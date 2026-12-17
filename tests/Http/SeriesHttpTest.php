<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt tras serii numeracji (API §3.1):
 *   GET /documents/series — predykcja PA/FA z cache 90 s,
 *   GET /orders/{id}/documents/series — kontekst zamówienia (A4b).
 *
 * Scenariusze przeniesione z testów wtyczki (F3/F4/F5): walidacja
 * `type`, cache bez nowych wywołań, pierwszy numer miesiąca po szerokości
 * okna, 404 nieznanego zamówienia, jawny błąd upstreama BEZ fabrykowanej
 * predykcji (decyzja W1).
 */
final class SeriesHttpTest extends TestCase
{
    private const DOC_MAP = '[{"id":10,"key":"E_PRO_FORMA","name":"Pro-forma"},'
        . '{"id":21,"key":"E_RECEIPT","name":"Paragon"}]';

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
        $docTypes = new MapCache(
            $rest,
            $this->h->settings,
            $this->h->clock,
            '/rest/api/orders/documents/map/',
            'cache.maps.docTypes',
            'doc_type',
            'Apilo zwróciło pustą mapę typów dokumentów.',
            43200,
        );

        $this->h->ctx->rest = $rest;
        $this->h->ctx->maps = ['docTypes' => $docTypes];
    }

    public function testInvalidSeriesIs422WithoutHttp(): void
    {
        [$status, $body] = $this->h->request('GET', '/documents/series?type=bogus', $this->h->authed());

        self::assertSame(422, $status);
        self::assertSame('invalid_series', $body['error']['code']);
        self::assertCount(0, $this->http->requests, 'walidacja przed siecią');
    }

    public function testGlobalSeriesPredictCacheAndRefresh(): void
    {
        $probe = '/finance/documents/?type=5&offset=0&limit=1';
        $chunk = '/finance/documents/?type=5&offset=0&limit=3';
        $this->http->script('GET', $probe, 200, '{"totalCount":3}');
        $this->http->script(
            'GET',
            $chunk,
            200,
            '{"totalCount":3,"documents":[{"documentNumber":"PA/042/012/2026/B"}]}'
        );

        [$status, $body] = $this->h->request('GET', '/documents/series?type=receipt', $this->h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame('PA', $body['series']);
        self::assertSame('PA/042/012/2026/B', $body['lastNumber'], 'format upstreama zachowany');
        self::assertSame('PA/043/012/2026/B', $body['predictedNumber'], 'szerokość licznika z oryginału');
        self::assertSame(3, $body['totalCount']);
        self::assertTrue($body['fresh']);
        self::assertSame(90, $body['cacheSeconds']);

        // Cache: drugi odczyt (inny alias, ten sam serializator) bez HTTP.
        [$status2, $body2] = $this->h->request('GET', '/documents/series?type=5', $this->h->authed());
        self::assertSame(200, $status2);
        self::assertFalse($body2['fresh']);
        self::assertSame('PA/043/012/2026/B', $body2['predictedNumber']);
        self::assertSame(1, $this->http->countRequests('GET', $probe), 'cache 90 s bez nowych wywołań');

        // ?refresh=1 pomija cache i strzela ponownie.
        $this->http->script('GET', $probe, 200, '{"totalCount":3}');
        $this->http->script('GET', $chunk, 200, '{"totalCount":3,"documents":[{"documentNumber":"PA/042/012/2026/B"}]}');
        [$status3, $body3] = $this->h->request('GET', '/documents/series?type=PA&refresh=1', $this->h->authed());
        self::assertSame(200, $status3);
        self::assertTrue($body3['fresh']);
        self::assertSame(2, $this->http->countRequests('GET', $probe));
    }

    public function testSeriesFirstNumberUsesScanWidth(): void
    {
        // Pusty miesiąc w oknie z licznikiem 3-cyfrowym → pierwszy numer
        // miesiąca w tej samej szerokości ('FA/001', nie 'FA/1').
        $this->http->script('GET', '/finance/documents/?type=1&offset=0&limit=1', 200, '{"totalCount":2}');
        $this->http->script(
            'GET',
            '/finance/documents/?type=1&offset=0&limit=2',
            200,
            '{"totalCount":2,"documents":['
            . '{"documentNumber":"FA/070/011/' . gmdate('Y') . '/B"},'
            . '{"documentNumber":"FA/071/011/' . gmdate('Y') . '/B"}]}'
        );

        [$status, $body] = $this->h->request('GET', '/documents/series?type=invoice', $this->h->authed());

        self::assertSame(200, $status);
        self::assertSame('FA', $body['series']);
        // Miesiąc w predykcji = bieżący, licznik zaczyna od 1 z szerokością okna.
        self::assertSame(
            sprintf('FA/%03d/%03d/%d/B', 1, (int) gmdate('n'), (int) gmdate('Y')),
            $body['predictedNumber'],
            'brak wpisu w bieżącym miesiącu → pierwszy numer, szerokość z oryginału (3 cyfry)'
        );
        self::assertSame('', $body['lastNumber'], 'żaden numer nie należy do bieżącego miesiąca');
    }

    public function testSeriesUpstreamFailureIsExplicitError(): void
    {
        $this->http->always('GET', '/finance/documents/', 500, '{}');

        [$status, $body] = $this->h->request('GET', '/documents/series?type=PA', $this->h->authed());

        self::assertSame(502, $status);
        self::assertSame('series_fetch_failed', $body['error']['code']);
        self::assertArrayNotHasKey('predictedNumber', $body, 'W1: żadnej fabrykowanej predykcji przy błędzie');
    }

    public function testSeriesConfigMissingIs503(): void
    {
        // Bez endpointu Apilo (brak konfiguracji) = 503, nie 502.
        $h = HttpHarness::make();
        $rest = new ApiloRest($this->http, $h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $h->ctx->rest = $rest;

        [$status, $body] = $h->request('GET', '/documents/series?type=PA', $h->authed());

        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
        self::assertCount(0, $this->http->requests);
    }

    public function testOrderSeriesContext(): void
    {
        $this->http->script(
            'GET',
            '/orders/SP000000001/documents/?limit=512',
            200,
            '{"documents":[{"id":9,"type":21,"number":"PA/5/12/2026/B","idExternal":"145701"}],"totalCount":1}'
        );
        $this->http->script(
            'GET',
            '/orders/SP000000001/',
            200,
            '{"apiloOrderId":"SP000000001","number":"SP000000001","paymentStatus":2}'
        );
        $this->http->script('GET', '/finance/documents/?type=5&offset=0&limit=1', 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);

        [$status, $body] = $this->h->request(
            'GET',
            '/orders/SP000000001/documents/series',
            $this->h->authed()
        );

        self::assertSame(200, $status);
        self::assertTrue($body['order']['paid'], 'paymentStatus=2 → brama otwarta');
        self::assertSame(2, $body['order']['paymentStatus']);
        self::assertSame('SP000000001', $body['order']['number']);
        self::assertSame('PA/5/12/2026/B', $body['existing']['number']);
        self::assertTrue($body['existing']['exists']);
        self::assertTrue($body['existingKnown'], 'katalog typów dostępny → existing jest wiarygodny');
        self::assertTrue($body['series']['ok']);
        self::assertSame('PA', $body['series']['series']);
        self::assertSame(
            sprintf('PA/1/%03d/%d/B', (int) gmdate('n'), (int) gmdate('Y')),
            $body['series']['predictedNumber'],
            'pusty totalCount → pierwszy numer bieżącego miesiąca'
        );
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'odczyt bez kolejki');
    }

    public function testOrderSeriesExistingUnknownWithoutCatalog(): void
    {
        // Brak mapy typów nie blokuje serii — FE dostaje
        // existingKnown:false („nie wiem", nie „brak").
        $this->h->ctx->maps = null;
        $this->http->script('GET', '/orders/A1/', 200, '{"apiloOrderId":"A1","number":"A1","paymentStatus":1}');
        $this->http->script('GET', '/finance/documents/?type=5&offset=0&limit=1', 200, '{"totalCount":0}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents/series', $this->h->authed());

        self::assertSame(200, $status);
        self::assertNull($body['existing']);
        self::assertFalse($body['existingKnown']);
        self::assertFalse($body['order']['paid']);
        self::assertTrue($body['series']['ok']);
    }

    public function testOrderSeriesUnknownOrderIs404(): void
    {
        $this->http->script('GET', '/orders/NOPE/', 404, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/NOPE/documents/series', $this->h->authed());

        self::assertSame(404, $status);
        self::assertSame('order_not_found', $body['error']['code']);
    }

    public function testOrderSeriesUnauthorizedIs401(): void
    {
        $this->http->script('GET', '/orders/A1/', 401, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents/series', $this->h->authed());

        self::assertSame(401, $status);
        self::assertSame('order_fetch_unauthorized', $body['error']['code']);
    }

    public function testOrderSeriesUpstreamFailureKeepsOrderContextError(): void
    {
        $this->http->script('GET', '/orders/A1/', 200, '{"apiloOrderId":"A1","number":"A1","paymentStatus":2}');
        $this->http->always('GET', '/finance/documents/', 500, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents/series', $this->h->authed());

        self::assertSame(502, $status);
        self::assertSame('series_fetch_failed', $body['error']['code']);
        self::assertArrayNotHasKey('predictedNumber', $body, 'W1: błąd zamiast zmyślonej predykcji');
    }

    public function testOrderSeriesInvalidTypeIs422(): void
    {
        [$status, $body] = $this->h->request('GET', '/orders/A1/documents/series?type=bogus', $this->h->authed());

        self::assertSame(422, $status);
        self::assertSame('invalid_series', $body['error']['code']);
        self::assertCount(0, $this->http->requests, 'walidacja przed siecią');
    }
}
