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
 * Świadoma RÓŻNICA wobec wtyczki (raportowana w dokumentacji):
 * **fallback panelowy (faza C) NIE jest tu portowany** — awaria REST
 * (0/401/403/429/5xx) kończy się wynikiem `status_change_failed` bez
 * drugiej trasy przez sesję panelu. Kod 401/403 bez fallbacku zostaje
 * bez `retryable` (jak `else` we wtyczkowym `write_failure`).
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
    ) {
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloRest $rest,
        \ProtezaApi\Ports\Settings\SettingsInterface $settings,
        ?MapCache $maps = null,
        LoggerInterface $logger = new NullLogger(),
    ): void {
        $runner->register(self::OP, (new self($rest, $settings, $maps, $logger))->handle(...));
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
            return self::writeFailure($out, $res, $orderId, $statusId, $this->logger);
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
