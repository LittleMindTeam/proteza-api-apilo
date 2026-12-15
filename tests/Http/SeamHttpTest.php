<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Tests\Apilo\FakePanelTransport;
use ProtezaApi\Tests\Apilo\FakeSmsSource;
use ProtezaApi\Tests\Apilo\PanelFixtures;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * Integracja: PRAWDZIWE seamy ApiloClient podpięte pod Ctx — /session/2fa,
 * /session/status?probe=1 i auto-handshake keepalive przez transport z skill
 * (bez cURL, bez sieci).
 */
final class SeamHttpTest extends TestCase
{
    /** Buduje harness z żywym klientem Apilo (creds + seamy w Ctx). */
    private function harness(?FakePanelTransport $transport = null): array
    {
        $h = HttpHarness::make();
        $h->settings->set('apilo.ui_login', 'agent@example.test');
        $h->settings->set('apilo.ui_password', 'sekret');
        $h->settings->set('apilo.panel_base', 'https://panel.example.pl');

        $transport ??= new FakePanelTransport();
        $client = new ApiloClient($h->settings, $transport, $h->store, $h->gate, $h->clock);
        $h->ctx->twoFactor = [$client, 'twoFactor'];
        $h->ctx->probe = [$client, 'probe'];

        return [$h, $client, $transport];
    }

    public function testTwoFactorOverHttpFullSuccess(): void
    {
        [$h, , $t] = $this->harness();
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2', 'auth-x')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));

        self::assertSame(200, $status);
        self::assertSame('active', $body['state']);
        self::assertSame('active', $h->settings->get('session.state'));
        $gate = $h->gate->status();
        self::assertTrue($gate['allowed']);
        self::assertSame(0, $gate['rejects']);
        self::assertFalse($h->settings->has(SessionGate::COOLDOWN_KEY), 'sukces kasuje cooldown');
    }

    public function testTwoFactorOverHttpInvalidCodeHitsGateReject(): void
    {
        [$h, , $t] = $this->harness();
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);

        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '999999']]));

        self::assertSame(422, $status);
        self::assertSame('invalid_code', $body['error']['code']);
        $gate = $h->gate->status();
        self::assertSame(1, $gate['rejects'], 'gateOutcome=reject → licznik rośnie');
        self::assertSame($h->clock->now() + SessionGate::REJECT_COOLDOWNS[0], $gate['cooldownUntil']);
    }

    public function testSessionStatusProbeUsesRealClient(): void
    {
        [$h, , $t] = $this->harness();
        $t->always('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        [$status, $body] = $h->request('GET', '/session/status?probe=1', $h->authed());

        self::assertSame(200, $status);
        self::assertSame('dead', $body['probe']['result']);
        self::assertSame('expired', $body['probe']['state']);
        self::assertSame('expired', $body['state'], 'sonda odświeżyła stan sesji');
        self::assertTrue($body['configured']);
    }

    public function testInternalProbeAutoHandshakeWithoutBridgeFailsCodeRequired(): void
    {
        [$h, , $t] = $this->harness();
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]); // sonda: dead
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]); // handshake: login
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);

        [$status, $body] = $h->request('POST', '/internal/session/probe', $h->internal());

        self::assertSame(200, $status);
        self::assertSame('dead', $body['result']);
        self::assertTrue($body['handshake']['attempted']);
        self::assertFalse($body['handshake']['success']);
        self::assertSame('code_required', $body['handshake']['code']);
        self::assertSame(0, $h->gate->status()['rejects'], 'code_required = infra, nie reject');
        self::assertSame(
            $h->clock->now() + SessionGate::INFRA_COOLDOWN,
            $h->settings->get(SessionGate::COOLDOWN_KEY),
            'infra daje cooldown, nie blokadę'
        );
    }

    public function testInternalProbeAutoHandshakeWithSmsBridgeSucceeds(): void
    {
        [$h, $client, $t] = $this->harness();
        $source = new FakeSmsSource();
        $source->add('Apilo', 'kod weryfikacyjny to 777888', $h->clock->now() - 3);
        $client->setSmsBridge(new SmsOtpBridge($source, $h->settings, $h->clock));

        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]); // sonda: dead
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::dashboard()]);
        // kolejne sondy: panel wciąż pokazuje ścianę (jar w fake nie rośnie)
        $t->always('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        [$status, $body] = $h->request('POST', '/internal/session/probe', $h->internal());

        self::assertSame(200, $status);
        self::assertTrue($body['handshake']['attempted']);
        self::assertTrue($body['handshake']['success'], 'auto-handshake z mostem SMS domknął logowanie');
        self::assertSame('active', $h->settings->get('session.state'));
        self::assertTrue($h->gate->status()['allowed']);

        // druga sonda w oknie throttle → ZERO SMS, zero żądań
        $count = count($t->requests);
        $second = $h->request('POST', '/internal/session/probe', $h->internal())[1];
        self::assertFalse($second['handshake']['attempted']);
        self::assertSame('throttled', $second['handshake']['code']);
        self::assertCount($count + 1, $t->requests, 'doszła tylko sonda — zero żądań handshakeu');
    }

    /** Auto-handshake przy ZAMKNIĘTEJ bramce = zero żądań do panelu. */
    public function testInternalProbeHandshakeRefusedByGate(): void
    {
        [$h, , $t] = $this->harness();
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]); // sonda: dead
        $h->settings->set(SessionGate::COOLDOWN_KEY, $h->clock->now() + 300);

        [$status, $body] = $h->request('POST', '/internal/session/probe', $h->internal());

        self::assertSame(200, $status);
        self::assertTrue($body['handshake']['attempted']);
        self::assertFalse($body['handshake']['success']);
        self::assertSame('login_cooldown', $body['handshake']['code']);
        self::assertCount(1, $t->requests, 'tylko sonda — handshake nie dotknął panelu');
    }
}
