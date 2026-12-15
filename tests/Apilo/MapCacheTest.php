<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * MapCache: łańcuch czterech warstew + backoff + stale-while-error
 * (port `Support\MapCache` — kontrakt z API.md §3.1).
 */
final class MapCacheTest extends TestCase
{
    private const ROWS = '[{"id":9,"key":"STATUS_9","name":"W realizacji"},'
        . '{"id":2,"name":"Nowe","description":"świeżo"}]';

    private ArraySettings $settings;
    private FakeClock $clock;
    private FakeHttpClient $http;
    private ApiloRest $rest;
    private MapCache $map;

    protected function setUp(): void
    {
        // Endpoint = host bez /rest/api (jak we wtyczce: api_endpoint . path).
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
    }

    public function testFreshFetchNormalizesAndSortsById(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);

        $cat = $this->map->get();

        self::assertTrue($cat['ok']);
        self::assertTrue($cat['fresh']);
        self::assertFalse($cat['stale']);
        self::assertSame(200, $cat['http']);
        self::assertCount(2, $cat['items']);
        self::assertSame(2, $cat['items'][0]['id'], 'kolejność rosnąca po id');
        self::assertSame('STATUS_9', $cat['items'][1]['key']);
        self::assertSame('STATUS_2', $cat['items'][0]['key'], 'brak key = prefiks_ID');
        self::assertSame($this->clock->now(), $cat['at']);
    }

    public function testSecondCallHitsCacheWithoutNetwork(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();

        $cat = $this->map->get();

        self::assertTrue($cat['ok']);
        self::assertFalse($cat['fresh'], 'wariant z cache');
        self::assertCount(1, $this->http->requests, 'cache obsługuje żądanie bez upstreama');
    }

    public function testRefreshBypassesCacheButNotBackoff(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();

        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $cat = $this->map->get(true);

        self::assertTrue($cat['fresh'], '?refresh=1 pomija cache');
        self::assertCount(2, $this->http->requests);
    }

    public function testTtlExpiryTriggersRefetch(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();

        $this->clock->advance(MapCache::TTL); // minął 1 h
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $cat = $this->map->get();

        self::assertTrue($cat['fresh'], 'wygasły cache = ponowne pobranie');
        self::assertCount(2, $this->http->requests);
    }

    public function testUpstreamDownServesLongCopyAsStale(): void
    {
        // 1. dobre pobranie → długa kopia
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();
        // 2. cache wygasł, upstream padł → serwujemy stale
        $this->clock->advance(MapCache::TTL);
        $this->http->always('GET', '/orders/status/map/', 500, '{"error":"boom"}');

        $cat = $this->map->get();

        self::assertTrue($cat['ok']);
        self::assertTrue($cat['stale'], 'stale-while-error');
        self::assertFalse($cat['fresh']);
        self::assertSame('stale_cache', $cat['code']);
        self::assertSame('STATUS_9', $cat['items'][1]['key'], 'ostatnia dobra mapa');
    }

    public function testFailureWithoutAnyCopyIs502(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');

        $cat = $this->map->get();

        self::assertFalse($cat['ok']);
        self::assertSame('status_map_failed', $cat['code']);
        self::assertSame(502, $cat['http']);
        self::assertStringContainsString('HTTP 500', $cat['message']);
    }

    public function testTransportFailureIs503Unavailable(): void
    {
        $this->http->failWith('GET', '/orders/status/map/', 'timeout');

        $cat = $this->map->get();

        self::assertFalse($cat['ok']);
        self::assertSame('apilo_rest_unavailable', $cat['code']);
        self::assertSame(503, $cat['http']);
    }

    public function testBackoffBlocksNewFetchesIncludingRefresh(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');
        $first = $this->map->get(); // zapamiętuje błąd
        self::assertFalse($first['ok']);

        $count = count($this->http->requests);
        $second = $this->map->get();
        $third = $this->map->get(true); // ?refresh=1 tez nie strzela

        self::assertFalse($second['ok']);
        self::assertSame('status_map_failed', $second['code'], 'zapamiętany błąd');
        self::assertFalse($third['ok']);
        self::assertCount($count, $this->http->requests, 'backoff 60 s = zero nowych strzałów');
    }

    public function testBackoffExpiresAfter60Seconds(): void
    {
        $this->http->always('GET', '/orders/status/map/', 500, '{}');
        $this->map->get();

        $this->clock->advance(MapCache::BACKOFF);
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $cat = $this->map->get();

        self::assertTrue($cat['ok'], 'po backoffie znowu próbujemy upstreama');
    }

    public function testBackoffServesStaleWithoutNetwork(): void
    {
        // dobre pobranie, potem błąd (backoff), cache wygasł
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();
        $this->clock->advance(MapCache::TTL);
        $this->http->script('GET', '/orders/status/map/', 500, '{}');
        $this->map->get(); // błąd + backoff + stale
        $count = count($this->http->requests);

        $this->clock->advance(30); // wciąż w backoffie
        $cat = $this->map->get(true);

        self::assertTrue($cat['ok']);
        self::assertTrue($cat['stale']);
        self::assertCount($count, $this->http->requests, 'w backoffie nawet ?refresh=1 nie strzela');
    }

    public function testEmptyMapIsInvalidAndNotCachedAsGood(): void
    {
        $this->http->always('GET', '/orders/status/map/', 200, '[]');

        $cat = $this->map->get();

        self::assertFalse($cat['ok']);
        self::assertSame('status_map_invalid', $cat['code']);
        self::assertSame(502, $cat['http']);
        self::assertSame('Apilo zwróciło pustą mapę statusów.', $cat['message']);
    }

    public function testEmptyMapFallsBackToLongCopy(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();
        $this->clock->advance(MapCache::TTL);
        $this->http->always('GET', '/orders/status/map/', 200, '[]');

        $cat = $this->map->get();

        self::assertTrue($cat['ok'], 'pusta mapa nie zastępuje starej wiedzy');
        self::assertTrue($cat['stale']);
        self::assertCount(2, $cat['items']);
    }

    public function testInvalidRowsAreDroppedAndEmptyMeansInvalid(): void
    {
        // id 0 i pusta nazwa = śmieć; zostaje tylko poprawny wiersz
        $this->http->script('GET', '/orders/status/map/', 200, '[{"id":0,"name":"x"},{"id":5,"name":"   "},{"id":4,"name":"OK"}]');

        $cat = $this->map->get();

        self::assertTrue($cat['ok']);
        self::assertCount(1, $cat['items']);
        self::assertSame(4, $cat['items'][0]['id']);
    }

    public function testFlushRemovesAllLayers(): void
    {
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        $this->map->get();
        self::assertNotNull($this->settings->get('cache.maps.statuses', null));
        self::assertNotNull($this->settings->get('cache.maps.statuses_last', null));

        $this->map->flush();

        self::assertNull($this->settings->get('cache.maps.statuses', null));
        self::assertNull($this->settings->get('cache.maps.statuses_last', null));
        // po flush kolejne get uderza w upstream
        $this->http->script('GET', '/orders/status/map/', 200, self::ROWS);
        self::assertTrue($this->map->get()['fresh']);
        self::assertCount(2, $this->http->requests);
    }

    public function testUnauthorizedUpstreamIs502Not401(): void
    {
        // 401/403 Apilo NIE jako 401 — inaczej klient pomyliłby to
        // z odrzuceniem naszego Bearera.
        $this->http->always('GET', '/orders/status/map/', 401, '{"error":"token"}');

        $cat = $this->map->get();

        self::assertSame('status_map_failed', $cat['code']);
        self::assertSame(502, $cat['http']);
    }
}
