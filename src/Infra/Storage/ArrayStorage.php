<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Storage;

use ProtezaApi\Ports\Storage\StorageInterface;

/**
 * Storage w pamięci — testy i tryb jednoprocesowy bez MySQL.
 * Zachowanie lustrzane do SQL: raw wiersze (payload/result jako JSON),
 * porównania czasów na stringach UTC ('Y-m-d H:i:s').
 */
final class ArrayStorage implements StorageInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $jobs = [];

    /** @var array<string, true> */
    private array $locks = [];

    public function insert(array $job): bool
    {
        $key = $job['idempotency_key'] ?? null;
        if (null !== $key && null !== $this->findByIdempotencyKey((string) $key)) {
            return false; // UNIQUE violation → dedup u wołającego
        }
        $this->jobs[(string) $job['id']] = $job;
        return true;
    }

    public function find(string $id): ?array
    {
        return $this->jobs[$id] ?? null;
    }

    public function findByIdempotencyKey(string $storedKey): ?array
    {
        foreach ($this->jobs as $job) {
            if (($job['idempotency_key'] ?? null) === $storedKey) {
                return $job;
            }
        }
        return null;
    }

    public function update(string $id, array $fields): void
    {
        if (!isset($this->jobs[$id])) {
            return;
        }
        $this->jobs[$id] = array_merge($this->jobs[$id], $fields);
    }

    public function claim(string $id, int $now): bool
    {
        $job = $this->jobs[$id] ?? null;
        if (null === $job || 'queued' !== $job['state']) {
            return false; // atomiczność: drugi claimer widzi inny state
        }
        $this->jobs[$id]['state'] = 'running';
        $this->jobs[$id]['started_at'] = gmdate('Y-m-d H:i:s', $now);
        $this->jobs[$id]['attempts'] = (int) $job['attempts'] + 1;
        return true;
    }

    public function recoverStaleRunning(string $id): bool
    {
        if (!isset($this->jobs[$id]) || 'running' !== $this->jobs[$id]['state']) {
            return false;
        }
        $this->jobs[$id]['state'] = 'queued';
        $this->jobs[$id]['started_at'] = null;
        return true;
    }

    public function staleQueued(int $olderThanSeconds, int $limit, int $now): array
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        $nowS = gmdate('Y-m-d H:i:s', $now);
        $out = [];
        foreach ($this->jobs as $job) {
            if ('queued' !== $job['state']) {
                continue;
            }
            if (!($job['created_at'] < $edge)) {
                continue;
            }
            // R9: next_run_at to termin backoffu — przed terminem pomijamy.
            $next = $job['next_run_at'] ?? null;
            if (null !== $next && '' !== $next && $next > $nowS) {
                continue;
            }
            $out[] = $job;
        }
        return $this->sortLimit($out, 'created_at', true, $limit);
    }

    public function staleRunning(int $olderThanSeconds, int $limit, int $now): array
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        $out = [];
        foreach ($this->jobs as $job) {
            if ('running' === $job['state']
                && null !== ($job['started_at'] ?? null)
                && $job['started_at'] < $edge
            ) {
                $out[] = $job;
            }
        }
        return $this->sortLimit($out, 'started_at', true, $limit);
    }

    public function countsByState(): array
    {
        $out = ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0];
        foreach ($this->jobs as $job) {
            $state = (string) $job['state'];
            $out[$state] = ($out[$state] ?? 0) + 1;
        }
        return $out;
    }

    public function recent(int $limit, string $state = ''): array
    {
        $out = [];
        foreach ($this->jobs as $job) {
            if ('' === $state || $job['state'] === $state) {
                $out[] = $job;
            }
        }
        return $this->sortLimit($out, 'created_at', false, $limit, 'id');
    }

    public function purgeFinished(int $olderThanSeconds, int $now): int
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        $removed = 0;
        foreach ($this->jobs as $id => $job) {
            if (in_array($job['state'], ['done', 'failed'], true)
                && null !== ($job['finished_at'] ?? null)
                && $job['finished_at'] < $edge
            ) {
                unset($this->jobs[$id]);
                $removed++;
            }
        }
        return $removed;
    }

    public function delete(string $id): void
    {
        unset($this->jobs[$id]);
    }

    public function deleteByOperation(string $operation): void
    {
        foreach ($this->jobs as $id => $job) {
            if (($job['operation'] ?? '') === $operation) {
                unset($this->jobs[$id]);
            }
        }
    }

    public function lock(string $name): bool
    {
        if (isset($this->locks[$name])) {
            return false;
        }
        $this->locks[$name] = true;
        return true;
    }

    public function unlock(string $name): void
    {
        unset($this->locks[$name]);
    }

    /**
     * @param list<array> $rows
     * @return list<array>
     */
    private function sortLimit(array $rows, string $key, bool $asc, int $limit, ?string $secondary = null): array
    {
        usort($rows, static function (array $a, array $b) use ($key, $asc, $secondary): int {
            $cmp = strcmp((string) ($a[$key] ?? ''), (string) ($b[$key] ?? ''));
            if (0 === $cmp && null !== $secondary) {
                $cmp = strcmp((string) ($a[$secondary] ?? ''), (string) ($b[$secondary] ?? ''));
            }
            return $asc ? $cmp : -$cmp;
        });
        return array_slice($rows, 0, max(1, $limit));
    }
}
