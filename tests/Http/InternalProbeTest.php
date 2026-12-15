<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Tests\Support\HttpHarness;

/** Trasy wewnętrzne: keepalive probe + auto-handshake (E2). */
final class InternalProbeTest extends TestCase
{
    public function testProbeWithoutSeamReportsNotConfigured(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/internal/session/probe', $h->internal());

        self::assertSame(200, $status);
        self::assertSame('not_configured', $body['result']);
        self::assertFalse($body['handshake']['attempted']);
    }

    public function testAliveSessionDoesNotTriggerHandshake(): void
    {
        $calls = 0;
        $h = HttpHarness::make([
            'probe' => static fn (): array => ['result' => 'alive', 'state' => 'active'],
            'twoFactor' => static function () use (&$calls): array {
                $calls++;
                return ['success' => true];
            },
        ]);
        [$status, $body] = $h->request('POST', '/internal/session/probe', $h->internal());

        self::assertSame(200, $status);
        self::assertSame('alive', $body['result']);
        self::assertFalse($body['handshake']['attempted']);
        self::assertSame(0, $calls, 'żywa sesja = zero logowań, zero SMS');
    }

    public function testDeadSessionTriggersHandshakeOnceThenThrottles(): void
    {
        $codes = [];
        $h = HttpHarness::make([
            'probe' => static fn (): array => ['result' => 'dead', 'state' => 'need_2fa'],
            'twoFactor' => static function (string $code) use (&$codes): array {
                $codes[] = $code;
                return ['success' => true];
            },
        ]);

        $first = $h->request('POST', '/internal/session/probe', $h->internal())[1];
        self::assertTrue($first['handshake']['attempted']);
        self::assertTrue($first['handshake']['success']);
        self::assertSame([''], $codes, "handshake woła seam z pustym kodem ('' = kod z mostu SMS)");

        // druga sonda w oknie 15 min → throttle, ZERO dodatkowych SMS
        $second = $h->request('POST', '/internal/session/probe', $h->internal())[1];
        self::assertFalse($second['handshake']['attempted']);
        self::assertSame('throttled', $second['handshake']['code']);
        self::assertCount(1, $codes);

        // po interwale handshake rusza ponownie
        $h->clock->advance(901);
        $third = $h->request('POST', '/internal/session/probe', $h->internal())[1];
        self::assertTrue($third['handshake']['attempted']);
        self::assertCount(2, $codes);
    }

    public function testProbeRequiresInternalSecret(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/internal/session/probe', [
            'headers' => ['Authorization' => 'Bearer ' . $h->ctx->secret],
        ]);

        self::assertSame(401, $status);
        self::assertSame('invalid_token', $body['error']['code']);
    }
}
