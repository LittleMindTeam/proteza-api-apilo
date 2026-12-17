<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderDocumentOp;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt `POST /orders/{id}/document` (API §3.3 + pipeline wtyczki):
 * guard `features.document` → walidacje (print/type/idExternal) → resolve
 * typu z powtórką Idempotency-Key PRZED słownikiem → dispatch_op →
 * pełny pipeline: predykcja serii, brama płatności fail-closed, pre-check,
 * POST, weryfikacja W1, druk fiskalny ze znacznikiem K2.
 *
 * Scenariusze portowane z `tests/order-document-test.php` wtyczki.
 */
final class OrderDocumentHttpTest extends TestCase
{
    private const DOC_MAP = '[{"id":10,"key":"E_PRO_FORMA","name":"Faktura pro forma"},'
        . '{"id":21,"key":"E_RECEIPT","name":"Paragon"},'
        . '{"id":22,"key":"E_INVOICE","name":"Faktura sprzedaży"}]';

    /** Nurty zgodne z width/licznikiem predykcji SeriesOp (totalCount 0). */
    private const PROBE_PA = '/finance/documents/?type=5&offset=0&limit=1';

    private FakeHttpClient $http;
    private HttpHarness $h;
    private MapCache $docTypes;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->h = HttpHarness::make([
            'settings' => [
                'apilo'     => ['api_endpoint' => 'https://api.apilo.example'],
                'features'  => ['document' => true],
            ],
        ]);

