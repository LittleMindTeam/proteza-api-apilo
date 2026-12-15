<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Tests\Support\HttpHarness;

/** Auth (API §1) + rate-limit globalny/health (API §5). */
final class AuthRateLimitTest extends TestCase
{
    public function testHealthIsPublic(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/health');

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertTrue($body['ok']);
    }

    public function testMissingHeaderIs401MissingToken(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/session/status');

        self::assertSame(401, $status);
        self::assertSame('missing_token', $body['error']['code']);
        self::assertFalse($body['success']);
    }

    public function testWrongHeaderFormatIs401InvalidTokenFormat(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/session/status', [
            'headers' => ['Authorization' => 'Token abc'],
        ]);

        self::assertSame(401, $status);
        self::assertSame('invalid_token_format', $body['error']['code']);
    }

    public function testWrongSecretIs401InvalidToken(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/session/status', [
            'headers' => ['Authorization' => 'Bearer apa_zly'],
        ]);

        self::assertSame(401, $status);
        self::assertSame('invalid_token', $body['error']['code']);
    }

    /** Main Bearer NIE otwiera /internal (osobny sekret — H1). */
    public function testMainSecretDoesNotOpenInternalRoutes(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/internal/jobs/apa_x/run', [
            'headers' => ['Authorization' => 'Bearer ' . $h->ctx->secret],
        ]);

        self::assertSame(401, $status);
        self::assertSame('invalid_token', $body['error']['code']);
    }

    public function testInternalSecretOpensInternalRoutes(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('POST', '/internal/jobs/apa_missing/run', $h->internal());

        self::assertSame(404, $status, 'auth przeszedł — trasa odpowiedziała 404, nie 401');
        self::assertSame('job_not_found', $body['error']['code']);
    }

    public function testValidTokenOpensProtectedRoute(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/session/status', $h->authed());

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
    }

    public function testHealthRateLimit(): void
    {
        $h = HttpHarness::make(['settings' => ['limits' => ['health' => [2, 60]]]]);

        self::assertSame(200, $h->request('GET', '/health')[0]);
        self::assertSame(200, $h->request('GET', '/health')[0]);
        [$status, $body] = $h->request('GET', '/health');

        self::assertSame(429, $status);
        self::assertSame('rate_limited', $body['error']['code']);
    }

    public function testGlobalRateLimitAppliesToAuthedRoutesPerIp(): void
    {
        $h = HttpHarness::make(['settings' => ['limits' => ['global' => [3, 60]]]]);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(200, $h->request('GET', '/session/status', $h->authed())[0]);
        }
        [$status, $body] = $h->request('GET', '/session/status', $h->authed());

        self::assertSame(429, $status);
        self::assertSame('rate_limited', $body['error']['code']);

        // inny IP ma własny bucket
        self::assertSame(200, $h->request('GET', '/session/status', $h->authed(['ip' => '10.0.0.2']))[0]);
    }

    public function testUnknownRouteIsEnvelope404(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/brak-takiej-trasy', $h->authed());

        self::assertSame(404, $status);
        self::assertFalse($body['success']);
        self::assertSame('not_found', $body['error']['code']);
    }
}
