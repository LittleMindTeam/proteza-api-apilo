<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\OrderCreateOp;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt `POST /orders` (utworzenie zamówienia, T1.2).
 *
 * Scenariusze portowane z `tests/order-create-test.php` wtyczki:
 *  - walidacja draftu PRZED koleijką (422 `invalid_order`, zero jobów),
 *  - `parseOrder` / `normalizeTax` / `buildPayload` (sumy, defaulty,
 *    adresy, paid, notatki),
 *  - tryby: dry_run (ZERO transportu), wait=1 (POST + GET weryfikacji),
 *    async 202,
 *  - ścieżki błędów: 422 rejected, 500 retryable, brak połączenia,
 *    401, brak id w odpowiedzi, weryfikacja nieudana (sukces + null),
 *  - Idempotency-Key: dedup per (operacja, ref = idExternal).
 *
 * Ustawienia integracji: `orders.create.*` w SettingsInterface.
 */
final class OrderCreateHttpTest extends TestCase
{
    private FakeHttpClient $http;
    private HttpHarness $h;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->h = HttpHarness::make(['settings' => self::settings()]);

        $rest = new ApiloRest($this->http, $this->h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $this->h->ctx->rest = $rest;
        OrderCreateOp::register($this->h->runner, $rest, $this->h->settings);
    }

    /** @return array<string,mixed> */
    private static function settings(): array
    {
        return [
            'apilo'  => ['api_endpoint' => 'https://api.apilo.example'],
            'orders' => ['create' => [
                'platform_id'    => 5,
                'carrier_account' => 7,
                'status'         => 134,
                'currency'       => 'PLN',
                'payment_cash'   => 3,
                'payment_card'   => 4,
            ]],
        ];
    }

    /** Typowy payload czatu: 2× głośnik 100 zł, odbiorca Jan Kowalski. */
    private static function validBody(): array
    {
        return [
            'items' => [
                ['name' => 'Głośnik X', 'sku' => 'SPK-1', 'price' => 100, 'qty' => 2, 'tax' => '23'],
            ],
            'customer' => ['name' => 'Jan Kowalski', 'city' => 'Warszawa'],
        ];
    }

    private function rest(): ApiloRest
    {
        return $this->h->ctx->rest;
    }

    private function op(?ApiloRest $rest = null): OrderCreateOp
    {
        return new OrderCreateOp($rest ?? $this->rest(), $this->h->settings);
    }

    /** @return array<string,mixed> draft z poprawnego body (z override'ami). */
    private static function draft(array $overrides = []): array
    {
        $parsed = OrderCreateOp::parseOrder(array_merge(self::validBody(), $overrides));
        self::assertTrue($parsed['success'] ?? false, 'draft powinien się sparsować');
        return $parsed['draft'];
    }

    /** Skrypt POST-a utworzenia + GET-a weryfikacji (FIFO). */
    private function scriptCreate(string $orderId): void
    {
        $this->http->script('POST', '/rest/api/orders/', 201, json_encode(['id' => $orderId]));
        $this->http->script('GET', '/rest/api/orders/' . $orderId . '/', 200, json_encode(['id' => $orderId, 'status' => 134]));
    }

    /* ======================= A. walidacja przed kolejką ==================== */

