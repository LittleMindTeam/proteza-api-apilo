<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\OrderUiOp;
use ProtezaApi\Apilo\OrderUiRules;
use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Apilo\FakePanelTransport;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt panel-flowu zamówień: `prices`, `items`, `items:remove`,
 * `invoice-address` — scenariusze portowane z `tests/order-ops-test.php`.
 *
 * Zakres:
 *  - walidatory payloadu (OrderUiRules::parse*) — 422 PRZED koleijką;
 *  - ceny: dry-run 2632→2799,50 (brutto + netto z VAT), already_in_sync,
 *    missing_position, prefetch_failed, qtyModified, no_position_match,
 *    pełny zapis + weryfikacja REST, verify_unconfirmed;
 *  - dodawanie: dry-run (wiersz index=3, netto 812,20), already_present,
 *    product_not_found, tax_option_missing, pełny zapis;
 *  - usuwanie: dry-run, service/ambiguous/paid/last-item/absent — bramki
 *    zero-żądaniowe, no_position_match, pełny zapis bez pól wiersza 0;
 *  - faktur: dry-run diff (4 pola + isInvoice), already_set_in_form,
 *    zapis z redirectem do detail (ui_form), save_not_confirmed;
 *  - trasy REST: 422 przed kolejką, invalid_order_id, strażnik budżetu
 *    (inline_budget_exceeded + retryable), ?dry_run=1 / ?wait=1 / async 202,
 *    Idempotency-Key (dedup), 401 bez Bearer;
 *  - ścieżki błędów: ściana 2FA (`2fa_required`), `parse_form_failed`
 *    (brak CSRF), `save_http_500`, `verify_unavailable` (weryfikacja REST
 *    pada po udanym zapisie), `remove_unconfirmed` (wiersz wciąż obecny)
 *    oraz prefetch 2xx z nie-JSON-em → `prefetch_failed`.
 *
 * Świadome nierówności kontraktu (1:1 z wtyczką): guard `not_configured`
 * w prices/remove/invoice daje TYLKO message, w items także code.
 *
 * Zero sieci: panel przez FakePanelTransport, REST przez FakeHttpClient.
 */
final class OrderUiHttpTest extends TestCase
{
    private const ORDER = '999999123';

    private FakeHttpClient $http;
    private FakePanelTransport $panel;
    private HttpHarness $h;
    private ApiloRest $rest;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->panel = new FakePanelTransport();
        $this->h = HttpHarness::make(['settings' => [
            'apilo' => [
                'api_endpoint' => 'https://api.apilo.example',
                'panel_base'   => 'https://panel.example.pl',
                'ui_login'     => 'agent@example.test',
                'ui_password'  => 'sekret',
            ],
        ]]);

        $this->rest = new ApiloRest($this->http, $this->h->settings);
        $this->rest->tokenProvider = static fn (): string => 'tok';
        $this->h->ctx->rest = $this->rest;

