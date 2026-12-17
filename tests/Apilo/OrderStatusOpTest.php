<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * order.status: przepływ PUT + weryfikacja GET, mapowanie błędów zapisu
 * (kody kontraktu API.md §6) — awarie kwalifikowane (0/401/403/429/5xx)
 * trafiają do fallbacku panelowego (faza D); op BEZ wstrzykniętego
 * klienta panelu kończy je `panel_unavailable` + `fallbackFrom`.
 */
final class OrderStatusOpTest extends TestCase
{
    private const MAP = '[{"id":2,"key":"STATUS_2","name":"Nowe"},'
        . '{"id":9,"key":"STATUS_9","name":"W realizacji"}]';

    private ArraySettings $settings;
    private FakeClock $clock;
    private FakeHttpClient $http;
    private ApiloRest $rest;
    private MapCache $map;
    private OrderStatusOp $op;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings(['apilo' => ['api_endpoint' => 'https://api.apilo.example']]);
        $this->clock = new FakeClock(1_700_000_000);
        $this->http = new FakeHttpClient();
        $this->rest = new ApiloRest($this->http, $this->settings);
        $this->rest->tokenProvider = static fn (): string => 'tok';
        $this->map = new MapCache(
            $this->rest,
            $this->settings,
            $this->clock,
            '/rest/api/orders/status/map/',
            'cache.maps.statuses',
            'status',
            'Apilo zwróciło pustą mapę statusów.',
        );
        $this->op = new OrderStatusOp($this->rest, $this->settings, $this->map);
    }

    /** @return array{order_id:string, payload:array} */
    private function job(int $status = 9, bool $dryRun = false): array
    {
        $payload = ['status' => $status];
        if ($dryRun) {
            $payload['dry_run'] = true;
        }
        return ['order_id' => 'A1', 'payload' => $payload];
    }

    private function lastPut(): ?array
    {
        foreach ($this->http->requests as $r) {
            if ('PUT' === $r['method']) {
                return $r;
            }
        }
        return null;
    }

    public function testSuccessWritesVerifiesAndReportsFrom(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 200, '{"updates":1}');
        $this->http->script('GET', '/orders/A1/', 200, '{"status":9}');

        $out = $this->op->handle($this->job());

        self::assertTrue($out['success']);
        self::assertSame('updated', $out['message']);
        self::assertSame(2, $out['from'], 'stan przed operacją');
        self::assertTrue($out['changed']);
        self::assertSame(1, $out['apiloUpdates']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame('W realizacji', $out['status']['name']);

        $put = $this->lastPut();
        self::assertNotNull($put);
        self::assertSame(['status' => 9], $put['options']['json'], 'body PUT = {"status":<int>}');
        self::assertStringEndsWith('/rest/api/orders/A1/status/', $put['url']);
    }

    public function testAlreadyInStatusShortCircuitsWithoutPut(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":9}');

        $out = $this->op->handle($this->job(9));

        self::assertTrue($out['success']);
        self::assertSame('already_in_status', $out['message']);
        self::assertFalse($out['changed']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame(9, $out['from']);
        self::assertNull($this->lastPut(), 'de-duplikat: zero zapisów');
        self::assertCount(2, $this->http->requests);
    }

    public function testDryRunDoesNotWrite(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');

        $out = $this->op->handle($this->job(9, true));

        self::assertTrue($out['success']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertTrue($out['changed'], '2 ≠ 9 → zmiana byłaby potrzebna');
        self::assertNull($this->lastPut());
        self::assertSame('PUT', $out['wouldSubmit']['method']);
        self::assertSame('/rest/api/orders/A1/status/', $out['wouldSubmit']['path']);
        self::assertSame(['status' => 9], $out['wouldSubmit']['body']);
        self::assertSame(2, $out['wouldSubmit']['from']);
    }

    public function testNotModifiedIsSuccessWithoutVerify(): void
    {
        // 304 = „No changes was made" — odpowiedź kontraktu, nie błąd.
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 304, '');

        $out = $this->op->handle($this->job());

        self::assertTrue($out['success']);
        self::assertSame('already_in_status', $out['message']);
        self::assertFalse($out['changed']);
        self::assertCount(3, $this->http->requests, '304 kończy bez GET weryfikującego');
    }

    public function testVerifyMismatchIsRetryable(): void
    {
        // Apilo przyjęł zapis, ale po GET status wrócił do starej wartości
        // (asynchronizm / czyjś równoległy zapis) → retryable, bez sukcesu.
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 200, '{"updates":1}');
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');

        $out = $this->op->handle($this->job());

        self::assertFalse($out['success']);
        self::assertSame('verify_failed', $out['code']);
        self::assertTrue($out['retryable'] ?? false);
        self::assertFalse($out['changed']);
    }

    public function testVerifyWithoutStatusFieldAcceptsPut(): void
    {
        // Brak pola status w GET = brak weryfikacji, ale PUT jest źródłem
        // prawdy — sukces bez verifiedVia (warning w logu).
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 200, '{"updates":1}');
        $this->http->script('GET', '/orders/A1/', 200, '{"nope":true}');

        $out = $this->op->handle($this->job());

        self::assertTrue($out['success']);
        self::assertNull($out['verifiedVia']);
    }

    public function testWriteTransportFailureFallsBackToPanelRetryable(): void
    {
        // Faza D: transport (0) kwalifikuje do panelu; bez klienta panelu
        // wynik = panel_unavailable z fallbackFrom i dziedziczonym retry.
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->failWith('PUT', '/orders/A1/status/', 'cURL error 28: timeout');

        $out = $this->op->handle($this->job());

        self::assertFalse($out['success']);
        self::assertSame('panel_unavailable', $out['code']);
        self::assertSame('apilo_rest_unavailable', $out['fallbackFrom']);
        self::assertTrue($out['retryable'] ?? false, 'transport = przejściowy — backoff dziedziczony');
    }

    public function testWrite400IsInvalidStatusUpstream(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 400, '{"message":"Bad status"}');

        $out = $this->op->handle($this->job());

        self::assertSame('invalid_status_upstream', $out['code']);
        self::assertArrayNotHasKey('retryable', $out, '400 = błąd payloadu, retry nic nie da');
    }

    public function testWrite404IsOrderNotFound(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 404, '{}');

        $out = $this->op->handle($this->job());

        self::assertSame('order_not_found', $out['code']);
        self::assertArrayNotHasKey('retryable', $out);
    }

    public function testWrite429FallsBackToPanelWithRetryInheritance(): void
    {
        // Faza D: 429 kwalifikuje do panelu — bez wstrzykniętego klienta
        // panel nieosiągalny, ale `retryable` DZIEDZICZONE z awarii REST.
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 429, '{}');

        $out = $this->op->handle($this->job());

        self::assertSame('panel_unavailable', $out['code']);
        self::assertSame('status_change_failed', $out['fallbackFrom'], 'fallbackFrom = kod awarii REST');
        self::assertTrue($out['retryable'] ?? false, '429 = backoff i ponowienie (dziedziczone)');
    }

    public function testWrite503FallsBackToPanelWithRetryInheritance(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->script('PUT', '/orders/A1/status/', 503, '{}');

        $out = $this->op->handle($this->job());

        self::assertSame('panel_unavailable', $out['code']);
        self::assertSame('status_change_failed', $out['fallbackFrom']);
        self::assertTrue($out['retryable'] ?? false);
    }

    public function testWrite401FallsBackToPanelButKeepsNoRetry(): void
    {
        // Faza D: 401 NADAL idzie do panelu (sesja REST ≠ sesja panelu),
        // ale REST-owa awaria 401 nie była retrywalna i panel bez
        // własnego retryable też nie dostaje dziedzictwa (przypadek C7).
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');
        $this->http->always('PUT', '/orders/A1/status/', 401, '{}');

        $out = $this->op->handle($this->job());

        self::assertSame('panel_unavailable', $out['code']);
        self::assertSame('status_change_failed', $out['fallbackFrom']);
        self::assertArrayNotHasKey('retryable', $out, '401 REST nie był retrywalny — brak dziedzictwa');
        self::assertCount(3, $this->http->requests, 'jeden PUT, panel poza transportem REST');
    }

    public function testUnknownStatusIdNeverTouchesOrders(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);

        $out = $this->op->handle($this->job(99));

        self::assertFalse($out['success']);
        self::assertSame('unknown_status', $out['code']);
        self::assertStringContainsString('99', $out['message']);
        self::assertCount(1, $this->http->requests, 'zero żądań poza słownikiem');
    }

    public function testCatalogFailureIsRetryable(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');

        $out = $this->op->handle($this->job());

        self::assertSame('status_map_failed', $out['code']);
        self::assertTrue($out['retryable'] ?? false, 'padający upstream = ponowienie z backoffem');
    }

    public function testMissingCatalogIsRetryableUnavailable(): void
    {
        $op = new OrderStatusOp($this->rest, $this->settings, null);

        $out = $op->handle($this->job());

        self::assertSame('apilo_rest_unavailable', $out['code']);
        self::assertTrue($out['retryable'] ?? false);
        self::assertCount(0, $this->http->requests, 'bez mapy zero strzałów');
    }

    public function testGuardRejectsEmptyOrderAndZeroStatus(): void
    {
        $out = $this->op->handle(['order_id' => '', 'payload' => ['status' => 9]]);
        self::assertSame('invalid_status', $out['code']);
        self::assertFalse($out['success']);

        $out2 = $this->op->handle($this->job(0));
        self::assertSame('invalid_status', $out2['code']);
        self::assertCount(0, $this->http->requests, 'guard przed słownikiem');
    }

    public function testCurrentStatusAcceptsScalarAndObjectForms(): void
    {
        $this->http->script('GET', '/orders/A1/', 200, '{"status":5}');
        self::assertSame(['ok' => true, 'status' => 5, 'message' => ''], OrderStatusOp::currentStatus($this->rest, 'A1'));

        $this->http->script('GET', '/orders/A1/', 200, '{"status":{"id":7}}');
        self::assertSame(7, OrderStatusOp::currentStatus($this->rest, 'A1')['status']);

        $this->http->script('GET', '/orders/A1/', 404, '{}');
        $fail = OrderStatusOp::currentStatus($this->rest, 'A1');
        self::assertFalse($fail['ok']);
        self::assertNull($fail['status']);
    }
}
