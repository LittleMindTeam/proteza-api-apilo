<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

/**
 * Widok joba w kontrakcie REST (GET /jobs/{id}, wynik dispatcha).
 * Klient czyta `{jobId, state, operation, …}` — nie surowy wiersz storage.
 */
final class JobView
{
    public static function of(?array $job): ?array
    {
        if (null === $job) {
            return null;
        }
        return [
            'jobId'     => (string) $job['id'],
            'state'     => (string) $job['state'],
            'operation' => (string) $job['operation'],
            'orderId'   => (string) ($job['order_id'] ?? ''),
            'attempts'  => (int) ($job['attempts'] ?? 0),
            'result'    => $job['result'] ?? null,
            'error'     => (string) ($job['error'] ?? ''),
            'createdAt' => (string) ($job['created_at'] ?? ''),
            'startedAt' => $job['started_at'] ?? null,
            'finishedAt'=> $job['finished_at'] ?? null,
        ];
    }
}