        OrderUiOp::register($this->h->runner, $this->client(), $this->rest);
    }

    /* ======================= infrastruktura ============================== */

    private function client(?array $settings = null): ApiloClient
    {
        $settings = null === $settings ? $this->h->settings : new ArraySettings($settings);
        return new ApiloClient($settings, $this->panel, $this->h->store, $this->h->gate, $this->h->clock);
    }

    private function op(?ApiloClient $client = null): OrderUiOp
    {
        return new OrderUiOp($client ?? $this->client(), $this->rest);
    }

    private static function fixture(string $name): string
    {
        $html = file_get_contents(__DIR__ . '/../fixtures/' . $name);
        self::assertNotFalse($html, 'brak fixture ' . $name);
        return (string) $html;
    }

    /* ---- surowe zamówienia (jak w teście wtyczki: raw_full / mutacje) ---- */

    /** @return array<string,mixed> */
    private static function rawFull(): array
    {
        return [
            'paymentStatus' => 0,
            'orderItems'    => [
                [
                    'sku' => 'JMPJMP5', 'originalName' => 'Gitarzysta SSQ JMPJMP5',
                    'productId' => 551, 'type' => 1, 'quantity' => 2,
                    'originalPriceWithTax' => 2632.00, 'tax' => '23', 'unit' => 'szt',
                ],
                [
                    'originalCode' => '7', 'originalName' => 'Odbiór osobisty',
                    'productId' => 9, 'type' => 2, 'quantity' => 1,
                    'originalPriceWithTax' => 0,
                ],
                [
                    'sku' => 'AKY100', 'originalName' => 'Kolumna AKY-100',
                    'productId' => 777, 'type' => 1, 'quantity' => 1,
                    'originalPriceWithTax' => 999.00, 'tax' => '23', 'unit' => 'szt',
                ],
            ],
        ];
    }

    /** Zamówienie BEZ dopisanej kolumny (do testów `items`). */
    private static function rawNoAky(): array
    {
        $raw = self::rawFull();
        array_pop($raw['orderItems']);
        return $raw;
    }

    /** Po zmianie ceny JMPJMP5 na 2799,50 (weryfikacja REST). */
    private static function rawSynced(): array
    {
        $raw            = self::rawFull();
        $raw['orderItems'][0]['originalPriceWithTax'] = 2799.50;
        return $raw;
    }

    /** Po dopisaniu AKY100 (weryfikacja REST operacji `items`). */
    private static function rawAdded(): array
    {
        $raw = self::rawNoAky();
        $raw['orderItems'][] = [
            'sku' => 'AKY100', 'originalName' => 'Kolumna AKY-100',
            'productId' => 777, 'type' => 1, 'quantity' => 1,
            'originalPriceWithTax' => 999.00, 'tax' => '23',
        ];
        return $raw;
    }

    /** Po usunięciu wiersza 0 (weryfikacja REST operacji `items:remove`). */
    private static function rawAfterRemove(): array
    {
        $raw            = self::rawFull();
        $raw['orderItems'] = [$raw['orderItems'][1], $raw['orderItems'][2]];
        return $raw;
    }

    /** Opcja wyszukiwarki panelu: produkt AKY100 (id 777, towar, VAT 23). */
    private static function searchJson(): string
    {
        return (string) json_encode(['items' => [
            [
                'id' => 777, 'sku' => 'AKY100', 'name' => 'Kolumna AKY-100',
                'tax' => '23', 'unit' => 'szt', 'type' => 1,
            ],
        ]]);
    }

    /** Prefetch / weryfikacja REST: GET /rest/api/orders/{id}/. */
    private function prefetch(array $raw, int $status = 200): void
    {
        $this->http->script(
            'GET',
            '/rest/api/orders/' . self::ORDER . '/',
            $status,
            (string) json_encode($raw)
        );
    }

    /** GET formularza edycji w sesji panelu. */
    private function scriptEdit(string $body, int $code = 200): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => $code, 'body' => $body]);
    }

    /** Ostatni POST do panelu (albo null) — do asercji payloadu zapisu. */
    private function lastPost(): ?array
    {
        for ($i = count($this->panel->requests) - 1; $i >= 0; --$i) {
            if ('POST' === $this->panel->requests[$i]['method']) {
                return $this->panel->requests[$i];
            }
        }
        return null;
    }

    /** Wywołanie handlera kolejki z payloadem (bez trasy HTTP). */
    private function handle(string $op, array $payload, bool $dry = false): array
    {
        $job = ['order_id' => self::ORDER, 'payload' => $payload];
        if ($dry) {
            $job['payload']['dry_run'] = true;
        }
        return match ($op) {
            OrderUiOp::PRICES   => $this->op()->handlePrices($job),
            OrderUiOp::ITEMS    => $this->op()->handleItems($job),
            OrderUiOp::REMOVE   => $this->op()->handleRemove($job),
            OrderUiOp::INVOICE  => $this->op()->handleInvoice($job),
        };
    }

    /** @return array{0:int, 1:array} */
    private function post(string $path, array $json, string $query = '', array $headers = []): array
    {
        return $this->h->request(
            'POST',
            '/orders/' . self::ORDER . '/' . ltrim($path, '/') . $query,
            $this->h->authed(['json' => $json, 'headers' => $headers])
        );
    }

    /* ======================= A. walidatory =============================== */

    public function testPriceTargetsValidator(): void
    {
        self::assertNotNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10.5]]));
        self::assertSame(10.5, OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10.5]])[0]['gross']);
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 'abc']]), 'cena nie-numeryczna');
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => -1]]), 'cena ujemna');
        self::assertNull(OrderUiRules::parsePriceTargets('x'), 'nie-tablica');
        self::assertNull(
            OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 1, 'qtyModified' => true]]),
            'qtyModified bez qty'
        );
        self::assertNull(OrderUiRules::parsePriceTargets([['price' => 1]]), 'ani sku ani nazwy');
        self::assertNull(
            OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 1, 'qty' => 0.5]]),
            'qty ułamkowe (<1) odrzucone, nie uciszane do 0'
        );
        self::assertNull(
            OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 1, 'qty' => 0]]),
            'qty = 0'
        );
    }

    public function testAddItemsValidator(): void
    {
        $out = OrderUiRules::parseAddItems([['sku' => 'A', 'price' => 9, 'qty' => 2]]);
        self::assertNotNull($out);
        self::assertTrue($out[0]['added'], 'linia zamierzenia = flaga added');
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A']]), 'brak price');
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A', 'price' => 1, 'qty' => 0]]), 'qty = 0');
    }

    public function testRemoveTargetsValidator(): void
    {
        self::assertNotNull(OrderUiRules::parseRemoveTargets([['sku' => 'A']]));
        self::assertNull(OrderUiRules::parseRemoveTargets([['index' => 3]]), 'bez sku i nazwy');
        self::assertNull(OrderUiRules::parseRemoveTargets([['sku' => 'A', 'index' => -1]]), 'ujemny index');
    }

    public function testInvoiceAddrValidator(): void
    {
        self::assertNotNull(OrderUiRules::parseInvoiceAddr(['city' => 'Warszawa']));
        self::assertNull(OrderUiRules::parseInvoiceAddr(['adress' => 'x']), 'obcy klucz = literówka');
        self::assertNull(OrderUiRules::parseInvoiceAddr([]), 'pusty');
        self::assertNull(OrderUiRules::parseInvoiceAddr(['city' => ['x']]), 'tablica zamiast stringa');
        self::assertSame(
            'Warszawa',
            OrderUiRules::parseInvoiceAddr(['city' => '  Warszawa  '])['city'],
            'wartości trimowane'
        );
    }

    /* ======================= guard: konfiguracja ========================= */

    public function testGuardNotConfiguredKeepsConsciousAsymmetry(): void
    {
        $bare = $this->op($this->client(['apilo' => ['api_endpoint' => 'https://api.apilo.example']]));

        $prices = $bare->handlePrices(['order_id' => self::ORDER, 'payload' => [
            'targets' => OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 1]]),
        ]]);
        self::assertFalse($prices['success']);
        self::assertSame('not_configured', $prices['message']);
        self::assertArrayNotHasKey('code', $prices, 'prices: TYLKO message (jak we wtyczce)');

        $items = $bare->handleItems(['order_id' => self::ORDER, 'payload' => [
            'items' => OrderUiRules::parseAddItems([['sku' => 'A', 'price' => 1]]),
        ]]);
        self::assertFalse($items['success']);
        self::assertSame('not_configured', $items['code'], 'items: code + message (świadoma nierówność)');
        self::assertSame('not_configured', $items['message']);

        self::assertCount(0, $this->panel->requests, 'zero żądań bez konfiguracji panelu');
        self::assertCount(0, $this->http->requests, 'zero prefetchu bez konfiguracji');
    }

    /* ======================= B. ceny ===================================== */

    public function testPricesDryRunBuildsWouldSubmitWithoutPost(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ], dry: true);

        self::assertTrue($out['success']);
        self::assertTrue($out['dryRun']);
        self::assertSame(1, $out['pending']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertNull($out['verifiedVia'], 'podgląd bez weryfikacji');
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');

        $changes = $out['wouldSubmit']['changes'];
        self::assertSame('2799,50', $changes[0]['to'], 'brutto w formacie panelu');
        self::assertSame('2276,02', $changes[1]['to'], 'netto przeliczone z VAT 23%');
        self::assertTrue($out['wouldSubmit']['csrfPresent']);
    }

    public function testPricesAlreadyInSyncSkipsSession(): void
    {
        $this->prefetch(self::rawFull());

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2632.00],
            ]),
        ]);

        self::assertTrue($out['success']);
        self::assertSame('already_in_sync', $out['message']);
        self::assertCount(0, $this->panel->requests, 'zero sesji przy zgodnej cenie');
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'));
    }

    public function testPricesMissingPosition(): void
    {
        $this->prefetch(self::rawFull());

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([['name' => 'Nieistniejąca Pozycja', 'price' => 10]]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('missing_position', $out['code']);
        self::assertCount(0, $this->panel->requests, 'bramka przed sesją');
    }

    public function testPricesPrefetchFailure(): void
    {
        $this->prefetch([], 500);

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([['sku' => 'A', 'name' => 'A', 'price' => 10]]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('prefetch_failed', $out['code']);
        self::assertCount(0, $this->panel->requests, 'bez REST nie otwieramy sesji');
    }

    public function testPricesQtyModifiedPushesQuantityDespiteEqualPrice(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([[
                'sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5',
                'price' => 2632.00, 'qty' => 5, 'qtyModified' => true,
            ]]),
        ], dry: true);

        self::assertTrue($out['success'], 'pending qty_differs mimo zgodnej ceny');
        self::assertSame(1, $out['pending']);
        self::assertSame('quantity', $out['wouldSubmit']['changes'][0]['field']);
        self::assertSame('5', $out['wouldSubmit']['changes'][0]['to']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testPricesNoPositionMatchInForm(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(str_replace('Gitarzysta SSQ JMPJMP5', 'Coś innego entirely', self::fixture('order-edit-items.html')));

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('no_position_match', $out['code']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testPricesFullSaveVerifiedViaRest(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawSynced());

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertTrue($out['success']);
        self::assertTrue($out['updated']);
        self::assertSame('updated', $out['message']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'dokładnie jeden POST');

        $post = $this->lastPost();
        self::assertNotNull($post);
        self::assertSame('2799,50', $post['post']['order[orderItems][0][originalPriceWithTax]']);
        self::assertSame('2276,02', $post['post']['order[orderItems][0][originalPriceWithoutTax]']);
        self::assertSame('csrf-items-xyz', $post['post']['order[_token]'], 'CSRF zachowany');
        self::assertArrayHasKey('order[button]', $post['post'], 'submit button dodany pustawy');
    }

    public function testPricesVerifyUnconfirmed(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawFull()); // REST wciąż ze starą ceną

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('rest', $out['verifiedVia'], 'weryfikacja przebiegła, ale nie potwierdziła');
        self::assertStringStartsWith('verify_unconfirmed:', (string) $out['message']);
    }

    /* ======================= C. dodawanie ================================= */

    public function testItemsDryRunBuildsRowWithoutPost(): void
    {
        $this->prefetch(self::rawNoAky());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('GET', '/warehouse/product/search/', ['code' => 200, 'body' => self::searchJson()]);

        $out = $this->handle(OrderUiOp::ITEMS, [
            'items' => OrderUiRules::parseAddItems([
                ['sku' => 'AKY100', 'name' => 'Kolumna AKY-100', 'price' => 999, 'qty' => 1],
            ]),
        ], dry: true);

        self::assertTrue($out['success']);
        self::assertSame(1, $out['added']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');

        $row = $out['wouldSubmit']['rows'][0];
        self::assertSame(3, $row['index'], 'nowy wiersz po 0,1,2');
        self::assertSame(777, $row['product'], 'productId ze szukajki panelu');
        self::assertSame('1', $row['qty']);
        self::assertSame('999,00', $row['gross']);
        self::assertSame('812,20', $row['net'], 'netto przy VAT 23%');
        self::assertTrue($out['wouldSubmit']['csrfPresent']);
    }

    public function testItemsAlreadyPresentSkipsSession(): void
    {
        $this->prefetch(self::rawFull());

        $out = $this->handle(OrderUiOp::ITEMS, [
            'items' => OrderUiRules::parseAddItems([
                ['sku' => 'AKY100', 'name' => 'Kolumna AKY-100', 'price' => 999, 'qty' => 1],
            ]),
        ]);

        self::assertTrue($out['success']);
        self::assertSame('already_present', $out['message']);
        self::assertCount(0, $this->panel->requests, 'idempotentny retry bez sesji');
    }

    public function testItemsProductNotFound(): void
    {
        $this->prefetch(self::rawNoAky());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('GET', '/warehouse/product/search/', ['code' => 200, 'body' => '{"items":[]}']);

        $out = $this->handle(OrderUiOp::ITEMS, [
            'items' => OrderUiRules::parseAddItems([['sku' => 'NOSUCHSKU', 'name' => 'Wymyślony', 'price' => 10]]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('product_not_found', $out['code']);
        self::assertSame('product_not_found:NOSUCHSKU', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testItemsTaxOptionMissing(): void
    {
        $this->prefetch(self::rawNoAky());
        // Z formularza zniknęły WSZYSTKIE opcje 23% — zostały same 8%.
        $form = str_replace('<option value="23" selected="selected">23%</option>', '', self::fixture('order-edit-items.html'));
        $this->scriptEdit($form);
        $this->panel->script('GET', '/warehouse/product/search/', ['code' => 200, 'body' => self::searchJson()]);

        $out = $this->handle(OrderUiOp::ITEMS, [
            'items' => OrderUiRules::parseAddItems([
                ['sku' => 'AKY100', 'name' => 'Kolumna AKY-100', 'price' => 999, 'qty' => 1],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('tax_option_missing', $out['code']);
        self::assertSame('tax_option_missing:23', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testItemsFullSaveVerifiedViaRest(): void
    {
        $this->prefetch(self::rawNoAky());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('GET', '/warehouse/product/search/', ['code' => 200, 'body' => self::searchJson()]);
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawAdded());

        $out = $this->handle(OrderUiOp::ITEMS, [
            'items' => OrderUiRules::parseAddItems([
                ['sku' => 'AKY100', 'name' => 'Kolumna AKY-100', 'price' => 999, 'qty' => 1],
            ]),
        ]);

        self::assertTrue($out['success']);
        self::assertSame(1, $out['added']);
        self::assertSame('added', $out['message']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'dokładnie jeden POST');

        $post = $this->lastPost();
        self::assertNotNull($post);
        $f = $post['post'];
        self::assertSame('Kolumna AKY-100', $f['order[orderItems][3][originalName]']);
        self::assertSame('777', $f['order[orderItems][3][product]']);
        self::assertSame('1', $f['order[orderItems][3][type]']);
        self::assertSame('1', $f['order[orderItems][3][quantity]']);
        self::assertSame('23', $f['order[orderItems][3][tax]']);
        self::assertSame('999,00', $f['order[orderItems][3][originalPriceWithTax]']);
        self::assertSame('812,20', $f['order[orderItems][3][originalPriceWithoutTax]']);
        self::assertSame('2632,00', $f['order[orderItems][0][originalPriceWithTax]'], 'istniejące wiersze zachowane');
    }

    /* ======================= D. usuwanie ================================== */

    /** @return list<array<string,mixed>> */
    private static function removeTargets(): array
    {
        return OrderUiRules::parseRemoveTargets([
            ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'index' => 0],
        ]);
    }

    public function testRemoveDryRunPlansRowWithoutPost(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()], dry: true);

        self::assertTrue($out['success']);
        self::assertSame(1, $out['removed']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
        self::assertSame(0, $out['wouldSubmit']['rows'][0]['index'], 'wiersz do skasowania = index 0');
        self::assertSame('Gitarzysta SSQ JMPJMP5', $out['wouldSubmit']['rows'][0]['name']);
    }

    public function testRemoveServiceGate(): void
    {
        $this->prefetch(self::rawFull());

        $out = $this->handle(OrderUiOp::REMOVE, [
            'targets' => OrderUiRules::parseRemoveTargets([['name' => 'Odbiór osobisty']]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('invalid_item', $out['code']);
        self::assertSame('service_not_removable', $out['message']);
        self::assertCount(0, $this->panel->requests, 'bramka przed sesją');
    }

    public function testRemoveAmbiguousGate(): void
    {
        $dup            = self::rawFull();
        $dup['orderItems'][] = $dup['orderItems'][2]; // drugi AKY100
        $this->prefetch($dup);

        $out = $this->handle(OrderUiOp::REMOVE, [
            'targets' => OrderUiRules::parseRemoveTargets([['sku' => 'AKY100']]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('invalid_item', $out['code']);
        self::assertSame('ambiguous:Kolumna AKY-100', $out['message']);
        self::assertCount(0, $this->panel->requests, 'nie strzelamy przy niejednoznaczności');
    }

    public function testRemoveAlreadyAbsent(): void
    {
        $this->prefetch(self::rawFull());

        $out = $this->handle(OrderUiOp::REMOVE, [
            'targets' => OrderUiRules::parseRemoveTargets([['sku' => 'NOSUCH']]),
        ]);

        self::assertTrue($out['success']);
        self::assertSame('already_absent', $out['message']);
        self::assertSame(1, $out['absent']);
        self::assertCount(0, $this->panel->requests, 'idempotentny retry bez sesji');
    }

    public function testRemoveLastItemGate(): void
    {
        $one            = self::rawFull();
        $one['orderItems'] = [$one['orderItems'][0], $one['orderItems'][1]]; // sam towar + usługa
        $this->prefetch($one);

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()]);

        self::assertFalse($out['success']);
        self::assertSame('cannot_remove_last_item', $out['code']);
        self::assertCount(0, $this->panel->requests, 'bramka przed sesją');
    }

    public function testRemovePaidGate(): void
    {
        $paid = self::rawFull();
        $paid['paymentStatus'] = 2;
        $this->prefetch($paid);

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()]);

        self::assertFalse($out['success']);
        self::assertSame('already_paid', $out['code']);
        self::assertCount(0, $this->panel->requests, 'bramka przed sesją');
    }

    public function testRemoveNoPositionMatchInForm(): void
    {
        $this->prefetch(self::rawFull());
        // Zmieniamy nazwę I productId — dopasowanie formularza idzie po id produktu.
        $form = str_replace(
            ['Gitarzysta SSQ JMPJMP5', 'name="order[orderItems][0][product]" value="551"'],
            ['Coś innego entirely', 'name="order[orderItems][0][product]" value="999"'],
            self::fixture('order-edit-items.html')
        );
        $this->scriptEdit($form);

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()]);

        self::assertFalse($out['success']);
        self::assertSame('no_position_match', $out['code']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testRemoveFullSaveDeletesRowFieldsAndVerifiesViaRest(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawAfterRemove());

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()]);

        self::assertTrue($out['success']);
        self::assertSame(1, $out['removed']);
        self::assertSame('removed', $out['message']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'dokładnie jeden POST');

        $post = $this->lastPost();
        self::assertNotNull($post);
        $f = $post['post'];
        $row0 = array_filter(
            array_keys($f),
            static fn (string $k): bool => 0 === strpos($k, 'order[orderItems][0]')
        );
        self::assertCount(0, $row0, 'ZERO pól skasowanego wiersza 0');
        self::assertArrayHasKey('order[orderItems][1][originalName]', $f, 'usługa zachowana');
        self::assertArrayHasKey('order[orderItems][2][originalPriceWithTax]', $f, 'wiersz 2 zachowany');
        self::assertSame('csrf-items-xyz', $f['order[_token]'], 'CSRF zachowany');
    }

    /* ============ F. ścieżki błędów 4 flowów (uwaga code-reviewera) ======== */

    public function testPrices2faWallSetsCodeRequired(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('two-factor.html'));

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('2fa_required', $out['code']);
        self::assertSame(ApiloClient::message2faWall(), $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ściana: zero zapisu');
    }

    public function testPricesParseFormWithoutCsrfFails(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(
            str_replace('name="order[_token]" value="csrf-items-xyz"', '', self::fixture('order-edit-items.html'))
        );

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('parse_form_failed', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'bez CSRF: zero zapisu');
    }

    public function testPricesSaveHttp500Fails(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 500, 'body' => '']);

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('save_http_500', $out['message']);
        self::assertNull($out['verifiedVia'], 'brak zapisu = brak weryfikacji');
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'jeden POST, bez weryfikacji');
    }

    public function testPricesVerifyUnavailableAfterSave(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch([], 500); // weryfikacja REST pada po udanym zapisie

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([
                ['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50],
            ]),
        ]);

        self::assertFalse($out['success'], 'zapis bez potwierdzenia = nieudany');
        self::assertSame('verify_unavailable', $out['message']);
        self::assertNull($out['verifiedVia']);
        self::assertSame('http_500', $out['verify_error']);
    }

    public function testRemoveUnconfirmedRowStillPresent(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawFull()); // wiersz WCIĄŻ obecny po zapisie

        $out = $this->handle(OrderUiOp::REMOVE, ['targets' => self::removeTargets()]);

        self::assertFalse($out['success']);
        self::assertSame('remove_unconfirmed', $out['code']);
        self::assertSame('verify_unconfirmed:Gitarzysta SSQ JMPJMP5', $out['message']);
        self::assertNull($out['verifiedVia']);
    }

    public function testPricesPrefetchInvalidJsonIsFailure(): void
    {
        // 2xx, ale ciało to nie JSON — nie mylimy z pustym zamówieniem
        // (wtyczka: success = 2xx && is_array($data)).
        $this->http->script(
            'GET',
            '/rest/api/orders/' . self::ORDER . '/',
            200,
            '<html>czytelne dla człowieka, nie dla json_decode</html>'
        );

        $out = $this->handle(OrderUiOp::PRICES, [
            'targets' => OrderUiRules::parsePriceTargets([['sku' => 'A', 'name' => 'A', 'price' => 10]]),
        ]);

        self::assertFalse($out['success']);
        self::assertSame('prefetch_failed', $out['code']);
        self::assertCount(0, $this->panel->requests, 'bez czytelnego odczytu nie otwieramy sesji');
    }

    /* ======================= E. adres faktury ============================ */

    /** @return array<string,string> */
    private static function addr(): array
    {
        return OrderUiRules::parseInvoiceAddr([
            'name'       => 'Firma Sp. z o.o.',
            'streetName' => 'ul. Nowa 5',
            'zipCode'    => '00-001',
            'city'       => 'Warszawa',
        ]);
    }

    /** Formularz PO zapisie (dane wpisane + zaznaczona flaga isInvoice). */
    private static function invoiceFormSaved(): string
    {
        $html = str_replace(
            [
                'name="order[addressInvoice][name]" value=""',
                'name="order[addressInvoice][streetName]" value="ul. Stara 1"',
                'name="order[addressInvoice][zipCode]" value=""',
                'name="order[addressInvoice][city]" value=""',
            ],
            [
                'name="order[addressInvoice][name]" value="Firma Sp. z o.o."',
                'name="order[addressInvoice][streetName]" value="ul. Nowa 5"',
                'name="order[addressInvoice][zipCode]" value="00-001"',
                'name="order[addressInvoice][city]" value="Warszawa"',
            ],
            self::fixture('order-edit-invoice.html')
        );
        return str_replace(
            '<input type="submit" name="order[button]" value="Zapisz">',
            '<input type="checkbox" name="order[isInvoice]" value="1" checked="checked">'
                . '<input type="submit" name="order[button]" value="Zapisz">',
            $html
        );
    }

    public function testInvoiceDryRunDiffsWithoutPost(): void
    {
        $this->scriptEdit(self::fixture('order-edit-invoice.html'));

        $out = $this->handle(OrderUiOp::INVOICE, ['addr' => self::addr()], dry: true);

        self::assertTrue($out['success']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');

        $diff = $out['wouldSubmit']['fields'];
        self::assertCount(5, $diff, '4 dane + flaga isInvoice');
        self::assertSame('ul. Stara 1', $diff['order[addressInvoice][streetName]']['from']);
        self::assertSame('ul. Nowa 5', $diff['order[addressInvoice][streetName]']['to']);
        self::assertSame('1', $diff['order[isInvoice]']['to']);
        self::assertTrue($out['wouldSubmit']['csrfPresent']);
    }

    public function testInvoiceAlreadySetSkipsSave(): void
    {
        $this->scriptEdit(self::invoiceFormSaved());

        $out = $this->handle(OrderUiOp::INVOICE, ['addr' => self::addr()]);

        self::assertTrue($out['success']);
        self::assertSame('already_set_in_form', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'de-dupe: zero zapisu');
    }

    public function testInvoiceFullSaveVerifiedViaUiForm(): void
    {
        $this->scriptEdit(self::fixture('order-edit-invoice.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', [
            'code' => 200, 'body' => '', 'redirect' => '/order/order/detail/' . self::ORDER . '/',
        ]);
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', [
            'code' => 200, 'body' => self::invoiceFormSaved(),
        ]);

        $out = $this->handle(OrderUiOp::INVOICE, ['addr' => self::addr()]);

        self::assertTrue($out['success']);
        self::assertTrue($out['updated']);
        self::assertSame('updated', $out['message']);
        self::assertSame('ui_form', $out['verifiedVia'], 'REST nie ma addressInvoice — weryfikuje formularz');
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'dokładnie jeden POST');

        $post = $this->lastPost();
        self::assertNotNull($post);
        $f = $post['post'];
        self::assertSame('Firma Sp. z o.o.', $f['order[addressInvoice][name]']);
        self::assertSame('Warszawa', $f['order[addressInvoice][city]']);
        self::assertSame('1', $f['order[isInvoice]'], 'flaga doklejona zawsze');
        self::assertSame('Jan Kowalski', $f['order[clientName]'], 'pole spoza targets zachowane');
        self::assertSame('', $f['order[addressInvoice][phone]'], 'pole poza targets bez zmian');
    }

    public function testInvoiceSaveWithoutDetailRedirectFails(): void
    {
        $this->scriptEdit(self::fixture('order-edit-invoice.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', [
            'code' => 200, 'body' => '', 'redirect' => '/order/order/edit/' . self::ORDER . '/',
        ]);

        $out = $this->handle(OrderUiOp::INVOICE, ['addr' => self::addr()]);

        self::assertFalse($out['success']);
        self::assertSame('save_not_confirmed', $out['message']);
    }

    /* ======================= F. trasy REST =============================== */

    public function testRouteValidationsHappenBeforeQueue(): void
    {
        $bad = [
            'prices: puste items'      => ['/prices', ['items' => []], 'invalid_items'],
            'prices: cena ujemna'      => ['/prices', ['items' => [['sku' => 'A', 'price' => -5]]], 'invalid_items'],
            'items: brak price'        => ['/items', ['items' => [['sku' => 'A']]], 'invalid_items'],
            'remove: puste targets'    => ['/items:remove', ['targets' => []], 'invalid_targets'],
            'remove: cel bez sku/nazwy'=> ['/items:remove', ['targets' => [['index' => 2]]], 'invalid_targets'],
            'invoice: obcy klucz'      => ['/invoice-address', ['addr' => ['adress' => 'x']], 'invalid_addr'],
            'invoice: pusty addr'      => ['/invoice-address', ['addr' => []], 'invalid_addr'],
        ];

        foreach ($bad as $label => [$path, $json, $code]) {
            [$status, $body] = $this->post($path, $json);
            self::assertSame(422, $status, $label);
            self::assertSame($code, $body['error']['code'] ?? '', $label);
        }

        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'walidacja przed koleijką');
        self::assertCount(0, $this->panel->requests, 'walidacja przed panelem');
        self::assertCount(0, $this->http->requests, 'walidacja przed REST');
    }

    public function testRouteRejectsInvalidOrderId(): void
    {
        // Id mieszczące się w jednym segmencie ścieżki → 422 zanim cokolwiek
        // pójdzie do Apilo (L9: ochrona URL-a upstream przed wędrówką).
        $bad = [
            str_repeat('a', 40),
            rawurlencode('id with space'),
            '..',
        ];
        foreach ($bad as $id) {
            [$status, $body] = $this->h->request(
                'POST',
                '/orders/' . $id . '/prices',
                $this->h->authed(['json' => ['items' => [['sku' => 'A', 'price' => 1]]]])
            );
            self::assertSame(422, $status, 'id: ' . $id);
            self::assertSame('invalid_order_id', $body['error']['code'] ?? '', 'id: ' . $id);
        }

        // Wędrówka przez `/` nie dobija się W OGÓLE do trasy (router widzi
        // dodatkowe segmenty) — odrzucone zanim cokolwiek sięgnie po kolejkę.
        [$status] = $this->h->request(
            'POST',
            '/orders/' . rawurlencode('../etc/passwd') . '/prices',
            $this->h->authed(['json' => ['items' => [['sku' => 'A', 'price' => 1]]]])
        );
        // 404 z przyczyny deterministycznej (nie przypadek): Slim dekoduje
        // surowy URI (RouteResolver: rawurldecode) ZANIM dopasowuje trasę,
        // więc `..%2Fetc%2Fpasswd` robi się `../etc/passwd` = dodatkowe
        // segmenty ścieżki → brak dopasowania, żądanie nigdy nie dochodzi
        // do handlera (a tam walidacja id zwróciłaby 422).
        self::assertSame(404, $status, 'ścieżka nie trafia do handlera');

        // Poprawne id przechodzi walidację (kończy się dopiero 422 na payloadzie).
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/ok-id.1_2/prices',
            $this->h->authed(['json' => ['items' => []]])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_items', $body['error']['code'] ?? '', 'nie invalid_order_id');

        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'walidacja id przed koleijką');
    }

    /**
     * Kolejność walidacji 1:1 z kontraktem wtyczki: payload jest parsowany
     * PRZED walidacją id, więc złe id + zły payload zgłasza błąd payloadu.
     */
    public function testPayloadValidationPrecedesOrderIdValidation(): void
    {
        foreach ([
            ['prices', 'invalid_items'],
            ['items', 'invalid_items'],
            ['items:remove', 'invalid_targets'],
            ['invoice-address', 'invalid_addr'],
        ] as [$route, $code]) {
            [$status, $body] = $this->h->request(
                'POST',
                '/orders/' . str_repeat('a', 40) . '/' . $route, // złe id w jednym segmencie (za długie)
                $this->h->authed(['json' => ['items' => 'nie-lista']])
            );
            self::assertSame(422, $status, $route);
            self::assertSame($code, $body['error']['code'] ?? '', $route . ': payload przed id');
        }
        self::assertCount(0, $this->http->requests, 'walidacja przed REST');
        self::assertCount(0, $this->panel->requests, 'walidacja przed panelem');
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testDeadlineGuardReturnsRetryableWithoutAnyRequest(): void
    {
        Deadline::set(1); // SLACK_S = 2 → exhausted od razu
        try {
            $out = $this->op()->handlePrices(['order_id' => self::ORDER, 'payload' => [
                'targets' => OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10.0]]),
            ]]);
        } finally {
            Deadline::clear();
        }

        self::assertFalse($out['success']);
        self::assertSame('inline_budget_exceeded', $out['code']);
        self::assertSame('inline_budget_exceeded', $out['message']);
        self::assertTrue($out['retryable'], 'retryable → job wraca do queued');
        self::assertCount(0, $this->panel->requests, 'strażnik przed sesją panelu');
        self::assertCount(0, $this->http->requests, 'strażnik przed prefetchem');
    }

    public function testRouteDryRunIsInlineWithoutSave(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));

        [$status, $body] = $this->post('/prices', [
            'items' => [['sku' => 'JMPJMP5', 'name' => 'Gitarzysta SSQ JMPJMP5', 'price' => 2799.50]],
        ], '?dry_run=1');

        self::assertSame(200, $status);
        self::assertSame('prices', $body['operation']);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['dryRun']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testRouteWaitRunsRealFlow(): void
    {
        $this->prefetch(self::rawFull());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawAfterRemove());

        [$status, $body] = $this->post('/items:remove', ['targets' => [['sku' => 'JMPJMP5']]], '?wait=1');

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertSame('items:remove', $body['operation'], 'nazwa operacji z dwukropkiem');
        self::assertSame('removed', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'));
    }

    public function testRouteAsyncReturns202(): void
    {
        $this->scriptEdit(self::fixture('order-edit-invoice.html'));
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', [
            'code' => 200, 'body' => '', 'redirect' => '/order/order/detail/' . self::ORDER . '/',
        ]);
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', [
            'code' => 200, 'body' => self::invoiceFormSaved(),
        ]);

        [$status, $body] = $this->post('/invoice-address', ['addr' => ['city' => 'Warszawa', 'name' => 'Firma Sp. z o.o.', 'streetName' => 'ul. Nowa 5', 'zipCode' => '00-001']]);

        self::assertSame(202, $status);
        self::assertNotEmpty($body['jobId']);
        self::assertSame('invoice-address', $body['operation']);
        // Bez spawnera w harnessze async dogrywa się inline (fallback produkcyjny).
        self::assertSame('done', $body['state']);
        self::assertSame('updated', $body['result']['message']);
    }

    public function testIdempotencyKeyDedupsSameRequest(): void
    {
        $this->prefetch(self::rawNoAky());
        $this->scriptEdit(self::fixture('order-edit-items.html'));
        $this->panel->script('GET', '/warehouse/product/search/', ['code' => 200, 'body' => self::searchJson()]);
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->prefetch(self::rawAdded());

        $items = ['items' => [['sku' => 'AKY100', 'name' => 'Kolumna AKY-100', 'price' => 999]]];
        $opts  = ['Idempotency-Key' => 'IDEM-E6-A'];

        [$s1, $first] = $this->post('/items', $items, '?wait=1', $opts);
        $panelCalls = count($this->panel->requests);

        // Powtórka z INNYM payloadem — scope zależy od klucza, nie od payloadu.
        [$s2, $second] = $this->post(
            '/items',
            ['items' => [['sku' => 'OTHER', 'name' => 'Inna', 'price' => 1]]],
            '?wait=1',
            $opts
        );

        self::assertSame(200, $s1);
        self::assertSame(200, $s2);
        self::assertSame($first['jobId'], $second['jobId'], 'powtórka nie tworzy drugiego joba');
        self::assertSame('added', $second['result']['message'], 'wynik oryginału nietknięty');
        self::assertCount($panelCalls, $this->panel->requests, 'ZERO nowych żądań do panelu');
    }

    public function testRouteWithoutBearerIs401(): void
    {
        [$status] = $this->h->request(
            'POST',
            '/orders/' . self::ORDER . '/prices',
            ['json' => ['items' => [['sku' => 'A', 'price' => 1]]]]
        );

        self::assertSame(401, $status);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }
}
