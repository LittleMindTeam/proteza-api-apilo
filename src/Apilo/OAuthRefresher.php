<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Http\HttpClientInterface;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Odświeżanie tokenu OAuth Apilo — realizacja seamu
 * `ApiloRest::$refresher` (podpięcie w `Bootstrap`).
 *
 * Kontrakt endpointu (endpoint tokenu znany z mechanizmu OAuth, z którego
 * korzystała wtyczka przez soft dependency):
 *
 *  - `POST {api_endpoint}/rest/auth/token/`,
 *  - ciało JSON `{"grantType": "refresh_token", "token": "<refresh_token>"}`,
 *  - nagłówki `Authorization: Basic base64(client_id:client_secret)`,
 *    `Content-Type`/`Accept: application/json`,
 *  - sukces = **HTTP 201** z `accessToken` ORAZ `refreshToken` — refresh
 *    token jest rotowany (jednorazowy), więc 201 bez `refreshToken` to
 *    zerwany łańcuch: BŁĄD, **nie** nadajemy pary.
 *
 * Zasady przejęte 1:1 z tamtego mechanizmu:
 *
 *  - **single-flight** przez `LockableSettingsInterface::locked()`
 *    (MySQL GET_LOCK) — N procesów ≠ N odświeżeń; pod lockiem podwójna
 *    kontrola: `token_expires_at` >10 min w przyszłości = token już
 *    odświeżony przez inny proces → true bez żądania;
 *  - **backoff** po porażkach: `300 s × 4^(n-1)`, sufit 6 h, kasuje się
 *    sam po sukcesie; bramka logowana najwyżej raz na okno;
 *  - brak konfiguracji (`refresh_token` / kredensjały / endpoint) lub
 *    wyczerpany budżet `Deadline` → false **bez** żądania i bez kary
 *    backoffu.
 *
 * W logach NIGDY nie trafia pełny token — wyłącznie jego długość.
 */
final class OAuthRefresher
{
    /** Pierwsza przerwa po porażce (s). */
    public const BACKOFF_BASE = 300;
    /** Mnożnik kolejnego okna. */
    public const BACKOFF_STEP = 4;
    /** Sufit odstępu (6 h). */
    public const BACKOFF_MAX = 21600;
    /** Token ważny jeszcze >10 min = odświeżony przez inny proces. */
    public const FRESH_WINDOW = 600;
    /** Ile sekund trzymamy locka (odświeżenie to jedno POST). */
    public const LOCK_TIMEOUT = 10;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LockableSettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Seam dla `ApiloRest::$refresher`.
     *
     * @return bool true = token świeży (odświeżono albo odświeżył inny
     *              proces) — wołający ponawia zapytanie raz.
     */
    public function __invoke(): bool
    {
        $endpoint = rtrim((string) $this->settings->get('apilo.api_endpoint', ''), '/');
        $refresh  = trim((string) $this->settings->get('apilo.refresh_token', ''));
        $clientId = trim((string) $this->settings->get('apilo.rest_client_id', ''));
        $secret   = trim((string) $this->settings->get('apilo.rest_client_secret', ''));

        if ('' === $endpoint || '' === $refresh || '' === $clientId || '' === $secret) {
            $this->logger->debug('oauth: refresh nie skonfigurowany — pominięto', [
                'endpoint' => '' !== $endpoint,
                'refresh_token' => '' !== $refresh,
                'client' => '' !== $clientId && '' !== $secret,
            ]);
            return false;
        }

        // Budżet inline jak w ApiloRest: bez resztki czasu nie startujemy
        // POST-a (30 s) — to nie jest awaria endpointu, więc bez backoffu.
        if (Deadline::exhausted()) {
            return false;
        }

        if ($this->backoffActive()) {
            return false;
        }

        try {
            return true === $this->settings->locked(
                'apilo.token_refresh',
                fn (): bool => $this->refreshLocked($endpoint, $refresh, $clientId, $secret),
                self::LOCK_TIMEOUT
            );
        } catch (\Throwable $e) {
            // Nie zdobyto locka — inny proces trzyma odświeżanie. Jeśli
            // zdążył zapisać parę, token jest świeży i wystarczy ponowić
            // zapytanie; jeśli nie — czekamy na backoff.
            $fresh = $this->looksFresh();
            $this->logger->warning('oauth: lock refresha niedostępny', [
                'error' => $e->getMessage(), 'fresh' => $fresh,
            ]);
            return $fresh;
        }
    }

