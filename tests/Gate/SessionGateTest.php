<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Gate;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;
use ProtezaApi\Tests\Support\FakeMailer;

/**
 * Port asercji z wtyczki (session-test / cron-retry): escalating cooldown,
 * blokada od 4. reject, single-flight lock, tryby ok', 'infra', 'none',
 * tryb shared (okna POS-a), alerty.
 */
final class SessionGateTest extends TestCase
{
    private FakeClock $clock;
    private ArraySettings $settings;
    private FakeMailer $mailer;
    private SessionGate $gate;

    protected function setUp(): void
    {
        $this->clock = new FakeClock(1_700_000_000);
        $this->settings = new ArraySettings();
        $this->mailer = new FakeMailer();
        $this->gate = new SessionGate(
            $this->settings,
            $this->clock,
            mailer: $this->mailer,
            adminEmail: 'admin@example.test',
        );
    }

    public function testBeginAllowedThenEndOkKeepsGateOpen(): void
    {
        self::assertNull($this->gate->begin('handshake'));
        $this->gate->end('ok');

        $status = $this->gate->status();
        self::assertTrue($status['allowed']);
        self::assertSame(0, $status['rejects']);
        self::assertFalse($status['lockHeld']);
    }

    /** Single-flight: drugi proces nie startuje, gdy lock trzymany. */
    public function testSecondBeginRefusedWhileLockHeld(): void
    {
        self::assertNull($this->gate->begin('handshake'));

        $other = new SessionGate($this->settings, $this->clock);
        $refusal = $other->begin('relogin');

        self::assertNotNull($refusal);
        self::assertSame('login_busy', $refusal['code']);
        self::assertGreaterThan($this->clock->now(), $refusal['nextAttemptAt']);

        // zamknięcie własnym tokenem zwalnia bramkę dla drugiego procesu
        $this->gate->end('none');
        self::assertNull($other->begin('relogin'));
        $other->end('none');
    }

    /** End() z niezgodnym tokenem (proces stracił lock) NIE kasuje cudzego. */
    public function testForeignEndDoesNotReleaseOurLock(): void
    {
        $this->gate->begin('handshake'); // nasz token zapisany

        // symulacja: lock wygasł i przejął go inny proces (nowy token)
        $foreignToken = $this->clock->now() . ':beefbeef';
        $this->settings->set(SessionGate::LOCK_KEY, $foreignToken);

        $this->gate->end('none'); // spóźnione end z NASZYM (starym) tokenem

        self::assertSame(
            $foreignToken,
            $this->settings->get(SessionGate::LOCK_KEY),
            'end nie kasuje locka z niezgodnym tokenem'
        );
    }

    /** Lock wygasły (proces padł) — następny begin przejmuje. */
    public function testStaleLockIsTakenOver(): void
    {
        $this->settings->set(
            SessionGate::LOCK_KEY,
            ($this->clock->now() - SessionGate::LOCK_TTL - 1) . ':cafefade'
        );

        self::assertNull($this->gate->begin('relogin'));
        $this->gate->end('none');
    }

    /** Fresh lock innej próby blokuje. */
    public function testFreshForeignLockBlocksBegin(): void
    {
        $this->settings->set(SessionGate::LOCK_KEY, $this->clock->now() . ':cafefade');

        $refusal = $this->gate->begin('relogin');
        self::assertNotNull($refusal);
        self::assertSame('login_busy', $refusal['code']);
    }

    public function testRejectEscalatesCooldown300_900_3600(): void
    {
        $expected = [300, 900, 3600];
        foreach ($expected as $i => $window) {
            self::assertNull($this->gate->begin('relogin'), 'reject #' . ($i + 1) . ' mieści się w oknie');
            $this->gate->end('reject');

            $status = $this->gate->status();
            self::assertSame($i + 1, $status['rejects']);
            self::assertSame($this->clock->now() + $window, $status['cooldownUntil']);
            self::assertFalse($status['allowed']);

            $refusal = $this->gate->begin('relogin');
            self::assertSame('login_cooldown', $refusal['code']);

            $this->clock->advance($window + 1); // okno wygasło
        }
    }

    /** 4. reject = blokada 24 h + alert (mail raz — nie przy każdym reject). */
    public function testFourthRejectBlocksAndAlertsOnce(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->gate->begin('relogin');
            $this->gate->end('reject');
            $this->clock->advance(3601);
        }
        self::assertCount(0, $this->mailer->sent, 'brak alertu przed blokadą');

        $this->gate->begin('relogin');
        $this->gate->end('reject'); // 4. reject

        $status = $this->gate->status();
        self::assertTrue($status['blocked']);
        self::assertSame('login_blocked', $status['reason']);
        self::assertSame($this->clock->now() + SessionGate::BLOCK_AUTO_S, (int) $this->settings->get(SessionGate::BLOCKED_KEY));
        self::assertCount(1, $this->mailer->sent, 'dokładnie jeden alert wejścia w blocked');
        self::assertStringContainsString('zablokowane', $this->mailer->sent[0]['subject']);

