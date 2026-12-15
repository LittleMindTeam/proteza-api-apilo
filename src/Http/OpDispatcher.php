<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

use ProtezaApi\Core\Envelope;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;

/**
 * Wspólny wzorzec dispatch_op (API §3.3) — async / inline / dry-run
 * z idempotencją, identyczny dla wszystkich operacji kolejkowanych.
 *
 * | Tryb    | Wywołanie      | Efekt                                        |
 * |---------|----------------|----------------------------------------------|
 * | async   | domyślny       | 202 + jobId, bieg przez spawn → sweep        |
 * | inline  | `?wait=1`      | wykonanie w żądaniu (budżet 55 s), 200 + view |
 * | dry-run | `?dry_run=1`   | zero zapisów, ZAWSZE inline, result.wouldSubmit |
 *
 * Idempotencja: header `Idempotency-Key` (do 64 znaków) — powtórka nie
 * tworzy drugiego joba; klucz scope'owany przez JobRepository.
 */
final class OpDispatcher
{
    public const MAX_IDEMPOTENCY_LENGTH = 64;

    public function __construct(
        private readonly JobRepository $repo,
        private readonly JobRunner $runner,
    ) {
    }

    /**
     * @param string $idempotencyKey pusty = brak headera.
     * @param bool   $dryRun         query `?dry_run=1` albo body.dryRun.
     * @param bool   $wait           query `?wait=1`.
     *
     * @return array{status:int, body:array}
     * @throws HttpError 422 invalid_idempotency_key | 500 job_create_failed
     */
    public function dispatch(
        string $operation,
        string $orderId,
        array $payload,
        string $idempotencyKey = '',
        bool $dryRun = false,
        bool $wait = false,
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) > self::MAX_IDEMPOTENCY_LENGTH) {
            throw HttpError::of(
                'invalid_idempotency_key',
                'Idempotency-Key może mieć najwyżej ' . self::MAX_IDEMPOTENCY_LENGTH . ' znaków.',
                422
            );
        }

        if ($dryRun) {
            $payload['dry_run'] = true;
            $wait = true; // podgląd zawsze inline
        }

        $created = $this->repo->create($operation, $orderId, $payload, $idempotencyKey);
        $job = $created['job'];
        if (null === $job) {
            throw HttpError::of('job_create_failed', 'Nie udało się utworzyć zadania w kolejce.', 500);
        }

        if ($wait) {
            $state = $this->runner->dispatch($job, true);
            return [
                'status' => 200,
                'body'   => Envelope::success(JobView::of($state) ?? []),
            ];
        }

        // Powtórka klucza (dedup): zwracamy istniejące zadanie BEZ respawnu —
        // jego bieg trwa (albo odbierze go sweep); drugi spawn byłby strzałem
        // w próżnię. Bez dedupu: spawner (loopback) albo inline fallback.
        if (!$created['dedup']) {
            $state = $this->runner->dispatch($job, false);
        } else {
            $state = $job;
        }
        return [
            'status' => 202,
            'body'   => Envelope::accepted(
                (string) $job['id'],
                (JobView::of($state) ?? []) + ['dedup' => $created['dedup']]
            ),
        ];
    }
}
