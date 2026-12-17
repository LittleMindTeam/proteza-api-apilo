<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\PanelForm;
use ProtezaApi\Apilo\PaymentTypeOp;
use ProtezaApi\Tests\Apilo\FakeHttpClient;
use ProtezaApi\Tests\Apilo\FakePanelTransport;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Kontrakt `POST /orders/{id}/payment-type` (zmiana formy płatności przez
 * panel UI) — scenariusze portowane z `tests/payment-type-dryrun-test.php`.
 *
 * Zakres:
 *  - parser formularza (PanelForm) z fixture order-edit.html:
 *    disabled/submit/checkbox/multi-select/textarea/CSRF;
 *  - przebieg suchy 62→63: success + wouldSubmit, ZERO POST;
 *  - de-dupe already_set, brak opcji w formularzu, ściana 2FA
 *    (code=2fa_required), GET code 0 → edit_get_failed;
 *  - pełny zapis: 1 POST ( CSRF z formularza, bez pól disabled ),
 *    weryfikacja REST (verifiedVia: rest) i fallback UI (ui_form);
 *  - trasa REST: walidacje 422 PRZED koleijką (zero jobów), błąd
 *    słownika 502/503, ?dry_run=1 inline, ?wait=1, async 202,
 *    Idempotency-Key (dedup) i powtórka PRZED padającym słownikiem.
 *
 * Zero sieci: panel przez FakePanelTransport, REST przez FakeHttpClient.
 */
final class PaymentTypeHttpTest extends TestCase
{
    private const MAP = '[{"id":61,"key":"PAYMENT_TYPE_BANK_TRANSFER","name":"Przelew bankowy"},'
        . '{"id":62,"key":"PAYMENT_TYPE_COD","name":"Pobranie"},'
        . '{"id":63,"key":"PAYMENT_TYPE_COD_COURIER","name":"Pobranie kurier"},'
        . '{"id":64,"key":"PAYMENT_TYPE_CASH_CARD","name":"Sklep stacjonarny"}]';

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

        $map = new MapCache(
            $this->rest,
            $this->h->settings,
            $this->h->clock,
            '/rest/api/orders/payment/map/',
            'cache.maps.payment',
            'payment',
            'Apilo zwróciło pustą mapę form płatności.',
        );
        $this->h->ctx->maps = ['payment' => $map];

