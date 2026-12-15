<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Storage;

/**
 * Trwałość kolejki zadań — odpowiednik tabeli `apilo_proteza_jobs`.
 *
 * Kontrakt wiersza (raw, BEZ dekodowania JSON — dekoduje JobRepository):
 *   id, operation, order_id, payload (json), state (queued|running|done|failed),
 *   attempts, idempotency_key (sha256 scope'owany, NULL), result (json),
 *   error, created_at, started_at, finished_at, next_run_at
 * Czasy: 'Y-m-d H:i:s' w UTC (tak jak w wtyczce).
 *
 * Implementacje: ArrayStorage (testy), PdoStorage (MySQL — GET_LOCK,
 * atomiczny claim przez UPDATE ... WHERE state='queued').
 */
interface StorageInterface
{
    /**
     * INSERT wiersza. false = naruszenie UNIQUE na idempotency_key
     * (wyścig dwóch żądań) — wołający czyta wtedy istniejący wiersz
     * przez findByIdempotencyKey() i robi dedup.
     */
    public function insert(array $job): bool;

    public function find(string $id): ?array;

    /** Wiersz po scope'owanym kluczu idempotencji (sha256), nie surowym. */
    public function findByIdempotencyKey(string $storedKey): ?array;

    /** Nadpisane pola wiersza (state, result, error, next_run_at...). */
    public function update(string $id, array $fields): void;

    /**
     * Atomiczny claim: queued → running + attempts+1 + started_at.
     * Zwraca true TYLKO dla jednego procesu (drugi widzi inny state).
     */
    public function claim(string $id, int $now): bool;

    /**
     * running → queued (started_at=NULL) po padnięciu wykonawcy.
     * true = wiersz faktycznie zmieniony.
     */
    public function recoverStaleRunning(string $id): bool;

    /**
     * queued starsze niż próg i gotowe (next_run_at pusty albo <= $now),
     * najstarsze pierwsze — kandydaci do odbioru.
     */
    public function staleQueued(int $olderThanSeconds, int $limit, int $now): array;

    /** running, których started_at przekroczył próg — podejrzane o padnięcie. */
    public function staleRunning(int $olderThanSeconds, int $limit, int $now): array;

    /** ['queued' => n, 'running' => n, 'done' => n, 'failed' => n] */
    public function countsByState(): array;

    /** Ostatnie zadania (created_at DESC, id DESC), opcjonalnie filtr stanu. */
    public function recent(int $limit, string $state = ''): array;

    /** Retencja: done/failed starsze niż $olderThanSeconds. Zwraca liczbę. */
    public function purgeFinished(int $olderThanSeconds, int $now): int;

    public function delete(string $id): void;

    /** Sprzątanie testów / operacyjne usuwanie po operacji. */
    public function deleteByOperation(string $operation): void;

    /**
     * Nazwany lock rozproszony — odpowiednik MySQL GET_LOCK na job_id
     * (drugi proces nie wykonuje tego samego zadania). Implementacja
     * PDO trzyma lock na połączeniu — znika z nim, jak GET_LOCK.
     */
    public function lock(string $name): bool;

    public function unlock(string $name): void;
}
