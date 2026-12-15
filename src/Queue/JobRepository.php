<?php

declare(strict_types=1);

namespace ProtezaApi\Queue;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Storage\StorageInterface;

/**
 * Repozytorium zadań (kolejka) — cykl: queued → running → done | failed
 * (albo powrót do queued przy retry). Port logiki 1:1 z wtyczki
 * (tam: Jobs/JobRepository.php), przez port StorageInterface.
 *
 * Idempotencja: klucz SCOPOWANY — w storage leży
 * `sha256(operation|order_id|klucz)`, nie surowy klucz klienta. Bez
 * scope'owania ten sam klucz dla dwóch żądań (np. klucz = orderId:
 * najpierw `prices`, potem `items`) deduplikowałby się globalnie
 * i druga operacja NIGDY by nie wykonała się (cicha utrata aktualizacji).
 * Podgląd `dry_run` klucza w ogóle nie zapisuje — zero skutków ubocznych.
 *
 * @phpstan-type Job array<string, mixed>
 */
final class JobRepository
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Nowe zadanie (albo istniejące dla tego samego klucza idempotencji).
     *
     * @return array{job: ?Job, dedup: bool} dedup=true → znaleziono po kluczu;
     *         job=null, dedup=false → insert nie przeszedł z innego powodu.
     */
    public function create(string $operation, string $orderId, array $payload, string $idempotencyKey = ''): array
    {
        $idempotencyKey = trim($idempotencyKey);
        $storedKey = '';
        if ('' !== $idempotencyKey) {
            $storedKey = self::scopeKey($operation, $orderId, $payload, $idempotencyKey);
            $existing = $this->findByStoredKey($storedKey);
            if (null !== $existing) {
                return ['job' => $existing, 'dedup' => true];
            }
        }

        $now = $this->clock->now();
        $job = [
            'id'              => 'apa_' . bin2hex(random_bytes(8)),
            'operation'       => $operation,
            'order_id'        => $orderId,
            'payload'         => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'state'           => 'queued',
            'attempts'        => 0,
            'idempotency_key' => ('' !== $storedKey) ? $storedKey : null,
            'result'          => null,
            'error'           => null,
            'created_at'      => gmdate('Y-m-d H:i:s', $now),
            'started_at'      => null,
            'finished_at'     => null,
            'next_run_at'     => null,
        ];

        // Wyścig dwu żądań z tym samym kluczem: INSERT zgłasza naruszenie
        // UNIQUE → czytamy zwycięzcę i zwracamy jego zadanie (dedup).
        if (!$this->storage->insert($job)) {
            if ('' !== $storedKey) {
                $existing = $this->findByStoredKey($storedKey);
                if (null !== $existing) {
                    return ['job' => $existing, 'dedup' => true];
                }
            }
            return ['job' => null, 'dedup' => false];
        }

        return ['job' => $this->get((string) $job['id']), 'dedup' => false];
    }

    public function get(string $id): ?array
    {
        return $this->hydrate($this->storage->find($id));
    }

    /** Szukanie po SCOPOWANYM kluczu (patrz scopeKey()). */
    public function findByStoredKey(string $storedKey): ?array
    {
        return $this->hydrate($this->storage->findByIdempotencyKey($storedKey));
    }

    /**
     * Klucz idempotencji scope'owany: sha256(operacja|zamówienie|klucz).
     *
     * Ten sam surowy klucz w innym scope = INNY klucz → osobne zadanie.
     * `dry_run` zwraca pusty klucz: podgląd nie ma skutków ubocznych,
     * a „podgląd → realizacja" z tym samym kluczem zawsze tworzy
     * osobne, realne zadanie.
     *
     * @return string 64 znaki hex albo '' gdy nie przechowujemy klucza.
     */
    public static function scopeKey(string $operation, string $orderId, array $payload, string $rawKey): string
    {
        if (!empty($payload['dry_run'])) {
            return '';
        }
        return hash('sha256', $operation . '|' . $orderId . '|' . $rawKey);
    }

    /** Ostatnie zadania (najnowsze pierwsze); $state='' = wszystkie. */
    public function recent(int $limit = 25, string $state = ''): array
    {
        $rows = $this->storage->recent(max(1, $limit), $state);
        return array_map($this->hydrate(...), $rows);
    }

    /** Liczniki stanów — pasek zdrowia kolejki w /health i dashboardzie. */
    public function stateCounts(): array
    {
        $counts = $this->storage->countsByState();
        return [
            'queued'  => (int) ($counts['queued'] ?? 0),
            'running' => (int) ($counts['running'] ?? 0),
            'done'    => (int) ($counts['done'] ?? 0),
            'failed'  => (int) ($counts['failed'] ?? 0),
        ];
    }

    /**
     * Przejęcie zadania do wykonania (atomiczny queued → running).
     * Zwraca true tylko dla jednego procesu — drugi dostaje false.
     */
    public function claim(string $id): bool
    {
        return $this->storage->claim($id, $this->clock->now());
    }

    public function finish(string $id, array $result): void
    {
        $this->storage->update($id, [
            'state'       => 'done',
            'result'      => json_encode($result, JSON_UNESCAPED_UNICODE),
            'error'       => null,
            'finished_at' => gmdate('Y-m-d H:i:s', $this->clock->now()),
        ]);
    }

    /**
     * Zadanie nieudane. retryable=true → wraca do queued (jeśli pula
     * prób się nie wyczerpała), inaczej → failed.
     *
     * @param ?array $result Opcjonalny wynik do zachowania (np.
     *                       {success:false, code:'2fa_required'} — klient
     *                       rozpoznaje kod błędu przez GET /jobs/{id}).
     * @return string nowy stan: 'queued' | 'failed'
     */
    public function fail(string $id, string $error, bool $retryable, ?array $result = null): string
    {
        $job = $this->get($id);
        $attempts = (int) ($job['attempts'] ?? 0);
        $next = ($retryable && null !== $job && $attempts < JobPolicy::MAX_ATTEMPTS)
            ? 'queued'
            : 'failed';

        // R9: retryable → backoff (next_run_at = teraz + backoff). Nie
        // próbujemy ponawiać od razu — 3 strzały w kilka sekund przy
        // przyczynowej awarii Apilo to tylko zbędne obciążenie.
        $nextRun = ('queued' === $next)
            ? gmdate('Y-m-d H:i:s', $this->clock->now() + JobPolicy::backoffSeconds($attempts))
            : null;

        $this->storage->update($id, [
            'state'       => $next,
            'error'       => mb_substr($error, 0, 1900),
            'result'      => (null !== $result) ? json_encode($result, JSON_UNESCAPED_UNICODE) : null,
            'finished_at' => ('failed' === $next) ? gmdate('Y-m-d H:i:s', $this->clock->now()) : null,
            'next_run_at' => $nextRun,
        ]);
        return $next;
    }

    /** Zdejmuje backoff — wymuszenie natychmiastowego ponowienia (testy, ręczne odblokowanie). */
    public function releaseBackoff(string $id): void
    {
        $this->storage->update($id, ['next_run_at' => null]);
    }

    /**
     * Zadania do odbioru: queued od dłuższego czasu i bez aktywnego
     * backoffu (next_run_at <= teraz) — młodsze pomijamy, bo prawdopodobnie
     * właśnie startują; przed terminem backoffu pomijamy, bo przyczynowa
     * awaria nie dostaje strzałów co request.
     */
    public function staleQueued(int $olderThanSeconds = 3, int $limit = 1): array
    {
        $now = $this->clock->now();
        $rows = $this->storage->staleQueued(max(0, $olderThanSeconds), $limit, $now);
        return array_map($this->hydrate(...), $rows);
    }

    /**
     * Zadania `running`, których wykonawca nie żyje (R2). Ostatecznym
     * arbitrem jest lock w JobRunner::run() — ten zbiór służy do
     * proaktywnego wabienia odzyskania przez sweep().
     */
    public function staleRunning(int $olderThanSeconds = 120, int $limit = 1): array
    {
        $rows = $this->storage->staleRunning(max(0, $olderThanSeconds), $limit, $this->clock->now());
        return array_map($this->hydrate(...), $rows);
    }

    /** Reset running → queued po padnięciu wykonawcy (TYLKO pod lockiem). */
    public function recoverStaleRunning(string $id): bool
    {
        return $this->storage->recoverStaleRunning($id);
    }

    /**
     * Retencja jobów (S6): done/failed starsze niż $days kasowane —
     * bez tego tabela (payload + result) rośnie w nieskończoność.
     * Świadomość dedupu: po purdze powtórka z tym samym Idempotency-Key
     * utworzy NOWY job zamiast zwrócić stary wynik — dlatego 30 dni
     * (świeże dedupy są nietknięte).
     */
    public function purgeFinished(int $days): int
    {
        return $this->storage->purgeFinished(max(1, $days) * 86400, $this->clock->now());
    }

    public function delete(string $id): void
    {
        $this->storage->delete($id);
    }

    public function deleteByOperation(string $operation): void
    {
        $this->storage->deleteByOperation($operation);
    }

    /** Lock na job (drugi proces nie wykonuje tego samego zadania). */
    public function lock(string $name): bool
    {
        return $this->storage->lock($name);
    }

    public function unlock(string $name): void
    {
        $this->storage->unlock($name);
    }

    /** Wiersz storage → tablica z dekodowanym payload/result. */
    private function hydrate(?array $row): ?array
    {
        if (null === $row || !isset($row['id'])) {
            return null;
        }
        $row['payload']  = json_decode((string) ($row['payload'] ?? ''), true);
        $row['result']   = (null !== ($row['result'] ?? null)) ? json_decode((string) $row['result'], true) : null;
        $row['attempts'] = (int) ($row['attempts'] ?? 0);
        $row['error']    = null !== ($row['error'] ?? null) ? (string) $row['error'] : '';
        return $row;
    }
}
