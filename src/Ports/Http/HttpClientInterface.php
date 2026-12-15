<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Http;

/**
 * Klient HTTP dla kodu domenowego (Apilo REST, webhooki, sondy).
 *
 * $options:
 *   headers : array<string,string>
 *   body    : string        surowe ciało
 *   json    : array|null    kodowane do JSON (wyklucza body)
 *   form    : array         application/x-www-form-urlencoded
 *   timeout : float         sekundy (domyślnie ustawia implementacja)
 */
interface HttpClientInterface
{
    public function request(string $method, string $url, array $options = []): Response;
}
