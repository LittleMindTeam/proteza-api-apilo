<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderNoteOp;
use ProtezaApi\Apilo\OrderTagOp;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt tras notatek i tagów (API §3.3): walidacja przed kolejką,
 * resolve tagów w słowniku (replay przed resolve), dispatch_op
 * (async / ?wait=1 / ?dry_run=1), idempotentny 304/404 i mapowanie
 * błędów upstreama na envelop.
 */
final class OrderNotesTagsHttpTest extends TestCase
{
    private const TAG_MAP = '[{"id":3,"key":"CARRIER_DPD","name":"Kurier DPD"},'
        . '{"id":7,"key":"CARRIER_INPOST","name":"Kurier InPost"}]';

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
        $tagMap = new MapCache(
            $rest,
            $this->h->settings,
            $this->h->clock,
            '/rest/api/orders/tag/map/',
            'cache.maps.tags',
            'tag',
            'Apilo zwróciło pustą mapę tagów.',
        );

        $this->h->ctx->rest = $rest;
        $this->h->ctx->maps = ['tags' => $tagMap];
        OrderNoteOp::register($this->h->runner, $rest);
        OrderTagOp::register($this->h->runner, $rest);
    }

    /* ------------------------------ notatki ------------------------------ */

    public function testNoteValidationHappensBeforeQueue(): void
    {
        [$status, $body] = $this->h->request('POST', '/orders/A1/notes', $this->h->authed(['json' => []]));
        self::assertSame(422, $status);
        self::assertSame('invalid_comment', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes',
            $this->h->authed(['json' => ['comment' => 'ok', 'type' => 9]])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_note_type', $body['error']['code']);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/../notes',
            $this->h->authed(['json' => ['comment' => 'ok']])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_order_id', $body['error']['code']);

        self::assertCount(0, $this->http->requests, 'walidacja przed zapytaniem do upstreama');
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'zero jobów przy odrzuceniu');
    }

    public function testNoteWaitInlineVerified(): void
    {
        $this->http->script('POST', '/orders/A1/note/', 201, '{}');
        $this->http->script('GET', '/orders/A1/note/', 200, '{"list":[{"comment":"Testowa notatka"}]}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?wait=1',
            $this->h->authed(['json' => ['comment' => 'Testowa notatka']])
        );

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame('added', $body['result']['message']);
        self::assertSame(
            ['type' => 2, 'comment' => 'Testowa notatka'],
            $this->http->requests[0]['options']['json'],
            'domyślny typ 2 = notatka wewnętrzna'
        );
    }

    public function testNoteUnverifiedWhenListDoesNotShowIt(): void
    {
        $this->http->script('POST', '/orders/A1/note/', 201, '{}');
        $this->http->script('GET', '/orders/A1/note/', 200, '{"list":[]}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?wait=1',
            $this->h->authed(['json' => ['comment' => 'Niewidoczna']])
        );

        self::assertTrue($body['result']['success'], 'brak potwierdzenia to nie błąd');
        self::assertNull($body['result']['verifiedVia']);
        self::assertSame('added_unverified', $body['result']['message']);
    }

    public function testNoteDryRunWritesNothing(): void
    {
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?dry_run=1',
            $this->h->authed(['json' => ['comment' => 'Podgląd', 'type' => 1]])
        );

        self::assertSame(200, $status);
        self::assertTrue($body['result']['success']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(
            ['type' => 1, 'comment' => 'Podgląd'],
            $body['result']['wouldSubmit']['body']
        );
        self::assertCount(0, $this->http->requests, 'podgląd = zero zapytań');
    }

    public function testNoteUpstream404FailsJob(): void
    {
        $this->http->script('POST', '/orders/A1/note/', 404, '{}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?wait=1',
            $this->h->authed(['json' => ['comment' => 'X']])
        );

        self::assertSame('failed', $body['state']);
        self::assertSame('order_not_found', $body['result']['code']);
    }

    public function testNoteTimeoutSeesNoteAlreadyWritten(): void
    {
        // POST ginie w transporcie, ale GET pokazuje, że notatka doszła —
        // decyzja W1: sukces zamiast ryzykownego ponowienia.
        $this->http->failWith('POST', '/orders/A1/note/', 'timeout');
        $this->http->script('GET', '/orders/A1/note/', 200, '{"list":[{"comment":"OO"}]}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?wait=1',
            $this->h->authed(['json' => ['comment' => 'OO']])
        );

        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['success']);
        self::assertSame('rest', $body['result']['verifiedVia']);
    }

    public function testNoteTimeoutWithoutReadStopsRetry(): void
    {
        // POST i GET nie odpowiadają → note_unverified bez ponowienia,
        // żeby nie zdublować wpisu.
        $this->http->failWith('POST', '/orders/A1/note/', 'timeout');
        $this->http->failWith('GET', '/orders/A1/note/', 'timeout');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/notes?wait=1',
            $this->h->authed(['json' => ['comment' => 'OO']])
        );

        self::assertSame('failed', $body['state'], 'retryable:false = state failed, bez kolejki ponowień');
        self::assertSame('note_unverified', $body['result']['code']);
        self::assertStringNotContainsString('apilo_rest_', $body['result']['message'], 'komunikat bez igieł transportu — JobRunner nie wymusi retry');
    }

    /* -------------------------------- tagi -------------------------------- */

    public function testTagAttachVerified(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);
        $this->http->script('POST', '/orders/A1/tag/', 201, '{}');
        $this->http->script('GET', '/orders/A1/tag/', 200, '{"list":[{"id":3}]}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags?wait=1',
            $this->h->authed(['json' => ['tag' => 'CARRIER_DPD']])
        );

        self::assertSame(200, $status);
        self::assertTrue($body['result']['success']);
        self::assertSame('attach', $body['result']['action']);
        self::assertSame(3, $body['result']['tag']);
        self::assertSame('attached', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
    }

    public function testTagAttach304IsIdempotentSuccess(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);
        $this->http->script('POST', '/orders/A1/tag/', 304, '{}');
        $this->http->script('GET', '/orders/A1/tag/', 200, '{"list":[{"id":3}]}');

        [, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags?wait=1',
            $this->h->authed(['json' => ['tag' => 3]])
        );

        self::assertSame('done', $body['state'], '304 = już przypięty, to nie jest błąd');
        self::assertTrue($body['result']['success']);
        self::assertFalse($body['result']['changed']);
        self::assertSame('already_attached', $body['result']['message']);
    }

    public function testTagDetach404IsAlreadyAbsent(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);
        $this->http->script('DELETE', '/orders/A1/tag/3/', 404, '{}');
        $this->http->script('GET', '/orders/A1/tag/', 200, '{"list":[]}');

        [$status, $body] = $this->h->request(
            'DELETE',
            '/orders/A1/tags/3?wait=1',
            $this->h->authed()
        );

        self::assertSame(200, $status);
        self::assertTrue($body['result']['success']);
        self::assertFalse($body['result']['changed']);
        self::assertSame('already_absent', $body['result']['message']);
        self::assertSame('detach', $body['result']['action']);
    }

    public function testTagUnknownIs422WithoutJob(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags',
            $this->h->authed(['json' => ['tag' => 'NieTakiTag']])
        );

        self::assertSame(422, $status);
        self::assertSame('unknown_tag', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'odrzucony resolve = zero jobów');
    }

    public function testTagAmbiguousCarriesCandidates(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags',
            $this->h->authed(['json' => ['tag' => 'kur']])
        );

        self::assertSame(422, $status);
        self::assertSame('ambiguous_tag', $body['error']['code']);
        self::assertCount(2, $body['error']['candidates']);
    }

    public function testTagMapFailureIs502WithoutJob(): void
    {
        $this->http->always('GET', '/orders/tag/map/', 500, '{}');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags',
            $this->h->authed(['json' => ['tag' => 'CARRIER_DPD']])
        );

        self::assertSame(502, $status);
        self::assertSame('tag_map_failed', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testTagDryRunWritesNothing(): void
    {
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);

        [$status, $body] = $this->h->request(
            'POST',
            '/orders/A1/tags?dry_run=1',
            $this->h->authed(['json' => ['tag' => 3]])
        );

        self::assertSame(200, $status);
        self::assertTrue($body['result']['success']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(
            ['method' => 'POST', 'path' => '/rest/api/orders/A1/tag/', 'body' => ['tag' => 3]],
            $body['result']['wouldSubmit']
        );
        self::assertSame(1, count($this->http->requests), 'tylko słownik, zero zapisu');
    }

    public function testTagReplayBeatsFailingResolve(): void
    {
        // 1. udany dispatch z kluczem.
        $this->http->script('GET', '/orders/tag/map/', 200, self::TAG_MAP);
        $this->http->script('POST', '/orders/A1/tag/', 201, '{}');
        $this->http->script('GET', '/orders/A1/tag/', 200, '{"list":[{"id":3}]}');
        $opts = $this->h->authed([
            'json'    => ['tag' => 3],
            'headers' => ['Idempotency-Key' => 'klient-tag-1'],
        ]);
        [, $first] = $this->h->request('POST', '/orders/A1/tags', $opts);
        self::assertNotEmpty($first['jobId']);

        // 2. słownik pada — resolve odrzuciłby powtórkę, ale klucza nie.
        $this->h->ctx->maps['tags']->flush();
        $this->http->always('GET', '/orders/tag/map/', 500, '{}');

        [$status, $second] = $this->h->request('POST', '/orders/A1/tags', $opts);

        self::assertSame(202, $status, 'powtórka Idempotency-Key wygrywa z padającym słownikiem');
        self::assertSame($first['jobId'], $second['jobId']);
        self::assertTrue($second['dedup']);
    }
}