        PaymentTypeOp::register($this->h->runner, $this->client(), $this->rest);
    }

    /* ======================= infrastruktura ============================== */

    private function client(?array $settings = null): ApiloClient
    {
        $settings = null === $settings ? $this->h->settings : new \ProtezaApi\Ports\Settings\ArraySettings($settings);
        return new ApiloClient($settings, $this->panel, $this->h->store, $this->h->gate, $this->h->clock);
    }

    private function op(?ApiloClient $client = null): PaymentTypeOp
    {
        return new PaymentTypeOp($client ?? $this->client(), $this->rest);
    }

    private static function fixture(string $name): string
    {
        $html = file_get_contents(__DIR__ . '/../fixtures/' . $name);
        self::assertNotFalse($html, 'brak fixture ' . $name);
        return (string) $html;
    }

    /** Formularz z zaznaczoną 62 (bieżący) i dostępną opcją 63. */
    private static function editForm(): string
    {
        return self::fixture('order-edit.html');
    }

    /** Formularz PO zapisie: 63 zaznaczona, 62 nadal dostępna. */
    private static function editFormSaved(): string
    {
        $html = self::editForm();
        $html = str_replace('value="62" selected="selected"', 'value="62"', $html);
        return str_replace('<option value="63">', '<option value="63" selected="selected">', $html);
    }

    /** Skrypt panelu: GET edycji → POST zapisu → (opcjonalnie) GET kontrolny. */
    private function scriptFlow(?string $verifyBody = null, int $postCode = 200): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => $postCode, 'body' => '']);
        if (null !== $verifyBody) {
            $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => $verifyBody]);
        }
    }

    private function handle(int $type, bool $dry = false): array
    {
        return $this->op()->handle([
            'order_id' => self::ORDER,
            'payload'  => ['paymentType' => $type, 'dry_run' => $dry],
        ]);
    }

    /* ======================= A. parser formularza ======================== */

    public function testParserExtractsOrderFormFromFixture(): void
    {
        $fields = PanelForm::extractOrderFormFields(self::editForm());

        self::assertSame('csrf-edit-abc123', $fields['order[_token]'], 'CSRF z hidden inputa');
        self::assertSame('999999123', $fields['order[id]']);
        self::assertSame('62', $fields['order[paymentType]'], 'zaznaczona opcja selecta');
        self::assertSame('Jan Kowalski', $fields['order[clientName]']);
        self::assertSame('1', $fields['order[confirm]'], 'checkbox z checked');
        self::assertSame('Prosimy o ostrożne pakowanie.', $fields['order[comment]'], 'textarea trim');
        self::assertSame(['vip'], $fields['order[tags][]'], 'multi-select = lista');

        self::assertArrayNotHasKey('order[secret]', $fields, 'pole disabled nie trafia do payloadu');
        self::assertArrayNotHasKey('order[button]', $fields, 'submit nie jest polem formularza');
        self::assertArrayNotHasKey('order[sendEmail]', $fields, 'checkbox bez checked = brak');

        self::assertSame([], PanelForm::extractOrderFormFields('<p>bez formularza</p>'), 'obcięcie bez znaczników');
    }

    public function testHasPaymentOptionPresence(): void
    {
        $html = self::editForm();
        self::assertTrue(PanelForm::hasPaymentOption($html, 62));
        self::assertTrue(PanelForm::hasPaymentOption($html, 63));
        self::assertFalse(PanelForm::hasPaymentOption($html, 999), 'nieistniejąca opcja');
        self::assertFalse(PanelForm::hasPaymentOption('<html>inne</html>', 62));
    }

    /* ======================= B. przepływ operacji ======================== */

    public function testGuardNotConfiguredWithoutPanelSettings(): void
    {
        $bare = new PaymentTypeOp(
            $this->client(['apilo' => ['api_endpoint' => 'https://api.apilo.example']]),
            $this->rest
        );

        $out = $bare->handle(['order_id' => self::ORDER, 'payload' => ['paymentType' => 63]]);

        self::assertFalse($out['success']);
        self::assertSame('not_configured', $out['message']);
        self::assertCount(0, $this->panel->requests, 'zero żądań bez konfiguracji panelu');
    }

    public function testDryRunBuildsWouldSubmitWithoutPost(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);

        $out = $this->handle(63, dry: true);

        self::assertTrue($out['success']);
        self::assertTrue($out['dryRun']);
        self::assertSame('dry_run_ok', $out['message']);
        self::assertSame(62, $out['wouldSubmit']['from']);
        self::assertSame(63, $out['wouldSubmit']['to']);
        self::assertSame('order[paymentType]', $out['wouldSubmit']['field']);
        self::assertSame('https://panel.example.pl/order/order/edit/' . self::ORDER . '/', $out['wouldSubmit']['action']);
        self::assertTrue($out['wouldSubmit']['csrfPresent']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu w dry-run');
        self::assertSame(1, $this->panel->countRequests('GET', '/order/order/edit/'));
    }

    public function testAlreadySetInFormSkipsSave(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);

        $out = $this->handle(62); // formularz już ma 62

        self::assertTrue($out['success']);
        self::assertSame('already_set_in_form', $out['message']);
        self::assertTrue($out['updated'], 'kontrakt: updated=true w stanie docelowym');
        self::assertSame(62, $out['paymentType']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'de-dupe: zero zapisu');
    }

    public function testDryRunAlreadySetReportsUpdatedFalse(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);

        $out = $this->handle(62, dry: true);

        self::assertTrue($out['success']);
        self::assertSame('already_set_in_form', $out['message']);
        self::assertFalse($out['updated'], 'podgląd nie zmienia stanu');
    }

    public function testPaymentOptionMissingWhenOptionRemoved(): void
    {
        // Opcja 63 usunięta z formularza (klient skasował ją w panelu).
        $form = str_replace('<option value="63">Pobranie kurier</option>', '', self::editForm());
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => $form]);

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('payment_option_missing:63', $out['message']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'brak opcji: zero zapisu');
    }

    public function test2faWallSetsCodeRequired(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::fixture('two-factor.html')]);

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('2fa_required', $out['code']);
        self::assertSame(ApiloClient::message2faWall(), $out['message']);
        self::assertCount(1, $this->panel->requests, 'ściana bez re-loginu');
    }

    public function testEditGetFailedOnTransportError(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 0, 'body' => '']);

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('edit_get_failed', $out['message']);
        self::assertArrayNotHasKey('code', $out, 'bramka nie zamknięta = brak 2fa_required');
    }

    public function testFullSaveVerifiedViaRest(): void
    {
        $this->scriptFlow();
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":63}');

        $out = $this->handle(63);

        self::assertTrue($out['success']);
        self::assertTrue($out['updated']);
        self::assertSame('updated', $out['message']);
        self::assertSame('rest', $out['verifiedVia']);
        self::assertSame(63, $out['paymentType']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'), 'dokładnie jeden POST');

        // Payload zapisu: podmiana + CSRF + order[button], bez pól disabled/submit.
        $post = null;
        foreach ($this->panel->requests as $r) {
            if ('POST' === $r['method']) {
                $post = $r;
                break;
            }
        }
        self::assertNotNull($post);
        self::assertSame('https://panel.example.pl/order/order/edit/' . self::ORDER . '/', $post['url']);
        self::assertSame('63', $post['post']['order[paymentType]']);
        self::assertSame('', $post['post']['order[button]'], 'submit button dodany pustawy');
        self::assertSame('csrf-edit-abc123', $post['post']['order[_token]'], 'CSRF zachowany');
        self::assertArrayHasKey('order[confirm]', $post['post'], 'zaznaczony checkbox wysłany');
        self::assertArrayNotHasKey('order[secret]', $post['post'], 'pole disabled NIE wysłane');
        self::assertSame(['vip'], $post['post']['order[tags][]']);
    }

    public function testSaveHttpErrorMapsCode(): void
    {
        $this->scriptFlow(null, 500);

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('save_http_500', $out['message']);
        self::assertSame(0, $this->http->countRequests('GET', '/rest/api/orders/'), 'bez zapisu nie ma weryfikacji');
    }

    public function testVerifyFallsBackToUiForm(): void
    {
        $this->scriptFlow(self::editFormSaved());
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 500, '{}');

        $out = $this->handle(63);

        self::assertTrue($out['success']);
        self::assertSame('updated', $out['message']);
        self::assertSame('ui_form', $out['verifiedVia'], 'REST padł → kontrola formularzem');
        self::assertSame(2, $this->panel->countRequests('GET', '/order/order/edit/'), 'GET edycji + GET kontrolny');
    }

    public function testMismatchAfterSaveUiWhenUiStillShowsOldType(): void
    {
        $this->scriptFlow(self::editForm()); // formularz wciąż ze starą 62
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 500, '{}');

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('mismatch_after_save_ui', $out['message']);
        self::assertNull($out['verifiedVia'], 'niepotwierdzone = bez via');
        self::assertSame(62, $out['paymentType'], 'widoczna wartość po zapisie');
    }

    public function testMismatchAfterSaveWhenRestDisagreesAndUiUnavailable(): void
    {
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);
        $this->panel->script('POST', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => '']);
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 0, 'body' => '']);
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":62}');

        $out = $this->handle(63);

        self::assertFalse($out['success']);
        self::assertSame('mismatch_after_save', $out['message'], 'REST rozstrzyga: 200, ale inny typ');
        self::assertNull($out['verifiedVia'], 'niepotwierdzone = bez via');
    }

    /* ======================= C. trasa REST =============================== */

    /** @return array{0:int, 1:array} */
    private function post(array $json, string $query = '', array $headers = []): array
    {
        return $this->h->request(
            'POST',
            '/orders/' . self::ORDER . '/payment-type' . $query,
            $this->h->authed(['json' => $json, 'headers' => $headers])
        );
    }

    public function testRouteValidationsHappenBeforeQueue(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);

        $bad = [
            'brak pola'     => [[], 'invalid_payment_type'],
            'float 62.5'    => [['paymentType' => 62.5], 'invalid_payment_type'],
            'bool true'     => [['paymentType' => true], 'invalid_payment_type'],
            'array'         => [['paymentType' => [62]], 'invalid_payment_type'],
            'same spacje'   => [['paymentType' => '  '], 'invalid_payment_type'],
            '62abc'         => [['paymentType' => '62abc'], 'unknown_payment_type'],
            '777 nie ma'    => [['paymentType' => 777], 'unknown_payment_type'],
            '5000 znaków'   => [['paymentType' => str_repeat('x', 5000)], 'unknown_payment_type'],
        ];

        foreach ($bad as $label => [$json, $code]) {
            [$status, $body] = $this->post($json);
            self::assertSame(422, $status, $label);
            self::assertSame($code, $body['error']['code'] ?? '', $label);
            if ('5000 znaków' === $label) {
                self::assertLessThan(
                    250,
                    mb_strlen((string) ($body['error']['message'] ?? '')),
                    'komunikat ucięty (shown = 120 znaków)'
                );
            }
        }

        // Id zamówienia walidowane PRZED słownikiem.
        [$status, $body] = $this->h->request(
            'POST',
            '/orders/@@invalid@@/payment-type',
            $this->h->authed(['json' => ['paymentType' => 62]])
        );
        self::assertSame(422, $status);
        self::assertSame('invalid_order_id', $body['error']['code']);

        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'walidacja przed koleijką');
        self::assertCount(0, $this->panel->requests, 'walidacja przed panelem');
    }

    public function testRouteWithoutDictionaryIs503(): void
    {
        $this->h->ctx->maps = null;

        [$status, $body] = $this->post(['paymentType' => 62]);

        self::assertSame(503, $status);
        self::assertSame('apilo_rest_unavailable', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()));
    }

    public function testRouteDictionaryFailureIs502(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 500, '{}');

        [$status, $body] = $this->post(['paymentType' => 62]);

        self::assertSame(502, $status);
        self::assertSame('payment_map_failed', $body['error']['code']);
        self::assertSame(0, array_sum($this->h->jobs->stateCounts()), 'bez mapy nie ma joba');
    }

    public function testRouteDryRunIsInlineWithoutSave(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);
        $this->panel->script('GET', '/order/order/edit/' . self::ORDER . '/', ['code' => 200, 'body' => self::editForm()]);

        [$status, $body] = $this->post(['paymentType' => 63], '?dry_run=1');

        self::assertSame(200, $status);
        self::assertSame('payment-type', $body['operation']);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['dryRun']);
        self::assertSame('dry_run_ok', $body['result']['message']);
        self::assertSame(63, $body['result']['wouldSubmit']['to']);
        self::assertSame(0, $this->panel->countRequests('POST', '/order/order/edit/'), 'ZERO zapisu');
    }

    public function testRouteWaitRealFlow(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);
        $this->scriptFlow();
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":63}');

        [$status, $body] = $this->post(['paymentType' => 63], '?wait=1');

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertSame('updated', $body['result']['message']);
        self::assertSame('rest', $body['result']['verifiedVia']);
        self::assertSame(1, $this->panel->countRequests('POST', '/order/order/edit/'));
    }

    public function testRouteAsyncReturns202(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);
        $this->scriptFlow();
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":63}');

        [$status, $body] = $this->post(['paymentType' => 63]);

        self::assertSame(202, $status);
        self::assertNotEmpty($body['jobId']);
        self::assertSame('payment-type', $body['operation']);
        // Bez spawnera w harnessze async dogrywa się inline (jak produkcyjny
        // fallback) — po odpowiedzi job jest wykonany.
        self::assertSame('done', $body['state']);
        self::assertSame('updated', $body['result']['message']);
    }

    public function testIdempotencyKeyDedupsSameRequest(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);
        $this->scriptFlow();
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":63}');
        $opts = ['Idempotency-Key' => 'IDEM-PT-A'];

        [$s1, $first] = $this->post(['paymentType' => 63], '?wait=1', $opts);
        $panelCalls = count($this->panel->requests);

        [$s2, $second] = $this->post(['paymentType' => 63], '?wait=1', $opts);

        self::assertSame(200, $s1);
        self::assertSame(200, $s2);
        self::assertSame($first['jobId'], $second['jobId'], 'powtórka nie tworzy drugiego joba');
        self::assertSame('updated', $second['result']['message'], 'wynik oryginału nietknięty');
        self::assertCount($panelCalls, $this->panel->requests, 'ZERO nowych żądań do panelu');
    }

    public function testReplayWinsOverFailingDictionary(): void
    {
        $this->http->always('GET', '/rest/api/orders/payment/map/', 200, self::MAP);
        $this->scriptFlow();
        $this->http->script('GET', '/rest/api/orders/' . self::ORDER . '/', 200, '{"paymentType":63}');
        $opts = ['Idempotency-Key' => 'IDEM-PT-B'];

        [$s1, $first] = $this->post(['paymentType' => 63], '?wait=1', $opts);
        self::assertSame(200, $s1);
        self::assertSame('done', $first['state']);

        // Słownik pada: warstwy skasowane, zapamiętany błąd w backoffie.
        $this->h->settings->delete('cache.maps.payment');
        $this->h->settings->delete('cache.maps.payment_last');
        $this->h->settings->set('cache.maps.payment_fail', [
            'code'    => 'payment_map_failed',
            'http'    => 502,
            'message' => 'Apilo zwróciło HTTP 500.',
            'at'      => $this->h->clock->now(),
        ]);
        $this->http->always('GET', '/rest/api/orders/payment/map/', 500, '{}');

        // Powtórka z tym samym kluczem WRACA do oryginalnego wyniku,
        // zamiast 502 z padającego słownika.
        [$s2, $second] = $this->post(['paymentType' => 63], '?wait=1', $opts);

        self::assertSame(200, $s2, 'replay przed resolve');
        self::assertSame($first['jobId'], $second['jobId']);
        self::assertSame('updated', $second['result']['message']);
    }
}
