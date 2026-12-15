<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Http;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Nieblokujący spawner loopback: POST {base_url}/internal/jobs/{id}/run
 * z sekretem wewnętrznym — uruchamia job w procesie HTTP (FPM), gdy
 * worker kolejki nie nadąża; klient odpuszcza po ~250 ms, serwer kończy
 * job w tle. On-request sweep jest siecią bezpieczeństwa.
 *
 * Kontrakt zwrotu (dispatch używa go, by zdecydować inline vs async):
 *
 *  - 2xx                 → true  (job dostarczony),
 *  - read-timeout        → true  („Operation timed out" — żądanie DOSZŁO,
 *                            serwer kończy w tle; inaczej niż poniżej),
 *  - nie-2xx (401/404/…) → FALSE (zła konfiguracja base_url/sekretu —
 *                            fałszywy sukces ukrywałby cichą degradację),
 *  - connect/DNS/refused → FALSE („Connection timed out", error 7/6 —
 *                            żądanie NIE doszło),
 *  - inny błąd transportu → FALSE.
 *
 * Guzzle (CurlFactory) zwraca ConnectException też dla error 28, więc
 * connect- vs read-timeout rozstrzyga treść komunikatu, nie typ wyjątku.
 */
final class LoopbackSpawner
{
    private readonly GuzzleClient $http;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeoutMs = 250,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?GuzzleClient $http = null,
    ) {
        $this->http = $http ?? new GuzzleClient(['http_errors' => false, 'connect_timeout' => 5]);
    }

    /** Kompatybilność z callable(string): bool w JobRunnerze. */
    public function __invoke(string $id): bool
    {
        return $this->spawn($id);
    }

    public function spawn(string $id): bool
    {
        $url = rtrim($this->baseUrl, '/')
            . '/internal/jobs/' . rawurlencode($id) . '/run';

        try {
            $res = $this->http->request('POST', $url, [
                'headers' => ['Authorization' => 'Bearer ' . $this->secret],
                'timeout' => $this->timeoutMs / 1000,
                'connect_timeout' => min(5.0, $this->timeoutMs / 1000 + 1),
            ]);
        } catch (ConnectException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'Operation timed out')) {
                // Read-timeout: połączenie było, żądanie poszło — serwer
                // kończy job w tle. Traktujemy jako sukces.
                return true;
            }
            // DNS / refused / „Connection timed out" — żądanie nie doszło.
            $this->logger->warning('spawn loopback: brak połączenia', [
                'jobId' => $id, 'error' => $msg,
            ]);
            return false;
        } catch (GuzzleException $e) {
            $this->logger->warning('spawn loopback: błąd transportu', [
                'jobId' => $id, 'error' => $e->getMessage(),
            ]);
            return false;
        }

        if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
            return true;
        }
        $this->logger->warning('spawn loopback: odpowiedź nie-2xx', [
            'jobId' => $id, 'http' => $res->getStatusCode(),
        ]);
        return false;
    }
}
