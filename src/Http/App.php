<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\DocumentReads;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\MapResolver;
use ProtezaApi\Apilo\OrderCreateOp;
use ProtezaApi\Apilo\OrderDocumentOp;
use ProtezaApi\Apilo\OrderUiOp;
use ProtezaApi\Apilo\OrderUiRules;
use ProtezaApi\Apilo\PaymentTypeOp;
use ProtezaApi\Apilo\OrderNoteOp;
use ProtezaApi\Apilo\OrderPaymentOp;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Apilo\OrderTagOp;
use ProtezaApi\Apilo\ProductLookupOp;
use ProtezaApi\Apilo\SeriesOp;
use ProtezaApi\Core\Envelope;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Queue\JobRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\App as SlimApp;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Response;

/**
 * Fabryka serwisu HTTP — trasy v1 + middleware + envelop błędów (API.md).
 *
 * Scieżki (bez prefiksu — serwis JEST v1):
 *   GET  /health                    publiczny, least-disclosure
 *   GET  /session/status            main Bearer, `?probe=1` = żywa sonda
 *   POST /session/2fa               main Bearer, bramka przed rate-limitem
 *   POST /session/unblock           main Bearer, wymaga {confirm:"unblock"}
 *   GET  /jobs/{id}                 main Bearer
 *   GET  /orders/statuses|…         main Bearer, słowniki (MapCache)
 *   GET  /orders, /orders/{id}      main Bearer, proxy odczytów REST
 *   POST /orders/{id}/status        main Bearer, dispatch_op (kolejka)
 *   POST /internal/jobs/{id}/run    internal secret (loopback spawnera)
 *   POST /internal/session/probe    internal secret (keepalive)
 *
 * Middleware w kolejności wykonania: RateLimit → Auth (+sweep) → trasa.
 */
final class App
{
    public static function create(Ctx $ctx): SlimApp
    {
        $app = AppFactory::create(); // slim/psr7 auto-detect

        $app->addBodyParsingMiddleware();

        // Kolejność LIFO: ostatni add = pierwszy w kolejce.
        $app->add(new Middleware\AuthMiddleware($ctx));
        $app->add(new Middleware\RateLimitMiddleware($ctx));

        self::registerRoutes($app, $ctx);
        self::registerErrorHandler($app, $ctx->logger);

        return $app;
    }

    private static function registerRoutes(SlimApp $app, Ctx $ctx): void
    {
        $app->get('/health', self::health($ctx));
        $app->get('/session/status', self::sessionStatus($ctx));
        $app->post('/session/2fa', self::twoFactor($ctx));
        $app->post('/session/unblock', self::unblock($ctx));
        $app->get('/jobs/{id}', self::jobView($ctx));

        // Warstwa REST (faza 5b): słowniki PRZED /orders/{id} (trasy
        // statyczne mają pierwszeństwo, ale trzymamy kolejność wzorca
        // z wtyczki — czytelność i bezpieczeństwo na wypadek zmiany routera).
        $app->get('/orders/statuses', self::mapRoute($ctx, 'statuses', 'statuses'));
        $app->get('/orders/payment-types', self::mapRoute($ctx, 'payment', 'paymentTypes'));
        $app->get('/orders/tags', self::mapRoute($ctx, 'tags', 'tags'));
        $app->get('/orders/documents/map', self::mapRoute($ctx, 'docTypes', 'docTypes'));
        $app->get('/orders', self::ordersList($ctx));

        // Mutacje i trasy szczegółowe PRZED GET /orders/{id} (kolejność
        // jak we wtyczce — specyficzne ścieżki nie mogą zniknąć pod
        // wzorcem {id}).
        // Utworzenie zamówienia (kolejka) — walidacja draftu PRZED kolejką.
        $app->post('/orders', self::orderCreate($ctx));
        $app->post('/orders/{id}/payment-type', self::orderPaymentType($ctx));
        $app->post('/orders/{id}/status', self::orderStatus($ctx));
        // Panel-flow zamówień (faza C) — kolejność jak w kontrakcie wtyczki:
        // prices → items → items:remove → invoice-address.
        $app->post('/orders/{id}/prices', self::orderPrices($ctx));
        $app->post('/orders/{id}/items', self::orderItems($ctx));
        $app->post('/orders/{id}/items:remove', self::orderItemsRemove($ctx));
        $app->post('/orders/{id}/invoice-address', self::orderInvoiceAddress($ctx));
        $app->post('/orders/{id}/payments', self::orderPayments($ctx));
        $app->post('/orders/{id}/notes', self::orderNote($ctx));
        $app->post('/orders/{id}/tags', self::orderTag($ctx, OrderTagOp::ACTION_ATTACH));
        $app->delete('/orders/{id}/tags/{tag}', self::orderTag($ctx, OrderTagOp::ACTION_DETACH));

        // Wystawienie dokumentu (kolejka, ZA flagą features.document —
        // guard 403 przed walidacją, kolejność jak w wtyczce).
        $app->post('/orders/{id}/document', self::orderDocument($ctx));

        // Odczyty dokumentów/serii i produktu — TAKŻE przed GET /orders/{id}
        // (kolejność jak we wtyczce, komentarz wyżej). Bez kolejki i bez
        // flag: niczego nie zmieniamy w Apilo.
        $app->get('/documents/series', self::documentSeries($ctx));
        $app->get('/orders/{id}/documents/series', self::orderDocumentSeries($ctx));
        $app->get('/orders/{id}/documents', self::orderDocuments($ctx));
        $app->get('/orders/{id}/proforma', self::orderProforma($ctx));
        $app->get('/orders/{id}/media/{document}', self::orderMedia($ctx));
        $app->get('/products/{sku}', self::productFetch($ctx));

        $app->get('/orders/{id}', self::orderFetch($ctx));

        $app->post('/internal/jobs/{id}/run', self::internalRun($ctx));
        $app->post('/internal/session/probe', self::internalProbe($ctx));

        // Webhook SMS (faza 6): sekret dostawcy w handlerze (X-Webhook-Secret),
        // nie Bearer — dostawca SMS nie zna sekretu wewnętrznego serwisu.
        $app->post('/webhook/sms', self::inboundSms($ctx));
    }

    /* ================================================================== *
     * Trasy
     * ================================================================== */

