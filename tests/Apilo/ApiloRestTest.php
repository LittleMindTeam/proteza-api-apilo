<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Settings\ArraySettings;

/** ApiloRest: bearer, deadline, retry 401/403, envelope wyniku (port wtyczki). */
final class ApiloRestTest extends TestCase
{
    private ArraySettings $settings;
    private FakeHttpClient $http;
    private ApiloRest $rest;

    protected function setUp(): void
    {
        // Endpoint = host bez /rest/api (jak we wtyczce: api_endpoint . path).
        $this->settings = new ArraySettings(['apilo' => ['api_endpoint' => 'https://api.apilo.example']]);
        $this->http = new FakeHttpClient();
        $this->rest = new ApiloRest($this->http, $this->settings);
        $this->rest->tokenProvider = static fn (): string => 'tok-1';
    }

    protected function tearDown(): void
    {
        Deadline::clear();
    }

    public function testGetSuccessEnvelope(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, '[{"id":9,"key":"S9","name":"W realizacji"}]');

        $res = $this->rest->request('GET', '/rest/api/orders/status/map/');

        self::assertTrue($res['success']);
        self::assertSame(200, $res['code']);
        self::assertSame('W realizacji', $res['data'][0]['name']);
        self::assertSame('', $res['message']);
        // Bearer + Accept application/json
        $opts = $this->http->requests[0]['options'];
        self::assertSame('Bearer tok-1', $opts['headers']['Authorization']);
        self::assertSame('application/json', $opts['headers']['Accept']);
        self::assertStringEndsWith('/rest/api/orders/status/map/', $this->http->requests[0]['url']);
    }

    public function testPostSendsJsonBody(): void
    {
        $this->http->script('POST', '/orders/', 200, '{"ok":1}');

        $res = $this->rest->request('POST', '/rest/api/orders/', ['ref' => 'A1']);

        self::assertTrue($res['success']);
        self::assertSame('application/json', $this->http->requests[0]['options']['headers']['Content-Type']);
        self::assertSame(['ref' => 'A1'], $this->http->requests[0]['options']['json']);
    }

    public function testMissingEndpointIsUnavailable(): void
    {
        $settings = new ArraySettings();
        $rest = new ApiloRest($this->http, $settings);
        $rest->tokenProvider = static fn (): string => 'tok';

        $res = $rest->request('GET', '/x');

        self::assertFalse($res['success']);
        self::assertSame(0, $res['code']);
        self::assertSame('apilo_rest_unavailable', $res['message']);
        self::assertCount(0, $this->http->requests, 'brak endpointu = zero żądań');
    }

    public function testMissingTokenIsUnavailable(): void
    {
        $this->rest->tokenProvider = static fn (): string => '';

        $res = $this->rest->request('GET', '/x');

        self::assertSame(0, $res['code']);
        self::assertSame('apilo_rest_unavailable', $res['message']);
        self::assertCount(0, $this->http->requests);
    }

    public function testExhaustedDeadlineShortCircuits(): void
    {
        Deadline::set(0); // wyczerpany od razu

        $res = $this->rest->request('GET', '/x');

        self::assertSame(0, $res['code']);
        self::assertSame('inline_budget_exceeded', $res['message']);
        self::assertCount(0, $this->http->requests, 'bez resztki budżetu nie startujemy zapytania');
    }

    public function testTimeoutNeverExceedsBudget(): void
    {
        Deadline::set(5);
        $this->http->script('GET', '/x', 200, '[]');

        $this->rest->request('GET', '/x');

        self::assertSame(5.0, $this->http->requests[0]['options']['timeout']);
        Deadline::clear();
        $this->http->script('GET', '/y', 200, '[]');
        $this->rest->request('GET', '/y');
        self::assertSame(30.0, $this->http->requests[1]['options']['timeout'], 'poza budżetem = domyślny timeout 30');
    }

    public function testUnauthorizedRetriesOnceAfterRefresh(): void
    {
        $refreshed = 0;
        $this->rest->refresher = static function () use (&$refreshed): bool {
            $refreshed++;
            return true;
        };
        // 1. strzał: token wygasł → 401; po refreshu: 200
        $this->http->script('GET', '/orders/', 401, '{"error":"expired"}');
        $this->http->script('GET', '/orders/', 200, '{"orders":[]}');

        $res = $this->rest->request('GET', '/rest/api/orders/');

        self::assertTrue($res['success']);
        self::assertSame(1, $refreshed);
        self::assertCount(2, $this->http->requests, 'dokładnie jeden retry');
    }

    public function testUnauthorizedWithoutRefreshReturns401(): void
    {
        $this->rest->refresher = static fn (): bool => false;
        $this->http->always('GET', '/orders/', 401, '{"error":"expired"}');

        $res = $this->rest->request('GET', '/rest/api/orders/');

        self::assertFalse($res['success']);
        self::assertSame(401, $res['code']);
        self::assertSame('http_401', $res['message']);
        self::assertCount(1, $this->http->requests, 'odmowa refreshu = brak retry');
    }

    public function testSingleRetryEvenWhenRefreshKeepsFailing(): void
    {
        $refreshed = 0;
        $this->rest->refresher = static function () use (&$refreshed): bool {
            $refreshed++;
            return true;
        };
        $this->http->always('GET', '/orders/', 401, '{}');

        $res = $this->rest->request('GET', '/rest/api/orders/');

        self::assertSame(401, $res['code']);
        self::assertSame(1, $refreshed, 'retry tylko raz (bez pętli)');
        self::assertCount(2, $this->http->requests);
    }

    public function testTransportExceptionIsCodeZero(): void
    {
        $this->http->failWith('GET', '/orders/', 'cURL error 28: timeout');

        $res = $this->rest->request('GET', '/rest/api/orders/');

        self::assertFalse($res['success']);
        self::assertSame(0, $res['code']);
        self::assertSame('transport_failed', $res['message']);
    }

    public function testBinaryReturnsRawBody(): void
    {
        $this->http->script('GET', '/media/1/', 200, "%PDF-1.4\ncontent");

        $res = $this->rest->request('GET', '/rest/api/media/1/', null, true);

        self::assertTrue($res['success']);
        self::assertSame("%PDF-1.4\ncontent", $res['raw']);
        self::assertSame([], $res['data']);
    }

    public function testErrorDataTextSummarizesApiloErrors(): void
    {
        $this->http->script('PUT', '/status/', 400, '{"message":"Bad status","errors":{"status":"nie istnieje"}}');

        $res = $this->rest->request('PUT', '/rest/api/status/', ['status' => 7]);

        self::assertFalse($res['success']);
        self::assertSame(400, $res['code']);
        self::assertStringContainsString('Bad status', $res['data_text']);
        self::assertStringContainsString('status: nie istnieje', $res['data_text']);
        self::assertSame('http_400', $res['message']);
    }

    public function testNotModifiedIsNotSuccessButKeepsCode(): void
    {
        // 304 „No changes was made" — kontrakt Apilo: odpowiedź, nie błąd.
        $this->http->script('PUT', '/status/', 304, '');

        $res = $this->rest->request('PUT', '/rest/api/status/', ['status' => 9]);

        self::assertFalse($res['success'], '304 nie jest 2xx');
        self::assertSame(304, $res['code'], 'wołający czyta code 304 jako brak zmian');
    }
}
