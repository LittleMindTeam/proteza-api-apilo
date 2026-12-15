<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Tests\Support\HttpHarness;

/** Sesja: /session/status, /session/2fa (bramka → rate-limit → seam), /session/unblock. */
final class SessionRoutesTest extends TestCase
{
    public function testSessionStatusShowsNotConfigured(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/session/status', $h->authed());

        self::assertSame(200, $status);
        self::assertSame('not_configured', $body['state']);
        self::assertFalse($body['configured']);
        self::assertSame('missing', $body['credentials']);
        self::assertArrayHasKey('gate', $body);
        self::assertArrayHasKey('rejects', $body['gate'], 'za auth pełne pole gate');
    }

    public function testSessionStatusWithProbeSeam(): void
    {
        $h = HttpHarness::make([
            'settings' => [
                'apilo' => ['ui_login' => 'agent', 'ui_password' => 'x', 'panel_base' => 'https://panel.example.pl'],
            ],
            'probe' => static fn (): array => ['result' => 'alive', 'state' => 'active'],
        ]);
        $body = $h->request('GET', '/session/status?probe=1', $h->authed())[1];

        self::assertTrue($body['configured']);
        self::assertSame('panel.example.pl', $body['panel']);
        self::assertSame('alive', $body['probe']['result']);
    }

    public function testTwoFactorRejectsBadCodeBeforeEverything(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '12ab']]));

        self::assertSame(422, $status);
        self::assertSame('invalid_code', $body['error']['code']);
    }

    /** Bramka PRzed rate-limitem: zamknięta bramka nie zużywa próby. */
    public function testClosedGateDoesNotConsumeRateLimitAttempts(): void
    {
        $attempts = 0;
        $h = HttpHarness::make([
            'settings' => ['limits' => ['twofa' => [10, 600]]],
            'twoFactor' => static function () use (&$attempts): array {
                $attempts++;
                return ['success' => false, 'code' => 'apilo_2fa_failed', 'gateOutcome' => 'none'];
            },
        ]);

        // zamykamy bramkę cooldownem i strzelamy 5 razy — wszystko 429 z bramki
        $h->settings->set(SessionGate::COOLDOWN_KEY, $h->clock->now() + 300);
        for ($i = 0; $i < 5; $i++) {
            [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));
            self::assertSame(429, $status);
            self::assertSame('login_cooldown', $body['error']['code']);
            self::assertGreaterThan(0, $body['error']['nextAttemptAt']);
        }
        self::assertSame(0, $attempts, 'żadnego kontaktu z seamem przy zamkniętej bramce');

        // otwieramy bramkę — powinno zostać pełnych 10 prób (te 5 nie liczyło się)
        $h->settings->delete(SessionGate::COOLDOWN_KEY);
        for ($i = 0; $i < 10; $i++) {
            [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));
            self::assertSame(422, $status, 'próba #' . ($i + 1) . ' powinna przejść do seamu');
        }
        self::assertSame(10, $attempts);

        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));
        self::assertSame(429, $status);
        self::assertSame('too_many_attempts', $body['error']['code']);
    }

    public function testTwoFactorSuccessResetsAttempts(): void
    {
        $h = HttpHarness::make([
            'settings' => ['limits' => ['twofa' => [1, 600]]],
            'twoFactor' => static fn (): array => ['success' => true, 'state' => 'active'],
        ]);

        // limit 1 na okno — gdyby sukces nie kasował licznika, druga próba
        // musiałaby dostać 429
        $first = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));
        $second = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));

        self::assertSame(200, $first[0]);
        self::assertSame('active', $first[1]['state']);
        self::assertSame(200, $second[0], 'udane logowanie skasowało licznik prób');
        self::assertSame('active', $h->settings->get('session.state'));
    }

    public function testTwoFactorRejectIncrementsGateCounter(): void
    {
        $h = HttpHarness::make([
            'twoFactor' => static fn (): array => [
                'success' => false, 'code' => 'login_failed', 'gateOutcome' => 'reject',
            ],
        ]);
        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));

        self::assertSame(401, $status);
        self::assertSame('login_failed', $body['error']['code']);

        $gate = $h->gate->status();
        self::assertSame(1, $gate['rejects'], 'Apilo odrzuciło → licznik reject rośnie');
        self::assertSame($h->clock->now() + 300, $gate['cooldownUntil']);
    }

    public function testTwoFactorInfraFailureSetsCooldownWithoutCounter(): void
    {
        $h = HttpHarness::make([
            'twoFactor' => static fn (): array => [
                'success' => false, 'code' => 'login_unavailable', 'gateOutcome' => 'infra',
            ],
        ]);
        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));

        self::assertSame(503, $status);
        self::assertSame('login_unavailable', $body['error']['code']);

        $gate = $h->gate->status();
        self::assertSame(0, $gate['rejects'], 'infra NIE rusza licznika reject');
        self::assertSame($h->clock->now() + 300, $gate['cooldownUntil']);
    }

    public function testTwoFactorWithoutSeamIs503AndKeepsGateOpen(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/session/2fa', $h->authed(['json' => ['code' => '123456']]));

        self::assertSame(503, $status);
        self::assertSame('login_unavailable', $body['error']['code']);
        self::assertTrue($h->gate->status()['allowed'], 'brak seamu to nie była próba — bramka otwarta');
    }

    public function testUnblockRequiresConfirmation(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/session/unblock', $h->authed(['json' => []]));

        self::assertSame(422, $status);
        self::assertSame('confirm_required', $body['error']['code']);
    }

    public function testUnblockClearsBlockedState(): void
    {
        $h = HttpHarness::make();
        $h->settings->set(SessionGate::BLOCKED_KEY, $h->clock->now() + 86400);
        $h->settings->set(SessionGate::REJECTS_KEY, 6);

        [$status, $body] = $h->request('POST', '/session/unblock', $h->authed(['json' => ['confirm' => 'unblock']]));

        self::assertSame(200, $status);
        self::assertTrue($body['gate']['allowed']);
        self::assertFalse($body['gate']['blocked']);
        self::assertSame(0, $body['gate']['rejects']);
        self::assertCount(1, $h->mailer->sent, 'odblokowanie zostawia alert');
    }
}
