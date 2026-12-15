<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use ProtezaApi\Ports\Http\HttpClientInterface;
use ProtezaApi\Ports\Http\Response;

/**
 * Klient HTTP kodu domenowego na Guzzle (Apilo REST, webhooki, sondy).
 *
 * Kontrakt portu:
 *  - `http_errors = false` — odpowiedzi 4xx/5xx to NORMALNY wynik do
 *    przeczytania (kod domenowy mapuje je sam), wyjątek leci tylko przy
 *    błędzie transportu (DNS, timeout, TCP) — wołający (ApiloRest)
 *    łapie Throwable i zwraca kod 0 `transport_failed`;
 *  - `timeout` z opcji nadaje port (ApiloRest liczy go z budżetu inline),
 *    domyślnie 30 s; connect_timeout 10 s;
 *  - nagłówki, json/body/form wg dokumentacji HttpClientInterface.
 */
final class GuzzleHttpClient implements HttpClientInterface
{
    private readonly Client $client;

    /** @param array $clientOptions Dodatkowe opcje Guzzle (np. handler w testach). */
    public function __construct(array $clientOptions = [])
    {
        $this->client = new Client(array_merge([
            'http_errors'    => false,
            'connect_timeout' => 10,
            'timeout'        => 30.0,
            'allow_redirects' => ['max' => 5],
        ], $clientOptions));
    }

    public function request(string $method, string $url, array $options = []): Response
    {
        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];

        $guzzle = ['headers' => $headers];
        if (isset($options['timeout'])) {
            $guzzle['timeout'] = (float) $options['timeout'];
        }
        if (null !== ($options['json'] ?? null)) {
            $guzzle['json'] = $options['json'];
        } elseif (isset($options['body'])) {
            $guzzle['body'] = (string) $options['body'];
        } elseif (isset($options['form'])) {
            $guzzle['form_params'] = $options['form'];
        }

        try {
            $res = $this->client->request(strtoupper($method), $url, $guzzle);
        } catch (GuzzleException $e) {
            // Transport (DNS/timeout/TCP) → wyjątek; warstwa domenowa
            // mapuje na stabilny kod 0 (ApiloRest::request).
            throw new \RuntimeException('transport: ' . $e->getMessage(), 0, $e);
        }

        $body = (string) $res->getBody();
        $headersOut = [];
        foreach ($res->getHeaders() as $name => $values) {
            $headersOut[(string) $name] = is_array($values) ? $values : [(string) $values];
        }

        return new Response($res->getStatusCode(), $headersOut, $body);
    }
}
