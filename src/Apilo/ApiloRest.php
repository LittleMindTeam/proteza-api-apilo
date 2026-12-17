<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Http\HttpClientInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Transport REST Apilo — OAuth Bearer + retry 401/403 + seam testowy.
 *
 * Port `Support\ApiloRest` z wtyczki (161 linii) na porty serwisu:
 *  - `wp_remote_*` → HttpClientInterface,
 *  - statyka + `ApiloConnect_Settings` → instancja + SettingsInterface
 *    (`apilo.api_endpoint`),
 *  - `ApiloConnection::ensure_ready()/force_refresh_token()` → seamy
 *    `$tokenProvider` / `$refresher` (bootstrap podpina OAuth; testy
 *    wstrzykują własny tok),
 *  - `Deadline` identyczny jak we wtyczce (R4): budżet wyczerpany =
 *    kod 0 `inline_budget_exceeded`, timeout min(30, resztki budżetu).
 *
 * Kontrakt wyniku tożsamy z wtyczką:
 *   {success, code, data, raw, data_text, message}
 * success = HTTP 2xx (304 NIE jest sukcesem — wołający czyta code 304
 * jako „brak zmian"), code 0 = transport/brak konfiguracji, message
 * dla code 0 = stabilny kod (`apilo_rest_unavailable`, `inline_budget_exceeded`).
 */
final class ApiloRest
{
    /**
     * Seam tokenu: fn(): string — aktualny access token ('' = brak).
     * @var callable|null
     */
    public $tokenProvider = null;

    /**
     * Seam odświeżenia: fn(): bool — wymuś refresh tokena po 401/403.
     * true = odświeżono, ponawiamy zapytanie raz.
     * @var callable|null
     */
    public $refresher = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly SettingsInterface $settings,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Jedno zapytanie do API Apilo.
     *
     * @param string      $method GET|POST|PUT|DELETE.
     * @param string      $path   Ścieżka względna, np. `/rest/api/orders/`.
     * @param array|null  $body   Payload JSON (null = bez ciała).
     * @param bool        $binary true = odpowiedź surowa (`raw` zamiast `data`) — PDF-y.
     * @param bool        $retried wewnętrzne: już raz ponowione po refreshu.
     */
    public function request(string $method, string $path, ?array $body = null, bool $binary = false, bool $retried = false): array
    {
        // R4: budżet inline wyczerpany — nie startujemy zapytania (nginx
        // i tak by je zerwał po 60 s). Kod 0 + 'inline_budget_exceeded'
        // mapuje się u agentów na retryable → job wraca do queued.
        if (Deadline::exhausted()) {
            return self::out(0, '', 'inline_budget_exceeded');
        }

        $endpoint = rtrim((string) $this->settings->get('apilo.api_endpoint', ''), '/');
        if ('' === $endpoint) {
            return self::out(0, '', 'apilo_rest_unavailable');
        }

        $token = null !== $this->tokenProvider ? (string) ($this->tokenProvider)() : '';
        if ('' === $token) {
            return self::out(0, '', 'apilo_rest_unavailable');
        }

        $options = [
            // R4: timeout nigdy nie przekracza resztki budżetu inline
            // (opcja transportu, NIE nagłówek — jak $args we wtyczce).
            'timeout' => (float) min(30, Deadline::remaining()),
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                // Także dla PDF-ów z /media/: live Apilo zwraca 415 na
                // `*/*` i na brak Accept — działa wyłącznie application/json.
                'Accept' => 'application/json',
            ],
        ];
        if (null !== $body) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['json'] = $body;
        }

        try {
            $res = $this->http->request($method, $endpoint . $path, $options);
        } catch (\Throwable $e) {
            // S2: szczegóły transportu TYLKO do logu — do klienta stabilny kod.
            $this->logger->error('apilo rest: błąd transportu', [
                'method'  => $method,
                'path'    => $path,
                'error'   => $e->getMessage(),
            ]);
            return self::out(0, '', 'transport_failed');
        }

        $code = $res->statusCode();

        // Refresh po 401/403 (jednokrotnie) — token wygasł w trakcie.
        if (!$retried && in_array($code, [401, 403], true)
            && null !== $this->refresher && true === ($this->refresher)()
        ) {
            return $this->request($method, $path, $body, $binary, true);
        }

        if ($binary) {
            return self::out($code, $res->body());
        }

        $data = $res->json();
        $out  = self::out($code, '', '', $data ?? []);
        // 2xx bez poprawnego JSON-a (null z `Response::json()`): NIE mylimy
        // z pustą odpowiedzią — konsument prefetchu (fetchOrderRaw, wzór
        // fetch_order_raw we wtyczce) mapuje to na nieudany odczyt, bo
        // „200 bez danych" i „200 nieczytelne" to różne sytuacje.
        if ($code >= 200 && $code < 300 && null === $data) {
            $out['invalid_json'] = true;
        }
        return $out;
    }

    /** Normalizacja odpowiedzi transportu do jednej postaci (jak we wtyczce). */
    private static function out(int $code, string $raw = '', string $message = '', ?array $data = null): array
    {
        $ok = $code >= 200 && $code < 300;
        $data ??= [];
        return [
            'success'   => $ok,
            'code'      => $code,
            'data'      => $data,
            'raw'       => $raw,
            'data_text' => $ok ? '' : self::summarizeErrors($data, $message),
            'message'   => $ok ? '' : (0 === $code ? $message : 'http_' . $code),
        ];
    }

    /** Skrót odpowiedzi błędnej Apilo do jednej czytelnej linii (do logu). */
    private static function summarizeErrors(array $data, string $fallback): string
    {
        if ([] === $data) {
            return $fallback;
        }
        $parts = [];
        if (isset($data['message']) && is_string($data['message'])) {
            $parts[] = $data['message'];
        }
        foreach (['errors', 'error', 'violations'] as $key) {
            if (is_array($data[$key] ?? null)) {
                foreach ($data[$key] as $k => $v) {
                    $parts[] = $k . ': ' . (is_scalar($v) ? (string) $v : (string) json_encode($v));
                }
            }
        }
        if ([] === $parts) {
            $parts[] = (string) json_encode($data);
        }
        return mb_substr(implode(' | ', $parts), 0, 300);
    }
}
