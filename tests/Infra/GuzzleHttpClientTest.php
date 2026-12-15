<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Http\GuzzleHttpClient;

final class GuzzleHttpClientTest extends TestCase
{
    public function testResponseIsMappedToPortResponse(): void
    {
        $mock = new MockHandler([new Response(201, ['X-Test' => 'v'], '{"a":1}')]);
        $client = new GuzzleHttpClient(['handler' => HandlerStack::create($mock)]);

        $res = $client->request('GET', 'https://example.test/x', ['headers' => ['H' => '1']]);

        self::assertSame(201, $res->statusCode());
        self::assertSame('{"a":1}', $res->body());
        self::assertSame('v', $res->header('X-Test'));
        self::assertTrue($res->isSuccess());
    }

    public function testJsonBodyAndTimeoutGoAsGuzzleOptions(): void
    {
        $mock = new MockHandler([new Response(200, [], '{}')]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new GuzzleHttpClient(['handler' => $stack]);

        $client->request('POST', 'https://example.test/y', [
            'json' => ['k' => 'v'],
            'timeout' => 7,
        ]);

        $sent = $history[0]['request'];
        self::assertSame('POST', $sent->getMethod());
        self::assertStringContainsString('application/json', $sent->getHeaderLine('Content-Type'));
        self::assertSame('{"k":"v"}', (string) $sent->getBody());

        $opts = $history[0]['options'];
        self::assertSame(7.0, $opts['timeout'], 'timeout z opcji portu = opcja transportu (nie nagłówek!)');
    }

    public function testFormParamsAndRawBody(): void
    {
        $mock = new MockHandler([new Response(200, [], 'ok'), new Response(200, [], 'ok')]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new GuzzleHttpClient(['handler' => $stack]);

        $client->request('POST', 'https://example.test/f', ['form' => ['a' => '1']]);
        $client->request('PUT', 'https://example.test/b', ['body' => 'raw']);

        self::assertStringContainsString('a=1', (string) $history[0]['request']->getBody());
        self::assertSame('raw', (string) $history[1]['request']->getBody());
        self::assertSame('PUT', $history[1]['request']->getMethod());
    }

    public function testHttp4xxIsNotAnException(): void
    {
        // http_errors=false: 4xx/5xx to wynik do odczytu, nie wyjątek.
        $mock = new MockHandler([new Response(404, [], 'gone')]);
        $client = new GuzzleHttpClient(['handler' => HandlerStack::create($mock)]);

        $res = $client->request('GET', 'https://example.test/z');
        self::assertSame(404, $res->statusCode());
        self::assertSame('gone', $res->body());
        self::assertFalse($res->isSuccess());
    }

    public function testTransportErrorThrowsRuntimeExceptionWithPrevious(): void
    {
        $mock = new MockHandler([
            new ConnectException('cURL error 28: Operation timed out', new Request('GET', 'x')),
        ]);
        $client = new GuzzleHttpClient(['handler' => HandlerStack::create($mock)]);

        try {
            $client->request('GET', 'https://example.test/slow');
            self::fail('transport musi wybuchnąć');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('transport:', $e->getMessage());
            self::assertInstanceOf(ConnectException::class, $e->getPrevious());
        }
    }
}
