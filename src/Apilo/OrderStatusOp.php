<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Settings\SettingsInterface;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `order.status` — zmiana statusu zamówienia (PUT + weryfikacja).
 *
 * Port REST-owej części `OrderStatusAgent` z wtyczki (943 linie):
 *  - `GET  /rest/api/orders/{id}/`        → stan bieżący (`from`),
 *  - `PUT  /rest/api/orders/{id}/status/` → body {"status": <int>};
 *    200 `{updates: N}`, 304 = brak zmian (to NIE jest błąd),
 *    400 = nieprawidłowy id statusu, 404 = brak zamówienia,
 *  - po zapisie weryfikacja niezależnym GET (`verifiedVia: "rest"`).
 *
 * **Fallback panelowy (faza D, port 1:1):** gdy PUT padnie kwalifikowaną
 * awarią (`restFallbackEligible` = 0/401/403/429/5xx — 400/404 są
 * definitywne i NIE idą do panelu), zmiana idzie drugą trasą przez
 * sesję panelu (`setStatusViaPanel`): GET detailu → badge „Status:" +
 * dropdown „Zmień status" (link `/order/order/change-status/{nr}/{id}/{csrf}/`)
 * → GET linku ( CSRF w URL ) → read-after-write (najpierw niezależny
 * REST GET, fallback = badge). Wyłącznie jako fallback — klient nie
 * wybiera trasy (bez `via`). Id statusów w panelu = id w REST, więc
 * słownik z fazy A działa dla obu tras.
 *
 * Świadome RÓŻNICE wobec wtyczki:
 *  - `no_curl` wycofane (transport jest wstrzyknięty);
 *  - `Credentials::resolve()` → `ApiloClient::isConfigured()`;
 *  - `Log::push` → PSR-3 LoggerInterface;
 *  - `page_fail_message` zna też `page['budget']` → `inline_budget_exceeded`
 *    (wzór `OrderUiOp::sessionMessage`).
 *
 * Kody panelu: `panel_unavailable`, `panel_detail_failed`,
 * `status_option_missing`, `panel_parse_failed`, `panel_change_failed`
 * (reguła `panelRetryable`: ponawiamy 0/429/5xx, NIE 401/403 — sesji
 * nie wyleczy backoff), `verify_failed`, `2fa_required`;
 * `fallbackFrom` = kod awarii REST (np. `apilo_rest_unavailable`,
 * `status_change_failed`); gdy panel padnie bez własnego `retryable`,
 * a REST był retrywalny — `retryable` dziedziczone z awarii REST.
 */
final class OrderStatusOp
{
    public const OP = 'order.status';

