<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt tras REST (faza 5b, API.md §3.1/§3.3) na pełnym Stole
 * testowym: słowniki, proxy odczytów, dispatch_op (async/wait/dry-run),
 * idempotencja i mapowanie błędów upstreama na envelop.
 */
final class RestRoutesHttpTest extends TestCase
{
    private const MAP = '[{"id":2,"key":"STATUS_2","name":"Nowe"},'
        . '{"id":9,"key":"STATUS_9","name":"W realizacji"},'
        . '{"id":10,"key":"STATUS_10","name":"Nowe (test)"}]';

    private FakeHttpClient $http;
    private HttpHarness $h;
    private MapCache $map;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->h = HttpHarness::make([
            'settings' => ['apilo' => ['api_endpoint' => 'https://api.apilo.example']],
        ]);

        $rest = new ApiloRest($this->http, $this->h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $this->map = new MapCache(
            $rest,
            $this->h->settings,
            $this->h->clock,
            '/rest/api/orders/status/map/',
            'cache.maps.statuses',
            'status',
            'Apilo zwróciło pustą mapę statusów.',
        );

        $this->h->ctx->rest = $rest;
        $this->h->ctx->maps = ['statuses' => $this->map];
        OrderStatusOp::register($this->h->runner, $rest, $this->h->settings, $this->map);
    }

