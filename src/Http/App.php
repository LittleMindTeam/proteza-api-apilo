<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

use ProtezaApi\Core\Envelope;
use ProtezaApi\Gate\SessionGate;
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
        $app->post('/internal/jobs/{id}/run', self::internalRun($ctx));
        $app->post('/internal/session/probe', self::internalProbe($ctx));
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
