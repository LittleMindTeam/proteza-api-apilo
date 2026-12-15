<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use ProtezaApi\Apilo\PanelTransportInterface;

/**
 * Transport z pełnym skryptem żądań — zero sieci w testach ApiloClient.
 *
 * Skryptujemy sekwencję: `script($method, $needle, $resp)` — każde wejście
 * zużywa się przy pierwszym pasującym żądaniu (FIFO w kolejności flowu);
 * `always(...)` — odpowiedź stała (sondy, reprobe). Żądanie bez pasującego
 * wpisu = RuntimeException (test wyraźnie mówi, co poszło nie tak).
 */
final class FakePanelTransport implements PanelTransportInterface
{
    /** @var list<array{method:string, url:string, post:?array, headers:list<string>}> */
    public array $requests = [];

    public int $reloads = 0;
    public bool $failBegin = false;

    /** Odpowiedź serwera „Set-Cookie" — skopiowana do jara przy żądaniu. */
    public string $serverJar = '';

    private string $jar = '';
    private bool $open = false;

    /** @var list<array{method:string, needle:string, resp:array, once:bool, used:bool}> */
    private array $script = [];

    /**
     * Pojedyncza odpowiedź zużywana przy pierwszym dopasowaniu.
     *
     * @param array{code:int, body:string, redirect?:string} $resp
     */
    public function script(string $method, string $needle, array $resp): void
    {
        $this->script[] = ['method' => strtoupper($method), 'needle' => $needle, 'resp' => $resp, 'once' => true, 'used' => false];
    }

    /**
     * Odpowiedź stała (dopasowuje każde żądanie, nie zużywa się).
     *
     * @param array{code:int, body:string, redirect?:string} $resp
     */
    public function always(string $method, string $needle, array $resp): void
    {
        $this->script[] = ['method' => strtoupper($method), 'needle' => $needle, 'resp' => $resp, 'once' => false, 'used' => false];
    }

    public function beginJar(string $persistedJar): bool
    {
        if ($this->failBegin) {
            return false;
        }
        $this->jar = $persistedJar;
        $this->open = true;
        return true;
    }

    public function request(string $method, string $url, ?array $postFields = null, array $extraHeaders = []): array
    {
        if (!$this->open) {
            throw new \RuntimeException('request() poza otwartym jarem: ' . $method . ' ' . $url);
        }
        $this->requests[] = ['method' => strtoupper($method), 'url' => $url, 'post' => $postFields, 'headers' => $extraHeaders];
        if ('' !== $this->serverJar) {
            $this->jar = $this->serverJar; // ciastko ustawione przez panel
        }

        foreach ($this->script as $i => $entry) {
            if ($entry['used']) {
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
            return $entry['resp'] + ['redirect' => $entry['resp']['redirect'] ?? ''];
        }

        throw new \RuntimeException('Brak skryptowanej odpowiedzi dla: ' . $method . ' ' . $url);
    }

    public function reloadJar(string $jar): void
    {
        $this->reloads++;
        if ($this->open) {
            $this->jar = $jar;
        }
    }

    public function endJar(): string
    {
        $jar = $this->jar;
        $this->jar = '';
        $this->open = false;
        return $jar;
    }

    /** Ile żądań poszło danym metodem/URL (diagnostyka w asercjach). */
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
