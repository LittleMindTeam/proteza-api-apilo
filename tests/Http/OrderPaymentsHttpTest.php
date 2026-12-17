<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderPaymentOp;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt `POST /orders/{id}/payments` (API §3.3): walidacje skalarne
 * PRZED słownikiem, resolve formy płatności (replay przed resolve),
 * dispatch_op, weryfikacja po rejestracji i decyzja W1 przy timeoutie.
 */
final class OrderPaymentsHttpTest extends TestCase
{
    private const PAY_MAP = '[{"id":62,"key":"PAYMENT_TYPE_CASH","name":"Gotówka"},'
        . '{"id":63,"key":"PAYMENT_TYPE_TRANSFER","name":"Przelew"}]';

    private FakeHttpClient $http;
    private HttpHarness $h;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->h = HttpHarness::make([
            'settings' => ['apilo' => ['api_endpoint' => 'https://api.apilo.example']],
        ]);

        $rest = new ApiloRest($this->http, $this->h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $payMap = new MapCache(
            $rest,
            $this->h->settings,
            $this->h->clock,
            '/rest/api/orders/payment/map/',
            'cache.maps.payment',
            'payment',
            'Apilo zwróciło pustą mapę form płatności.',
        );

        $this->h->ctx->rest = $rest;
        $this->h->ctx->maps = ['payment' => $payMap];
        OrderPaymentOp::register($this->h->runner, $rest);
    }

    /** Poprawne body bazowe (kwota/data ok, brak pól opcjonalnych). */
    private function valid(array $overrides = []): array
    {
        return array_merge(['amount' => 1259.98, 'paymentDate' => '2026-12-12', 'type' => 62], $overrides);
    }

    public function testScalarValidationHappensBeforeDictionary(): void
    {
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['amount' => 0])])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_amount', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['paymentDate' => 'wczoraj'])])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_payment_date', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['idExternal' => ['x']])])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_id_external', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['comment' => str_repeat('a', 129)])])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_comment', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['type' => null])])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_payment_type', $body['error']['code']);

        self::assertCount(0, $this->http->requests, 'walidacje skalarne PRZED słownikiem');
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testPaymentWaitInlineVerified(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);
        $this->http->script('POST', '/orders/A1/payment/', 201, '{"updates":1}');
        $this->http->script(
            'GET',
            '/orders/A1/',
            200,
            '{"paymentStatus":2,"orderPayments":[{"idExternal":"EXT1","amount":1259.98,"type":62}]}'
        );

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?wait=1',
            $this->h->authed(['json' => $this->valid(['idExternal' => 'EXT1', 'comment' => 'POD'])])
        );

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertTrue($body['result']['registered']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame('registered', $body['result']['message']);
        self::assertSame(2, $body['result']['paymentStatus']);
        self::assertSame(1, $body['result']['apiloUpdates']);
        self::assertSame(
            ['type' => 62, 'amount' => '1259.98', 'paymentDate' => '2026-12-12T00:00:00+00:00', 'idExternal' => 'EXT1', 'comment' => 'POD'],
            $this->http->requests[1]['options']['json'],
            'payload upstreama 1:1 (amount jako string po round)'
        );
    }

    public function testPaymentUnverifiedWhenOrderDoesNotShowIt(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);
        $this->http->script('POST', '/orders/A1/payment/', 201, '{"updates":1}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":0,"orderPayments":[]}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?wait=1',
            $this->h->authed(['json' => $this->valid()])
        );

        self::assertTrue($body['result']['success'], 'brak potwierdzenia to nie błąd');
        self::assertNull($body['result']['verifiedVia']);
        self::assertSame('registered_unverified', $body['result']['message']);
    }

    public function testPaymentDryRunWritesNothing(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?dry_run=1',
            $this->h->authed(['json' => $this->valid()])
        );

        self::assertSame(200, $status);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(
            [
                'method'      => 'POST',
                'path'        => '/rest/api/orders/A1/payment/',
                'body'        => ['type' => 62, 'amount' => '1259.98', 'paymentDate' => '2026-12-12T00:00:00+00:00'],
            ],
            $body['result']['wouldSubmit']
        );
        self::assertCount(1, $this->http->requests, 'tylko słownik, zero zapisu');
    }

    public function testUnknownPaymentTypeIs422WithoutJob(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments',
            $this->h->authed(['json' => $this->valid(['type' => 'NieTakaForma'])])
        );

        self::assertSame(422, $status);
        self::assertSame('unknown_payment_type', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testPaymentTimeoutSeesPaymentAlreadyWritten(): void
    {
        // POST ginie w transporcie, ale GET widzi wpłatę (po kwocie i formie)
        // — decyzja W1: sukces zamiast ryzykownego ponowienia.
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);
        $this->http->failWith('POST', '/orders/A1/payment/', 'timeout');
        $this->http->script(
            'GET',
            '/orders/A1/',
            200,
            '{"paymentStatus":2,"orderPayments":[{"amount":1259.98,"type":62}]}'
        );

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?wait=1',
            $this->h->authed(['json' => $this->valid()])
        );

        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertSame('rest', $body['result']['verifiedVia']);
    }

    public function testPaymentTimeoutWithoutReadStopsRetry(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);
        $this->http->failWith('POST', '/orders/A1/payment/', 'timeout');
        $this->http->failWith('GET', '/orders/A1/', 'timeout');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?wait=1',
            $this->h->authed(['json' => $this->valid()])
        );

        self::assertSame('failed', $body['state'], 'retryable:false = bez kolejki ponowień');
        self::assertSame('payment_unverified', $body['result']['code']);
        self::assertStringNotContainsString('apilo_rest_', $body['result']['message']);
    }

    public function testUpstreamRejectionIsPermanent(): void
    {
        $this->http->script('GET', '/orders/payment/map/', 200, self::PAY_MAP);
        $this->http->script('POST', '/orders/A1/payment/', 400, '{}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/payments?wait=1',
            $this->h->authed(['json' => $this->valid()])
        );

        self::assertSame('failed', $body['state']);
        self::assertSame('invalid_payment_upstream', $body['result']['code']);
    }
}
