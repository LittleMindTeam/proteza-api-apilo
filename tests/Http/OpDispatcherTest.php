<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Http\HttpError;
use ProtezaApi\Http\OpDispatcher;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;
use ProtezaApi\Tests\Support\FakeClock;
use Psr\Log\NullLogger;

/** Wzorzec dispatch_op (API §3.3): async / inline / dry-run + idempotencja. */
final class OpDispatcherTest extends TestCase
{
    private FakeClock $clock;
    private JobRepository $repo;
    private JobRunner $runner;
    private OpDispatcher $dispatcher;

    /** @var list<string> */
    private array $spawned = [];

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->repo = new JobRepository(new ArrayStorage(), $this->clock);
        $this->runner = new JobRunner(
            $this->repo,
            $this->clock,
            new ArraySettings(),
            new NullLogger(),
            function (string $id): bool {
                $this->spawned[] = $id;
                return true;
            },
        );
        $this->runner->register('pay', static fn (): array => ['success' => true, 'paid' => true]);
        $this->dispatcher = new OpDispatcher($this->repo, $this->runner);
    }

    public function testAsyncReturns202AndSpawns(): void
    {
        ['status' => $status, 'body' => $body] = $this->dispatcher->dispatch('pay', 'ORDER-1', ['amount' => 10]);

        self::assertSame(202, $status);
        self::assertTrue($body['success']);
        self::assertStringStartsWith('apa_', $body['jobId']);
        self::assertSame('queued', $body['state']);
        self::assertFalse($body['dedup']);
        self::assertSame([$body['jobId']], $this->spawned, 'loopback spawnowany zamiast inline');
        self::assertSame('queued', $this->repo->get($body['jobId'])['state']);
    }

    public function testWaitRunsInlineAndReturnsResult(): void
    {
        ['status' => $status, 'body' => $body] = $this->dispatcher->dispatch('pay', 'ORDER-1', [], wait: true);

        self::assertSame(200, $status);
        self::assertSame('done', $body['state']);
        self::assertTrue($body['result']['paid']);
        self::assertSame([], $this->spawned, 'inline bez spawnu');
    }

    public function testDryRunForcesInlineAndStoresNoIdempotencyKey(): void
    {
        ['status' => $status, 'body' => $body] = $this->dispatcher->dispatch('pay', 'ORDER-1', ['amount' => 5], 'key-1', dryRun: true);

        self::assertSame(200, $status, 'dry-run zawsze inline');
        $job = $this->repo->get($body['jobId']);
        self::assertTrue($job['payload']['dry_run']);
        self::assertNull($job['idempotency_key'], 'podgląd nie zapisuje klucza');
    }

    public function testIdempotencyDedupReturnsSameJob(): void
    {
        ['status' => $firstStatus, 'body' => $first] = $this->dispatcher->dispatch('pay', 'ORDER-1', ['a' => 1], 'same-key');
        ['status' => $secondStatus, 'body' => $second] = $this->dispatcher->dispatch('pay', 'ORDER-1', ['a' => 1], 'same-key');

        self::assertSame(202, $secondStatus);
        self::assertSame($first['jobId'], $second['jobId'], 'powtórka nie tworzy drugiego joba');
        self::assertTrue($second['dedup']);
        self::assertCount(1, $this->spawned);
    }

    public function testKeyScopeDiffersPerOperation(): void
    {
        $this->runner->register('ship', static fn (): array => ['success' => true]);
        $a = $this->dispatcher->dispatch('pay', 'ORDER-1', [], 'same-key');
        $b = $this->dispatcher->dispatch('ship', 'ORDER-1', [], 'same-key');

        self::assertNotSame($a['body']['jobId'], $b['body']['jobId'], 'scope: klucz nie dedupluje między operacjami');
    }

    public function testOverlongIdempotencyKeyIs422(): void
    {
        $this->expectException(HttpError::class);
        $this->expectExceptionMessageMatches('/najwyżej 64/');

        $this->dispatcher->dispatch('pay', 'ORDER-1', [], str_repeat('x', 65));
    }
}
