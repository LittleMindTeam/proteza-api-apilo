<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Gate;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Gate\Keepalive;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/** Port asercji keepalive'u z wtyczki: okna 15 min, throttle SMS, heartbeat 1/h. */
final class KeepaliveTest extends TestCase
{
    private FakeClock $clock;
    private ArraySettings $settings;
    private Keepalive $keepalive;

    protected function setUp(): void
    {
        $this->clock = new FakeClock(1_700_000_000);
        $this->settings = new ArraySettings();
        $this->keepalive = new Keepalive($this->settings, $this->clock);
    }

    public function testProbeIsDueInitiallyThenThrottledFor15Min(): void
    {
        self::assertTrue($this->keepalive->probeDue());

        $this->keepalive->touchProbe(); // rezerwacja PRZED strzałem
        self::assertFalse($this->keepalive->probeDue());

        $this->clock->advance(Keepalive::PROBE_INTERVAL - 1);
        self::assertFalse($this->keepalive->probeDue());

        $this->clock->advance(1);
        self::assertTrue($this->keepalive->probeDue());
    }

    public function testDisabledKeepaliveNeverDue(): void
    {
        $this->settings->set('keepalive.enabled', false);

        self::assertFalse($this->keepalive->enabled());
        self::assertFalse($this->keepalive->probeDue());
        self::assertFalse($this->keepalive->handshakeDue());
    }

    public function testHeartbeatAllowsOneLogPerHour(): void
    {
        self::assertTrue($this->keepalive->allowHeartbeat());
        self::assertFalse($this->keepalive->allowHeartbeat(), 'drugi log w tej samej godzinie pomijany');

        $this->clock->advance(Keepalive::HEARTBEAT_INTERVAL);
        self::assertTrue($this->keepalive->allowHeartbeat());
    }

    public function testHandshakeOnlyWhenDead(): void
    {
        $calls = 0;
        $handshaker = function () use (&$calls): array {
            $calls++;
            return ['success' => true];
        };

        $result = $this->keepalive->maybeHandshake('alive', $handshaker);

        self::assertFalse($result['attempted']);
        self::assertSame(0, $calls, 'żywa sesja = zero logowań, zero SMS');
    }

    public function testDeadSessionTriggersHandshakeOnce(): void
    {
        $calls = 0;
        $handshaker = function () use (&$calls): array {
            $calls++;
            return ['success' => true];
        };

        $first = $this->keepalive->maybeHandshake('dead', $handshaker);
        self::assertTrue($first['attempted']);
        self::assertTrue($first['success']);
        self::assertSame(1, $calls);

        // kolejne wołanie w oknie 15 min → throttle, ZERO dodatkowych SMS
        $second = $this->keepalive->maybeHandshake('dead', $handshaker);
        self::assertFalse($second['attempted']);
        self::assertSame('throttled', $second['code']);
        self::assertSame(1, $calls);

        $this->clock->advance(Keepalive::HANDSHAKE_INTERVAL);
        $third = $this->keepalive->maybeHandshake('dead', $handshaker);
        self::assertTrue($third['attempted']);
        self::assertSame(2, $calls);
    }

    public function testFailedHandshakeReportsCodeAndStaysThrottled(): void
    {
        $handshaker = fn (): array => ['success' => false, 'code' => 'sms_timeout'];

        $result = $this->keepalive->maybeHandshake('dead', $handshaker);

        self::assertTrue($result['attempted']);
        self::assertFalse($result['success']);
        self::assertSame('sms_timeout', $result['code']);

        $again = $this->keepalive->maybeHandshake('dead', fn (): array => ['success' => true]);
        self::assertSame('throttled', $again['code'], 'nieudana próba też zajmuje okno');
    }

    public function testFailedHandshakeWithoutCodeGetsDefault(): void
    {
        $result = $this->keepalive->maybeHandshake('dead', fn (): array => ['success' => false]);

        self::assertSame('apilo_2fa_failed', $result['code']);
    }
}
