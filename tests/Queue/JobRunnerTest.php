<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Queue;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Core\Deadline;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Queue\JobPolicy;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * Port asercji z wtyczki: tests/queue-test.php (JobRunner: rejestr,
 * wykonanie, brak handlera, retry) i tests/cron-retry-test.php
 * (stale_running, sweep, budżet R4).
 */
final class JobRunnerTest extends TestCase
{
    private FakeClock $clock;
    private ArrayStorage $storage;
    private JobRepository $repo;
    private ArraySettings $settings;
    private JobRunner $runner;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->storage = new ArrayStorage();
        $this->repo = new JobRepository($this->storage, $this->clock);
        $this->settings = new ArraySettings();
        $this->runner = new JobRunner($this->repo, $this->clock, $this->settings);
        Deadline::clear();
    }

    protected function tearDown(): void
    {
        Deadline::clear();
    }

    private function queued(string $op = 'payment-type', array $payload = []): string
    {
        $res = $this->repo->create($op, 'ORDER-1', $payload);
        return (string) $res['job']['id'];
    }

    public function testRegisterAndRunSuccess(): void
    {
        $id = $this->queued();
        $seen = null;
        $this->runner->register('payment-type', function (array $job) use (&$seen): array {
            $seen = $job;
            return ['success' => true, 'data' => ['type' => 'blik']];
        });

        self::assertTrue($this->runner->hasHandler('payment-type'));
        $state = $this->runner->run($id);

        self::assertSame('done', $state['state']);
        self::assertSame('blik', $state['result']['data']['type']);
        self::assertSame(1, $state['attempts']);
        self::assertSame('ORDER-1', $seen['order_id']);
    }

    public function testRunOnUnknownJobReturnsNull(): void
    {
        self::assertNull($this->runner->run('apa_missing'));
    }

    public function testNoHandlerFailsPermanently(): void
    {
        $id = $this->queued();
        $state = $this->runner->run($id);

        self::assertSame('failed', $state['state']);
        self::assertStringContainsString('no_handler', $state['error']);
    }

    public function testHandlerFailureRetryableReturnsToQueue(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => true, 'message' => 'edit_get_failed: cos',
        ]);

        $state = $this->runner->run($id);

        self::assertSame('queued', $state['state']);
        self::assertNotNull($state['next_run_at'], 'retry = backoff (R9)');
    }

    public function testHandlerFailurePermanent(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => false, 'message' => '422 validation',
        ]);

        $state = $this->runner->run($id);

        self::assertSame('failed', $state['state']);
        self::assertNull($state['next_run_at']);
    }

    public function testStructuredErrorCodeSurvivesFailure(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => false,
            'code' => '2fa_required', 'message' => 'wymagany kod 2FA',
        ]);

        $state = $this->runner->run($id);

        self::assertSame('failed', $state['state']);
        self::assertSame('2fa_required', $state['result']['code']);
    }

    public function testRunRespectsBackoffGate(): void
    {
        $id = $this->queued();
        $calls = 0;
        $this->runner->register('payment-type', function () use (&$calls): array {
            $calls++;
            return ['success' => false, 'retryable' => true, 'message' => 'blad'];
        });

        $this->runner->run($id); // strzał 1 → queued + backoff 5 s
        $state = $this->runner->run($id); // przed terminem → bez strzału

        self::assertSame(1, $calls, 'backoff blokuje strzał przed terminem');
        self::assertSame('queued', $state['state']);

        $this->clock->advance(JobPolicy::backoffSeconds(1) + 1);
        $state = $this->runner->run($id); // po terminie → strzał 2
        self::assertSame(2, $calls);
        self::assertSame('queued', $state['state'], 'attempts=2 < 3 → jeszcze kolejka');
    }

    public function testExhaustsAfterMaxAttempts(): void
    {
        $id = $this->queued();
        $calls = 0;
        $this->runner->register('payment-type', function () use (&$calls): array {
            $calls++;
            return ['success' => false, 'retryable' => true, 'message' => 'blad'];
        });

        for ($try = 0; $try < JobPolicy::MAX_ATTEMPTS; $try++) {
            $this->runner->run($id);
            $this->clock->advance(60); // omijamy backoff
        }

        $state = $this->runner->run($id);
        self::assertSame(JobPolicy::MAX_ATTEMPTS, $calls, 'dokładnie MAX_ATTEMPTS strzałów');
        self::assertSame('failed', $state['state']);
    }

    /** R2: lock wolny + `running` = wykonawca nie żyje → odzyskanie. */
    public function testStaleRunningIsRecoveredAndExecuted(): void
    {
        $id = $this->queued();
        // symulacja: proces padł w trakcie (claim wykonany, brak locka)
        $this->repo->claim($id);

        $calls = 0;
        $this->runner->register('payment-type', function () use (&$calls): array {
            $calls++;
            return ['success' => true];
        });

        $state = $this->runner->run($id);

        self::assertSame('done', $state['state']);
        self::assertSame(1, $calls);
        self::assertSame(2, $state['attempts'], 'odzyskanie nie traci próby');
    }

    /** Próby wyczerpane + padnięty running → trwałe failed (bez resurrekcji w nieskończoność). */
    public function testStaleRunningExhaustedFailsPermanently(): void
    {
        $id = $this->queued();
        $this->repo->claim($id);
        $this->repo->claim($id); // nie przejdzie (już running) — ręcznie podbijamy
        $this->storage->update($id, ['attempts' => JobPolicy::MAX_ATTEMPTS]);

        $this->runner->register('payment-type', fn (): array => ['success' => true]);
        $state = $this->runner->run($id);

        self::assertSame('failed', $state['state']);
        self::assertStringContainsString('stale_running', $state['error']);
    }

    public function testFinishedJobIsNotRerun(): void
    {
        $id = $this->queued();
        $calls = 0;
        $this->runner->register('payment-type', function () use (&$calls): array {
            $calls++;
            return ['success' => true];
        });

        $this->runner->run($id);
        $state = $this->runner->run($id);

        self::assertSame(1, $calls);
        self::assertSame('done', $state['state']);
    }

    public function testDispatchWaitRunsInlineWithBudget(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => ['success' => true, 'x' => 1]);
        $job = $this->repo->get($id);

        $state = $this->runner->dispatch($job, true);

        self::assertSame('done', $state['state']);
        self::assertFalse(Deadline::active(), 'budżet skasowany w finally');
    }

    public function testDispatchWithoutWaitAndWithoutSpawnerRunsInline(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => ['success' => true]);
        $job = $this->repo->get($id);

        $state = $this->runner->dispatch($job, false);

        self::assertSame('done', $state['state'], 'brak spawnera → fallback inline');
    }

    public function testDispatchWithSpawnerReturnsImmediately(): void
    {
        $spawned = [];
        $runner = new JobRunner($this->repo, $this->clock, $this->settings, spawner: function (string $id) use (&$spawned): bool {
            $spawned[] = $id;
            return true;
        });
        $id = $this->queued();
        $runner->register('payment-type', fn (): array => ['success' => true]);
        $job = $this->repo->get($id);

        $state = $runner->dispatch($job, false);

        self::assertSame([$id], $spawned, 'spawner wywołany zamiast inline');
        self::assertSame('queued', $state['state'], 'wynik wróci po pętli spawn → run');
    }

    /** R4: wyczerpany budżet inline + transportowy błąd → retry, nie failed. */
    public function testExhaustedDeadlineTurnsTransportFailureIntoRetry(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => false, 'message' => 'edit_get_failed: timeout',
        ]);

        Deadline::set(0); // budżet wyzerowany → exhausted()
        $state = $this->runner->run($id);
        Deadline::clear();

        self::assertSame('queued', $state['state'], 'transport + brak czasu = wraca do kolejki');

        // kontrast: bez wyczerpania budżetu ten sam błąd jest trwały
        $id2 = $this->queued('payment-type2');
        $this->runner->register('payment-type2', fn (): array => [
            'success' => false, 'retryable' => false, 'message' => 'edit_get_failed: timeout',
        ]);
        $state2 = $this->runner->run($id2);
        self::assertSame('failed', $state2['state']);
    }

    /**
     * `verify_unavailable`: zapis OK, budżet skończył się przed weryfikacją
     * REST — mutacja jest zastosowana, więc powtórka (already_in_sync) jest
     * bezpieczna; bez tego needle job padałby na stałe.
     */
    public function testExhaustedDeadlineRetriesVerifyUnavailable(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => false, 'message' => 'verify_unavailable',
        ]);

        Deadline::set(0);
        $state = $this->runner->run($id);
        Deadline::clear();

        self::assertSame('queued', $state['state'], 'verify bez budżetu = retry, nie failed');

        // kontrast: bez wyczerpania budżetu (inna przyczyna braku weryfikacji)
        // ten sam message zostaje trwały — needle działa tylko pod exhausted()
        $id2 = $this->queued('payment-type2');
        $this->runner->register('payment-type2', fn (): array => [
            'success' => false, 'retryable' => false, 'message' => 'verify_unavailable',
        ]);
        self::assertSame('failed', $this->runner->run($id2)['state']);
    }

    /** Wyjątek handlera nie rozwala procesu — zadanie trafia do retry. */
    public function testHandlerExceptionIsCaughtAndRetried(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', function (): array {
            throw new \RuntimeException('reczny wyjatek');
        });

        $state = $this->runner->run($id);

        self::assertSame('queued', $state['state']);
        self::assertStringContainsString('exception:', $state['error']);
        self::assertStringNotContainsString('reczny wyjatek', $state['error'], 'S3: bez treści wyjątku do klienta');
    }

    /** Sweep: odbiór uwięzionych queued + retencja. */
    public function testSweepPicksUpStaleQueuedAndPurges(): void
    {
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => ['success' => true]);

        self::assertSame(0, $this->runner->sweep(), 'świeże queued (<3 s) nie ruszone');

        $this->clock->advance(4);
        $taken = $this->runner->sweep();

        self::assertSame(1, $taken);
        self::assertSame('done', $this->repo->get($id)['state']);
    }

    public function testSweepRespectsBackoffAndThrottlesPurge(): void
    {
        // purge throttle: pierwszy sweep ustawia last_purge
        $this->runner->sweep();
        self::assertGreaterThan(0, (int) $this->settings->get('queue.last_purge'));

        // stale_queued z aktywnym backoffem NIE jest odbierany
        $id = $this->queued();
        $this->runner->register('payment-type', fn (): array => [
            'success' => false, 'retryable' => true, 'message' => 'x',
        ]);
        $this->repo->claim($id);
        $this->repo->fail($id, 'blad', true);
        // +4 s: starsze niż 3 s (kandydat), ale backoff (5 s) jeszcze aktywny
        $this->clock->advance(4);

        self::assertSame(0, $this->runner->sweep(), 'backoff chroni przed strzałem co sweep');
    }
}
