<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt odczytów dokumentów i produktu (API §3.1):
 *   GET /orders/{id}/documents  — lista (proxy, zero kolejki),
 *   GET /orders/{id}/proforma   — PDF base64 przez katalog typów,
 *   GET /orders/{id}/media/{doc}— generyczny PDF dowolnego dokumentu,
 *   GET /products/{sku}         — lookup magazynowy (kontrakt #2).
 */
final class DocumentReadsHttpTest extends TestCase
{
    private const DOC_MAP = '[{"id":10,"key":"E_PRO_FORMA","name":"Pro-forma"},'
        . '{"id":21,"key":"E_RECEIPT","name":"Paragon"}]';
    private const PROFORMA_PDF = '%PDF-1.4 proforma-content';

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

    /* ------------------------- lista dokumentów ------------------------- */

    public function testDocumentsListContract(): void
    {
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":1,"type":10},{"id":2,"type":21}],"totalCount":2}'
        );

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents', $this->h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame('A1', $body['order']);
        self::assertCount(2, $body['documents']);
        self::assertSame(2, $body['totalCount']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'odczyt bez kolejki');
    }

    public function testDocumentsUpstream404(): void
    {
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 404, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents', $this->h->authed());

        self::assertSame(404, $status);
        self::assertSame('order_not_found', $body['error']['code']);
    }

    public function testDocumentsTransportFailIs503(): void
    {
        $this->http->failWith('GET', '/orders/A1/documents/', 'timeout');

        [$status, $body] = $this->h->request('GET', '/orders/A1/documents', $this->h->authed());

        self::assertSame(503, $status, 'transport bez połączenia = apilo_rest_unavailable');
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
    }

    public function testDocumentsInvalidOrderIdIs422(): void
    {
        [$status, $body] = $this->h->request('GET', '/orders/' . str_repeat('a', 33) . '/documents', $this->h->authed());

        self::assertSame(422, $status);
        self::assertSame('invalid_order_id', $body['error']['code']);
        self::assertCount(0, $this->http->requests);
    }

    /* ----------------------------- proforma ---------------------------- */

    public function testProformaHappyPath(): void
    {
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":77,"type":10,"number":"PF/1/12/2026/B","createdAt":"2026-12-12"}],"totalCount":1}'
        );
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', '/orders/A1/media/77/', 200, self::PROFORMA_PDF);

        [$status, $body] = $this->h->request('GET', '/orders/A1/proforma', $this->h->authed());

        self::assertSame(200, $status);
        self::assertSame('A1', $body['order']);
        self::assertSame(77, $body['document']['id']);
        self::assertSame('application/pdf', $body['mime']);
        self::assertSame(strlen(self::PROFORMA_PDF), $body['size']);
        self::assertSame(base64_encode(self::PROFORMA_PDF), $body['pdfBase64']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testProformaNotFound(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":2,"type":21}],"totalCount":1}'
        );

        [$status, $body] = $this->h->request('GET', '/orders/A1/proforma', $this->h->authed());

        self::assertSame(404, $status);
        self::assertSame('proforma_not_found', $body['error']['code']);
        self::assertStringContainsString('Apilo wystawia ją automatycznie', $body['error']['message']);
    }

    public function testProformaMapUnavailableIs503(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 500, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/proforma', $this->h->authed());

        self::assertSame(503, $status);
        self::assertSame('doc_map_unavailable', $body['error']['code']);
    }

    public function testProformaNotPdfIs502(): void
    {
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":77,"type":10}],"totalCount":1}'
        );
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', '/orders/A1/media/77/', 200, '<html>error page</html>');

        [$status, $body] = $this->h->request('GET', '/orders/A1/proforma', $this->h->authed());

        self::assertSame(502, $status);
        self::assertSame('proforma_pdf_invalid', $body['error']['code']);
    }

    /* -------------------------- media (PDF) ---------------------------- */

    public function testMediaValidationRejectsNonNumericId(): void
    {
        foreach (['abc', '123456789012', '5;drop'] as $bad) {
            [$status, $body] = $this->h->request('GET', '/orders/A1/media/' . $bad, $this->h->authed());
            self::assertSame(422, $status, 'id dokumentu: ' . $bad);
            self::assertSame('invalid_document_id', $body['error']['code']);
        }
        self::assertCount(0, $this->http->requests, 'walidacja przed siecią');
    }

    public function testMediaHappyPath(): void
    {
        $this->http->script('GET', '/orders/A1/media/5/', 200, '%PDF-1.4 doc');

        [$status, $body] = $this->h->request('GET', '/orders/A1/media/5', $this->h->authed());

        self::assertSame(200, $status);
        self::assertSame('A1', $body['order']);
        self::assertSame(5, $body['documentId']);
        self::assertSame('application/pdf', $body['mime']);
        self::assertSame(base64_encode('%PDF-1.4 doc'), $body['pdfBase64']);
    }

    public function testMediaUpstream404(): void
    {
        $this->http->script('GET', '/orders/A1/media/5/', 404, '{}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/media/5', $this->h->authed());

        self::assertSame(404, $status);
        self::assertSame('order_not_found', $body['error']['code']);
        self::assertStringContainsString('Nie udało się pobrać dokumentu 5', $body['error']['message']);
    }

    public function testMediaNotPdfIs502(): void
    {
        $this->http->script('GET', '/orders/A1/media/5/', 200, '{"json":"not a pdf"}');

        [$status, $body] = $this->h->request('GET', '/orders/A1/media/5', $this->h->authed());

        self::assertSame(502, $status);
        self::assertSame('document_pdf_invalid', $body['error']['code']);
    }

    /* ---------------------------- produkt ------------------------------ */

    public function testProductFoundAndQueryUpperCased(): void
    {
        $this->http->script(
            'GET',
            '/warehouse/product/?sku=ABC123',
            200,
            '{"products":[{"sku":"ABC123","name":"Widget","priceWithTax":12.5,"tax":23,"status":1}]}'
        );

        [$status, $body] = $this->h->request('GET', '/products/abc123', $this->h->authed());

        self::assertSame(200, $status);
        self::assertSame(
            ['sku' => 'ABC123', 'name' => 'Widget', 'priceWithTax' => 12.5, 'tax' => 23],
            $body['product'],
            'kontrakt: tylko cztery pola produktu'
        );
        self::assertStringContainsString('sku=ABC123', $this->http->requests[0]['url'], 'filtr API jest case-sensitive');
    }

    public function testProductNotFoundWhenInactiveOrMismatched(): void
    {
        $this->http->script(
            'GET',
            '/warehouse/product/?sku=ABC123',
            200,
            '{"products":[{"sku":"ABC123","name":"Nieaktywny","priceWithTax":1,"tax":23,"status":0}]}'
        );
        [$status, $body] = $this->h->request('GET', '/products/abc123', $this->h->authed());
        self::assertSame(404, $status, 'status 0 = nieaktywny → brak');
        self::assertSame('product_not_found', $body['error']['code']);

        $this->http->script(
            'GET',
            '/warehouse/product/?sku=ABC123',
            200,
            '{"products":[{"sku":"OTHER","name":"Obcy","priceWithTax":1,"tax":23,"status":1}]}'
        );
        [, $body2] = $this->h->request('GET', '/products/abc123', $this->h->authed());
        self::assertSame('product_not_found', $body2['error']['code'], 'duplikat: porównanie SKU po naszej stronie');
    }

    public function testProductUpstream404MeansNotFound(): void
    {
        $this->http->script('GET', '/warehouse/product/?sku=ABC123', 404, '{}');

        [$status, $body] = $this->h->request('GET', '/products/abc123', $this->h->authed());

        self::assertSame(404, $status, 'kontrakt #2: 404 endpointu listy = „brak"');
        self::assertSame('product_not_found', $body['error']['code']);
    }

    public function testProductTransportFailureIs502(): void
    {
        $this->http->failWith('GET', '/warehouse/product/', 'timeout');

        [$status, $body] = $this->h->request('GET', '/products/abc123', $this->h->authed());

        self::assertSame(502, $status, 'problem API ≠ brak produktu i ≠ auth naszego API');
        self::assertSame('product_lookup_failed', $body['error']['code']);
    }

    public function testProductInvalidSkuIs422(): void
    {
        [$status, $body] = $this->h->request('GET', '/products/' . str_repeat('a', 65), $this->h->authed());

        self::assertSame(422, $status);
        self::assertSame('invalid_sku', $body['error']['code']);
        self::assertCount(0, $this->http->requests);
    }
}
