<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * ApiloClient: logowanie, sonda, handshake 2FA, re-login — port z wtyczki
 * na PanelTransportInterface (skrypt zamiast cURL).
 */
final class ApiloClientTest extends TestCase
{
    private ArraySettings $settings;
    private FakeClock $clock;
    private FakePanelTransport $transport;
    private SessionStore $store;
    private SessionGate $gate;
    private ApiloClient $client;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings([
            'apilo' => [
                'ui_login'    => 'agent@example.test',
                'ui_password' => 'sekret',
                'panel_base'  => 'https://panel.example.pl/',
            ],
        ]);
        $this->clock = new FakeClock();
        $this->transport = new FakePanelTransport();
        $this->store = new SessionStore($this->settings);
        $this->gate = new SessionGate($this->settings, $this->clock);
        $this->client = new ApiloClient(
            $this->settings,
            $this->transport,
            $this->store,
            $this->gate,
            $this->clock,
        );
        // sesja z poprzedniego przebiegu — reprobe sonduje odświeżony jar
        $this->settings->set($this->store->optionKey('agent@example.test'), 'JAR-SESSION');
    }

    /* ---------------------------------------------------------------- *
     * Detekcja ścian (czyste funkcje)
     * ---------------------------------------------------------------- */

    public function testLooksLikeLoginPageByRedirectOrBody(): void
    {
        self::assertTrue(ApiloClient::looksLikeLoginPage('', 'https://panel.example.pl/authorization/login'));
        self::assertTrue(ApiloClient::looksLikeLoginPage('<input name="_password">', ''));
        self::assertFalse(ApiloClient::looksLikeLoginPage(PanelFixtures::dashboard(), 'https://panel.example.pl/dashboard'));
        self::assertFalse(ApiloClient::looksLikeLoginPage(PanelFixtures::twofaPage(), ''));
    }

    public function testLooksLike2faPageByRedirectOrBody(): void
    {
        self::assertTrue(ApiloClient::looksLike2faPage('', 'https://panel.example.pl/authorization/2fa/'));
        self::assertTrue(ApiloClient::looksLike2faPage(PanelFixtures::twofaPage(), ''));
        self::assertFalse(ApiloClient::looksLike2faPage(PanelFixtures::loginPage(), ''));
        self::assertFalse(ApiloClient::looksLike2faPage(PanelFixtures::dashboard(), ''));
    }

    public function testNeedsReloginMatrix(): void
    {
        // ściana login → warto
        self::assertTrue(ApiloClient::needsRelogin(200, PanelFixtures::loginPage(), ''));
        // puste 200 (sesja padła bez treści) → warto
        self::assertTrue(ApiloClient::needsRelogin(200, '', ''));
        // ściana 2FA → NIE (re-login i tak ląduje na 2FA)
        self::assertFalse(ApiloClient::needsRelogin(200, PanelFixtures::twofaPage(), ''));
        // błąd sieci / 404 / 5xx → NIE (re-login wykopnąłby sesję)
        self::assertFalse(ApiloClient::needsRelogin(0, '', ''));
        // 500 z treścią NIEbędącą ścianą (page błędu) → nie ponawiamy
        self::assertFalse(ApiloClient::needsRelogin(500, 'Internal Server Error', ''));
        // zdrowa treść → NIE
        self::assertFalse(ApiloClient::needsRelogin(200, PanelFixtures::dashboard(), ''));
    }

    public function testExtractInputValueAndAttr(): void
    {
        $html = '<input type="hidden" name="_csrf_token" value="abc&amp;123" />';
        self::assertSame('abc&123', ApiloClient::extractInputValue($html, '_csrf_token'));
        self::assertSame('', ApiloClient::extractInputValue($html, '_brak'));
        self::assertSame("v", ApiloClient::attr('<input value=\'v\'>', 'value'));
    }

    public function testGateOutcomeMapping(): void
    {
        self::assertSame('ok', ApiloClient::gateOutcome(''));
        self::assertSame('reject', ApiloClient::gateOutcome('login_failed'));
        self::assertSame('reject', ApiloClient::gateOutcome('invalid_code'));
        self::assertSame('none', ApiloClient::gateOutcome('not_configured'));
        self::assertSame('none', ApiloClient::gateOutcome('cookie_temp_failed'));
        self::assertSame('infra', ApiloClient::gateOutcome('csrf_missing'));
        self::assertSame('infra', ApiloClient::gateOutcome('sms_timeout'));
        self::assertSame('infra', ApiloClient::gateOutcome('login_unavailable'));
    }

    /* ---------------------------------------------------------------- *
     * login()
     * ---------------------------------------------------------------- */

    public function testLoginSuccessSetsActiveState(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->withSession(
            fn ($c) => $c->login('https://panel.example.pl', 'agent@example.test', 'sekret')
        );

        self::assertTrue($out['success']);
        self::assertSame('', $out['wall']);
        self::assertSame('active', $this->settings->get('session.state'));
        // POST wysłany z CSRF z formularza
        $post = $this->transport->requests[1]['post'];
        self::assertSame('csrf-login', $post['_csrf_token']);
        self::assertSame('sekret', $post['_password']);
    }

    public function testLoginRejectedWallLogin(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        $out = $this->client->withSession(fn ($c) => $c->login('https://panel.example.pl', 'a', 'b'));

        self::assertFalse($out['success']);
        self::assertSame('login', $out['wall']);
        self::assertSame('expired', $this->settings->get('session.state'));
        self::assertSame('reject', ApiloClient::loginGateOutcome($out));
    }

    public function testLoginWall2faSetsNeed2fa(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);

        $out = $this->client->withSession(fn ($c) => $c->login('https://panel.example.pl', 'a', 'b'));

        self::assertFalse($out['success']);
        self::assertSame('2fa', $out['wall']);
        self::assertSame('need_2fa', $this->settings->get('session.state'));
        // ściana 2FA = codzienny stan po nocnym wygaśnięciu → NIE reject
        self::assertSame('ok', ApiloClient::loginGateOutcome($out));
    }

    public function testLoginWithoutCsrfFails(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->withSession(fn ($c) => $c->login('https://panel.example.pl', 'a', 'b'));

        self::assertFalse($out['success']);
        self::assertStringContainsString('CSRF', $out['message']);
        // brak weryfikacji przez Apilo → infra, nie reject
        self::assertSame('infra', ApiloClient::loginGateOutcome($out));
    }

    public function testLoginHttpErrorFails(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 500, 'body' => 'oops']);

        $out = $this->client->withSession(fn ($c) => $c->login('https://panel.example.pl', 'a', 'b'));

        self::assertFalse($out['success']);
        self::assertSame('infra', ApiloClient::loginGateOutcome($out));
    }

    /* ---------------------------------------------------------------- *
     * sessionAlive() / probe()
     * ---------------------------------------------------------------- */

    public function testProbeDeadWhenLoginWallServed(): void
    {
        $this->transport->always('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        self::assertSame('dead', $this->client->sessionAlive());
        self::assertSame('expired', $this->settings->get('session.state'));
    }

    public function testProbeAliveKeepsSession(): void
    {
        $this->transport->always('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $probe = $this->client->probe();

        self::assertSame('alive', $probe['result']);
        self::assertSame('active', $probe['state']);
    }

    public function testProbeNotConfigured(): void
    {
        $settings = new ArraySettings();
        $client = new ApiloClient($settings, $this->transport, $this->store, $this->gate, $this->clock);

        $probe = $client->probe();

        self::assertSame('not_configured', $probe['result']);
        self::assertSame('not_configured', $probe['state']);
    }

    public function testProbeCookieTempFailed(): void
    {
        $this->transport->failBegin = true;

        self::assertSame('cookie_temp_failed', $this->client->sessionAlive());
        // brak jara = brak kontaktu — stan się nie zmienia
        self::assertNull($this->settings->get('session.state', null));
    }

    /* ---------------------------------------------------------------- *
     * twoFactor() — seam 2FA
     * ---------------------------------------------------------------- */

    public function testTwoFactorFullHandshakeSuccess(): void
    {
        $t = $this->transport;
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2', 'auth-x', '1')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->twoFactor('123456');

        self::assertTrue($out['success']);
        self::assertSame('', $out['code']);
        self::assertSame('ok', $out['gateOutcome']);
        self::assertSame('two_factor_verified', $out['message']);
        self::assertSame('active', $this->settings->get('session.state'));

        // krok 4: wysłany kod + CSRF z kroku 2 + _trusted domyślne '1'
        $post = null;
        foreach ($t->requests as $r) {
            if ('POST' === $r['method'] && false !== strpos($r['url'], '2fa_check')) {
                $post = $r['post'];
            }
        }
        self::assertNotNull($post);
        self::assertSame('123456', $post['_auth_code']);
        self::assertSame('csrf-2', $post['_csrf_token']);
        self::assertSame('auth-x', $post['_auth']);
        self::assertSame('1', $post['_trusted']);
    }

    public function testTwoFactorAlreadyAuthenticatedWhenLoginReturnsSession(): void
    {
        // GET login zwraca dashboard brak CSRF → wall='' → probe sesji
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->twoFactor('123456');

        self::assertTrue($out['success']);
        self::assertSame('already_authenticated', $out['message']);
        self::assertSame('ok', $out['gateOutcome']);
    }

    public function testTwoFactorInvalidCodeWithReprobeLosing(): void
    {
        $t = $this->transport;
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);

        $out = $this->client->twoFactor('999999');

        self::assertFalse($out['success']);
        self::assertSame('invalid_code', $out['code']);
        self::assertSame('reject', $out['gateOutcome']);
        self::assertSame('need_2fa', $this->settings->get('session.state'));
        self::assertSame(1, $t->reloads, 'reprobe sonduje odświeżony jar');
    }

    public function testTwoFactorInvalidCodeButRaceWonByOtherHandshake(): void
    {
        $t = $this->transport;
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-1')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        // drugi handshake zdążył: po reloadie jara panel jest zalogowany
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->twoFactor('999999');

        self::assertTrue($out['success']);
        self::assertSame('already_authenticated', $out['message']);
        self::assertSame('ok', $out['gateOutcome']);
        self::assertSame('active', $this->settings->get('session.state'));
    }

    public function testTwoFactorRejectedPasswordIsReject(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        $out = $this->client->twoFactor('123456');

        self::assertFalse($out['success']);
        self::assertSame('login_failed', $out['code']);
        self::assertSame('reject', $out['gateOutcome']);
    }

    public function testTwoFactorInfraWhenLoginBrokenThenProbeFails(): void
    {
        // GET login padł (500) → wall='' → probe też 500 → login_unavailable
        $this->transport->script('GET', '/authorization/login/', ['code' => 500, 'body' => 'oops']);
        $this->transport->script('GET', '/authorization/login/', ['code' => 500, 'body' => 'oops']);

        $out = $this->client->twoFactor('123456');

        self::assertFalse($out['success']);
        self::assertSame('login_unavailable', $out['code']);
        self::assertSame('infra', $out['gateOutcome']);
    }

    public function testTwoFactorWallMissingIsInfra(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $this->transport->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->twoFactor('123456');

        self::assertSame('wall_missing', $out['code']);
        self::assertSame('infra', $out['gateOutcome']);
    }

    public function testTwoFactorCsrfMissingIsInfra(): void
    {
        $page = PanelFixtures::twofaPage('');
        // formularz bez CSRF (pusta wartość)
        $page = str_replace('value=""', '', $page);
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $this->transport->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => $page]);

        $out = $this->client->twoFactor('123456');

        self::assertSame('csrf_missing', $out['code']);
        self::assertSame('infra', $out['gateOutcome']);
    }

    public function testTwoFactorNotConfiguredIsNone(): void
    {
        $client = new ApiloClient(new ArraySettings(), $this->transport, $this->store, $this->gate, $this->clock);

        $out = $client->twoFactor('123456');

        self::assertFalse($out['success']);
        self::assertSame('not_configured', $out['code']);
        self::assertSame('none', $out['gateOutcome']);
    }

    public function testTwoFactorCookieTempFailedIsNone(): void
    {
        $this->transport->failBegin = true;

        $out = $this->client->twoFactor('123456');

        self::assertSame('cookie_temp_failed', $out['code']);
        self::assertSame('none', $out['gateOutcome']);
    }

    public function testTwoFactorEmptyCodeWithoutBridgeIsCodeRequired(): void
    {
        $this->transport->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $this->transport->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $this->transport->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);

        $out = $this->client->twoFactor(''); // '' = auto-handshake z keepalive

        self::assertSame('code_required', $out['code']);
        self::assertSame('infra', $out['gateOutcome']);
    }

    public function testTwoFactorEmptyCodeUsesSmsBridge(): void
    {
        $source = new FakeSmsSource();
        $now = $this->clock->now();
        $source->add('Apilo', 'Kod weryfikacyjny to 444555', $now - 5);
        $bridge = new SmsOtpBridge($source, $this->settings, $this->clock);
        $this->client->setSmsBridge($bridge);

        $t = $this->transport;
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);
        $t->script('POST', '2fa_check', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->twoFactor('');

        self::assertTrue($out['success']);
        foreach ($t->requests as $r) {
            if ('POST' === $r['method'] && false !== strpos($r['url'], '2fa_check')) {
                self::assertSame('444555', $r['post']['_auth_code'], 'kod z mostu SMS idzie do 2fa_check');
            }
        }
    }

    public function testTwoFactorSmsTimeoutIsInfra(): void
    {
        $bridge = new SmsOtpBridge(new FakeSmsSource(), $this->settings, $this->clock);
        $this->client->setSmsBridge($bridge);
        $this->settings->set('sms.wait_seconds', 0);

        $t = $this->transport;
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);
        $t->script('GET', '/authorization/2fa/', ['code' => 200, 'body' => PanelFixtures::twofaPage('csrf-2')]);

        $out = $this->client->twoFactor('');

        self::assertFalse($out['success']);
        self::assertSame('sms_timeout', $out['code']);
        self::assertSame('infra', $out['gateOutcome']);
        self::assertCount(3, $this->transport->requests, 'timeout kasuje bieg — zero POST 2fa_check');
    }

    /* ---------------------------------------------------------------- *
     * withSession + fetchPageWithRellogin
     * ---------------------------------------------------------------- */

    public function testWithSessionReportsCookieFailure(): void
    {
        $this->transport->failBegin = true;

        $out = $this->client->withSession(static fn (): array => ['success' => true]);

        self::assertFalse($out['success']);
        self::assertSame('cookie_temp_failed', $out['code']);
        self::assertCount(0, $this->transport->requests);
    }

    public function testWithSessionPersistsJarEvenWhenWorkFails(): void
    {
        // serwer „ustawia" ciastko sesji przy żądaniu
        $this->transport->serverJar = 'JAR-NEW';
        $this->transport->script('GET', '/x', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        try {
            $this->client->withSession(function ($client): void {
                $client->fetchPageWithRellogin('https://panel.example.pl/x');
                throw new \RuntimeException('boom');
            });
            self::fail('wyjątek z callbacku powinien przejść dalej');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        // persist jara ZAWSZE w finally — także po błędzie pracy
        self::assertSame(
            'JAR-NEW',
            $this->settings->get($this->store->optionKey('agent@example.test'), null)
        );
    }

    public function testFetchPageFreshSessionIsOk(): void
    {
        $this->transport->script('GET', 'https://panel.example.pl/orders', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertTrue($out['ok']);
        self::assertFalse($out['retried']);
        self::assertSame('', $out['gate']);
        self::assertSame(1, $this->transport->countRequests('GET', '/orders'));
    }

    public function testFetchPageReloginsOnceWhenSessionExpired(): void
    {
        $t = $this->transport;
        // 1) strona docelowa → ściana login
        $t->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        // 2) relogin: GET login + POST check
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-9')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::dashboard()]);
        // 3) ponowny GET strony docelowej
        $t->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::dashboard()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertTrue($out['ok']);
        self::assertTrue($out['retried']);
        self::assertSame('', $out['gate']);
        // bramka zamknięta po sukcesie — zero rejectów
        $gate = $this->gate->status();
        self::assertSame(0, $gate['rejects']);
        self::assertTrue($gate['allowed']);
    }

    public function testFetchPageSkipsReloginWhenStateNeed2fa(): void
    {
        $this->settings->set('session.state', 'need_2fa');
        $this->transport->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertFalse($out['ok']);
        self::assertFalse($out['retried']);
        self::assertTrue($out['on_2fa']);
        self::assertSame('need_2fa', $out['gate']);
        self::assertCount(1, $this->transport->requests, 'ścieżka bez żądań — zero POST /authorization/check/');
    }

    public function testFetchPageRefusedByGateCooldown(): void
    {
        $this->settings->set(SessionGate::COOLDOWN_KEY, $this->clock->now() + 300);
        $this->transport->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertSame('login_cooldown', $out['gate']);
        self::assertFalse($out['retried']);
        self::assertCount(1, $this->transport->requests, 'zamknięta bramka = zero kontaktu z panelem');
    }

    public function testFetchPageRelloginRejectedIncrementsGate(): void
    {
        $t = $this->transport;
        $t->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::loginPage()]);
        $t->script('GET', '/authorization/login/', ['code' => 200, 'body' => PanelFixtures::loginPage('csrf-9')]);
        $t->script('POST', '/authorization/check/', ['code' => 200, 'body' => PanelFixtures::loginPage()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertFalse($out['ok']);
        self::assertTrue($out['retried']);
        self::assertStringContainsString('login', $out['relogin_error']);
        $gate = $this->gate->status();
        self::assertSame(1, $gate['rejects'], 'Apilo odrzuciło hasło → licznik reject');
        self::assertFalse($gate['allowed'], 'rosnący cooldown');
    }

    public function testFetchPage2faWallDoesNotRetryLogin(): void
    {
        $this->transport->script('GET', '/orders', ['code' => 200, 'body' => PanelFixtures::twofaPage()]);

        $out = $this->client->withSession(fn ($client) => $client->fetchPageWithRellogin('https://panel.example.pl/orders'));

        self::assertFalse($out['ok']);
        self::assertTrue($out['on_2fa']);
        self::assertFalse($out['retried'], 'ściana 2FA nie uruchamia re-logowania');
        self::assertCount(1, $this->transport->requests);
    }
}
