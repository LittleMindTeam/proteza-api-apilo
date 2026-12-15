<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use ProtezaApi\Ports\Http\HttpClientInterface;
use ProtezaApi\Ports\Http\Response;

/**
 * Skryptowany klient HTTP do testów ApiloRest — zero sieci.
 *
 * `script($method, $needle, $status, $body, $headers)` — odpowiedź
 * zużywana przy pierwszym pasującym żądaniu (FIFO); `always(...)` —
 * odpowiedź stała. Żądanie bez skryptu = RuntimeException (test jasno
 * mówi, co poszło nie tak). `failWith()` — wyjątek transportowy.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method:string, url:string, options:array}> */
    public array $requests = [];

    /** @var list<array{method:string, needle:string, status:int, body:string, headers:array, once:bool, used:bool, fail:?string}> */
    private array $script = [];

    public function script(string $method, string $needle, int $status, string $body, array $headers = []): void
    {
        $this->script[] = compact('needle', 'status', 'body', 'headers')
            + ['method' => strtoupper($method), 'once' => true, 'used' => false, 'fail' => null];
    }

    public function always(string $method, string $needle, int $status, string $body, array $headers = []): void
    {
        $this->script[] = compact('needle', 'status', 'body', 'headers')
            + ['method' => strtoupper($method), 'once' => false, 'used' => false, 'fail' => null];
    }

    /** Żądanie kończy się wyjątkiem transportowym (np. timeout) — jednorazowo. */
    public function failWith(string $method, string $needle, string $message): void
    {
        $this->script[] = ['method' => strtoupper($method), 'needle' => $needle, 'status' => 0, 'body' => '', 'headers' => [], 'once' => true, 'used' => false, 'fail' => $message];
    }

    public function request(string $method, string $url, array $options = []): Response
    {
        $this->requests[] = ['method' => strtoupper($method), 'url' => $url, 'options' => $options];

        // Najpierw niewykorzystane jednorazowe skrypty (FIFO), potem
        // wpisy stałe — dzięki temu `always()` wcześniejszego błędu nie
        // zasłania późniejszego `script()` w teście (kolejność dodania
        // nie może blokować fixtures).
        foreach ([0, 1] as $pass) {
            foreach ($this->script as $i => $entry) {
                if (0 === $pass) {
                    if (!$entry['once'] || $entry['used']) {
                        continue;
                    }
                } elseif ($entry['once']) {
                    continue;
                }
                if ($entry['method'] !== strtoupper($method)) {
                    continue;
                }
                if (false === strpos($url, $entry['needle'])) {
                    continue;
                }
                if ($entry['once']) {
                    $this->script[$i]['used'] = true;
                }
                if (null !== $entry['fail']) {
                    throw new \RuntimeException($entry['fail']);
                }
                return new Response($entry['status'], $entry['headers'], $entry['body']);
            }
        }

        throw new \RuntimeException('Brak skryptowanej odpowiedzi HTTP dla: ' . $method . ' ' . $url);
    }

    public function countRequests(string $method, string $needle): int
    {
        $n = 0;
        foreach ($this->requests as $r) {
            if ($r['method'] === strtoupper($method) && false !== strpos($r['url'], $needle)) {
                $n++;
            }
        }
        return $n;
    }
}