        // 5. reject przy aktywnym blocked → bez drugiego maila
        $this->gate->end('reject');
        self::assertCount(1, $this->mailer->sent);
    }

    public function testBlockedRefusesBeginAndAutoExpiresAfter24h(): void
    {
        $this->settings->set(SessionGate::BLOCKED_KEY, $this->clock->now() + 3600);

        $refusal = $this->gate->begin('relogin');
        self::assertSame('login_blocked', $refusal['code']);

        $this->clock->advance(3601);
        self::assertNull($this->gate->begin('relogin'), 'po 24 h blokada mija sama');
        $this->gate->end('none');
        self::assertFalse($this->settings->has(SessionGate::BLOCKED_KEY), 'wygasły blocked posprzątany');
    }

    /** infra: stały cooldown 5 min, licznik reject NIE rusza. */
    public function testInfraCooldownDoesNotTouchRejectCounter(): void
    {
        $this->gate->begin('relogin');
        $this->gate->end('infra');

        $status = $this->gate->status();
        self::assertSame(0, $status['rejects']);
        self::assertSame($this->clock->now() + SessionGate::INFRA_COOLDOWN, $status['cooldownUntil']);
        self::assertSame('login_cooldown', $this->gate->begin('relogin')['code'] ?? '');

        $this->clock->advance(SessionGate::INFRA_COOLDOWN + 1);
        self::assertNull($this->gate->begin('relogin'));
        $this->gate->end('ok');
    }

    /** none: tylko zwolnienie locka, zero zmian w liczniku/cooldownie. */
    public function testNoneChangesNothingButReleasesLock(): void
    {
        $this->gate->begin('relogin');
        $this->gate->end('none');

        $status = $this->gate->status();
        self::assertTrue($status['allowed']);
        self::assertSame(0, $status['rejects']);
        self::assertNull($this->gate->begin('relogin'));
        $this->gate->end('none');
    }

    /** ok zeruje eskalację (nawet po wcześniejszych rejectach). */
    public function testOkResetsRejectsAndCooldown(): void
    {
        $this->gate->begin('relogin');
        $this->gate->end('reject');
        $this->clock->advance(301);
        $this->gate->begin('relogin');
        $this->gate->end('ok');

        $status = $this->gate->status();
        self::assertSame(0, $status['rejects']);
        self::assertSame(0, $status['cooldownUntil']);
        self::assertTrue($status['allowed']);
    }

    public function testUnblockClearsEverythingAndAlertsOnlyIfWasBlocked(): void
    {
        $this->settings->set(SessionGate::BLOCKED_KEY, $this->clock->now() + 86400);
        $this->settings->set(SessionGate::REJECTS_KEY, 7);

        $this->gate->unblock('cli');

        $status = $this->gate->status();
        self::assertTrue($status['allowed']);
        self::assertSame(0, $status['rejects']);
        self::assertCount(1, $this->mailer->sent, 'zdjęcie blokady nie jest ciche');
        self::assertStringContainsString('Odblokowano', $this->mailer->sent[0]['subject']);

        // drugie unblock bez blokady → bez maila
        $this->gate->unblock('cli');
        self::assertCount(1, $this->mailer->sent);
    }

    /** Shared: okna POS-a zamykają bramkę (tylko odczyt). */
    public function testSharedModeRespectsPosWindows(): void
    {
        // świeżo zablokowany lock POS-a
        $this->settings->set(SessionGate::POS_LOCK_KEY, $this->clock->now() - 10);
        $refusal = $this->gate->begin('handshake');
        self::assertSame('login_busy', $refusal['code']);

        // świeży fail POS-a
        $this->settings->delete(SessionGate::POS_LOCK_KEY);
        $this->settings->set(SessionGate::POS_FAIL_KEY, $this->clock->now() - 10);
        $refusal = $this->gate->begin('handshake');
        self::assertSame('login_cooldown', $refusal['code']);

        // status tez widzi okna (allowed=false z powodem)
        $status = $this->gate->status();
        self::assertFalse($status['allowed']);
        self::assertGreaterThan(0, $status['posBusyUntil']);

        // wygaśnięcie okien → bramka otwarta
        $this->clock->advance(SessionGate::POS_FAIL_COOLDOWN_S + 1);
        self::assertNull($this->gate->begin('handshake'));
        $this->gate->end('none');
    }

    /** own: okna POS-a ignorowane (to nie jest nasza wspólna sesja). */
    public function testOwnModeIgnoresPosWindows(): void
    {
        $this->settings->set('session.mode', 'own');
        $this->settings->set(SessionGate::POS_LOCK_KEY, $this->clock->now() - 10);
        $this->settings->set(SessionGate::POS_FAIL_KEY, $this->clock->now() - 10);

        self::assertNull($this->gate->begin('handshake'));
        $this->gate->end('none');
    }

    public function testStatusReasonPrecedence(): void
    {
        // blocked > cooldown
        $this->settings->set(SessionGate::BLOCKED_KEY, $this->clock->now() + 100);
        $this->settings->set(SessionGate::COOLDOWN_KEY, $this->clock->now() + 50);
        self::assertSame('login_blocked', $this->gate->status()['reason']);

        // cooldown > lock
        $this->settings->delete(SessionGate::BLOCKED_KEY);
        $this->settings->set(SessionGate::LOCK_KEY, $this->clock->now() . ':aa');
        self::assertSame('login_cooldown', $this->gate->status()['reason']);

        // lock alone
        $this->settings->delete(SessionGate::COOLDOWN_KEY);
        self::assertSame('login_busy', $this->gate->status()['reason']);
        self::assertFalse($this->gate->status()['allowed']);
    }

    public function testAlertsCanBeDisabledByConfig(): void
    {
        $this->settings->set('gate.alerts', false);
        for ($i = 0; $i < 4; $i++) {
            $this->gate->begin('relogin');
            $this->gate->end('reject');
            $this->clock->advance(3601);
        }

        self::assertTrue($this->gate->status()['blocked']);
        self::assertCount(0, $this->mailer->sent);
    }
}