    /** Pełny przepływ PUT: mapa + przed-GET + PUT + GET weryfikujący. */
    private function scriptStatusFlow(int $from = 2, int $putStatus = 200, string $putBody = '{"updates":1}', int $after = 9): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":' . $from . '}');
        $this->http->script('PUT', '/orders/A1/status/', $putStatus, $putBody);
        if (200 === $putStatus) {
            $this->http->script('GET', '/orders/A1/', 200, '{"status":' . $after . '}');
        }
    }

    private function countPut(): int
    {
        return $this->http->countRequests('PUT', '/orders/A1/status/');
    }

    /* ------------------------------ słowniki ------------------------------ */

    public function testStatusesMapRouteContract(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);

        [$status, $body, $response] = $this->h->request('GET', '/orders/statuses', $this->h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame(3, $body['count']);
        self::assertTrue($body['fresh']);
        self::assertFalse($body['stale']);
        self::assertNotEmpty($body['cachedAt']);
        self::assertSame('W realizacji', $body['statuses'][1]['name']);
        self::assertSame(2, $body['statuses'][0]['id'], 'posortowane po id');
        self::assertSame('private, max-age=60', $response->getHeaderLine('Cache-Control'));

        // Drugie żądanie z cache — zero strzałów do upstreama.
        [, $cached] = $this->h->request('GET', '/orders/statuses', $this->h->authed());
        self::assertFalse($cached['fresh'], 'druga odpowiedź z cache');
        self::assertSame(3, $cached['count']);
        self::assertCount(1, $this->http->requests);
    }

    public function testMapRouteRefreshBypassesCache(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->h->request('GET', '/orders/statuses', $this->h->authed());

        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        [, $body, $response] = $this->h->request('GET', '/orders/statuses?refresh=1', $this->h->authed());

        self::assertTrue($body['fresh'], '?refresh=1 pomija cache');
        self::assertCount(2, $this->http->requests);
        self::assertSame('private, max-age=0, must-revalidate', $response->getHeaderLine('Cache-Control'));
    }

    public function testMapRouteUpstreamErrorIs502(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/statuses', $this->h->authed());

        self::assertSame(502, $status);
        self::assertSame('status_map_failed', $body['error']['code']);
        self::assertStringContainsString('HTTP 500', $body['error']['message']);
    }

    public function testMapRouteWithoutWiredMapsIs503(): void
    {
        $this->h->ctx->maps = null;

        [$status, $body] = $this->h->request('GET', '/orders/statuses', $this->h->authed());

        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
        self::assertCount(0, $this->http->requests);
    }

    public function testMapRouteUnwiredSpecIs503(): void
    {
        // Tylko statuses podpięty w setUp — payment-types nie.
        [$status, $body] = $this->h->request('GET', '/orders/payment-types', $this->h->authed());

        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
    }

    public function testMapRouteRequiresAuth(): void
    {
        [$status, $body] = $this->h->request('GET', '/orders/statuses');

        self::assertSame(401, $status);
        self::assertSame('missing_token', $body['error']['code']);
    }

    /* ------------------------------- lista -------------------------------- */

    public function testOrdersListValidation(): void
    {
        [$status, $body] = $this->h->request('GET', '/orders?limit=0', $this->h->authed());
        self::assertSame(422, $status);
        self::assertSame('invalid_limit', $body['error']['code']);

        [$status, $body] = $this->h->request('GET', '/orders?offset=100001', $this->h->authed());
        self::assertSame(422, $status);
        self::assertSame('invalid_offset', $body['error']['code']);

        [$status, $body] = $this->h->request('GET', '/orders?idExternal=' . rawurlencode('a b!'), $this->h->authed());
        self::assertSame(422, $status);
        self::assertSame('invalid_id_external', $body['error']['code']);

        self::assertCount(0, $this->http->requests, 'walidacja przed zapytaniem do upstreama');
    }

    public function testOrdersListSuccess(): void
    {
        $this->http->script(
            'GET',
            '/rest/api/orders/?',
            200,
            '{"orders":[{"id":"A1"},{"id":"A2"}],"totalCount":42}'
        );

        [$status, $body] = $this->h->request('GET', '/orders?limit=2&idExternal=A1', $this->h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame(2, $body['count']);
        self::assertSame(42, $body['totalCount']);
        self::assertSame('A1', $body['orders'][0]['id']);
        self::assertStringContainsString('limit=2', $this->http->requests[0]['url']);
        self::assertStringContainsString('idExternal=A1', $this->http->requests[0]['url']);
    }

    public function testOrdersListUpstreamMapping(): void
    {
        $this->http->script('GET', '/rest/api/orders/?', 401, '{}');
        [$status, $body] = $this->h->request('GET', '/orders', $this->h->authed());
        self::assertSame(401, $status, '401 upstreama = 401 (brak naszego toku)');
        self::assertSame('order_fetch_unauthorized', $body['error']['code']);

        $this->http->always('GET', '/rest/api/orders/?', 404, '{}');
        [$status, $body] = $this->h->request('GET', '/orders', $this->h->authed());
        self::assertSame(404, $status);
        self::assertSame('order_not_found', $body['error']['code']);
    }

    /* --------------------------- odczyt jednego --------------------------- */

    public function testOrderFetchSuccess(): void
    {
        $this->http->script('GET', '/orders/A1/', 200, '{"id":"A1","status":{"id":9}}');

        [$status, $body] = $this->h->request('GET', '/orders/A1', $this->h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame('A1', $body['order']['id']);
        self::assertSame(9, $body['order']['status']['id']);
    }

    public function testOrderFetchErrorMapping(): void
    {
        // Transport / brak połączenia → 503.
        $this->http->failWith('GET', '/orders/A1/', 'timeout');
        [$status, $body] = $this->h->request('GET', '/orders/A1', $this->h->authed());
        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);

        // HTTP upstreama → 502.
        $this->http->always('GET', '/orders/A1/', 500, '{}');        [$status, $body] = $this->h->request('GET', '/orders/A1', $this->h->authed());
        self::assertSame(502, $status);
        self::assertSame('order_fetch_failed', $body['error']['code']);
    }

    public function testOrderFetchInvalidIdIs422(): void
    {
        foreach (['..', str_repeat('a', 33)] as $bad) {
            [$status, $body] = $this->h->request('GET', '/orders/' . rawurlencode($bad), $this->h->authed());
            self::assertSame(422, $status, 'id: ' . $bad);
            self::assertSame('invalid_order_id', $body['error']['code']);
        }
        self::assertCount(0, $this->http->requests, 'walidacja id przed upstreamem (ochrona ścieżki)');
    }

    public function testOrderFetchWithoutRestLayerIs503(): void
    {
        $this->h->ctx->rest = null;

        [$status, $body] = $this->h->request('GET', '/orders/A1', $this->h->authed());

        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
    }

    /* --------------------------- order.status ----------------------------- */

    public function testStatusValidationBeforeUpstream(): void
    {
        [$status, $body] = $this->h->request('POST', '/orders/A1/status', $this->h->authed(['json' => []]));
        self::assertSame(422, $status);
        self::assertSame('invalid_status', $body['error']['code']);

        [$status, $body] = $this->h->request('POST', '/orders/../status', $this->h->authed(['json' => ['status' => 9]]));
        self::assertSame(422, $status, 'id z kropkami nie przechodzi L9');
        self::assertSame('invalid_order_id', $body['error']['code']);

        // Złe id + zły payload → BŁĄD ID: ta trasa waliduje id pierwsze
        // (odwrotnie niż cztery trasy panel-flow) — lock na porządku
        // obiecanym w docs/API.md.
        [$status, $body] = $this->h->request('POST', '/orders/../status', $this->h->authed(['json' => []]));
        self::assertSame(422, $status);
        self::assertSame('invalid_order_id', $body['error']['code'], 'id przed payloadem');

        self::assertCount(0, $this->http->requests);
    }

    public function testStatusUnknownAndAmbiguousResolve(): void
    {
        // Nieznany status → 422 ze wskazówką listy.
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status',
            $this->h->authed(['json' => ['status' => 'Brak Takiego Statusu']])
        );
        self::assertSame(422, $status);
        self::assertSame('unknown_status', $body['error']['code']);
        self::assertStringContainsString('GET /orders/statuses', $body['error']['message']);

        // Wieloznaczność → kandydaci, zero joba.
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status',
            $this->h->authed(['json' => ['status' => 'owe']])
        );
        self::assertSame(422, $status);
        self::assertSame('ambiguous_status', $body['error']['code']);
        self::assertCount(2, $body['error']['candidates']);
        self::assertSame(
            0,
            array_sum($this->h->jobs->stateCounts()),
            'odrzucony resolve = zero utworzonych jobów'
        );
    }

    public function testStatusMapFailureIs502WithoutJob(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status',
            $this->h->authed(['json' => ['status' => 9]])
        );

        self::assertSame(502, $status);
        self::assertSame('status_map_failed', $body['error']['code']);
    }

    public function testStatusAsyncReturns202(): void
    {
        $this->scriptStatusFlow();

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status',
            $this->h->authed(['json' => ['status' => 9]])
        );

        self::assertSame(202, $status);
        self::assertTrue($body['success']);
        self::assertNotEmpty($body['jobId']);
        self::assertSame('order.status', $body['operation']);
        self::assertSame(1, $this->countPut(), 'jeden PUT w całym przepływie');
    }

    public function testStatusWaitInlineReturnsResult(): void
    {
        $this->scriptStatusFlow();

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status?wait=1',
            $this->h->authed(['json' => ['status' => 9]])
        );

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame(2, $body['result']['from']);
    }

    public function testStatusDryRunWritesNothing(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::MAP);
        $this->http->script('GET', '/orders/A1/', 200, '{"status":2}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status?dry_run=1',
            $this->h->authed(['json' => ['status' => 9]])
        );

        self::assertSame(200, $status);
        self::assertTrue($body['result']['success']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(['status' => 9], $body['result']['wouldSubmit']['body']);
        self::assertSame(0, $this->countPut(), 'podgląd = zero zapisów');
    }

    public function testStatusIdempotencyKeyDedupsJobs(): void
    {
        $this->scriptStatusFlow();

        $opts = $this->h->authed([
            'json'     => ['status' => 9],
            'headers'  => ['Idempotency-Key' => 'klient-123'],
        ]);
        [$status, $first] = $this->h->request('POST', '/orders/A1/status', $opts);
        self::assertSame(202, $status);
        $calls = count($this->http->requests);

        [, $second] = $this->h->request('POST', '/orders/A1/status', $opts);

        self::assertTrue($second['success']);
        self::assertSame($first['jobId'], $second['jobId'], 'ten sam job, bez respawnu');
        self::assertTrue($second['dedup']);
        self::assertSame($calls, count($this->http->requests), 'powtórka nie wykonuje operacji ponownie');
        self::assertSame(1, $this->countPut());
    }

    public function testIdempotencyKeyTooLongIs422(): void
    {
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/status',
            $this->h->authed([
                'json'    => ['status' => 9],
                'headers' => ['Idempotency-Key' => str_repeat('x', 65)],
            ])
        );

        self::assertSame(422, $status);
        self::assertSame('invalid_idempotency_key', $body['error']['code']);
        self::assertCount(0, $this->http->requests);
    }

    public function testReplayBeatsFailingResolve(): void
    {
        // 1. udany dispatch z kluczem.
        $this->scriptStatusFlow();
        $opts = $this->h->authed([
            'json'    => ['status' => 9],
            'headers' => ['Idempotency-Key' => 'klient-777'],
        ]);
        [, $first] = $this->h->request('POST', '/orders/A1/status', $opts);
        self::assertNotEmpty($first['jobId']);

        // 2. słownik pada — resolve odrzuciłby powtórkę, ale klucza nie.
        $this->map->flush();
        $this->http->always('GET', '/orders/status/map/', 500, '{}');

        [$status, $second] = $this->h->request('POST', '/orders/A1/status', $opts);

        self::assertSame(202, $status, 'powtórka Idempotency-Key wygrywa z padającym słownikiem');
        self::assertSame($first['jobId'], $second['jobId']);
        self::assertTrue($second['dedup']);
    }
}
