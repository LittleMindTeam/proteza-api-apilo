<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Tests\Support\HttpHarness;

/** /health (least disclosure) + GET /jobs/{id} + on-request sweep. */
final class HealthJobsTest extends TestCase
{
    public function testHealthShapeAndNoStore(): void
    {
        $h = HttpHarness::make();
        [$status, $body, $response] = $h->request('GET', '/health');

        self::assertSame(200, $status);
        self::assertTrue($body['success']);
        self::assertSame('proteza-api-apilo', $body['service']);
        self::assertSame(
            ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0],
            $body['queue']['counts']
        );
        self::assertArrayHasKey('gate', $body);
        // least disclosure: trasa publiczna bez wrażliwych pól
        self::assertArrayNotHasKey('rejects', $body['gate']);
        self::assertArrayNotHasKey('lockHeld', $body['gate']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('apa_', (string) $response->getBody() . json_encode($body), 'zero sekretów w ciele');
    }

    public function testHealthShowsBlockedGate(): void
    {
        $h = HttpHarness::make();
        $h->settings->set(SessionGate::BLOCKED_KEY, $h->clock->now() + 3600);

        $body = $h->request('GET', '/health')[1];

        self::assertTrue($body['gate']['blocked']);
        self::assertSame('login_blocked', $body['gate']['reason']);
        self::assertSame($h->clock->now() + 3600, $body['gate']['nextAttemptAt']);
    }

    public function testJobViewReturnsContractShape(): void
    {
        $h = HttpHarness::make();
        $created = $h->jobs->create('order.create', 'ORDER-1', ['items' => []]);
        $id = (string) $created['job']['id'];

        [$status, $body] = $h->request('GET', '/jobs/' . $id, $h->authed());

        self::assertSame(200, $status);
        self::assertSame($id, $body['jobId']);
        self::assertSame('queued', $body['state']);
        self::assertSame('order.create', $body['operation']);
        self::assertSame('ORDER-1', $body['orderId']);
        self::assertSame(0, $body['attempts']);
        self::assertArrayHasKey('createdAt', $body);
    }

    public function testJobViewUnknownIdIs404(): void
    {
        $h = HttpHarness::make();
        [$status, $body] = $h->request('GET', '/jobs/apa_bogus', $h->authed());

        self::assertSame(404, $status);
        self::assertSame('job_not_found', $body['error']['code']);
    }

    /** On-request sweep (API §4.3): authowane żądanie odbiera uwięzione queued. */
    public function testAuthedRequestSweepsStaleQueued(): void
    {
        $h = HttpHarness::make([
            'register' => static function ($runner): void {
                $runner->register('test-op', static fn (): array => ['success' => true, 'ran' => true]);
            },
        ]);
        $created = $h->jobs->create('test-op', 'ORDER-9', []);
        $id = (string) $created['job']['id'];

        // świeże (<3 s) — sweep nie rusza
        $h->request('GET', '/jobs/' . $id, $h->authed());
        self::assertSame('queued', $h->jobs->get($id)['state']);

        $h->clock->advance(4);
        $body = $h->request('GET', '/jobs/' . $id, $h->authed())[1];

        self::assertSame('done', $body['state'], 'queued >3 s wykonane przy żądaniu z Bearerem');
        self::assertTrue($body['result']['ran']);
    }

    public function testSweepCanBeDisabled(): void
    {
        $h = HttpHarness::make([
            'settings' => ['queue' => ['sweep_on_request' => false]],
            'register' => static function ($runner): void {
                $runner->register('test-op', static fn (): array => ['success' => true]);
            },
        ]);
        $id = (string) $h->jobs->create('test-op', 'ORDER-9', [])['job']['id'];
        $h->clock->advance(10);

        $h->request('GET', '/jobs/' . $id, $h->authed());

        self::assertSame('queued', $h->jobs->get($id)['state'], 'wyłączone = brak wykonania');
    }
}