        $rest = new ApiloRest($this->http, $this->h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $this->docTypes = new MapCache(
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
        $this->h->ctx->maps = ['docTypes' => $this->docTypes];
        OrderDocumentOp::register(
            $this->h->runner,
            $rest,
            $this->h->settings,
            $this->h->clock,
            $this->docTypes
        );
    }

    private function rest(): ApiloRest
    {
        return $this->h->ctx->rest;
    }

    /* --------------------------- guard i walidacje ------------------------- */

    public function testFeatureOffIs403BeforeValidation(): void
    {
        $h = HttpHarness::make(['settings' => ['apilo' => ['api_endpoint' => 'https://api.apilo.example']]]);

        [$status, $body] = $h->request('POST', '/orders/A1/document', $h->authed(['json' => ['type' => 21]]));

        self::assertSame(403, $status);
        self::assertSame('feature_off', $body['error']['code']);
        self::assertCount(0, $this->http->requests, 'guard przed walidacją i słownikiem');
        self::assertSame(0, array_sum($h->jobs->stateCounts()));
    }

    public function testScalarValidationsHappenBeforeDictionary(): void
    {
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document',
            $this->h->authed(['json' => ['type' => 21, 'print' => 'yes']])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_print', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document',
            $this->h->authed(['json' => []])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_document_type', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document',
            $this->h->authed(['json' => ['type' => []]])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_document_type', $body['error']['code']);

        self::assertCount(0, $this->http->requests, 'walidacje skalarne PRZED słownikiem');
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testUnknownTypeIs422WithDictFetched(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document',
            $this->h->authed(['json' => ['type' => 'NieTakiTyp']])
        );

        self::assertSame(422, $status);
        self::assertSame('unknown_document_type', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testIdExternalTooLongIs422AfterDictionary(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document',
            $this->h->authed(['json' => ['type' => 21, 'idExternal' => str_repeat('a', 37)]])
        );

        self::assertSame(422, $status);
        self::assertSame('invalid_id_external', $body['error']['code']);
        self::assertSame(1, $this->http->countRequests('GET', '/orders/documents/map/'));
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    /* ------------------------------ tryby ---------------------------------- */

    public function testDryRunSubmitsNothing(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?dry_run=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame(200, $status);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(
            [
                'method' => 'POST',
                'path'   => '/rest/api/orders/A1/documents/',
                'body'   => ['type' => 21],
                'print'  => true, // auto-druk dla paragonu (E_RECEIPT)
            ],
            $body['result']['wouldSubmit']
        );
        self::assertCount(1, $this->http->requests, 'tylko słownik — zero sieci operacyjnej');
    }

    public function testReplayRunsBeforeDictionaryOnResolveFailure(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->script('POST', '/orders/A1/documents/', 201, '{"id":9,"number":"PF/1/12/2026/B"}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":9,"type":10,"number":"PF/1/12/2026/B"}],"totalCount":1}'
        );

        $opts = $this->h->authed(['json' => ['type' => 10], 'headers' => ['Idempotency-Key' => 'doc-k-1']]);
        [$status] = $this->h->request('POST', '/orders/A1/document?wait=1', $opts);
        self::assertSame(200, $status);

        // Powtórka z tym samym kluczem, ale z nieznanym typem: wynik
        // pierwotnego żądania ZAMIAST błędu słownika.
        $opts2 = $this->h->authed(['json' => ['type' => 'NieTakiTyp'], 'headers' => ['Idempotency-Key' => 'doc-k-1']]);
        [$status2, $body2] = $this->h->request('POST', '/orders/A1/document?wait=1', $opts2);

        self::assertSame(200, $status2);
        self::assertSame('done', $body2['state'], 'replay PRZED resolve');
        self::assertTrue($body2['result']['success']);
        self::assertSame(1, $this->http->countRequests('GET', '/orders/documents/map/'));
    }

    /* --------------------------- brama płatności --------------------------- */

    public function testPaymentGateBlocksUnpaidOrder(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":0}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame(200, $status);
        self::assertSame('failed', $body['state']);
        self::assertSame('document_payment_required', $body['result']['code']);
        self::assertStringContainsString('paymentStatus=0', $body['result']['message']);
        self::assertSame(0, $this->http->countRequests('POST', '/orders/A1/documents/'), 'bramka przed POST');
    }

    public function testPaymentGateUnknownOrderIs404(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/NOPE/', 404, '{}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/NOPE/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame('failed', $body['state'], 'order_not_found bez retry');
        self::assertSame('order_not_found', $body['result']['code']);
    }

    public function testNonGatedTypeSkipsPaymentGateAndPrediction(): void
    {
        // Proforma: bez bramy, bez predykcji, bez auto-druku.
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->script('POST', '/orders/A1/documents/', 201, '{"id":9,"number":"PF/1/12/2026/B"}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":9,"type":10,"number":"PF/1/12/2026/B","idExternal":""}],"totalCount":1}'
        );

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 'E_PRO_FORMA']])
        );

        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['issued']);
        self::assertSame('issued', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertArrayNotHasKey('printed', $body['result'], 'auto-druk tylko dla paragonu');
        self::assertCount(4, $this->http->requests, 'tylko słownik + 2×lista + POST (bez bramy i predykcji)');
        self::assertSame(0, $this->http->countRequests('GET', '/finance/documents/'), 'bez predykcji');
    }

    /* --------------------------- ścieżka główna ---------------------------- */

    public function testIssueReceiptWithPrint(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->script('POST', '/orders/A1/documents/', 201, '{"id":55,"number":"PA/001/012/2026/B"}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":55,"type":21,"number":"PA/001/012/2026/B","idExternal":"145701"}],"totalCount":1}'
        );
        $this->http->script('POST', '/finance/documents/145701/documents/', 200, '{"number":"R-0001"}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        $r = $body['result'];
        self::assertTrue($r['success']);
        self::assertTrue($r['issued']);
        self::assertSame('issued_printed', $r['message']);
        self::assertSame('rest', $r['verifiedVia']);
        self::assertTrue($r['printed']);
        self::assertSame('R-0001', $r['receiptNumber']);
        self::assertArrayHasKey('predictedNumber', $r, 'predykcja przed bramką (nieblokująca)');
        self::assertSame(1, $this->http->countRequests('POST', '/orders/A1/documents/'));
        self::assertSame(1, $this->http->countRequests('POST', '/finance/documents/'));
        // Znacznik K2 ustawiony przed wysłaniem druku.
        self::assertNotNull(
            $this->h->settings->get('guard.print.' . md5('A1|145701')),
            'znacznik wysyłki ustawiony ZANIM druk poszedł'
        );
        self::assertSame(
            ['idExternal' => 145701, 'number' => null, 'status' => 1, 'type' => 1],
            $this->http->requests[count($this->http->requests) - 1]['options']['json'],
            'payload druku 1:1 (type=1 = PRINT_TYPE_PRINTED)'
        );
    }

    public function testExistingNumberedDocumentIsIdempotentSkip(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":7,"type":21,"number":"PA/041/012/2026/B"}],"totalCount":1}'
        );

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertTrue($body['result']['documentExists']);
        self::assertSame('document_already_exists', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame(0, $this->http->countRequests('POST', ''), 'żadnego POST — brak dubla i brak re-printu');
    }

    public function testExistingUnnumberedDocumentOnlyPrints(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":7,"type":21,"number":"","idExternal":"777"}],"totalCount":1}'
        );
        $this->http->script('POST', '/finance/documents/777/documents/', 200, '{"number":"R-0002"}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertTrue($body['result']['documentExists']);
        self::assertTrue($body['result']['printed']);
        self::assertSame('R-0002', $body['result']['receiptNumber']);
        self::assertSame(0, $this->http->countRequests('POST', '/orders/A1/documents/'), 'bez drugiego wystawienia');
        self::assertSame(1, $this->http->countRequests('POST', '/finance/documents/'));
    }

    /* ----------------------- decyzja W1 (timeout POST) ---------------------- */

    public function testTimeoutVerifySeesDocument(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->failWith('POST', '/orders/A1/documents/', 'timeout');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":55,"type":21,"number":"PA/001/012/2026/B","idExternal":"145701"}],"totalCount":1}'
        );

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21, 'print' => false]])
        );

        self::assertSame('done', $body['state'], 'dokument powstał mimo timeout — sukces zamiast retry');
        self::assertTrue($body['result']['success']);
        self::assertTrue($body['result']['issued']);
        self::assertSame('issued', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame(1, $this->http->countRequests('POST', '/orders/A1/documents/'), 'bez ponowienia');
    }

    public function testTimeoutWithoutReadStopsRetry(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->failWith('POST', '/orders/A1/documents/', 'timeout');
        $this->http->failWith('GET', '/orders/A1/documents/', 'timeout');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21, 'print' => false]])
        );

        self::assertSame('failed', $body['state'], 'retryable:false = bez ponowienia (drugi POST = dubel)');
        self::assertSame('document_unverified', $body['result']['code']);
        self::assertStringNotContainsString('apilo_rest_', $body['result']['message']);
        self::assertStringNotContainsString('Brak połączenia', $body['result']['message']);
    }

    public function testPostRejectedUpstreamIsPermanent(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->script('POST', '/orders/A1/documents/', 400, '{}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21, 'print' => false]])
        );

        self::assertSame('failed', $body['state']);
        self::assertSame('invalid_document_upstream', $body['result']['code']);
        self::assertStringContainsString('HTTP 400', $body['result']['message']);
    }

    public function testIssuedUnverifiedWhenListDoesNotShowIt(): void
    {
        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');
        $this->http->script('POST', '/orders/A1/documents/', 201, '{"id":55,"number":"PA/001/012/2026/B"}');
        $this->http->script('GET', '/orders/A1/documents/?limit=512', 200, '{"documents":[],"totalCount":0}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21, 'print' => false]])
        );

        self::assertSame('done', $body['state'], 'brak potwierdzenia to nie błąd');
        self::assertTrue($body['result']['success']);
        self::assertTrue($body['result']['issued']);
        self::assertNull($body['result']['verifiedVia']);
        self::assertSame('issued_unverified', $body['result']['message']);
    }

    /* ------------------------- znacznik druku (K2) -------------------------- */

    public function testPrintGuardBlocksSecondPrint(): void
    {
        // Znacznik z poprzedniej wysyłki (w FakeClocku czas nie płynie).
        $this->h->settings->set('guard.print.' . md5('A1|777'), $this->h->clock->now());

        $this->http->script('GET', '/orders/documents/map/', 200, self::DOC_MAP);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');
        $this->http->script(
            'GET',
            '/orders/A1/documents/?limit=512',
            200,
            '{"documents":[{"id":7,"type":21,"number":"","idExternal":"777"}],"totalCount":1}'
        );

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/document?wait=1',
            $this->h->authed(['json' => ['type' => 21]])
        );

        self::assertSame('failed', $body['state'], 'retryable:false — celowe ponowienie tylko ręczne');
        self::assertSame('document_print_unverified', $body['result']['code']);
        self::assertStringContainsString('był już wysłany', $body['result']['message']);
        self::assertSame(0, $this->http->countRequests('POST', ''), 'żaden POST — druk już poszedł');
    }

    /* ------------------------------ lock (K2) ------------------------------ */

    public function testBusyLockReturnsDocumentInProgress(): void
    {
        $base = $this->h->settings;
        $busy = new class($base) implements LockableSettingsInterface {
            public function __construct(private readonly ArraySettings $inner)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->inner->get($key, $default);
            }

            public function set(string $key, mixed $value): void
            {
                $this->inner->set($key, $value);
            }

            public function has(string $key): bool
            {
                return $this->inner->has($key);
            }

            public function delete(string $key): void
            {
                $this->inner->delete($key);
            }

            public function locked(string $lockKey, callable $fn, int $timeoutSeconds = 5): mixed
            {
                throw new \RuntimeException('lock busy');
            }
        };

        $op = new OrderDocumentOp($this->rest(), $busy, $this->h->clock, $this->docTypes);
        $this->http->script('GET', self::PROBE_PA, 200, '{"totalCount":0}');
        $this->http->script('GET', '/orders/A1/', 200, '{"paymentStatus":2}');

        $out = $op->issue('A1', 21, '', false, false, 'E_RECEIPT');

        self::assertFalse($out['success']);
        self::assertSame('document_in_progress', $out['code']);
        self::assertTrue($out['retryable']);
        self::assertSame(0, $this->http->countRequests('POST', ''), 'lock przed pre-checkiem i POST');
    }
}