    /** Ścieżka mapy statusów w API Apilo. */
    public const MAP_PATH = '/rest/api/orders/status/map/';

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly SettingsInterface $settings,
        private readonly ?MapCache $maps = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ApiloClient $client = null,
    ) {
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloRest $rest,
        \ProtezaApi\Ports\Settings\SettingsInterface $settings,
        ?MapCache $maps = null,
        LoggerInterface $logger = new NullLogger(),
        ?ApiloClient $client = null,
    ): void {
        $runner->register(self::OP, (new self($rest, $settings, $maps, $logger, $client))->handle(...));
    }

    /**
     * Handler joba: fn(array $job): array{success:bool, code?:string, retryable?:bool, ...}
     *
     * @param array $job Wiersz zadania: order_id + payload {status, dry_run?}.
     */
    public function handle(array $job): array
    {
        $orderId = (string) ($job['order_id'] ?? '');
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $statusId = (int) ($payload['status'] ?? 0);
        $dryRun = !empty($payload['dry_run']);

        $out = [
            'success'      => false,
            'status'       => null,
            'from'         => null,
            'changed'      => null,
            'apiloUpdates' => 0,
            'verifiedVia'  => null,
            'message'      => '',
        ];

        // Guard: nie ruszamy Apilo bez sensownego id (kontrakt 422 na etapie dispatcha,
        // tu ostatnia linia obrony przed złym wierszem joba).
        if ('' === $orderId || $statusId < 1) {
            $out['code'] = 'invalid_status';
            $out['message'] = 'invalid_order_or_status';
            return $out;
        }

        // Słownik — id musi istnieć w Apilo (Apilo przyjmie tylko sensowne id).
        $cat = null !== $this->maps ? $this->maps->get(false) : ['ok' => false, 'code' => 'apilo_rest_unavailable', 'message' => 'Brak połączenia z Apilo: brak słownika statusów.', 'items' => [], 'fresh' => false];
        if (empty($cat['ok'])) {
            $out['code'] = (string) $cat['code'];
            $out['message'] = (string) $cat['message'];
            if (self::isRetryableCode($out['code'])) {
                $out['retryable'] = true;
            }
            return $out;
        }

        $target = null;
        foreach ($cat['items'] as $st) {
            if ((int) $st['id'] === $statusId) {
                $target = $st;
                break;
            }
        }
        if (null === $target) {
            $out['code'] = 'unknown_status';
            $out['message'] = 'Status o id ' . $statusId . ' nie istnieje w słowniku Apilo.';
            $this->logger->warning('order.status: brak statusu w słowniku', ['order' => $orderId, 'to' => $statusId]);
            return $out;
        }
        $out['status'] = $target;

        // Stan przed operacją (`from`) + de-duplikat GET przed zapisem.
        $before = self::currentStatus($this->rest, $orderId);
        if (true === $before['ok']) {
            $out['from'] = $before['status'];
        }
        if (true === $before['ok'] && null !== $before['status'] && (int) $before['status'] === $statusId) {
            $out['success'] = true;
            $out['changed'] = false;
            $out['verifiedVia'] = 'rest';
            $out['message'] = 'already_in_status';
            return $out;
        }

        // Dry-run: zero zapisów, ale słownik i stan bieżący pobrane
        // (wyjątek od „zero strzałów" — z nich liczymy wouldSubmit i from).
        if ($dryRun) {
            $out['success'] = true;
            $out['changed'] = true === $before['ok'] ? ((int) $before['status'] !== $statusId) : null;
            $out['dryRun']  = true;
            $out['message'] = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'method' => 'PUT',
                'path'   => '/rest/api/orders/' . rawurlencode($orderId) . '/status/',
                'body'   => ['status' => $statusId],
                'from'   => $before['status'],
            ];
            return $out;
        }

        // --- zapis ---
        $res = $this->rest->request(
            'PUT',
            '/rest/api/orders/' . rawurlencode($orderId) . '/status/',
            ['status' => $statusId]
        );
        $code = (int) $res['code'];

        // 304 = „No changes was made" — kontrakt Apilo opisuje to jako
        // odpowiedź, nie błąd (SUCCES z perspektywy klienta).
        if (304 === $code) {
            $out['success'] = true;
            $out['changed'] = false;
            $out['message'] = 'already_in_status';
            return $out;
        }

        if (empty($res['success'])) {
            $failed = self::writeFailure($out, $res, $orderId, $statusId, $this->logger);
            if (!self::restFallbackEligible($code)) {
                return $failed; // 400/404 i inne definitywne — BEZ panelu
            }
            // REST padł (transport/auth/limit/5xx) — panel sesji może jeszcze
            // umieć (faza D: WYŁĄCZNIE fallback, bez `via` w kontrakcie).
            $this->logger->warning('order.status: REST padł — fallback panelowy', [
                'order' => $orderId, 'http' => $code, 'code' => (string) $failed['code'], 'to' => $statusId,
            ]);
            $panel = $this->setStatusViaPanel(
                $orderId,
                $statusId,
                null,
                ['code' => (string) $failed['code'], 'http' => $code],
            );
            // Obie trasy padły → dziedzicz `retryable` z awarii REST: skoro
            // transport/auth/5xx padł przejściowo, backoff kolejki ma sens.
            // Przy SUKCESIE panelu (mimo awarii REST) wynik jest finalny —
            // retryable nie powstaje.
            if (empty($panel['success']) && !array_key_exists('retryable', $panel) && !empty($failed['retryable'])) {
                $panel['retryable'] = true;
            }
            return $panel;
        }

        $updates = isset($res['data']['updates']) ? (int) $res['data']['updates'] : 1;
        $out['apiloUpdates'] = $updates;
        $out['changed'] = $updates > 0;
        $out['message'] = $updates > 0 ? 'updated' : 'already_in_status';
        // PUT odpowiedział 2xx = zapis przyjęty (klucz `success` musi być
        // jawnie true — JobRunner czyta go jako warunek sukcesu joba).
        $out['success'] = true;

        // Weryfikacja niezależnym GET: czy na pewno stoi docelowy status.
        // Brak odczytu = akceptujemy odpowiedź PUT (to zapis źródłowy).
        $after = self::currentStatus($this->rest, $orderId);
        if (true === $after['ok']) {
            if (null !== $after['status'] && (int) $after['status'] === $statusId) {
                $out['verifiedVia'] = 'rest';
            } else {
                $out['success'] = false;
                $out['changed'] = false;
                $out['code'] = 'verify_failed';
                $out['message'] = 'Po zapisie status=' . var_export($after['status'], true) . ', oczekiwano ' . $statusId . '.';
                // Retryable: rozjazd read-after-write (asynchronizm Apilo albo
                // czyjś równoległy zapis) — ponowienie jest idempotentne
                // (przed-GET zamknie je jako already_in_status).
                $out['retryable'] = true;
                $this->logger->error('order.status: rozjazd weryfikacji', [
                    'order' => $orderId, 'got' => $after['status'], 'want' => $statusId,
                ]);
                return $out;
            }
        } else {
            $this->logger->warning('order.status: weryfikacja nieudana', [
                'order' => $orderId, 'msg' => (string) $after['message'],
            ]);
        }

        $this->logger->info('order.status: zmieniono', [
            'order' => $orderId, 'from' => $out['from'], 'to' => $statusId,
            'updates' => $updates, 'via' => (string) ($out['verifiedVia'] ?? ''),
        ]);
        return $out;
    }

    /**
     * Aktualny status zamówienia (`GET /rest/api/orders/{id}/`).
     *
     * @return array{ok:bool, status:?int, message:string}
     */
    public static function currentStatus(ApiloRest $rest, string $orderId): array
    {
        $res = $rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        if (empty($res['success'])) {
            return ['ok' => false, 'status' => null, 'message' => self::failureMessage($res)];
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        // Apilo zwraca status także jako obiekt z id — bierzemy obie postaci.
        $raw = $data['status'] ?? null;
        if (is_array($raw)) {
            $raw = $raw['id'] ?? null;
        }
        if (null === $raw || !is_numeric($raw)) {
            return ['ok' => false, 'status' => null, 'message' => 'order_status_missing'];
        }
        return ['ok' => true, 'status' => (int) $raw, 'message' => ''];
    }

    /**
     * Nieudany PUT → wynik operacji (kody kontraktu API.md §6).
     *
     * @param array $out  bufor wyniku (kopiowany).
     * @param array $res  odpowiedź transportu ApiloRest.
     */
    private static function writeFailure(array $out, array $res, string $orderId, int $statusId, LoggerInterface $logger): array
    {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];

        if (0 === $code) {
            // Transport / brak połączenia / wyczerpany budżet inline.
            $out['code'] = (false !== strpos($msg, 'inline_budget')) ? 'inline_budget_exceeded' : 'apilo_rest_unavailable';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } elseif (400 === $code) {
            $out['code'] = 'invalid_status_upstream';
            $out['message'] = 'Apilo odrzuciło id statusu ' . $statusId . '.';
        } elseif (404 === $code) {
            $out['code'] = 'order_not_found';
            $out['message'] = 'Apilo nie zna zamówienia ' . $orderId . '.';
        } elseif (in_array($code, [429, 500, 502, 503, 504], true)) {
            $out['code'] = 'status_change_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } else {
            // 401/403 i inne 4xx: bez fallbacku panelowego to finalna
            // odpowiedź — bez retryu (backoff nie naprawi odmowy auth).
            $out['code'] = 'status_change_failed';
            $out['message'] = self::failureMessage($res);
        }

        $logger->error('order.status: PUT nieudany', [
            'order' => $orderId,
            'http'  => $code,
            'to'    => $statusId,
            'code'  => $out['code'],
            'msg'   => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
        ]);
        return $out;
    }

    /* =====================================================================
     * Fallback panelowy (faza D): REST padł → zmiana przez panel Apilo
     * =================================================================== */

    /**
     * Czy awaria REST kwalifikuje się do fallbacku panelowego.
     *
     * Tylko klasa „transport/auth/limit padł" (0, 401, 403, 429, 5xx).
     * Definitywne odpowiedzi upstreama — 400 (złe id) i 404 (brak
     * zamówienia) — NIE idą do panelu: panel i tak by je odrzucił,
     * a ukrylibyśmy prawdziwy powód odmowy.
     */
    private static function restFallbackEligible(int $http): bool
    {
        return in_array($http, [0, 401, 403, 429, 500, 502, 503, 504], true);
    }

    /**
     * Czy odpowiedź PANELU przy zmianie jest warta ponowienia?
     *
     * Osobna reguła niż `restFallbackEligible` (mimo pokrywających się
     * kodów) — inny kontekst: tu decydujemy, czy backoff kolejki ma
     * sens dla GET-a na panelu. 401/403 panelu to problem sesji/uprawnień
     * SAMEGO panelu (nie wyleczysz tego backoffem — sesję odświeża
     * keepalive), 400/404 to odpowiedź definitywna. Ponawiamy tylko:
     * brak połączenia, limit i awarie 5xx.
     */
    private static function panelRetryable(int $http): bool
    {
        return in_array($http, [0, 429, 500, 502, 503, 504], true);
    }

    /**
     * Zmiana statusu przez panel Apilo (fallback po awarii REST).
     *
     * Panel nie ma pola `order[status]` w formularzu edycji — status
     * zmienia link z dropdownu „Zmień status" na stronie detailu:
     * `GET /order/order/change-status/{nr}/{id}/{csrf}/` (id = te same
     * co w REST).
     *
     * @param string    $orderId    apiloOrderId (numer panelu).
     * @param int       $statusId   docelowy id statusu.
     * @param ?callable $restVerify seam testowy weryfikacji REST
     *                               fn(string, int): array{ok:bool, status:?int}
     *                               (null = prawdziwy `currentStatus`).
     * @param array     $fallback   info o awarii REST: {code, http} →
     *                               wynik dostaje `fallbackFrom`.
     * @return array{success:bool, changed:bool, status:?array, apiloUpdates:int,
     *               verifiedVia:?string, message:string, code?:string,
     *               retryable?:bool, from:?int, fallbackFrom?:string}
     */
    public function setStatusViaPanel(
        string $orderId,
        int $statusId,
        ?callable $restVerify = null,
        array $fallback = [],
    ): array {
        $orderId = trim($orderId);
        $out     = [
            'success'      => false,
            'changed'      => false,
            'status'       => null,
            'apiloUpdates' => 0,
            'verifiedVia'  => null,
            'message'      => '',
            'from'         => null,
        ];
        if ('' !== (string) ($fallback['code'] ?? '')) {
            $out['fallbackFrom'] = (string) $fallback['code'];
        }
        if ('' === $orderId || $statusId < 1) {
            $out['code']    = 'invalid_status';
            $out['message'] = 'invalid_order_or_status';
            $this->logger->warning('order.status: panel guard', ['order' => $orderId, 'code' => 'invalid_status']);
            return $out;
        }
        if (null === $this->client || !$this->client->isConfigured()) {
            $out['code']    = 'panel_unavailable';
            $out['message'] = 'not_configured';
            return $out;
        }

        // Etykieta celu z REST-słownika, gdy działa (klucz STATUS_x w
        // wyniku); panelowa etykieta z dropdownu i tak jest źródłem
        // prawdy dla de-duplikatu i weryfikacji (panelFlow ją zwraca).
        $cat = null !== $this->maps ? $this->maps->get(false) : ['ok' => false, 'items' => []];
        if (!empty($cat['ok'])) {
            foreach ($cat['items'] as $st) {
                if ((int) $st['id'] === $statusId) {
                    $out['status'] = $st;
                    break;
                }
            }
        }

        $result = $this->client->withSession(
            fn (ApiloClient $client, array $credentials): array => $this->panelFlow(
                $client,
                $orderId,
                $statusId,
                (string) ($credentials['base'] ?? ''),
                $restVerify,
            )
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            // withSession sygnalizuje tylko brak jara (reszta = panelFlow).
            $out['code']    = 'panel_unavailable';
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }

        // Etykieta: wpis ze słownika REST ma pierwszeństwo (ma `key`);
        // bez niego zostaje wpis zbudowany z etykiety panelowej.
        $result['status'] = (null !== $out['status']) ? $out['status'] : ($result['status'] ?? null);
        if (isset($out['fallbackFrom'])) {
            $result['fallbackFrom'] = $out['fallbackFrom'];
        }
        return $result;
    }

    /**
     * Przepływ panelowy (wykonywany W sesji cookie).
     *
     * Kolejność: GET detail → parsery (badge + dropdown) → de-duplikat
     * (already_in_status) → GET linku zmiany → weryfikacja read-after-write
     * (REST GET, potem ponowny GET detailu).
     *
     * @param ?callable $restVerify seam testowy weryfikacji REST.
     */
    private function panelFlow(
        ApiloClient $client,
        string $orderId,
        int $statusId,
        string $base,
        ?callable $restVerify,
    ): array {
        $out = [
            'success'      => false,
            'changed'      => false,
            'status'       => null,
            'apiloUpdates' => 0,
            'verifiedVia'  => null,
            'message'      => '',
            'from'         => null,
        ];

        $detailUrl = rtrim($base, '/') . '/order/order/detail/' . rawurlencode($orderId) . '/';
        $page      = $client->fetchPageWithRellogin($detailUrl);
        $body      = (string) $page['body'];

        if (empty($page['ok'])) {
            // Ściana 2FA / zamknięta bramka (E1) albo zwykły błąd GET.
            $out['code'] = ('' !== (string) ($page['gate'] ?? '') || !empty($page['on_2fa']))
                ? '2fa_required'
                : 'panel_detail_failed';
            $out['message'] = self::pageFailMessage($page, 'panel_detail_failed');
            $this->logger->error('order.status: GET detailu panelu nieudany', [
                'order' => $orderId, 'step' => 'panel_detail', 'code' => (int) $page['code'], 'msg' => $out['message'],
            ]);
            return $out;
        }

        $links = self::parseStatusLinks($body, $orderId);
        $label = isset($links[$statusId]) ? trim((string) $links[$statusId]['label']) : '';
        if ('' === $label) {
            // Pusty dropdown = strona nieczytelna (drift markupu), nie
            // „brak statusu w liście" — diagnoza ma być prawdziwa.
            if (0 === count($links)) {
                $out['code']    = 'panel_parse_failed';
                $out['message'] = 'panel_dropdown_unreadable';
                $this->logger->error('order.status: dropdown statusów nieczytelny', [
                    'order' => $orderId, 'step' => 'panel_parse', 'found' => 0, 'to' => $statusId,
                ]);
                return $out;
            }
            $out['code']    = 'status_option_missing';
            $out['message'] = 'Panel nie oferuje statusu o id ' . $statusId . ' dla zamówienia ' . $orderId . '.';
            $this->logger->error('order.status: brak statusu w dropdownie', [
                'order' => $orderId, 'step' => 'panel_option_missing', 'to' => $statusId, 'found' => count($links),
            ]);
            return $out;
        }

        $current = self::parseCurrentStatus($body);
        if ('' === $current) {
            // Stanu nie da się odczytać = nie da się zrobić de-duplikatu
            // ani weryfikacji — nie piszemy w ciemno.
            $out['code']    = 'panel_parse_failed';
            $out['message'] = 'panel_status_unreadable';
            $this->logger->error('order.status: badge statusu nieczytelny', [
                'order' => $orderId, 'step' => 'panel_parse',
            ]);
            return $out;
        }
        $out['from']   = self::idForLabel($links, $current);
        $out['status'] = [
            'id'          => $statusId,
            'key'         => '',
            'name'        => $label,
            'description' => '',
        ];

        // Już ustawiony — zero zapisu (ponawianie bez efektu ubocznego).
        if (self::norm($current) === self::norm($label)) {
            $out['success']     = true;
            $out['changed']     = false;
            $out['verifiedVia'] = 'panel';
            $out['message']     = 'already_in_status';
            $this->logger->info('order.status: panel — status już ustawiony', [
                'order' => $orderId, 'step' => 'panel_already', 'to' => $statusId,
            ]);
            return $out;
        }

        // --- zapis: GET linku z dropdownu (token CSRF w URL) ---
        $actionUrl = rtrim($base, '/') . $links[$statusId]['href'];
        $change    = $client->request('GET', $actionUrl);
        $cc        = (int) ($change['code'] ?? 0);
        if ($cc < 200 || $cc >= 400) {
            $out['code']      = 'panel_change_failed';
            $out['message']   = 'Panel zwrócił HTTP ' . $cc . ' przy zmianie statusu na ' . $statusId . '.';
            $out['retryable'] = self::panelRetryable($cc);
            $this->logger->error('order.status: GET zmiany na panelu nieudany', [
                'order' => $orderId, 'step' => 'panel_change', 'http' => $cc, 'to' => $statusId,
            ]);
            return $out;
        }

        // Weryfikacja: najpierw NIEZALEŻNY kanał (REST GET), potem
        // ponowny GET detailu i badge.
        $verified = $this->verifyStatusWrite($orderId, $statusId, $label, $client, $detailUrl, $restVerify);
        if (empty($verified['ok'])) {
            $out['code']      = 'verify_failed';
            $out['message']   = 'Po zapisie panel pokazuje "' . (string) $verified['got'] . '", oczekiwano statusu ' . $statusId . ' (' . $label . ').';
            $out['retryable'] = true; // read-after-write: ponowienie idempotentne
            $this->logger->error('order.status: weryfikacja panelowa nieudana', [
                'order' => $orderId, 'step' => 'panel_verify', 'got' => (string) $verified['got'], 'want' => $statusId,
            ]);
            return $out;
        }

        $out['success']      = true;
        $out['changed']      = true;
        $out['apiloUpdates'] = 1;
        $out['verifiedVia']  = (string) $verified['via'];
        $out['message']      = 'updated';
        $this->logger->info('order.status: zmieniono przez panel', [
            'order' => $orderId, 'from' => $out['from'], 'to' => $statusId,
            'via' => (string) $verified['via'], 'step' => 'panel_change',
        ]);
        return $out;
    }

    /**
     * Weryfikacja po zapisie panelowym: REST GET → ponowny GET detailu.
     *
     * REST ma pierwszeństwo (niezależny kanał), ale przy awarii — czyli
     * typowej sytuacji tego fallbacku — pada też odczyt i zostaje badge
     * z panelu.
     *
     * @param ?callable $restVerify seam testowy: fn(string, int): array{ok:bool, status:?int}.
     * @return array{ok:bool, via:?string, got:string}
     */
    private function verifyStatusWrite(
        string $orderId,
        int $statusId,
        string $label,
        ApiloClient $client,
        string $detailUrl,
        ?callable $restVerify,
    ): array {
        $rest = (null !== $restVerify)
            ? $restVerify($orderId, $statusId)
            : self::currentStatus($this->rest, $orderId);
        if (is_array($rest) && !empty($rest['ok']) && null !== ($rest['status'] ?? null) && (int) $rest['status'] === $statusId) {
            return ['ok' => true, 'via' => 'rest', 'got' => (string) $rest['status']];
        }

        $page = $client->fetchPageWithRellogin($detailUrl);
        if (empty($page['ok'])) {
            return ['ok' => false, 'via' => null, 'got' => self::pageFailMessage($page, 'panel_verify_read_failed')];
        }
        $got = self::parseCurrentStatus((string) $page['body']);
        if ('' !== $got && self::norm($got) === self::norm($label)) {
            return ['ok' => true, 'via' => 'panel', 'got' => $got];
        }
        return ['ok' => false, 'via' => null, 'got' => $got];
    }

    /* ---------------------------------------------------------------------
     * Parsery strony detailu (seam: czyste funkcje na HTML-u)
     * ------------------------------------------------------------------ */

    /**
     * Bieżący status z badge przy polu „Status:" na stronie detailu.
     *
     * HTML: `<div class="col-md-5 name"> Status: </div>
     *        <div class="col-md-7 value"> <span … title="Oczekuje na …">…`
     * Fallback (przeciw driftowi markupu): najbliższy blok
     * `col-md-7 value` przed `id="order_status_change"` (dropdown
     * „Zmień status" stoi zaraz za badge). Taki wąski wycinek — NIE
     * ostatni `title="…"` gdziekolwiek w page: fałszywy odczyt =
     * zmyślony `from`, błędny de-duplikat albo fałszywy `verify_failed`.
     * Gdy nie trafia — `''` (głośne `panel_parse_failed`), nie zgadujemy.
     *
     * @return string Nazwa statusu ('' gdy nie rozpoznano).
     */
    public static function parseCurrentStatus(string $html): string
    {
        $re = '#col-md-5\s+name">\s*Status:\s*</div>\s*<div class="col-md-7 value">\s*<span[^>]*\btitle="([^"]*)"#isu';
        if (preg_match($re, $html, $m)) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5);
        }
        $pos = strpos($html, 'order_status_change');
        if (false !== $pos) {
            $before = substr($html, 0, $pos);
            $block  = strrpos($before, 'col-md-7 value');
            if (false !== $block && preg_match('#title="([^"]*)"#u', substr($before, $block), $m)) {
                return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5);
            }
        }
        return '';
    }

    /**
     * Dropdown „Zmień status": id → [href, label] dla danego zamówienia.
     *
     * Linki mają postać `/order/order/change-status/{nr}/{id}/{csrf}/`
     * (token CSRF w URL — GET wykonuje zmianę).
     *
     * @return array<int, array{href:string, label:string}>
     */
    public static function parseStatusLinks(string $html, string $orderId): array
    {
        $out = [];
        if (!preg_match_all('#<a\b([^>]*)>(.*?)</a>#isu', $html, $m, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($m as $a) {
            $href = ApiloClient::attr((string) $a[1], 'href');
            if ('' === $href || false === strpos($href, '/order/order/change-status/')) {
                continue;
            }
            if (!preg_match('#^/order/order/change-status/([^/]+)/(\d+)/([A-Za-z0-9_\-.]+)/?$#', $href, $mm)) {
                continue;
            }
            if (rawurldecode($mm[1]) !== $orderId) {
                continue;
            }
            $id = (int) $mm[2];
            if (isset($out[$id])) {
                continue;
            }
            $label = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $a[2])));
            $out[$id] = [
                'href'  => $href,
                'label' => html_entity_decode($label, ENT_QUOTES | ENT_HTML5),
            ];
        }
        return $out;
    }

    /**
     * Id statusu dla etykiety (nazwa z badge → id z dropdownu panelu).
     *
     * @param array<int, array{href:string, label:string}> $links
     */
    private static function idForLabel(array $links, string $label): ?int
    {
        $want = self::norm($label);
        if ('' === $want) {
            return null;
        }
        foreach ($links as $id => $row) {
            if (self::norm((string) $row['label']) === $want) {
                return (int) $id;
            }
        }
        return null;
    }

    /** Normalizacja nazwy statusu do porównań (bez ogonków, małe litery). */
    private static function norm(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5);
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = strtr($s, [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
            'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        ]);
        return (string) preg_replace('/\s+/u', ' ', $s);
    }

    /**
     * Komunikat z nieudanej strony panelu (wzór `OrderUiOp::sessionMessage`).
     *
     * @param array $page Wynik `fetchPageWithRellogin()`.
     */
    private static function pageFailMessage(array $page, string $fallback): string
    {
        if (!empty($page['budget'])) {
            return 'inline_budget_exceeded';
        }
        if (!empty($page['on_2fa'])) {
            return ApiloClient::message2faWall();
        }
        $reloginError = (string) ($page['relogin_error'] ?? '');
        if ('' !== $reloginError) {
            return $reloginError;
        }
        if (!empty($page['on_login'])) {
            return 'relogin_failed';
        }
        return $fallback;
    }

    private static function failureMessage(array $res): string
    {
        $msg = (string) $res['message'];
        if (0 === (int) $res['code']) {
            return 'Brak połączenia z Apilo: ' . ('' !== $msg ? $msg : 'nieznany błąd');
        }
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }

    /** Czy kod błędu nadaje się do ponowienia (kolejka da backoff). */
    private static function isRetryableCode(string $code): bool
    {
        return in_array($code, ['apilo_rest_unavailable', 'status_map_failed', 'inline_budget_exceeded'], true);
    }
}
