<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;
use Psr\Log\NullLogger;

/**
 * Faza D — fallback panelowy zmiany statusu (port `order-status-panel-test`).
 *
 * Zakres (decyzja: WYŁĄCZNIE fallback „REST padł → panel"):
 *  - parsery strony detailu: badge „Status:" (`parseCurrentStatus`)
 *    i dropdown „Zmień status" (`parseStatusLinks`) na fixtures nagranym
 *    z żywego panelu;
 *  - `setStatusViaPanel()`: de-duplikat (already_in_status), zapis przez
 *    GET `/order/order/change-status/{nr}/{id}/{csrf}/`, weryfikacja
 *    read-after-write: najpierw REST GET (seam), potem ponowny GET
 *    detailu (badge) — `verifiedVia: rest | panel`;
 *  - kody panelu: 2fa_required, panel_detail_failed, status_option_missing,
 *    panel_parse_failed, panel_change_failed (reguła `panelRetryable`),
 *    verify_failed, panel_unavailable;
 *  - selekcja fallbacku w `handle()`: 0/401/403/429/5xx → panel,
 *    400/404 → BEZ panelu; `fallbackFrom` w wyniku; dziedziczenie
 *    `retryable` z awarii REST (401 REST + panel padł → bez retryu);
 *  - dry_run: zero PUT, zero panelu.
 *
 * Sieć: REST przez FakeHttpClient (seam transportu), panel przez
 * FakePanelTransport — ZERO wywołań HTTP.
 */
final class OrderStatusPanelTest extends TestCase
{
    private const ORDER  = 'SP000000001';
    private const TARGET = 9;

    /** Mapa statusów (7/9/21/55 — jak w teście wtyczki). */
    private const MAP = '[{"id":7,"key":"STATUS_7","name":"Nowy"},'
        . '{"id":9,"key":"STATUS_9","name":"W realizacji"},'
        . '{"id":21,"key":"STATUS_21","name":"Przyjęte"},'
        . '{"id":55,"key":"STATUS_55","name":"Zakończone"}]';

    private ArraySettings $settings;
    private FakeClock $clock;
    private FakeHttpClient $http;
    private FakePanelTransport $panel;
    private ApiloRest $rest;
    private MapCache $map;
    private ApiloClient $client;
    private OrderStatusOp $op;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings(['apilo' => [
            'api_endpoint' => 'https://api.apilo.example',
            'panel_base'   => 'https://panel.example.pl',
            'ui_login'     => 'agent@example.test',
            'ui_password'  => 'sekret',
        ]]);
        $this->clock  = new FakeClock(1_700_000_000);
        $this->http   = new FakeHttpClient();
        $this->panel  = new FakePanelTransport();
        $this->rest   = new ApiloRest($this->http, $this->settings);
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
        $this->client = new ApiloClient(
            $this->settings,
            $this->panel,
            new SessionStore($this->settings),
            new SessionGate($this->settings, $this->clock),
            $this->clock,
        );
        $this->op = new OrderStatusOp($this->rest, $this->settings, $this->map, new NullLogger(), $this->client);