    /** GET /health — publiczna liveness, zero sekretów w ciele (S1). */
    private static function health(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $gate = $ctx->gate->status();
            $body = Envelope::success([
                'ok'      => true,
                'service' => 'proteza-api-apilo',
                'env'     => (string) $ctx->settings->get('app.env', 'dev'),
                'queue'   => [
                    'enabled' => true,
                    'counts'  => $ctx->jobs->stateCounts(),
                ],
                'session' => [
                    'state'      => self::sessionState($ctx),
                    'lastChange' => (string) $ctx->settings->get('session.last_change', ''),
                ],
                // least disclosure: trasa publiczna — bez rejects/lockHeld
                'gate' => [
                    'allowed'       => $gate['allowed'],
                    'blocked'       => $gate['blocked'],
                    'reason'        => $gate['reason'],
                    'nextAttemptAt' => $gate['nextAttemptAt'],
                ],
                'features' => [
                    'sms_bridge' => (bool) $ctx->settings->get('features.sms_bridge', false),
                    'document'   => (bool) $ctx->settings->get('features.document', false),
                ],
            ]);

            return self::json($response, 200, $body, ['Cache-Control' => 'no-store']);
        };
    }

    /** GET /session/status — pełny stan sesji + bramki (za auth). */
    private static function sessionStatus(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $login = (string) $ctx->settings->get('apilo.ui_login', '');
            $pass = (string) $ctx->settings->get('apilo.ui_password', '');
            $configured = ('' !== $login && '' !== $pass);
            $hasSession = $configured && $ctx->store->exists($login);

            // ?probe=1 — żywa sonda panelu (kosztuje request, zero SMS).
            // UWAGA: PRZED złożeniem odpowiedzi — stan sesji liczony jest
            // po sondzie, żeby /session/status od razu pokazywał jej wynik.
            $probe = null;
            if ('1' === (string) ($request->getQueryParams()['probe'] ?? '')) {
                $probe = null !== $ctx->probe
                    ? (array) ($ctx->probe)()
                    : ['result' => 'not_configured', 'state' => 'unknown'];
            }

            $body = Envelope::success([
                'state'       => self::sessionState($ctx),
                'configured'  => $configured,
                'hasSession'  => $hasSession,
                'mode'        => $ctx->store->mode(),
                'panel'       => self::panelHost((string) $ctx->settings->get('apilo.panel_base', '')),
                'credentials' => $configured ? 'set' : 'missing',
                'lastCheck'   => [
                    'at'     => (int) $ctx->settings->get('session.last_check_at', 0),
                    'atText' => (string) $ctx->settings->get('session.last_check_text', ''),
                    'source' => (string) $ctx->settings->get('session.last_check_source', ''),
                ],
                'gate'        => $ctx->gate->status(),
            ]);

            if (null !== $probe) {
                $body['probe'] = $probe;
            }

            return self::json($response, 200, $body, ['Cache-Control' => 'no-store']);
        };
    }

    /** POST /session/2fa — domknięcie logowania kodem z SMS (API §3.2). */
    private static function twoFactor(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            // 1) Format BEZ kontaktem z panelem.
            $parsed = (array) $request->getParsedBody();
            $code = trim((string) ($parsed['code'] ?? ''));
            if (!preg_match('/^\d{6,8}$/', $code)) {
                throw HttpError::of('invalid_code', 'Kod musi mieć 6-8 cyfr.', 422);
            }

            // 2) Bramka PRZED rate-limitem: zamknięta bramka nie zużywa próby.
            $gate = $ctx->gate->status();
            if (!$gate['allowed']) {
                throw HttpError::of(
                    $gate['reason'] ?: 'login_cooldown',
                    SessionGate::message($gate['reason'] ?: 'login_cooldown'),
                    429,
                    ['nextAttemptAt' => $gate['nextAttemptAt']]
                );
            }

            // 3) Brak podpiętej domeny = brak panelu, nie próba logowania.
            if (null === $ctx->twoFactor) {
                throw HttpError::of('login_unavailable', 'Panel logowania nieosiągalny (domena 2FA nie podpięta).', 503);
            }

            // 4) Lock single-flight (race względem status() wyżej).
            $refusal = $ctx->gate->begin('handshake');
            if (null !== $refusal) {
                throw HttpError::of($refusal['code'], $refusal['message'], 429, [
                    'nextAttemptAt' => $refusal['nextAttemptAt'],
                ]);
            }

            // 5) Rate-limit 2fa: 10 / 10 min per IP (udane kasuje licznik).
            $conf = $ctx->settings->get('limits.twofa', [10, 600]);
            $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');
            if (!$ctx->limiter->hit('2fa', $ip, (int) ($conf[0] ?? 10), (int) ($conf[1] ?? 600))) {
                $ctx->gate->end('none'); // nie trzymamy locka przy odmowie
                throw HttpError::of('too_many_attempts', 'Zbyt wiele prób logowania — spróbuj później.', 429);
            }

            // 6) Seam domeny + zamknięcie bramki.
            try {
                $result = (array) ($ctx->twoFactor)($code);
            } catch (\Throwable $e) {
                $ctx->gate->end('none');
                throw $e;
            }
            $ok = !empty($result['success']);
            $outcome = (string) ($result['gateOutcome'] ?? ($ok ? 'ok' : 'infra'));
            $ctx->gate->end($outcome);

            if ($ok) {
                $ctx->limiter->reset('2fa', $ip);
                $ctx->settings->set('session.state', 'active');
                $ctx->settings->set('session.last_change', gmdate('Y-m-d H:i:s'));
                return self::json($response, 200, Envelope::success([
                    'state'   => 'active',
                    'message' => (string) ($result['message'] ?? 'Logowanie zakończone.'),
                ]));
            }

            $code2 = (string) ($result['code'] ?? 'apilo_2fa_failed');
            throw match ($code2) {
                'login_failed' => HttpError::of('login_failed', 'Apilo odrzuciło logowanie.', 401),
                'login_unavailable', 'panel_unreachable' => HttpError::of('login_unavailable', 'Panel nieosiągalny.', 503),
                default => HttpError::of($code2, (string) ($result['message'] ?? 'Logowanie nieudane.'), 422),
            };
        };
    }

    /** POST /session/unblock — odblokowanie po lockoucie (E4), z potwierdzeniem. */
    private static function unblock(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $parsed = (array) $request->getParsedBody();
            if ('unblock' !== (string) ($parsed['confirm'] ?? '')) {
                throw HttpError::of('confirm_required', 'Wymagane potwierdzenie: {"confirm": "unblock"}.', 422);
            }
            $ctx->gate->unblock('rest');

            return self::json($response, 200, Envelope::success([
                'gate' => $ctx->gate->status(),
            ]));
        };
    }

    /** GET /jobs/{id} — stan zadania z kolejki. */
    private static function jobView(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $job = $ctx->jobs->get((string) ($args['id'] ?? ''));
            if (null === $job) {
                throw HttpError::of('job_not_found', 'Nie znaleziono zadania o podanym id.', 404);
            }
            return self::json($response, 200, Envelope::success(JobView::of($job)));
        };
    }

    /** POST /internal/jobs/{id}/run — punkt wejścia loopbacka spawnera. */
    private static function internalRun(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $state = $ctx->runner->run((string) ($args['id'] ?? ''));
            if (null === $state) {
                throw HttpError::of('job_not_found', 'Nie znaleziono zadania o podanym id.', 404);
            }
            return self::json($response, 200, Envelope::success(JobView::of($state)));
        };
    }

    /** POST /internal/session/probe — keepalive: sonda + auto-handshake (E2). */
    private static function internalProbe(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $probe = null !== $ctx->probe
                ? (array) ($ctx->probe)()
                : ['result' => 'not_configured', 'state' => 'unknown'];
            $live = (string) ($probe['result'] ?? 'unknown');

            $handshake = $ctx->keepalive->maybeHandshake($live, static function () use ($ctx): array {
                if (null === $ctx->twoFactor) {
                    return ['success' => false, 'code' => 'login_unavailable'];
                }
                // Auto-handshake JEST próbą logowania — bramka jak w handlerze
                // /session/2fa (lock, cooldowny, licznik reject). Odmowa = zero
                // żądań do panelu i zero SMS.
                $refusal = $ctx->gate->begin('handshake');
                if (null !== $refusal) {
                    return ['success' => false, 'code' => (string) $refusal['code']];
                }
                try {
                    $result = (array) ($ctx->twoFactor)(''); // '' = kod z mostu SMS
                } catch (\Throwable $e) {
                    $ctx->gate->end('none');
                    throw $e;
                }
                $ok = !empty($result['success']);
                $ctx->gate->end((string) ($result['gateOutcome'] ?? ($ok ? 'ok' : 'infra')));
                return $result;
            });

            return self::json($response, 200, Envelope::success([
                'result'    => $live,
                'state'     => (string) ($probe['state'] ?? 'unknown'),
                'handshake' => $handshake,
            ]));
        };
    }

    /**
     * POST /webhook/sms — wejście SMS do skrzynki mostu 2FA (faza 6).
     *
     * Auth: `X-Webhook-Secret: <sms.webhook_secret>` ALBO
     * `Authorization: Bearer <internal secret>` (klient, który umie
     * wysłać nagłówek Authorization). Pusty `sms.webhook_secret` =
     * webhook dostępny WYŁĄCZNIE przez internal Bearer (brak nagłówka
     * albo zły sekret → 401 — nie ujawniamy stanu konfiguracji).
     *
     * Body (JSON): {from, text, receivedAt?} — receivedAt unix ts
     * (domyślnie zegar serwisu). Odpowiedź 202: SMS w skrzynce.
     */
    private static function inboundSms(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            // 1) Sekret webhooka (albo sekret wewnętrzny w Bearerze).
            $expected = (string) $ctx->settings->get('sms.webhook_secret', '');
            $provided = (string) $request->getHeaderLine('X-Webhook-Secret');
            $ok = '' !== $expected && hash_equals($expected, $provided);
            if (!$ok && '' !== $ctx->internalSecret) {
                $bearer = '';
                if (preg_match('/^Bearer\s+(\S+)$/i', (string) $request->getHeaderLine('Authorization'), $m)) {
                    $bearer = (string) $m[1];
                }
                $ok = '' !== $bearer && hash_equals($ctx->internalSecret, $bearer);
            }
            if (!$ok) {
                $ctx->logger->warning('webhook sms: odrzucony sekret');
                throw HttpError::of('invalid_token', 'Nieprawidłowy sekret webhooka.', 401);
            }

            // 2) Most niepodpięty albo źródło tylko-do-odczytu (pull) → 503.
            //    push() to umiejętność webhooka (WebhookSmsSource), nie portu
            //    SmsSourceInterface — sprawdzamy jawnie.
            if (!$ctx->sms instanceof \ProtezaApi\Ports\Sms\SmsSourceInterface
                || !method_exists($ctx->sms, 'push')) {
                throw HttpError::of('sms_bridge_unavailable', 'Most SMS nie jest podpięty.', 503);
            }

            // 3) Walidacja payloadu (webhook jest z zewnątrz — nie ufamy).
            $parsed = (array) $request->getParsedBody();
            if ([] === $parsed) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                $parsed = is_array($decoded) ? $decoded : [];
            }
            $from = trim((string) ($parsed['from'] ?? ''));
            $text = trim((string) ($parsed['text'] ?? ''));
            if ('' === $from || '' === $text || mb_strlen($from) > 64 || mb_strlen($text) > 4096) {
                throw HttpError::of('invalid_sms_payload', 'Payload SMS musi mieć pola from i text (do 64/4096 znaków).', 422);
            }
            // Zły UTF-8 (np. body application/x-www-form-urlencoded w złym
            // kodowaniu): odrzucamy, zanim trafi do KV — inaczej ring buffer
            // musiałby przechować zniekształcenia.
            if (!mb_check_encoding($from, 'UTF-8') || !mb_check_encoding($text, 'UTF-8')) {
                throw HttpError::of('invalid_sms_payload', 'Pola from i text muszą być poprawnym UTF-8.', 422);
            }
            $at = isset($parsed['receivedAt']) ? (int) $parsed['receivedAt'] : null;
            if (null !== $at && ($at <= 0 || $at > $ctx->clock->now() + 300)) {
                throw HttpError::of('invalid_sms_payload', 'receivedAt to unix ts z przeszłości (maks. +5 min tolerancji).', 422);
            }

            // 4) Do skrzynki.
            $idx = $ctx->sms->push($from, $text, $at);
            $ctx->logger->info('webhook sms: przyjęty', ['from' => $from, 'at' => $at ?? $ctx->clock->now()]);

            return self::json($response, 202, Envelope::success([
                'accepted' => true,
                'position' => $idx,
            ]));
        };
    }

    /* ================================================================== *
     * Warstwa REST (faza 5b): słowniki + proxy odczytów + order.status
     * ================================================================== */

    /**
     * GET /orders/statuses|payment-types|tags|documents/map — proxy słowników.
     *
     * Łańcuch MapCache (cache → świeże → długa kopia → błąd, backoff 60 s),
     * kontrakt 1:1 z API.md §3.1.
     *
     * @param string $spec        klucz w $ctx->maps (statuses|payment|tags|docTypes).
     * @param string $responseKey klucz zbioru w odpowiedzi (statuses|paymentTypes|…).
     */
    private static function mapRoute(Ctx $ctx, string $spec, string $responseKey): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx, $spec, $responseKey): ResponseInterface {
            $map = is_array($ctx->maps) ? ($ctx->maps[$spec] ?? null) : null;
            if (!$map instanceof MapCache) {
                throw HttpError::of('apilo_rest_unavailable', 'Brak połączenia z Apilo.', 503);
            }
            $refresh = '1' === (string) ($request->getQueryParams()['refresh'] ?? '');
            $cat = $map->get($refresh);
            if (!$cat['ok']) {
                throw HttpError::of((string) $cat['code'], (string) $cat['message'], (int) $cat['http']);
            }

            $body = Envelope::success([
                'count'    => count($cat['items']),
                'cachedAt' => gmdate('c', (int) $cat['at']),
                'fresh'    => (bool) $cat['fresh'],
                'stale'    => (bool) $cat['stale'],
                $responseKey => $cat['items'],
            ]);
            // Słownik prawie niezmienny — krótki cache oszczędza strzałów
            // do nas; przy ?refresh=1 nie cache'ujemy odpowiedzi (inaczej
            // sens wymuszania znika).
            return self::json($response, 200, $body, [
                'Cache-Control' => $refresh ? 'private, max-age=0, must-revalidate' : 'private, max-age=60',
            ]);
        };
    }

    /** GET /orders — lista zamówień z Apilo (proxy odczytowe, API §3.1). */
    private static function ordersList(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $query = [];

            $idExternal = trim((string) ($request->getQueryParams()['idExternal'] ?? ''));
            if ('' !== $idExternal) {
                if (strlen($idExternal) > 64 || !preg_match('/^[a-zA-Z0-9_\-.]+$/', $idExternal)) {
                    throw HttpError::of('invalid_id_external', 'idExternal: 1–64 znaki ze zbioru [a-zA-Z0-9_-.].', 422);
                }
                $query['idExternal'] = $idExternal;
            }

            $rawLimit = $request->getQueryParams()['limit'] ?? null;
            if (null !== $rawLimit && '' !== (string) $rawLimit) {
                if (!preg_match('/^\d+$/', (string) $rawLimit) || (int) $rawLimit < 1 || (int) $rawLimit > 100) {
                    throw HttpError::of('invalid_limit', 'Parametr "limit": liczba 1–100.', 422);
                }
                $query['limit'] = (int) $rawLimit;
            } else {
                $query['limit'] = 20;
            }

            $rawOffset = $request->getQueryParams()['offset'] ?? null;
            if (null !== $rawOffset && '' !== (string) $rawOffset) {
                if (!preg_match('/^\d+$/', (string) $rawOffset) || (int) $rawOffset > 100000) {
                    throw HttpError::of('invalid_offset', 'Parametr "offset": liczba 0–100000.', 422);
                }
                $query['offset'] = (int) $rawOffset;
            }

            $rest = self::rest($ctx);
            $res = $rest->request('GET', '/rest/api/orders/?' . http_build_query($query));
            if (!$res['success'] || !is_array($res['data'])) {
                self::rethrowOrderFetch($res);
            }

            $data = $res['data'];
            $orders = isset($data['orders']) && is_array($data['orders'])
                ? array_values($data['orders'])
                : [];

            return self::json($response, 200, Envelope::success([
                'orders'     => $orders,
                'totalCount' => (int) ($data['totalCount'] ?? count($orders)),
                'count'      => count($orders),
            ]));
        };
    }

    /** GET /orders/{id} — proxy odczytu zamówienia (API §3.1). */
    private static function orderFetch(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $rest = self::rest($ctx);
            $res = $rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
            if (!$res['success']) {
                self::rethrowOrderFetch($res);
            }

            return self::json($response, 200, Envelope::success(['order' => $res['data']]));
        };
    }

    /** Fabryka opa serii (odczyt z cache 90 s — patrz SeriesOp). */
    private static function seriesOp(Ctx $ctx): SeriesOp
    {
        return new SeriesOp(self::rest($ctx), $ctx->settings, $ctx->clock, $ctx->logger);
    }

    /** Fabryka odczytów dokumentów (mapa typów z rejestracji Bootstrapu). */
    private static function documentReads(Ctx $ctx): DocumentReads
    {
        $docTypes = (is_array($ctx->maps) && (($ctx->maps['docTypes'] ?? null) instanceof MapCache))
            ? $ctx->maps['docTypes']
            : null;

        return new DocumentReads(self::rest($ctx), self::seriesOp($ctx), $docTypes, $ctx->logger);
    }

    /**
     * GET /documents/series — stan serii numeracji PA/FA (API §3.1).
     *
     * Query: `?type=receipt|invoice|PA|FA|5|1` (domyślnie alias `receipt`),
     * `?refresh=1` (pomiń cache 90 s). Odczyt BEZ kolejki.
     */
    private static function documentSeries(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response) use ($ctx): ResponseInterface {
            $raw = $request->getQueryParams()['type'] ?? null;
            // Domyślny alias 'receipt' przechodzi przez predict bez
            // normalize (jak we wtyczce) — trafia w typ paragonu, bo
            // lookup rozróżnia tylko 'FA'.
            $series = (null === $raw || '' === trim((string) $raw))
                ? 'receipt'
                : SeriesOp::normalizeSeries($raw);
            if (null === $series) {
                throw HttpError::of('invalid_series', 'Parametr "type": receipt | invoice | PA | FA | 5 | 1.', 422);
            }
            $fresh = '1' === (string) ($request->getQueryParams()['refresh'] ?? '');

            $r = self::seriesOp($ctx)->predict($series, $fresh);
            if (empty($r['ok'])) {
                $code = (string) ($r['code'] ?: 'series_fetch_failed');
                $status = 502;
                if ('apilo_rest_unavailable' === $code) {
                    $status = 503;
                } elseif ('series_fetch_unauthorized' === $code) {
                    $status = 401;
                }
                throw HttpError::of($code, (string) $r['message'], $status);
            }

            return self::json($response, 200, Envelope::success([
                'series'          => $r['series'],
                'lastNumber'      => $r['lastNumber'],
                'predictedNumber' => $r['predictedNumber'],
                'totalCount'      => $r['totalCount'],
                'cachedAt'        => $r['cachedAt'],
                'fresh'           => $r['fresh'],
                'cacheSeconds'    => SeriesOp::CACHE_TTL,
            ]));
        };
    }

    /**
     * GET /orders/{id}/documents/series — stan serii W KONTEKŚCIE
     * zamówienia (A4b): paymentStatus bramki + istniejący dokument +
     * predykcja w jednym odczycie (API §3.1).
     */
    private static function orderDocumentSeries(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $raw = $request->getQueryParams()['type'] ?? null;
            $series = (null === $raw || '' === trim((string) $raw))
                ? 'PA'
                : SeriesOp::normalizeSeries($raw);
            if (null === $series) {
                throw HttpError::of('invalid_series', 'Parametr "type": receipt | invoice | PA | FA | 5 | 1.', 422);
            }
            $fresh = '1' === (string) ($request->getQueryParams()['refresh'] ?? '');

            $r = self::documentReads($ctx)->seriesForOrder($orderId, $series, $fresh);
            if (empty($r['success'])) {
                $code = (string) ($r['code'] ?: 'series_fetch_failed');
                $status = 502;
                if ('apilo_rest_unavailable' === $code) {
                    $status = 503;
                } elseif (in_array($code, ['order_fetch_unauthorized', 'series_fetch_unauthorized'], true)) {
                    $status = 401;
                } elseif ('order_not_found' === $code) {
                    $status = 404;
                }
                throw HttpError::of($code, (string) $r['message'], $status);
            }

            return self::json($response, 200, Envelope::success($r));
        };
    }

    /** GET /orders/{id}/documents — lista dokumentów zamówienia (API §3.1). */
    private static function orderDocuments(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $list = self::documentReads($ctx)->listDocuments($orderId);
            if (empty($list['success'])) {
                throw HttpError::of(
                    (string) $list['code'],
                    (string) $list['message'],
                    (int) ($list['http'] ?? 502)
                );
            }

            return self::json($response, 200, Envelope::success([
                'order'      => $orderId,
                'documents'  => $list['documents'],
                'totalCount' => $list['totalCount'],
            ]));
        };
    }

    /** GET /orders/{id}/proforma — proforma jako PDF base64 (API §3.1). */
    private static function orderProforma(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $out = self::documentReads($ctx)->fetchProforma($orderId);
            if (empty($out['success'])) {
                throw HttpError::of(
                    (string) ($out['code'] ?? 'proforma_failed'),
                    (string) ($out['message'] ?? 'Nie udało się pobrać proformy.'),
                    (int) ($out['http'] ?? 502)
                );
            }

            return self::json($response, 200, Envelope::success([
                'order'     => $orderId,
                'document'  => $out['document'],
                'mime'      => 'application/pdf',
                'size'      => $out['size'],
                'pdfBase64' => $out['pdfBase64'],
            ]));
        };
    }

    /**
     * GET /orders/{id}/media/{document} — generyczny PDF dowolnego
     * dokumentu zamówienia (faza D, API §3.1). `{document}` = id z listy
     * `GET /orders/{id}/documents` (upstream przyjmuje samo `\d+`).
     */
    private static function orderMedia(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }
            $docId = trim((string) ($args['document'] ?? ''));
            if (1 !== preg_match('/^\d{1,11}$/', $docId)) {
                throw HttpError::of(
                    'invalid_document_id',
                    'Id dokumentu: same cyfry (1–11) z listy GET /orders/{id}/documents.',
                    422
                );
            }

            $out = self::documentReads($ctx)->fetchMedia($orderId, (int) $docId);
            if (empty($out['success'])) {
                throw HttpError::of(
                    (string) ($out['code'] ?? 'document_fetch_failed'),
                    (string) ($out['message'] ?? 'Nie udało się pobrać dokumentu.'),
                    (int) ($out['http'] ?? 502)
                );
            }

            return self::json($response, 200, Envelope::success([
                'order'      => $orderId,
                'documentId' => (int) $docId,
                'mime'       => 'application/pdf',
                'size'       => $out['size'],
                'pdfBase64'  => $out['pdfBase64'],
            ]));
        };
    }

    /**
     * GET /products/{sku} — lookup produktu w magazynie (API §3.1).
     *
     * Mapowanie: brak konfiguracji → 503, http_404 → 404 (kontrakt #2:
     * „brak"), pozostałe http i błędy transportu → 502 (NIE 401 — klient
     * pomyliłby to z odrzuceniem naszego Bearera).
     */
    private static function productFetch(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $sku = trim((string) ($args['sku'] ?? ''));
            if (1 !== preg_match('/^[A-Za-z0-9._-]{1,64}$/', $sku)) {
                throw HttpError::of('invalid_sku', 'SKU: 1-64 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $found = ProductLookupOp::find(self::rest($ctx), $sku);

            if (!empty($found['error'])) {
                $msg = (string) ($found['message'] ?? '');
                if ('apilo_rest_unavailable' === $msg || 'apilo_rest_not_connected' === $msg) {
                    throw HttpError::of('apilo_rest_unavailable', 'Brak połączenia z magazynem Apilo.', 503);
                }
                if ('http_404' === $msg) {
                    // 404 z endpointu listy = dla konsumenta „brak" —
                    // zgodnie z kontraktem #2 nie rozróżniamy dalej.
                    throw HttpError::of('product_not_found', 'Nie znaleziono produktu o podanym SKU.', 404);
                }
                // Pozostałe http_*** i błędy transportu (0-code) → 502.
                throw HttpError::of('product_lookup_failed', 'Nie udało się odczytać produktu z Apilo.', 502);
            }

            if (empty($found['found'])) {
                throw HttpError::of('product_not_found', 'Nie znaleziono produktu o podanym SKU.', 404);
            }

            $row = is_array($found['product'] ?? null) ? $found['product'] : [];
            return self::json($response, 200, Envelope::success([
                'product' => [
                    'sku'          => (string) ($row['sku'] ?? ''),
                    'name'         => (string) ($row['name'] ?? ''),
                    'priceWithTax' => $row['priceWithTax'] ?? null,
                    'tax'          => $row['tax'] ?? null,
                ],
            ]));
        };
    }

    /**
     * POST /orders — utworzenie zamówienia w Apilo (serce scenariusza czatowego).
     *
     * Kolejność jak we wtyczce: walidacja draftu (`parseOrder`, czysta —
     * złe żądanie nie tworzy joba) → ref joba = idExternal (do 32 znaków)
     * → dispatch_op (async / ?wait=1 / ?dry_run=1; dry_run buduje payload
     * jako wouldSubmit bez sieci).
     */
    private static function orderCreate(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $body = (array) $request->getParsedBody();

            $parsed = OrderCreateOp::parseOrder($body);
            if (empty($parsed['success'])) {
                throw HttpError::of(
                    'invalid_order',
                    (string) ($parsed['message'] ?? 'Nieprawidłowe dane zamówienia.'),
                    422
                );
            }

            // Ref joba w Dzienniku: idExternal nadawcy (o ile podany).
            $ref = mb_substr((string) ($parsed['draft']['idExternal'] ?? ''), 0, 32);

            $flags = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderCreateOp::OP,
                $ref,
                ['order' => $parsed['draft']],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/payment-type — zmiana formy płatności przez panel UI
     * (kolejka; REST Apilo nie ma PUT dla paymentType).
     *
     * Kolejność jak we wtyczce: walidacja id → walidacja pola (tylko
     * string/int — JSON 42.5, true, tablica = 422) → limit 256 znaków →
     * resolve w słowniku payment/map → powtórka Idempotency-Key WYGRYWA
     * z odrzuceniem resolve (padający upstream nie psuje powtórki) →
     * dispatch_op (async / ?wait=1 / ?dry_run=1 — dry_run parsuje
     * formularz i zwraca wouldSubmit bez zapisu).
     */
    private static function orderPaymentType(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Id PRZED resztą: tania walidacja, zanim ktokolwiek obejrzy słownik.
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();
            $raw = $body['paymentType'] ?? null;
            if (!is_string($raw) && !is_int($raw)) {
                throw HttpError::of(
                    'invalid_payment_type',
                    'Pole "paymentType" musi być id (liczbą), key (np. "PAYMENT_TYPE_CASH_CARD") albo nazwą formy płatności. Lista: GET /orders/payment-types.',
                    422
                );
            }
            // Limit długości PRZED resolve() — normalizacja kosztuje regexy
            // na całym wejściu; mb_substr nie psuje UTF-8 jak substr.
            if (is_string($raw) && strlen($raw) > 256) {
                $raw = mb_substr($raw, 0, 256);
            }

            $flags = self::dispatchFlags($request, $body);

            $resolved = self::resolveMap($ctx, 'payment', 'paymentType', 'payment_type', $raw, self::paymentMessages());
            if (empty($resolved['ok'])) {
                // Powtórka Idempotency-Key PRZED uznaniem błędu (scope nie
                // zależy od payloadu — padający słownik nie psuje powtórki).
                $replay = self::idempotentReplay($ctx, PaymentTypeOp::OP, $orderId, $flags['idem'], $flags['dry'], $flags['wait']);
                if (null !== $replay) {
                    return self::json($response, $replay['status'], $replay['body']);
                }
                $extra = !empty($resolved['candidates']) ? ['candidates' => $resolved['candidates']] : [];
                throw HttpError::of((string) $resolved['code'], (string) $resolved['message'], (int) $resolved['http'], $extra);
            }

            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                PaymentTypeOp::OP,
                $orderId,
                ['paymentType' => (int) $resolved['paymentType']['id']],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/prices — zmiana cen pozycji (kolejka, panel flow).
     *
     * Walidacja payloadu 422 PRZED koleijką (bez resolve słownika —
     * powtórka Idempotency-Key rozstrzyga dopiero w dispatchFlags).
     */
    private static function orderPrices(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Payload PRZED id — 1:1 z kontraktem wtyczki: tam handler
            // parsuje body, a format id z trasy waliduje dopiero
            // `dispatch_op` (w portcie robimy to w tym samym miejscu —
            // tu, po payloadzie). Złe id + zły payload → błąd payloadu.
            $body    = (array) $request->getParsedBody();
            $targets = OrderUiRules::parsePriceTargets($body['items'] ?? null);
            if (null === $targets) {
                throw HttpError::of(
                    'invalid_items',
                    'Pole "items" musi być niepustą listą pozycji: {sku|name, price (liczba >= 0), qty?}.',
                    422
                );
            }

            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $flags      = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderUiOp::PRICES,
                $orderId,
                ['targets' => $targets],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/items — dopisanie pozycji (kolejka, panel flow).
     */
    private static function orderItems(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Payload PRZED id — 1:1 z kontraktem wtyczki (patrz orderPrices).
            $body  = (array) $request->getParsedBody();
            $items = OrderUiRules::parseAddItems($body['items'] ?? null);
            if (null === $items) {
                throw HttpError::of(
                    'invalid_items',
                    'Pole "items" musi być niepustą listą pozycji: {sku|name, price (liczba >= 0), qty? (>= 1)}.',
                    422
                );
            }

            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $flags      = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderUiOp::ITEMS,
                $orderId,
                ['items' => $items],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/items:remove — usunięcie pozycji (kolejka, panel flow).
     */
    private static function orderItemsRemove(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Payload PRZED id — 1:1 z kontraktem wtyczki (patrz orderPrices).
            $body    = (array) $request->getParsedBody();
            $targets = OrderUiRules::parseRemoveTargets($body['targets'] ?? null);
            if (null === $targets) {
                throw HttpError::of(
                    'invalid_targets',
                    'Pole "targets" musi być niepustą listą celów: {sku|name, index?}.',
                    422
                );
            }

            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $flags      = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderUiOp::REMOVE,
                $orderId,
                ['targets' => $targets],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/invoice-address — dane nabywcy na fakturę (kolejka,
     * panel flow bez prefetch REST — upstream nie ma addressInvoice).
     * Alias pola: `address` zamiast `addr` (zgodność z naturalnym zapisem).
     */
    private static function orderInvoiceAddress(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Payload PRZED id — 1:1 z kontraktem wtyczki (patrz orderPrices).
            $body = (array) $request->getParsedBody();
            $raw  = $body['addr'] ?? null;
            if (null === $raw && isset($body['address'])) {
                $raw = $body['address']; // "addr" wg kontraktu, "address" w naturalnym zapisie
            }
            $addr = OrderUiRules::parseInvoiceAddr($raw);
            if (null === $addr) {
                throw HttpError::of(
                    'invalid_addr',
                    'Pole "addr" musi być niepustym obiektem z rozpoznawanych kluczy: ' . implode(', ', OrderUiRules::invoiceAddrKeys()) . '.',
                    422
                );
            }

            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $flags      = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderUiOp::INVOICE,
                $orderId,
                ['addr' => $addr],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/status — zmiana statusu (kolejka, API §3.3).
     *
     * Kolejność jak we wtyczce: walidacja id → walidacja pola → resolve
     * w słowniku (bez mapy żądania nie da się zwalidować → 502/503 bez
     * joba) → powtórka Idempotency-Key wygrywa z odrzuceniem resolve →
     * dispatch_op (async / ?wait=1 / ?dry_run=1).
     */
    private static function orderStatus(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Id PRZED resztą: tania walidacja, zanim ktokolwiek obejrzy słownik.
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();
            $raw = $body['status'] ?? null;
            if (!is_string($raw) && !is_int($raw)) {
                throw HttpError::of(
                    'invalid_status',
                    'Pole "status" musi być id (liczbą), key (np. "STATUS_9") albo nazwą statusu (np. "W realizacji"). Lista: GET /orders/statuses.',
                    422
                );
            }
            if (is_string($raw) && strlen($raw) > 256) {
                $raw = mb_substr($raw, 0, 256);
            }

            $flags = self::dispatchFlags($request, $body);
            $dry = $flags['dry'];
            $wait = $flags['wait'];
            $idem = $flags['idem'];

            // Resolve w słowniku (bez mapy = brak możliwości walidacji).
            $resolved = self::resolveStatus($ctx, $raw);
            if (empty($resolved['ok'])) {
                // Powtórka Idempotency-Key PRZED uznaniem błędu: nieświeży
                // cache nie może zepsuć powtórki (scope nie zależy od payloadu).
                $replay = self::idempotentReplay($ctx, OrderStatusOp::OP, $orderId, $idem, $dry, $wait);
                if (null !== $replay) {
                    return self::json($response, $replay['status'], $replay['body']);
                }
                $extra = !empty($resolved['candidates']) ? ['candidates' => $resolved['candidates']] : [];
                throw HttpError::of(
                    (string) $resolved['code'],
                    (string) $resolved['message'],
                    (int) $resolved['http'],
                    $extra
                );
            }

            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderStatusOp::OP,
                $orderId,
                ['status' => (int) $resolved['status']['id']],
                $idem,
                $dry,
                $wait
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/payments — rejestracja wpłaty (kolejka).
     *
     * Kolejność jak we wtyczce: walidacja id → walidacje skalarne
     * (amount/paymentDate/idExternal/comment PRZED słownikiem — literówka
     * w kwocie nie może generować strzału w padający upstream) → resolve
     * formy płatności (replay przed resolve) → dispatch_op.
     */
    private static function orderPayments(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();

            $amount = OrderPaymentOp::parseAmount($body['amount'] ?? null);
            if (null === $amount) {
                throw HttpError::of('invalid_amount', 'Pole "amount" musi być liczbą od 0.01 do 9999999.99 (kwota wpłaty).', 422);
            }
            $paymentDate = OrderPaymentOp::parseDate($body['paymentDate'] ?? null);
            if (null === $paymentDate) {
                throw HttpError::of('invalid_payment_date', 'Pole "paymentDate" musi być datą (YYYY-MM-DD albo ISO 8601, np. 2026-12-12T20:00:00Z).', 422);
            }
            $idExternal = '';
            if (isset($body['idExternal'])) {
                // Tablica/obiekt zamiast tekstu = 422, nie warning przy rzutowaniu.
                if (!is_scalar($body['idExternal'])) {
                    throw HttpError::of('invalid_id_external', 'idExternal: maks. 64 znaki [a-zA-Z0-9_-.].', 422);
                }
                if ('' !== trim((string) $body['idExternal'])) {
                    $idExternal = OrderPaymentOp::parseIdExternal($body['idExternal']);
                    if (null === $idExternal) {
                        throw HttpError::of('invalid_id_external', 'idExternal: maks. 64 znaki [a-zA-Z0-9_-.].', 422);
                    }
                }
            }
            $comment = '';
            if (isset($body['comment'])) {
                if (!is_scalar($body['comment'])) {
                    throw HttpError::of('invalid_comment', 'Pole "comment" musi być tekstem do 128 znaków.', 422);
                }
                if ('' !== trim((string) $body['comment'])) {
                    $comment = OrderPaymentOp::parseComment($body['comment']);
                    if (null === $comment) {
                        throw HttpError::of('invalid_comment', 'Pole "comment" musi być tekstem do 128 znaków.', 422);
                    }
                }
            }

            $raw = $body['type'] ?? null;
            if (!is_string($raw) && !is_int($raw)) {
                throw HttpError::of(
                    'invalid_payment_type',
                    'Pole "type" musi być id (liczbą), key albo nazwą formy płatności. Lista: GET /orders/payment-types.',
                    422
                );
            }
            if (is_string($raw) && strlen($raw) > 256) {
                $raw = mb_substr($raw, 0, 256);
            }

            $flags = self::dispatchFlags($request, $body);

            $resolved = self::resolveMap($ctx, 'payment', 'paymentType', 'payment_type', $raw, self::paymentMessages());
            if (empty($resolved['ok'])) {
                $replay = self::idempotentReplay($ctx, OrderPaymentOp::OP, $orderId, $flags['idem'], $flags['dry'], $flags['wait']);
                if (null !== $replay) {
                    return self::json($response, $replay['status'], $replay['body']);
                }
                $extra = !empty($resolved['candidates']) ? ['candidates' => $resolved['candidates']] : [];
                throw HttpError::of((string) $resolved['code'], (string) $resolved['message'], (int) $resolved['http'], $extra);
            }

            $payload = [
                'type'        => (int) $resolved['paymentType']['id'],
                'amount'      => $amount,
                'paymentDate' => $paymentDate,
            ];
            if ('' !== $idExternal) {
                $payload['idExternal'] = $idExternal;
            }
            if ('' !== $comment) {
                $payload['comment'] = $comment;
            }

            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderPaymentOp::OP,
                $orderId,
                $payload,
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/notes — notatka do zamówienia (kolejka).
     *
     * Walidacja id → walidacji komentarza i typu → dispatch_op.
     * Bez słownika, więc bez ścieżki replay-przed-resolve.
     */
    private static function orderNote(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();

            $comment = OrderNoteOp::parseComment($body['comment'] ?? null);
            if (null === $comment) {
                throw HttpError::of(
                    'invalid_comment',
                    'Pole "comment" jest wymagane (niepusty tekst, maks. ' . OrderNoteOp::COMMENT_MAX . ' znaków).',
                    422
                );
            }
            $type = OrderNoteOp::parseType($body['type'] ?? null);
            if (null === $type) {
                throw HttpError::of('invalid_note_type', 'Pole "type" musi być 1 (wiadomość od klienta) albo 2 (notatka wewnętrzna).', 422);
            }

            $flags = self::dispatchFlags($request, $body);
            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderNoteOp::OP,
                $orderId,
                ['comment' => $comment, 'type' => $type],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/tags · DELETE /orders/{id}/tags/{tag} — tagi.
     *
     * Jedna operacja na obie trasy (różnicuje je `action`), resolve
     * w słowniku tagów przed kolejką — jak statusy (replay przed resolve).
     *
     * @param string $action OrderTagOp::ACTION_ATTACH|ACTION_DETACH.
     */
    private static function orderTag(Ctx $ctx, string $action): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx, $action): ResponseInterface {
            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();
            $raw = OrderTagOp::ACTION_ATTACH === $action
                ? ($body['tag'] ?? null)
                : ($args['tag'] ?? null);
            if (!is_string($raw) && !is_int($raw)) {
                throw HttpError::of(
                    'invalid_tag',
                    'Pole "tag" musi być id (liczbą), key albo nazwą tagu. Lista: GET /orders/tags.',
                    422
                );
            }
            if (is_string($raw) && strlen($raw) > 256) {
                $raw = mb_substr($raw, 0, 256);
            }

            $flags = self::dispatchFlags($request, $body);

            $resolved = self::resolveMap($ctx, 'tags', 'tag', 'tag', $raw, self::tagMessages());
            if (empty($resolved['ok'])) {
                $replay = self::idempotentReplay($ctx, OrderTagOp::OP, $orderId, $flags['idem'], $flags['dry'], $flags['wait']);
                if (null !== $replay) {
                    return self::json($response, $replay['status'], $replay['body']);
                }
                $extra = !empty($resolved['candidates']) ? ['candidates' => $resolved['candidates']] : [];
                throw HttpError::of((string) $resolved['code'], (string) $resolved['message'], (int) $resolved['http'], $extra);
            }

            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderTagOp::OP,
                $orderId,
                ['tag' => (int) $resolved['tag']['id'], 'action' => $action],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * POST /orders/{id}/document — wystawienie dokumentu (ZA flagą).
     *
     * W v1 flaga `features.document` zwykle wyłączona → 403 `feature_off`
     * ZANIM ktokolwiek obejrzy słownik typów (kolejność jak we wtyczce:
     * guard → walidacja id → print/type/idExternal → resolve z powtórką
     * Idempotency-Key PRZED uznaniem błędu słownika → dispatch_op).
     */
    private static function orderDocument(Ctx $ctx): callable
    {
        return function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($ctx): ResponseInterface {
            // Guard PRZED walidacją — wzorzec wtyczki (feature_off 403).
            if (!(bool) $ctx->settings->get('features.document', false)) {
                throw HttpError::of(
                    'feature_off',
                    'Operacja document jest w v1 wyłączona (zakres: bez wystawiania dokumentów).',
                    403
                );
            }

            $orderId = trim((string) ($args['id'] ?? ''));
            if (!self::validOrderId($orderId)) {
                throw HttpError::of('invalid_order_id', 'Id zamówienia: 1-32 znaki ze zbioru [A-Za-z0-9._-].', 422);
            }

            $body = (array) $request->getParsedBody();

            $print = null;
            if (array_key_exists('print', $body)) {
                if (!is_bool($body['print'])) {
                    throw HttpError::of(
                        'invalid_print',
                        'Pole "print" musi być logiczne (true = wymuś druk, false = bez druku, brak = auto dla paragonu).',
                        422
                    );
                }
                $print = $body['print'];
            }

            $raw = $body['type'] ?? null;
            if (!is_string($raw) && !is_int($raw)) {
                throw HttpError::of(
                    'invalid_document_type',
                    'Pole "type" musi być id (liczbą), key (np. "E_PRO_FORMA") albo nazwą typu dokumentu. Lista: GET /orders/documents/map.',
                    422
                );
            }
            if (is_string($raw) && strlen($raw) > 256) {
                $raw = mb_substr($raw, 0, 256);
            }

            $flags = self::dispatchFlags($request, $body);

            $resolved = self::resolveMap($ctx, 'docTypes', 'docType', 'document_type', $raw, self::documentTypeMessages());
            if (empty($resolved['ok'])) {
                // Powtórka Idempotency-Key PRZED słownikiem (scope nie
                // zależy od payloadu — padający upstream nie psuje powtórki).
                $replay = self::idempotentReplay($ctx, OrderDocumentOp::OP, $orderId, $flags['idem'], $flags['dry'], $flags['wait']);
                if (null !== $replay) {
                    return self::json($response, $replay['status'], $replay['body']);
                }
                $extra = !empty($resolved['candidates']) ? ['candidates' => $resolved['candidates']] : [];
                throw HttpError::of((string) $resolved['code'], (string) $resolved['message'], (int) $resolved['http'], $extra);
            }

            $idExternal = '';
            if (isset($body['idExternal'])) {
                if (!is_scalar($body['idExternal'])) {
                    throw HttpError::of('invalid_id_external', 'idExternal: 1–36 znaków [a-zA-Z0-9_-.] (ref dokumentu).', 422);
                }
                if ('' !== trim((string) $body['idExternal'])) {
                    $idExternal = OrderDocumentOp::parseIdExternal($body['idExternal']);
                    if (null === $idExternal) {
                        throw HttpError::of('invalid_id_external', 'idExternal: 1–36 znaków [a-zA-Z0-9_-.] (ref dokumentu).', 422);
                    }
                }
            }

            $dispatcher = new OpDispatcher($ctx->jobs, $ctx->runner);
            $out = $dispatcher->dispatch(
                OrderDocumentOp::OP,
                $orderId,
                [
                    'docType'    => (int) $resolved['docType']['id'],
                    // K1: key typu rozpoznany tym samym katalogiem, który
                    // zobaczy job — eliminuje rozjazd cache'u mapy 12 h.
                    'docKey'     => (string) ($resolved['docType']['key'] ?? ''),
                    'idExternal' => $idExternal,
                    'print'      => $print,
                ],
                $flags['idem'],
                $flags['dry'],
                $flags['wait']
            );
            return self::json($response, $out['status'], $out['body']);
        };
    }

    /**
     * Rozpoznanie statusu (wąska wrzutka na wspólny resolveMap).
     *
     * @return array{ok:bool, status:?array, code:string, http:int, message:string, candidates?:array}
     */
    private static function resolveStatus(Ctx $ctx, mixed $raw): array
    {
        return self::resolveMap($ctx, 'statuses', 'status', 'status', $raw, self::statusMessages());
    }

    /**
     * Rozpoznanie wartości przez MapResolver + MapCache (wynik resolve,
     * NIGDY wyjątek — wołający mapuje kod/http na envelope).
     *
     * Klucz wyniku w `$field` (MapResolver kładzie rezultat pod nim).
     *
     * @param string $spec     klucz w $ctx->maps (statuses|payment|tags|docTypes).
     * @param string $field    klucz encji w wyniku ('status'|'paymentType'|'tag'|'docType').
     * @param string $kind     prefiks kodów błędu ('status' → invalid/unknown/ambiguous_status).
     * @param array  $messages {invalid, unknown, ambiguous} — teksty z placeholderami.
     * @return array{ok:bool, <field>:?array, code:string, http:int, message:string, candidates?:array}
     */
    private static function resolveMap(Ctx $ctx, string $spec, string $field, string $kind, mixed $raw, array $messages): array
    {
        $map = is_array($ctx->maps) ? ($ctx->maps[$spec] ?? null) : null;
        if (!$map instanceof MapCache) {
            return [
                'ok'      => false,
                $field    => null,
                'code'    => 'apilo_rest_unavailable',
                'http'    => 503,
                'message' => 'Brak połączenia z Apilo: brak słownika.',
            ];
        }

        $cat = $map->get(false);
        if (!$cat['ok']) {
            return [
                'ok'      => false,
                $field    => null,
                'code'    => (string) $cat['code'],
                'http'    => (int) $cat['http'],
                'message' => (string) $cat['message'],
            ];
        }

        $resolve = static fn (array $items, bool $fresh, ?callable $retry): array => MapResolver::resolve([
            'input'    => $raw,
            'items'    => $items,
            'field'    => $field,
            'kind'     => $kind,
            'fresh'    => $fresh,
            'retry'    => $retry,
            'messages' => $messages,
        ]);

        // Nieznane id przy nieświeżym cache = jedno ponowne pobranie
        // (bez obejścia backoffu — padający upstream i tak da błąd mapy).
        return $resolve($cat['items'], (bool) $cat['fresh'], static function ($in) use ($map, $field, $kind, $messages): array {
            $again = $map->get(true);
            if (!$again['ok']) {
                return [
                    'ok'      => false,
                    $field    => null,
                    'code'    => (string) $again['code'],
                    'http'    => (int) $again['http'],
                    'message' => (string) $again['message'],
                ];
            }
            return MapResolver::resolve([
                'input'    => $in,
                'items'    => $again['items'],
                'field'    => $field,
                'kind'     => $kind,
                'fresh'    => (bool) $again['fresh'],
                'messages' => $messages,
            ]);
        });
    }

    /** @return array{invalid:string, unknown:string, ambiguous:string} */
    private static function statusMessages(): array
    {
        return [
            'invalid'   => 'Pole "status" musi być id (liczbą), key (np. "STATUS_9") albo nazwą statusu (np. "W realizacji"). Lista: GET /orders/statuses.',
            'unknown'   => 'Nie rozpoznano statusu "{shown}". Lista statusów: GET /orders/statuses.',
            'ambiguous' => 'Status "{shown}" pasuje do {count} pozycji — podaj dokładniej (id albo key). Lista: GET /orders/statuses.',
        ];
    }

    /** @return array{invalid:string, unknown:string, ambiguous:string} */
    private static function paymentMessages(): array
    {
        return [
            'invalid'   => 'Pole "paymentType" musi być id (liczbą), key (np. "PAYMENT_TYPE_CASH_CARD") albo nazwą formy płatności. Lista: GET /orders/payment-types.',
            'unknown'   => 'Nie rozpoznano formy płatności "{shown}". Lista: GET /orders/payment-types.',
            'ambiguous' => 'Forma płatności "{shown}" pasuje do kilku pozycji ({count}) — podaj id albo pełną nazwę.',
        ];
    }

    /** @return array{invalid:string, unknown:string, ambiguous:string} */
    private static function tagMessages(): array
    {
        return [
            'invalid'   => 'Pole "tag" musi być id (liczbą), key albo nazwą tagu. Lista: GET /orders/tags.',
            'unknown'   => 'Nie rozpoznano tagu "{shown}". Lista tagów: GET /orders/tags.',
            'ambiguous' => 'Tag "{shown}" pasuje do {count} pozycji — podaj dokładniej (id albo key). Lista: GET /orders/tags.',
        ];
    }

    /** @return array{invalid:string, unknown:string, ambiguous:string} */
    private static function documentTypeMessages(): array
    {
        return [
            'invalid'   => 'Pole "type" musi być id (liczbą), key (np. "E_PRO_FORMA") albo nazwą typu dokumentu. Lista: GET /orders/documents/map.',
            'unknown'   => 'Nie rozpoznano typu dokumentu "{shown}". Lista: GET /orders/documents/map.',
            'ambiguous' => 'Typ dokumentu "{shown}" pasuje do kilku pozycji ({count}) — podaj id albo pełną nazwę.',
        ];
    }

    /**
     * Wspólne flagi dispatch_op: dry_run / wait / Idempotency-Key
     * (z walidacją długości — identyczne dla każdej mutacji).
     *
     * @return array{dry:bool, wait:bool, idem:string}
     */
    private static function dispatchFlags(ServerRequestInterface $request, array $body): array
    {
        $query = $request->getQueryParams();
        $dry = '1' === (string) ($query['dry_run'] ?? '') || !empty($body['dryRun']);
        $wait = $dry || '1' === (string) ($query['wait'] ?? '');
        $idem = trim((string) $request->getHeaderLine('Idempotency-Key'));
        if (strlen($idem) > OpDispatcher::MAX_IDEMPOTENCY_LENGTH) {
            throw HttpError::of(
                'invalid_idempotency_key',
                'Idempotency-Key może mieć najwyżej ' . OpDispatcher::MAX_IDEMPOTENCY_LENGTH . ' znaków.',
                422
            );
        }
        return ['dry' => $dry, 'wait' => $wait, 'idem' => $idem];
    }

    /**
     * Powtórka z `Idempotency-Key`, gdy resolve odrzucił żądanie.
     *
     * scope zależy tylko od operacji, zamówienia i klucza (NIE od payloadu),
     * więc istniejący job odszukamy przed słownikiem — padający upstream
     * nie psuje powtórki.
     *
     * @param string $op nazwa operacji (OrderStatusOp::OP, OrderNoteOp::OP, …).
     * @return array{status:int, body:array}|null null = brak powtórki.
     */
    private static function idempotentReplay(Ctx $ctx, string $op, string $orderId, string $idem, bool $dry, bool $wait): ?array
    {
        if ('' === $idem || $dry) {
            return null; // podgląd nie ma klucza (scopeKey zwraca '')
        }
        $stored = JobRepository::scopeKey($op, $orderId, [], $idem);
        if ('' === $stored) {
            return null;
        }
        $existing = $ctx->jobs->findByStoredKey($stored);
        if (null === $existing) {
            return null;
        }

        // Ten sam bieg co dispatch: 202 bez ?wait, stan joba z ?wait=1
        // (done/failed zwraca się bez ponownego wykonania — JobRunner).
        $state = $wait
            ? $ctx->runner->dispatch($existing, true)
            : $existing;
        return $wait
            ? ['status' => 200, 'body' => Envelope::success(JobView::of($state) ?? [])]
            : ['status' => 202, 'body' => Envelope::accepted((string) $existing['id'], (JobView::of($state) ?? []) + ['dedup' => true])];
    }

    /** Instancja ApiloRest albo 503, gdy warstwa REST niepodpięta. */
    private static function rest(Ctx $ctx): ApiloRest
    {
        if (!$ctx->rest instanceof ApiloRest) {
            throw HttpError::of('apilo_rest_unavailable', 'Brak połączenia z Apilo.', 503);
        }
        return $ctx->rest;
    }

    /**
     * Mapowanie błędu odczytu zamówienia na kontrakt (API §3.1):
     * 503 brak połączenia / 404 brak / 401 auth upstreama / 502 inne.
     * Zawsze rzuca — sygnatura dla czytelności wołań.
     */
    private static function rethrowOrderFetch(array $res): never
    {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];
        if (0 === $code || false !== strpos($msg, 'apilo_rest_')) {
            throw HttpError::of('apilo_rest_unavailable', 'Brak połączenia z Apilo.', 503);
        }
        if ('http_404' === $msg) {
            throw HttpError::of('order_not_found', 'Nie znaleziono zamówienia w Apilo.', 404);
        }
        if (in_array($code, [401, 403], true)) {
            throw HttpError::of('order_fetch_unauthorized', 'Apilo odrzuciło autoryzację (HTTP ' . $code . ').', 401);
        }
        throw HttpError::of('order_fetch_failed', 'Apilo zwróciło HTTP ' . $code . '.', 502);
    }

    /**
     * L9: format id zamówienia dopuszczalny w URL-ach Apilo.
     *
     * 1-32 znaki ze zbioru [A-Za-z0-9._-]; kropki dopuszczalne (format
     * Apilo), ale NIE same kropki — `rawurlencode()` nie koduje kropki,
     * więc `..` zmodyfikowałoby ścieżkę upstream.
     */
    private static function validOrderId(string $id): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9._-]{1,32}$/', $id)
            && 1 !== preg_match('/^\.+$/', $id);
    }

    /* ================================================================== *
     * Envelop błędów (API §2) — jedyny kształt, jaki widzi klient
     * ================================================================== */

    private static function registerErrorHandler(SlimApp $app, LoggerInterface $logger): void
    {
        $errorMiddleware = $app->addErrorMiddleware(false, false, false);
        $handler =
            static function (ServerRequestInterface $request, \Throwable $e, bool $display = false) use ($logger): ResponseInterface {
                $response = new Response();

                if ($e instanceof HttpError) {
                    $body = Envelope::error($e->errorCode, $e->getMessage(), $e->status, $e->extra);
                    $status = $e->status;
                } elseif ($e instanceof HttpNotFoundException) {
                    $body = Envelope::error('not_found', 'Nie znaleziono trasy.', 404);
                    $status = 404;
                } elseif ($e instanceof HttpMethodNotAllowedException) {
                    $body = Envelope::error('method_not_allowed', 'Metoda niedozwolona dla tej trasy.', 405);
                    $status = 405;
                } else {
                    // S3: do klienta tylko stabilny kod — treść wyjątku do logu
                    // (może zawierać ścieżki, fragmenty SQL, dane panelu).
                    $logger->error('http: nieobsłużony wyjątek', [
                        'path'      => $request->getUri()->getPath(),
                        'exception' => get_class($e) . ': ' . $e->getMessage(),
                    ]);
                    $body = Envelope::error('internal_error', 'Wewnętrzny błąd serwisu.', 500);
                    $status = 500;
                }

                return self::json($response, $status, $body);
            };

        // Jedna rejestracja Throwable (handleSubclasses) = envelope dla
        // HttpError, 404/405 i każdego nieobsłużonego wyjątku.
        $errorMiddleware->setErrorHandler(\Throwable::class, $handler, true);
    }

    /* ================================================================== *
     * Pomocnicze
     * ================================================================== */

    private static function json(ResponseInterface $response, int $status, array $body, array $headers = []): ResponseInterface
    {
        $response = $response->withStatus($status)->withHeader('Content-Type', 'application/json');
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, (string) $value);
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->getBody()->write(false === $json ? '{}' : $json);
        return $response;
    }

    /** Stan sesji dla /health i /session/status. */
    private static function sessionState(Ctx $ctx): string
    {
        $configured = ('' !== (string) $ctx->settings->get('apilo.ui_login', ''))
            && ('' !== (string) $ctx->settings->get('apilo.ui_password', ''));
        if (!$configured) {
            return 'not_configured';
        }
        $stored = (string) $ctx->settings->get('session.state', '');
        if (in_array($stored, ['active', 'need_2fa', 'expired'], true)) {
            return $stored;
        }
        return $ctx->store->exists((string) $ctx->settings->get('apilo.ui_login', '')) ? 'active' : 'need_2fa';
    }

    private static function panelHost(string $panelBase): string
    {
        $host = parse_url($panelBase, PHP_URL_HOST);
        return is_string($host) ? $host : '';
    }
}
