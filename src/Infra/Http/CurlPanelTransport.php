<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Http;

use ProtezaApi\Apilo\PanelTransportInterface;
use ProtezaApi\Core\Deadline;

/**
 * Transport panelu Apilo na cURL — port 1:1 zachowania wtyczkowego
 * `ApiloClient::request()`:
 *
 *  - jar cookie w pliku roboczym (FOLLOWLOCATION zjada ciastka między
 *    krokami CSRF/login/2FA — jak w oryginale),
 *  - FOLLOWLOCATION (max 5) + SSL verify,
 *  - `redirect` = Location z nagłówków, albo URL efektywny po redirectach,
 *  - timeout = min(28 s, reszka budżetu inline R4).
 *
 * Budżet inline czytany jest też w guardzie ApiloClient::http() — tutaj
 * dodatkowo ogranicza timeout, żeby żądanie zdążyło wrócić przed nginx.
 *
 * Bez rozszerzenia cURL request() zwraca code 0 (brak transportu —
 * domena zgłosi login_unavailable / sonda uzna sesję za niepewną).
 */
final class CurlPanelTransport implements PanelTransportInterface
{
    private const TIMEOUT = 28;
    private const CONNECT_TIMEOUT = 10;

    private string $cookieFile = '';
    private bool $open = false;

    public function beginJar(string $persistedJar): bool
    {
        $file = tempnam(sys_get_temp_dir(), 'apa-jar-');
        if (false === $file) {
            return false;
        }
        $this->cookieFile = $file;
        $this->open = true;
        if ('' !== $persistedJar) {
            @file_put_contents($file, $persistedJar);
        }
        return true;
    }

    public function request(string $method, string $url, ?array $postFields = null, array $extraHeaders = []): array
    {
        if (!$this->open || !function_exists('curl_init')) {
            return ['code' => 0, 'body' => '', 'redirect' => ''];
        }

        $headers = array_merge(
            [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'User-Agent: ProtezaApi/1.0',
            ],
            $extraHeaders
        );

        $ch = curl_init($url);
        if (false === $ch) {
            return ['code' => 0, 'body' => '', 'redirect' => ''];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => min(self::TIMEOUT, Deadline::remaining()),
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_COOKIEJAR      => $this->cookieFile,
            CURLOPT_COOKIEFILE     => $this->cookieFile,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HEADER         => true,
        ]);

        if ('POST' === strtoupper($method)) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, self::encodeBody($postFields ?? []));
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $hsz = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if (!is_string($raw)) {
            return ['code' => 0, 'body' => '', 'redirect' => ''];
        }

        $headerBlob = substr($raw, 0, $hsz);
        $body = substr($raw, $hsz);
        $location = '';
        if (preg_match('/^Location:\s*(.+)$/mi', $headerBlob, $m)) {
            $location = trim($m[1]);
        }

        return [
            'code'     => $code,
            'body'     => is_string($body) ? $body : '',
            'redirect' => '' !== $location ? $location : $effective,
        ];
    }

    public function reloadJar(string $jar): void
    {
        if ($this->open && '' !== $jar) {
            @file_put_contents($this->cookieFile, $jar);
        }
    }

    public function endJar(): string
    {
        $content = '';
        if ($this->open && '' !== $this->cookieFile && is_readable($this->cookieFile)) {
            $content = (string) file_get_contents($this->cookieFile);
        }
        if ('' !== $this->cookieFile && file_exists($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
        $this->cookieFile = '';
        $this->open = false;
        return $content;
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private static function encodeBody(array $fields): string
    {
        $parts = [];
        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $parts[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $item);
                }
                continue;
            }
            $parts[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        return implode('&', $parts);
    }
}