        // Słownik statusów dostępny dla obu ścieżek (REST-słownik w
        // setStatusViaPanel i resolve w handle()).
        $this->http->always('GET', '/orders/status/map/', 200, self::MAP);
    }

    /* ======================= infrastruktura ============================== */

    private static function fixture(string $name): string
    {
        $html = file_get_contents(__DIR__ . '/../fixtures/' . $name);
        self::assertNotFalse($html, 'brak fixture ' . $name);
        return (string) $html;
    }

    /** HTML detailu — badge „Oczekuje na płatność - przelew tradycyjny" (id 30). */
    private static function detail(): string
    {
        return self::fixture('order-status-detail.html');
    }

    /** Wersja „po zmianie": TYLKO badge (limit 1) — dropdown zachowuje etykiety. */
    private static function changed(): string
    {
        $html = self::detail();
        $html = (string) preg_replace(
            '#title="Oczekuje na płatność - przelew tradycyjny"#u',
            'title="W realizacji"',
            $html,
            1
        );
        return (string) preg_replace(
            '#>Oczekuje na płatność - przelew tradycyjny</span>#u',
            '>W realizacji</span>',
            $html,
            1
        );
    }

    /** @return array{order_id:string, payload:array} */
    private function job(int $status = self::TARGET, bool $dryRun = false): array
    {
        $payload = ['status' => $status];
        if ($dryRun) {
            $payload['dry_run'] = true;
        }
        return ['order_id' => self::ORDER, 'payload' => $payload];
    }

    private static function restVerifyOk(): callable
    {
        return static fn (string $orderId, int $expected): array => ['ok' => true, 'status' => $expected];
    }

    private static function restVerifyDead(): callable
    {
        return static fn (string $orderId, int $expected): array => ['ok' => false, 'status' => null];
    }

    private function putCount(): int
    {
        return $this->http->countRequests('PUT', '/orders/' . self::ORDER . '/status/');
    }

    /* ===================================================================== *
     * A. Parsery strony detailu (fixture nagrany z żywego panelu)
     * ===================================================================== */

    public function testParserReadsBadgeAndDropdown(): void
    {
        $detail = self::detail();

        self::assertSame('Oczekuje na płatność - przelew tradycyjny', OrderStatusOp::parseCurrentStatus($detail));

        $links = OrderStatusOp::parseStatusLinks($detail, self::ORDER);
        self::assertSame([7, 9, 21, 14, 30], array_keys($links), 'kolejność dropdownu z HTML');
        self::assertSame('W realizacji', $links[9]['label']);
        self::assertStringContainsString('/order/order/change-status/SP000000001/9/', $links[9]['href']);
        self::assertSame([], OrderStatusOp::parseStatusLinks($detail, 'SP999999999'), 'obcy numer → pusta mapa');
    }

    public function testParserRefusesToGuessWhenBadgeIsMissing(): void
    {
        // Brak struktury badge → NIE zgadujemy (fałszywy odczyt = zmyślony from).
        $loose = '<span title="Do wysłania">Do wysłania</span><div class="dropdown" id="order_status_change">';
        self::assertSame('', OrderStatusOp::parseCurrentStatus($loose));

        // Drift etykiety (col-md-5 opada), ale blok wartości i dropdown są
        // na miejscu → fallback przez najbliższy `col-md-7 value` przed dropdownem.
        $drift = '<div class="tooltip" title="Obcy tooltip"></div>'
            . '<div class="col-md-7 value"> <span data-x="1" title="Do wysłania">x</span></div>'
            . '<div class="dropdown" id="order_status_change">';
        self::assertSame('Do wysłania', OrderStatusOp::parseCurrentStatus($drift));

        // Obcy tooltip ZA blisko dropdownu, bez bloku col-md-7 → pusty string.
        $foreign = '<div class="tooltip" title="Obcy tooltip"></div><div class="dropdown" id="order_status_change">';
        self::assertSame('', OrderStatusOp::parseCurrentStatus($foreign));
        self::assertSame('', OrderStatusOp::parseCurrentStatus('<html><body>cos</body></html>'));
    }

    public function testParserDecodesHtmlEntities(): void
    {
        $ent = '<div class="col-md-5 name"> Status: </div><div class="col-md-7 value"> <span title="Light &amp; Sound - Dropshipping">x</span>';
        self::assertSame('Light & Sound - Dropshipping', OrderStatusOp::parseCurrentStatus($ent));
    }

    /* ===================================================================== *
     * B. Panel flow (setStatusViaPanel z seamem REST)
     * ===================================================================== */

    public function testB1FullSuccessVerifiedByRest(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 200, 'body' => '']);

        $out = $this->op->setStatusViaPanel(
            self::ORDER,
            self::TARGET,
            self::restVerifyOk(),
            ['code' => 'status_change_failed', 'http' => 503],
        );

        self::assertSame([true, true, 'updated'], [$out['success'], $out['changed'], $out['message']]);
        self::assertSame('rest', $out['verifiedVia'], 'niezależny kanał REST ma pierwszeństwo');
        self::assertSame(1, $out['apiloUpdates']);
        self::assertSame(30, $out['from'], 'badge z dropdownu (id etykiety bieżącej)');
        self::assertSame('status_change_failed', $out['fallbackFrom'], 'fallbackFrom z awarii REST');
        self::assertSame([9, 'STATUS_9'], [$out['status']['id'] ?? null, $out['status']['key'] ?? null], 'wpis REST-słownika ma pierwszeństwo');
        self::assertCount(2, $this->panel->requests, 'GET detail + GET change-status (verify=REST)');
        self::assertStringContainsString(
            '/order/order/change-status/' . self::ORDER . '/9/',
            $this->panel->requests[1]['url'],
            'action GET = link dropdownu id=9',
        );
    }

    public function testB2RestDeadFallsBackToBadgeVerification(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 200, 'body' => '']);
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::changed()]);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyDead());

        self::assertSame([true, 'panel'], [$out['success'], $out['verifiedVia']]);
        self::assertCount(3, $this->panel->requests, 'detail, change, verify-detail');
        self::assertArrayNotHasKey('fallbackFrom', $out, 'wywołanie bezpośrednie = bez fallbackFrom');
    }

    public function testB3DedupAlreadyInStatusWithoutWrite(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::changed()]);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyOk());

        self::assertSame([true, false, 'already_in_status'], [$out['success'], $out['changed'], $out['message']]);
        self::assertSame(9, $out['from'], 'nazwa z dropdownu');
        self::assertCount(1, $this->panel->requests, 'ZERO GET-a zmiany');
    }

    public function testB4TargetMissingFromDropdown(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);

        $out = $this->op->setStatusViaPanel(self::ORDER, 55, self::restVerifyOk());

        self::assertSame([false, 'status_option_missing'], [$out['success'], $out['code'] ?? null]);
        self::assertStringContainsString('Panel nie oferuje statusu o id 55', $out['message']);
        self::assertCount(1, $this->panel->requests, 'tylko GET detailu');
    }

    public function testB5TwoFactorWall(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', [
            'code' => 200,
            'body' => self::fixture('two-factor.html'),
        ]);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyOk());

        self::assertSame([false, '2fa_required'], [$out['success'], $out['code'] ?? null]);
        self::assertSame(ApiloClient::message2faWall(), $out['message']);
    }

    public function testB6VerifyFailedWhenStatusUnchanged(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 200, 'body' => '']);
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyDead());

        self::assertSame([false, 'verify_failed', true], [$out['success'], $out['code'] ?? null, $out['retryable'] ?? null]);
        self::assertCount(3, $this->panel->requests, 'panel musiał wykonać GET zmiany i weryfikacji');
    }

    public function testB7PanelUnreachableIsDetailFailed(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 0, 'body' => '']);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyOk());

        self::assertSame([false, 'panel_detail_failed'], [$out['success'], $out['code'] ?? null]);
    }

    public function testB8EntryGuardsDoNoRequests(): void
    {
        $out = $this->op->setStatusViaPanel('', self::TARGET);
        self::assertSame('invalid_status', $out['code'] ?? null);
        $out = $this->op->setStatusViaPanel(self::ORDER, 0);
        self::assertSame('invalid_status', $out['code'] ?? null);
        self::assertCount(0, $this->panel->requests, 'ZERO requestów');
    }

    public function testB8bNotConfiguredPanelIsUnavailable(): void
    {
        $bare = new OrderStatusOp($this->rest, $this->settings, $this->map);
        $out  = $bare->setStatusViaPanel(self::ORDER, self::TARGET);

        self::assertSame([false, 'panel_unavailable', 'not_configured'], [$out['success'], $out['code'] ?? null, $out['message']]);
        self::assertCount(0, $this->panel->requests);
    }

    public function testB9ChangeHttp503IsRetryable(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 503, 'body' => '']);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyOk());

        self::assertSame([false, 'panel_change_failed', true], [$out['success'], $out['code'] ?? null, $out['retryable'] ?? null]);
        self::assertStringContainsString('HTTP 503', $out['message']);
        self::assertCount(2, $this->panel->requests, 'detail + change, zero weryfikacji');
    }

    public function testB10ChangeHttp401IsNotRetryable(): void
    {
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 401, 'body' => '']);

        $out = $this->op->setStatusViaPanel(self::ORDER, self::TARGET, self::restVerifyOk());

        // panel_retryable: backoff nie wyleczy sesji — robi to keepalive.
        self::assertSame([false, 'panel_change_failed', false], [$out['success'], $out['code'] ?? null, $out['retryable'] ?? null]);
    }

    /* ===================================================================== *
     * C. Selekcja fallbacku w handle() (REST → panel)
     * ===================================================================== */

    public function testC1DefinitiveHttp400And404SkipPanel(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->script('PUT', '/orders/' . self::ORDER . '/status/', 400, '{}');

        $out = $this->op->handle($this->job());
        self::assertSame('invalid_status_upstream', $out['code']);
        self::assertCount(0, $this->panel->requests, '400 = definitywne, BEZ panelu');

        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->script('PUT', '/orders/' . self::ORDER . '/status/', 404, '{}');

        $out = $this->op->handle($this->job());
        self::assertSame('order_not_found', $out['code']);
        self::assertCount(0, $this->panel->requests, '404 = definitywne, BEZ panelu');
    }

    public function testC2Http503FallsBackAndSucceedsViaPanel(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}'); // de-dup przed PUT
        $this->http->script('PUT', '/orders/' . self::ORDER . '/status/', 503, '{}');
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 500, ''); // weryfikacja REST martwa
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 200, 'body' => '']);
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::changed()]);

        $out = $this->op->handle($this->job());

        self::assertSame([true, 'panel', 'status_change_failed'], [
            $out['success'], $out['verifiedVia'], $out['fallbackFrom'] ?? null,
        ]);
        self::assertArrayNotHasKey('retryable', $out, 'sukces panelu = wynik finalny, bez retryu');
        self::assertSame(1, $this->putCount(), 'PUT się liczył');
    }

    public function testC3TransportFailurePanelDeadInheritsRetryable(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->failWith('PUT', '/orders/' . self::ORDER . '/status/', 'cURL error 28: timeout');
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 0, 'body' => '']);

        $out = $this->op->handle($this->job());

        self::assertSame(['panel_detail_failed', 'apilo_rest_unavailable'], [
            $out['code'] ?? null, $out['fallbackFrom'] ?? null,
        ]);
        self::assertTrue($out['retryable'] ?? false, 'retryable z awarii REST (backoff zostaje)');
    }

    public function testC2bHttp401FallsBackAndSucceedsViaPanel(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->script('PUT', '/orders/' . self::ORDER . '/status/', 401, '{}');
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 500, ''); // weryfikacja REST martwa
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::detail()]);
        $this->panel->script('GET', '/order/order/change-status/' . self::ORDER . '/9/', ['code' => 200, 'body' => '']);
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 200, 'body' => self::changed()]);

        $out = $this->op->handle($this->job());

        self::assertSame([true, 'status_change_failed'], [$out['success'], $out['fallbackFrom'] ?? null], '401 mimo braku retryu w REST idzie do panelu');
    }

    public function testC5Http429FallsBackRetryable(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->script('PUT', '/orders/' . self::ORDER . '/status/', 429, '{}');
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 0, 'body' => '']);

        $out = $this->op->handle($this->job());

        self::assertSame(['status_change_failed', true], [$out['fallbackFrom'] ?? null, $out['retryable'] ?? null], '429 = przejściowy, retryable dziedziczony');
    }

    public function testC7Http401PlusPanelDeadDoesNotInventRetry(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->always('PUT', '/orders/' . self::ORDER . '/status/', 401, '{}');
        $this->panel->script('GET', '/order/order/detail/' . self::ORDER . '/', ['code' => 0, 'body' => '']);

        $out = $this->op->handle($this->job());

        self::assertSame(['panel_detail_failed', 'status_change_failed'], [
            $out['code'] ?? null, $out['fallbackFrom'] ?? null,
        ]);
        self::assertArrayNotHasKey('retryable', $out, '401 REST nie był retrywalny + panel bez retryable → bez retryu');
    }

    public function testC6DryRunNeverTouchesPutOrPanel(): void
    {
        $this->http->script('GET', '/orders/' . self::ORDER . '/', 200, '{"status":7}');
        $this->http->always('PUT', '/orders/' . self::ORDER . '/status/', 503, '{}');

        $out = $this->op->handle($this->job(self::TARGET, dryRun: true));

        self::assertSame([true, true, 'dry_run_ok'], [$out['success'], $out['dryRun'] ?? null, $out['message']]);
        self::assertSame(0, $this->putCount(), 'ZERO PUT');
        self::assertCount(0, $this->panel->requests, 'ZERO panelu');
        self::assertSame([
            'method' => 'PUT',
            'path'   => '/rest/api/orders/' . self::ORDER . '/status/',
            'body'   => ['status' => 9],
            'from'   => 7,
        ], $out['wouldSubmit']);
    }
}
