<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Queue;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Queue\JobPolicy;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * Port asercji z wtyczki: tests/queue-test.php (create/dedup/claim/fail)
 * i tests/cron-retry-test.php (backoff, purge).
 */
final class JobRepositoryTest extends TestCase
{
    private FakeClock $clock;
    private ArrayStorage $storage;
    private JobRepository $repo;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->storage = new ArrayStorage();
        $this->repo = new JobRepository($this->storage, $this->clock);
    }

    public function testCreateStoresOperationAndJsonPayload(): void
    {
        $res = $this->repo->create('payment-type', 'ORDER-1', ['orderId' => 'ORDER-1']);

        self::assertFalse($res['dedup']);
        $job = $res['job'];
        self::assertNotNull($job);
        self::assertSame('payment-type', $job['operation']);
        self::assertSame('ORDER-1', $job['order_id']);
        self::assertSame('queued', $job['state']);
        self::assertSame(0, $job['attempts']);
        self::assertIsArray($job['payload']);
        self::assertSame('ORDER-1', $job['payload']['orderId']);
        // id z prefiksem (taki sam kształt jak we wtyczce)
        self::assertMatchesRegularExpression('/^apa_[0-9a-f]{16}$/', $job['id']);
    }

    public function testSameIdempotencyKeyReturnsExistingJob(): void
    {
        $first = $this->repo->create('payment-type', 'O1', ['a' => 1], 'key-1');
        $second = $this->repo->create('payment-type', 'O1', ['a' => 1], 'key-1');

        self::assertFalse($first['dedup']);
        self::assertTrue($second['dedup']);
        self::assertSame($first['job']['id'], $second['job']['id']);
        self::assertSame(1, $this->storage->countsByState()['queued']);
    }

    /**
     * Regresja R1: ten sam surowy klucz w INNYM scope (inna operacja)
     * = osobne zadanie. Bez scope'owania druga operacja nigdy by
     * nie wykonała się (cicha utrata aktualizacji).
     */
    public function testKeyIsScopedByOperationAndOrder(): void
    {
        $a = $this->repo->create('prices', 'O1', [], 'same-key');
        $b = $this->repo->create('items', 'O1', [], 'same-key');
        $c = $this->repo->create('prices', 'O2', [], 'same-key');

        self::assertNotSame($a['job']['id'], $b['job']['id']);
        self::assertNotSame($a['job']['id'], $c['job']['id']);
        self::assertSame(3, $this->storage->countsByState()['queued']);
    }

    /** dry_run: podgląd klucza nie zapisuje — zero skutków ubocznych. */
    public function testDryRunStoresNoKeyAndPreviewIsSeparate(): void
    {
        $preview = $this->repo->create('prices', 'O1', ['dry_run' => true], 'key-1');
        self::assertNull($preview['job']['idempotency_key']);

        $real = $this->repo->create('prices', 'O1', ['amount' => 10], 'key-1');
        self::assertFalse($real['dedup']);
        self::assertNotSame($preview['job']['id'], $real['job']['id']);
        self::assertNotNull($real['job']['idempotency_key']);
    }

    /** Zmiana payloadu z tym samym kluczem = dedup (kontrakt klienta). */
    public function testDuplicateInsertBlockedByStorageKey(): void
    {
        $this->repo->create('prices', 'O1', ['x' => 1], 'k');
        $storedKey = JobRepository::scopeKey('prices', 'O1', ['x' => 1], 'k');

        self::assertFalse($this->storage->insert([
            'id' => 'apa_dup', 'idempotency_key' => $storedKey,
        ]));
        self::assertNotNull($this->storage->findByIdempotencyKey($storedKey));
    }

    public function testClaimIsAtomicSecondClaimFails(): void
    {
        $res = $this->repo->create('op', 'O1', []);

        self::assertTrue($this->repo->claim($res['job']['id']));
        self::assertFalse($this->repo->claim($res['job']['id']));

        $job = $this->repo->get($res['job']['id']);
        self::assertSame('running', $job['state']);
        self::assertSame(1, $job['attempts']);
        self::assertNotNull($job['started_at']);
    }

    public function testFailRetryableGoesBackToQueuedWithBackoff(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);

        $state = $this->repo->fail($id, 'cos padlo', true);

        self::assertSame('queued', $state);
        $job = $this->repo->get($id);
        self::assertSame('queued', $job['state']);
        self::assertSame('cos padlo', $job['error']);
        self::assertNotNull($job['next_run_at']);
        // backoff po 1. próbie = 5 s (JobPolicy)
        $expected = gmdate('Y-m-d H:i:s', $this->clock->now() + JobPolicy::backoffSeconds(1));
        self::assertSame($expected, $job['next_run_at']);
    }

    public function testFailNonRetryableIsPermanent(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);

        $state = $this->repo->fail($id, 'walidacja 422', false);

        self::assertSame('failed', $state);
        $job = $this->repo->get($id);
        self::assertSame('failed', $job['state']);
        self::assertNull($job['next_run_at']);
        self::assertNotNull($job['finished_at']);
    }

    /** Pula prób: 3 strzały i koniec (MAX_ATTEMPTS). */
    public function testExhaustsAfterMaxAttempts(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];

        $states = [];
        for ($try = 1; $try <= JobPolicy::MAX_ATTEMPTS; $try++) {
            self::assertTrue($this->repo->claim($id));
            $states[] = $this->repo->fail($id, 'blad', true);
        }

        self::assertSame(['queued', 'queued', 'failed'], $states);
        self::assertSame(JobPolicy::MAX_ATTEMPTS, $this->repo->get($id)['attempts']);
    }

    /** Backoff (R9): kolejny run() przed terminem nie strzela. */
    public function testBackoffGateOnRunTiming(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);
        $this->repo->fail($id, 'blad', true);

        $jobs = $this->repo->staleQueued(0, 5);
        self::assertSame([], $jobs, 'backoff aktywny → kandydat do odbioru wykluczony');

        $this->clock->advance(JobPolicy::backoffSeconds(1) + 1);
        $jobs = $this->repo->staleQueued(0, 5);
        self::assertCount(1, $jobs);
        self::assertSame($id, $jobs[0]['id']);
    }

    public function testStaleQueuedAgeThreshold(): void
    {
        $first = $this->repo->create('op', 'O1', []);
        $this->clock->advance(10);
        $second = $this->repo->create('op', 'O2', []); // najnowszy

        $jobs = $this->repo->staleQueued(3, 5);
        self::assertCount(1, $jobs);
        self::assertSame($first['job']['id'], $jobs[0]['id'], 'tylko starsze niż 3 s');

        self::assertCount(0, $this->repo->staleQueued(999, 5), 'nic nie jest jeszcze tak stare');
        unset($second);
    }

    public function testStaleRunningFindsOrphans(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $this->repo->claim($res['job']['id']);

        self::assertCount(0, $this->repo->staleRunning(120, 5));
        $this->clock->advance(121);
        $stale = $this->repo->staleRunning(120, 5);
        self::assertCount(1, $stale);
        self::assertSame($res['job']['id'], $stale[0]['id']);

        self::assertTrue($this->repo->recoverStaleRunning($res['job']['id']));
        self::assertSame('queued', $this->repo->get($res['job']['id'])['state']);
    }

    public function testStateCounts(): void
    {
        $a = $this->repo->create('op', 'O1', []);
        $b = $this->repo->create('op', 'O2', []);
        $this->repo->claim($a['job']['id']);
        $this->repo->finish($a['job']['id'], ['ok' => true]);

        $counts = $this->repo->stateCounts();
        self::assertSame(1, $counts['queued']);
        self::assertSame(0, $counts['running']);
        self::assertSame(1, $counts['done']);
        self::assertSame(0, $counts['failed']);
        unset($b);
    }

    /** Retencja (S6): done/failed starsze niż N dni kasowane, świeże nietknięte. */
    public function testPurgeFinishedRemovesOldKeepsFresh(): void
    {
        $old = $this->repo->create('op', 'OLD', []);
        $this->repo->claim($old['job']['id']);
        $this->repo->finish($old['job']['id'], ['ok' => true]);

        $this->clock->advance((JobPolicy::RETENTION_DAYS + 1) * 86400);

        $fresh = $this->repo->create('op', 'FRESH', []);
        $this->repo->claim($fresh['job']['id']);
        $this->repo->finish($fresh['job']['id'], ['ok' => true]);

        $removed = $this->repo->purgeFinished(JobPolicy::RETENTION_DAYS);

        self::assertSame(1, $removed);
        self::assertNull($this->repo->get($old['job']['id']));
        self::assertNotNull($this->repo->get($fresh['job']['id']));
    }

    public function testFinishWritesResultJsonAndClearsError(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);
        $this->repo->finish($id, ['code' => 'ok', 'data' => ['x' => 1]]);

        $job = $this->repo->get($id);
        self::assertSame('done', $job['state']);
        self::assertSame('ok', $job['result']['code']);
        self::assertSame(1, $job['result']['data']['x']);
        self::assertNotNull($job['finished_at']);
    }

    public function testFailKeepsStructuredResultForClient(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);
        $this->repo->fail($id, '2fa wymagany', false, [
            'success' => false,
            'code'    => '2fa_required',
            'message' => 'panel zadal kod',
        ]);

        $job = $this->repo->get($id);
        self::assertSame('failed', $job['state']);
        self::assertSame('2fa_required', $job['result']['code']);
    }

    public function testRecentFiltersByStateNewestFirst(): void
    {
        $a = $this->repo->create('op', 'O1', []);
        $this->clock->advance(5);
        $b = $this->repo->create('op', 'O2', []);
        $this->repo->claim($b['job']['id']);
        $this->repo->finish($b['job']['id'], []);

        $recent = $this->repo->recent(10);
        self::assertSame($b['job']['id'], $recent[0]['id'], 'najnowsze pierwsze');

        $done = $this->repo->recent(10, 'done');
        self::assertCount(1, $done);
        self::assertSame($b['job']['id'], $done[0]['id']);
        unset($a);
    }

    public function testReleaseBackoffClearsNextRun(): void
    {
        $res = $this->repo->create('op', 'O1', []);
        $id = $res['job']['id'];
        $this->repo->claim($id);
        $this->repo->fail($id, 'x', true);
        self::assertNotNull($this->repo->get($id)['next_run_at']);

        $this->repo->releaseBackoff($id);
        self::assertNull($this->repo->get($id)['next_run_at']);
    }

    public function testLockIsExclusive(): void
    {
        self::assertTrue($this->repo->lock('apa_job_x'));
        self::assertFalse($this->repo->lock('apa_job_x'));
        $this->repo->unlock('apa_job_x');
        self::assertTrue($this->repo->lock('apa_job_x'));
    }
}