    public function testInvalidBodiesAre422BeforeQueue(): void
    {
        $bad = [
            'brak body'              => [[], 'Oczekiwano obiektu'],
            'brak items'             => [['customer' => ['name' => 'X']], 'items'],
            'puste items'            => [['items' => [], 'customer' => ['name' => 'X']], 'items'],
            'pozycja bez name/sku'   => [['items' => [['price' => 1]], 'customer' => ['name' => 'X']], 'name'],
            'cena ujemna'            => [['items' => [['name' => 'A', 'price' => -5]], 'customer' => ['name' => 'X']], 'price'],
            'cena nie-liczba'        => [['items' => [['name' => 'A', 'price' => 'abc']], 'customer' => ['name' => 'X']], 'price'],
            'qty 0'                  => [['items' => [['name' => 'A', 'price' => 1, 'qty' => 0]], 'customer' => ['name' => 'X']], 'qty'],
            'stawka spoza enumu'     => [['items' => [['name' => 'A', 'price' => 1, 'tax' => '99.00']], 'customer' => ['name' => 'X']], 'tax'],
            'brak customer'          => [['items' => [['name' => 'A', 'price' => 1]]], 'customer'],
            'customer bez name'      => [['items' => [['name' => 'A', 'price' => 1]], 'customer' => ['city' => 'X']], 'name'],
            'obcy klucz adresu'      => [['items' => [['name' => 'A', 'price' => 1]], 'customer' => ['name' => 'X', 'hack' => 'y']], 'klucze'],
            'payment spoza cash/card' => [array_merge(self::validBody(), ['payment' => 'transfer']), 'payment'],
            'paymentStatus 7'        => [array_merge(self::validBody(), ['paymentStatus' => 7]), 'paymentStatus'],
            'currency nie-ISO'       => [array_merge(self::validBody(), ['currency' => 'PLN!']), 'currency'],
            'orderedAt nie-data'     => [array_merge(self::validBody(), ['orderedAt' => 'wczoraj']), 'orderedAt'],
            'idExternal za długie'    => [array_merge(self::validBody(), ['idExternal' => str_repeat('x', 65)]), 'idExternal'],
        ];

        foreach ($bad as $label => [$body, $needle]) {
            [$status, $resp] = $this->h->request('POST', '/orders', $this->h->authed(['json' => $body]));
            self::assertSame(422, $status, $label);
            self::assertSame('invalid_order', $resp['error']['code'] ?? '', $label);
            self::assertStringContainsString($needle, (string) ($resp['error']['message'] ?? ''), $label);
        }

        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'walidacja przed koleijką');
        self::assertCount(0, $this->http->requests, 'walidacja przed siecią');
    }

    /* ======================= B/C. parse + normalizeTax ===================== */

    public function testParseNormalizesDraft(): void
    {
        $parsed = OrderCreateOp::parseOrder(self::validBody());
        self::assertTrue($parsed['success']);
        self::assertSame(100.0, $parsed['draft']['items'][0]['price']);
        self::assertSame(2, $parsed['draft']['items'][0]['qty']);
        self::assertSame('23.00', $parsed['draft']['items'][0]['tax'], '"23" → "23.00"');
        self::assertNull($parsed['draft']['delivery'], 'domyślnie adres dostawy = nabywca');
        self::assertSame(0, $parsed['draft']['paymentStatus']);

        $ean = OrderCreateOp::parseOrder([
            'items' => [['name' => 'A', 'price' => 1, 'ean' => '4006-3813-393']],
            'customer' => ['name' => 'X'],
        ]);
        self::assertSame('40063813393', $ean['draft']['items'][0]['ean'], 'ean oczyszczony do cyfr');

        $full = OrderCreateOp::parseOrder(array_merge(self::validBody(), [
            'payment' => 'card',
            'isInvoice' => true,
            'note' => "Czat: <b>prośba</b> o szybką wysyłkę",
            'idExternal' => 'CHAT-7788',
            'orderedAt' => '2026-12-11T10:00:00+01:00',
            'delivery' => ['name' => 'Firma SA', 'streetName' => 'Puławska 1', 'zipCode' => '02-595', 'city' => 'Warszawa'],
        ]));
        self::assertTrue($full['success']);
        self::assertSame('CHAT-7788', $full['draft']['idExternal']);
        self::assertSame('Czat: prośba o szybką wysyłkę', $full['draft']['note'], 'tagi wypadały z notatki');
        self::assertSame(gmdate('c', strtotime('2026-12-11T10:00:00+01:00')), $full['draft']['orderedAt']);
        self::assertNotNull($full['draft']['delivery']);
    }

    public function testNormalizeTax(): void
    {
        self::assertSame('23.00', OrderCreateOp::normalizeTax('23'));
        self::assertSame('8.00', OrderCreateOp::normalizeTax('8,00'));
        self::assertSame('0.00', OrderCreateOp::normalizeTax(0));
        self::assertSame('-1.00', OrderCreateOp::normalizeTax('-1'));
        self::assertSame('', OrderCreateOp::normalizeTax(''));
        self::assertNull(OrderCreateOp::normalizeTax('23.5'), 'poza enumem');
        self::assertNull(OrderCreateOp::normalizeTax('abc'));
    }

    /* ======================= D/E. build_payload =========================== */

    public function testBuildPayloadDefaultsAndSums(): void
    {
        $payload = $this->op()->buildPayload(self::draft());
        self::assertIsArray($payload);
        self::assertSame(5, $payload['platformId'], 'platformId z orders.create.platform_id');
        self::assertSame(7, $payload['carrierAccount']);
        self::assertSame(134, $payload['status']);
        self::assertSame('PLN', $payload['originalCurrency']);
        self::assertSame(3, $payload['paymentType'], 'payment = cash → ustawienie payment_cash');
        self::assertSame('200', $payload['originalAmountTotalWithTax'], 'brutto 2×100');
        self::assertSame('162.6', $payload['originalAmountTotalWithoutTax'], 'netto 2×81.30');
        self::assertSame('0', $payload['originalAmountTotalPaid'], 'paid = 0 przy paymentStatus 0');
        self::assertFalse($payload['isInvoice']);
        self::assertCount(1, $payload['orderItems']);

        $item = $payload['orderItems'][0];
        self::assertSame('23.00', $item['tax']);
        self::assertSame('100', $item['originalPriceWithTax']);
        self::assertSame('81.3', $item['originalPriceWithoutTax']);
        self::assertSame(2, $item['quantity']);
        self::assertSame(1, $item['type'], 'produkt');
        self::assertSame('szt.', $item['unit']);
        self::assertSame('SPK-1', $item['sku']);

        self::assertSame('Jan Kowalski', $payload['addressCustomer']['name']);
        self::assertSame('PL', $payload['addressCustomer']['country'], 'domyślny kraj');
        self::assertSame($payload['addressCustomer'], $payload['addressDelivery'], 'brak osobnego → wysyłka do nabywcy');
        self::assertStringContainsString('T', $payload['orderedAt'], 'orderedAt w ISO 8601');
        self::assertArrayNotHasKey('orderNotes', $payload, 'bez notatki nie ma pola');
        self::assertArrayNotHasKey('idExternal', $payload, 'bez idExternal nie ma pola');
    }

    public function testBuildPayloadVariants(): void
    {
        $full = $this->op()->buildPayload(self::draft([
            'payment' => 'card',
            'isInvoice' => true,
            'note' => 'Czat: prośba o szybką wysyłkę',
            'idExternal' => 'CHAT-7788',
            'orderedAt' => '2026-12-11T10:00:00+01:00',
            'delivery' => ['name' => 'Firma SA', 'city' => 'Warszawa'],
        ]));
        self::assertSame(4, $full['paymentType'], 'payment = card → payment_card');
        self::assertTrue($full['isInvoice']);
        self::assertSame('CHAT-7788', $full['idExternal']);
        self::assertSame('Czat: prośba o szybką wysyłkę', $full['orderNotes'][0]['comment']);
        self::assertSame(2, $full['orderNotes'][0]['type'], 'type 2 = komentarz');
        self::assertSame('Firma SA', $full['addressDelivery']['name'], 'delivery osobne od nabywcy');
        self::assertSame('PL', $full['addressDelivery']['country']);
        self::assertSame(gmdate('c', strtotime('2026-12-11T10:00:00+01:00')), $full['orderedAt'], 'z żądania (UTC)');

        // paymentStatus 2 = opłacone → paid = brutto; jawny paymentType wygrywa.
        $paid = $this->op()->buildPayload(self::draft(['paymentStatus' => 2, 'paymentType' => 99]));
        self::assertSame('200', $paid['originalAmountTotalPaid']);
        self::assertSame(99, $paid['paymentType'], 'jawny paymentType nadpisuje cash');

        // 0%: netto = brutto.
        $zero = OrderCreateOp::parseOrder([
            'items' => [['name' => 'Usługa', 'price' => 50, 'tax' => '0.00']],
            'customer' => ['name' => 'X'],
        ]);
        $zeroPayload = $this->op()->buildPayload($zero['draft']);
        self::assertSame('50', $zeroPayload['originalAmountTotalWithoutTax']);
        self::assertSame('50', $zeroPayload['orderItems'][0]['originalPriceWithoutTax']);

        // Adres na fakturę przez alias invoiceAddress (faza D).
        $inv = $this->op()->buildPayload(self::draft([
            'invoiceAddress' => ['companyName' => 'Firma Sp. z o.o.', 'city' => 'Kraków'],
        ]));
        self::assertSame('Firma Sp. z o.o.', $inv['addressInvoice']['companyName']);
        self::assertSame('PL', $inv['addressInvoice']['country']);
    }

    /* ======================= ustawienia =================================== */

    public function testSettingsMissingStopsBeforeNetwork(): void
    {
        $bare = new OrderCreateOp($this->rest(), new ArraySettings());
        $out = $bare->run(self::draft());

        self::assertFalse($out['success']);
        self::assertSame('settings_missing', $out['code']);
        self::assertCount(0, $this->http->requests);

        // Przez trasę: failed bez żadnego strzału do Apilo.
        $h = HttpHarness::make(['settings' => ['apilo' => ['api_endpoint' => 'https://api.apilo.example']]]);
        $rest = new ApiloRest($this->http, $h->settings);
        $rest->tokenProvider = static fn (): string => 'tok';
        $h->ctx->rest = $rest;
        OrderCreateOp::register($h->runner, $rest, $h->settings);

        [$status, $body] = $h->request('POST', '/orders?wait=1', $h->authed(['json' => self::validBody()]));
        self::assertSame(200, $status);
        self::assertSame('failed', $body['state']);
        self::assertSame('settings_missing', $body['result']['code']);
        self::assertCount(0, $this->http->requests, 'zero sieci bez ustawień');
    }

    /* ======================= tryby ======================================== */

    public function testDryRunSubmitsNothing(): void
    {
        [$status, $body] = $this->h->request(
            'POST',
            '/orders?dry_run=1',
            $this->h->authed(['json' => self::validBody()])
        );

        self::assertSame(200, $status);
        self::assertSame('create', $body['operation']);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['dryRun']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertCount(1, $body['result']['wouldSubmit']['orderItems']);
        self::assertCount(0, $this->http->requests, 'dry_run: ZERO transportu');
    }

    public function testWaitRealCreateVerified(): void
    {
        $this->scriptCreate('AI240999003');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders?wait=1',
            $this->h->authed(['json' => array_merge(self::validBody(), ['idExternal' => 'CHAT-1'])])
        );

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertSame('CHAT-1', $body['orderId'], 'ref joba = idExternal');
        self::assertSame('AI240999003', $body['result']['orderId']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame('created_verified', $body['result']['message']);
        self::assertCount(2, $this->http->requests, 'POST + GET weryfikacji');
        self::assertSame(1, $this->http->countRequests('POST', '/rest/api/orders/'));
        self::assertSame(1, $this->http->countRequests('GET', '/rest/api/orders/AI240999003/'));
    }

    public function testAsyncReturns202(): void
    {
        $this->scriptCreate('AI240999004');

        [$status, $body] = $this->h->request(
            'POST',
            '/orders',
            $this->h->authed(['json' => self::validBody()])
        );

        self::assertSame(202, $status);
        self::assertNotEmpty($body['jobId']);
        self::assertSame('create', $body['operation']);
        // Bez spawnera w harnessze async dogrywa się inline (jak w produkcyjnym
        // fallbacku) — po odpowiedzi job jest już wykonany.
        self::assertSame('done', $body['state']);
        self::assertSame('AI240999004', $body['result']['orderId']);
    }

    /* ======================= ścieżki błędów =============================== */

    public function testUpstream422IsPermanent(): void
    {
        $this->http->script('POST', '/rest/api/orders/', 422, json_encode([
            'message' => 'Validation failed',
            'errors'  => ['platformId' => 'platforma nie istnieje'],
        ]));

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertFalse($out['success']);
        self::assertSame('order_create_rejected', $out['code']);
        self::assertArrayNotHasKey('retryable', $out, 'odpowiedź 422 nie jest ponawiana');
        self::assertStringContainsString('Apilo odrzuciło payload', $out['message']);
        self::assertStringNotContainsString('platformId', $out['message'], 'surowiec upstreama tylko do logu (S2)');
    }

    public function testUpstream500IsRetryable(): void
    {
        $this->http->script('POST', '/rest/api/orders/', 500, '{}');

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertFalse($out['success']);
        self::assertSame('order_create_failed', $out['code']);
        self::assertTrue($out['retryable']);
        self::assertSame('Błąd Apilo (HTTP 500).', $out['message']);
    }

    public function testUpstream401IsUnauthorized(): void
    {
        $this->http->script('POST', '/rest/api/orders/', 401, '{}');

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertSame('order_create_unauthorized', $out['code']);
        self::assertArrayNotHasKey('retryable', $out);
        self::assertStringContainsString('HTTP 401', $out['message']);
    }

    public function testRestUnavailableGateIsRetryable(): void
    {
        // Brak endpointu w konfiguracji → ApiloRest zwraca kod 0
        // `apilo_rest_unavailable` ZANIM ktokolwiek dotknie sieci.
        $noEndpoint = new ApiloRest($this->http, new ArraySettings());

        $out = $this->op($noEndpoint)->handle(['payload' => ['order' => self::draft()]]);

        self::assertFalse($out['success']);
        self::assertSame('apilo_rest_unavailable', $out['code'], 'kod = msg, jak we wtyczce');
        self::assertTrue($out['retryable']);
        self::assertCount(0, $this->http->requests);
    }

    public function testTransportFailureIsRetryable(): void
    {
        $this->http->failWith('POST', '/rest/api/orders/', 'timeout');

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertFalse($out['success']);
        self::assertSame('order_create_failed', $out['code']);
        self::assertTrue($out['retryable'], 'błąd transportu: kod 0 → retryable');
        self::assertStringContainsString('Brak połączenia z Apilo', $out['message']);
    }

    public function testCreateWithoutIdIsNotInvented(): void
    {
        $this->http->script('POST', '/rest/api/orders/', 201, '{}');

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertFalse($out['success']);
        self::assertSame('create_no_id', $out['code']);
        self::assertArrayNotHasKey('retryable', $out, 'ponowienie zdublowałoby zamówienie');
        self::assertSame(0, $this->http->countRequests('GET', '/rest/api/orders/'), 'bez id nie ma weryfikacji');
    }

    public function testVerificationFailureKeepsSuccess(): void
    {
        $this->http->script('POST', '/rest/api/orders/', 201, '{"id":"AI240999002"}');
        $this->http->script('GET', '/rest/api/orders/AI240999002/', 404, '{}');

        $out = $this->op()->handle(['payload' => ['order' => self::draft()]]);

        self::assertTrue($out['success'], 'sukces POST-a zostaje');
        self::assertSame('AI240999002', $out['orderId']);
        self::assertNull($out['verifiedVia']);
        self::assertSame('created_unverified', $out['message']);
    }

    /* ======================= idempotencja ================================= */

    public function testIdempotencyKeyDedupsSameRequest(): void
    {
        $this->scriptCreate('AI240999003');
        $json = array_merge(self::validBody(), ['idExternal' => 'CHAT-1']);
        $opts = $this->h->authed(['json' => $json, 'headers' => ['Idempotency-Key' => 'IDEM-T12-A']]);

        [$status, $first] = $this->h->request('POST', '/orders?wait=1', $opts);
        self::assertSame(200, $status);
        self::assertSame('done', $first['state']);
        $calls = count($this->http->requests);

        // Powtórka tego samego żądania: ten sam job, zero nowego transportu.
        [$status2, $second] = $this->h->request('POST', '/orders?wait=1', $opts);
        self::assertSame(200, $status2);
        self::assertSame($first['jobId'], $second['jobId'], 'powtórka nie tworzy drugiego joba');
        self::assertSame('AI240999003', $second['result']['orderId'], 'wynik oryginału nietknięty');
        self::assertCount($calls, $this->http->requests, 'ZERO nowych wywołań');
    }

    public function testIdempotencyScopeDiffersPerIdExternal(): void
    {
        $this->scriptCreate('AI240999003');
        $this->scriptCreate('AI240999006');

        $key = ['Idempotency-Key' => 'IDEM-T12-A'];
        [$s1, $first] = $this->h->request(
            'POST',
            '/orders?wait=1',
            $this->h->authed(['json' => array_merge(self::validBody(), ['idExternal' => 'CHAT-1']), 'headers' => $key])
        );
        [$s2, $second] = $this->h->request(
            'POST',
            '/orders?wait=1',
            $this->h->authed(['json' => array_merge(self::validBody(), ['idExternal' => 'INNY']), 'headers' => $key])
        );

        self::assertSame(200, $s1);
        self::assertSame(200, $s2);
        self::assertNotSame($first['jobId'], $second['jobId'], 'inny ref (idExternal) = inny scope klucza');
        self::assertSame('done', $second['state'], 'drugie żądanie WYKONANE, nie zgaszone');
        self::assertSame('AI240999006', $second['result']['orderId']);
        self::assertSame(4, count($this->http->requests), 'po 2 ścieżki na żądanie');
    }

    public function testDryRunDoesNotConsumeIdempotencyKey(): void
    {
        $this->scriptCreate('AI240999005');
        $key = ['Idempotency-Key' => 'IDEM-T12-DRY'];

        [$s1, $dry] = $this->h->request(
            'POST',
            '/orders?dry_run=1',
            $this->h->authed(['json' => self::validBody(), 'headers' => $key])
        );
        [$s2, $real] = $this->h->request(
            'POST',
            '/orders?wait=1',
            $this->h->authed(['json' => self::validBody(), 'headers' => $key])
        );

        self::assertSame(200, $s1);
        self::assertSame(200, $s2);
        self::assertTrue($dry['result']['dryRun'], 'pierwszy to podgląd');
        self::assertNotSame($dry['jobId'], $real['jobId'], 'dry nie zjada realizacji');
        self::assertSame('done', $real['state']);
        self::assertSame('AI240999005', $real['result']['orderId']);
        self::assertSame(2, count($this->http->requests), 'tylko realizacja poszła transportem');
    }
}