    /** Właściwe odświeżanie — wykonywane POD lockiem. */
    private function refreshLocked(string $endpoint, string $refresh, string $clientId, string $secret): bool
    {
        // Podwójna kontrola po przejęciu locka: rotacja refresh tokena jest
        // jednorazowa — druga próba tym samym tokenem zerwałaby łańcuch.
        if ($this->looksFresh()) {
            $this->logger->info('oauth: token już odświeżony przez inny proces — pominięto');
            return true;
        }
        // Backoff jeszcze raz pod lockiem: procesy czekające minęły
        // bramkę, zanim zwycięzca zapisał porażkę.
        if ($this->backoffActive()) {
            return false;
        }

        $options = [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $secret),
                'Content-Type' => 'application/json',
                'Accept'        => 'application/json',
            ],
            'json'    => ['grantType' => 'refresh_token', 'token' => $refresh],
            'timeout' => (float) min(30, Deadline::remaining()),
        ];

        try {
            $res = $this->http->request('POST', $endpoint . '/rest/auth/token/', $options);
        } catch (\Throwable $e) {
            // Błąd transportu też ma backoff — inaczej martwy endpoint
            // dostawałby żądania przy każdym 401.
            $this->logger->error('oauth: transport refresha nieudany', ['error' => $e->getMessage()]);
            $this->recordFailure(0);
            return false;
        }

        $code = $res->statusCode();
        $data = $res->json();
        if (201 !== $code) {
            $this->logger->error('oauth: refresh odrzucony', [
                'http' => $code,
                'err'  => is_array($data) ? (string) ($data['message'] ?? '') : 'brak JSON-a',
            ]);
            $this->recordFailure($code);
            return false;
        }

        $access = trim((string) ($data['accessToken'] ?? ''));
        if ('' === $access) {
            $this->logger->error('oauth: 201 bez accessToken', ['http' => 201]);
            $this->recordFailure(201);
            return false;
        }

        $newRefresh = trim((string) ($data['refreshToken'] ?? ''));
        if ('' === $newRefresh) {
            // Zerwany łańcuch rotacji: NIE nadpisujemy istniejącej pary —
            // stary refresh token pozostaje w settings do reautoryzacji.
            $this->logger->critical('oauth: 201 bez refreshToken — łańcuch rotacji zerwany', [
                'old_refresh_len' => strlen($refresh),
            ]);
            $this->recordFailure(201);
            return false;
        }

        $expiresIn = $this->expiresIn($data);
        $this->settings->set('apilo.access_token', $access);
        $this->settings->set('apilo.refresh_token', $newRefresh);
        $this->settings->set('apilo.token_expires_at', date('Y-m-d H:i:s', $this->clock->now() + $expiresIn));
        // Sukces kasuje backoff (jak reset_refresh_backoff we wtyczce).
        $this->settings->set('apilo.refresh_backoff_failures', 0);
        $this->settings->set('apilo.refresh_backoff_retry_at', 0);

        $this->logger->info('oauth: token odświeżony', [
            'access_len'  => strlen($access),
            'refresh_len' => strlen($newRefresh),
            'expires_in'  => $expiresIn,
        ]);
        return true;
    }

    /** Czy `token_expires_at` leży daleko w przyszłości (ktoś odświeżył). */
    private function looksFresh(): bool
    {
        $expiresAt = trim((string) $this->settings->get('apilo.token_expires_at', ''));
        if ('' === $expiresAt) {
            return false;
        }
        $ts = strtotime($expiresAt);
        return false !== $ts && ($ts - $this->clock->now()) > self::FRESH_WINDOW;
    }

    /** Bramka backoffu (true = nie wolno uderzać w endpoint). */
    private function backoffActive(): bool
    {
        $retryAt = (int) $this->settings->get('apilo.refresh_backoff_retry_at', 0);
        if ($retryAt <= $this->clock->now()) {
            return false;
        }
        // Najwyżej jedno logowanie na okno — bez spamu w logach.
        $loggedFor = (int) $this->settings->get('apilo.refresh_backoff_logged_for', 0);
        if ($loggedFor !== $retryAt) {
            $this->settings->set('apilo.refresh_backoff_logged_for', $retryAt);
            $this->logger->warning('oauth: refresh w backoffie — żądanie pominięte', [
                'failures'  => (int) $this->settings->get('apilo.refresh_backoff_failures', 0),
                'retry_at'  => date('Y-m-d H:i:s', $retryAt),
            ]);
        }
        return true;
    }

    /** Zapis nieudanej próby + przesunięcie następnej (300 s × 4^(n-1), max 6 h). */
    private function recordFailure(int $httpCode): void
    {
        $failures = max(0, (int) $this->settings->get('apilo.refresh_backoff_failures', 0)) + 1;
        $delay    = (int) min(self::BACKOFF_MAX, self::BACKOFF_BASE * (self::BACKOFF_STEP ** ($failures - 1)));
        $this->settings->set('apilo.refresh_backoff_failures', $failures);
        $this->settings->set('apilo.refresh_backoff_retry_at', $this->clock->now() + $delay);
        $this->settings->set('apilo.refresh_backoff_last_http', $httpCode);
        $this->logger->warning('oauth: nieudane odświeżenie — backoff', [
            'failures' => $failures,
            'delay_s'  => $delay,
            'http'     => $httpCode,
        ]);
    }

    /** Ile sekund żyje nowy access token (`accessTokenExpireAt`, domyślnie 1 h). */
    private function expiresIn(array $data): int
    {
        $at = (string) ($data['accessTokenExpireAt'] ?? '');
        if ('' === $at) {
            return 3600;
        }
        $ts = strtotime($at);
        return false === $ts ? 3600 : max(0, $ts - $this->clock->now());
    }
}
