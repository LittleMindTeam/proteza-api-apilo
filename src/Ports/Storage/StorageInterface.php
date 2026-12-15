<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Storage;

/**
 * Trwałość kolejki zadań (odpowiednik tabeli z wtyczki).
 *
 * Job = tablica asocjacyjna. Minimalny kształt (weryfikowany przy portingu
 * JobRepository — tu jest szew, nie schemat):
 *   id, operation, payload, status(queued|running|done|failed),
 *   attempts, max_attempts, run_at, locked_until, idempotency_key,
 *   result, error, created_at, updated_at
 *
 * Implementacje: PdoStorage (MySQL w serwisie), ArrayStorage (testy).
 */
interface StorageInterface
{
    /** Wrzuć zadanie do kolejki. Unikalność idempotency_key pilnuje storage. */
    public function insert(array $job): void;

    public function find(string $id): ?array;

    /** Nadpisz pola zadania (status, attempts, result, error, locked_until...). */
    public function update(string $id, array $fields): void;

    /**
     * Znajdź po kluczu idempotencji — jeżeli istnieje, nowe żądanie NIE
     * tworzy drugiego zadania, tylko zwraca istniejące (kontrakt: klient
     * może bezkarnie powtórzyć request z tym samym Idempotency-Key).
     */
    public function findByIdempotencyKey(string $key): ?array;

    /**
     * Pobierz zadania gotowe do wykonania (status=queued, run_at <= $now)
     * i oznacz je jako running w jednej operacji atomowej — dwa workerzy
     * nigdy nie mogą wziąć tego samego wiersza.
     *
     * @return array<int, array> przejęte zadania
     */
    public function claimDue(int $limit, int $now): array;

    /**
     * Sweep osieroconych: zadania `running`, których lock wygasł
     * (locked_until < $now) → z powrotem do `queued` z podbiciem attempts.
     * Zwraca liczbę uratowanych.
     */
    public function sweepOrphans(int $now): int;

    /** Liczniki per status: ['queued' => n, 'running' => n, ...] — do /health. */
    public function countsByStatus(): array;

    /**
     * Nazwany lock rozproszony (singleton sweepa, jedna sonda sesji naraz).
     * false = ktoś inny trzyma.
     */
    public function lock(string $name, int $ttlSeconds, int $now): bool;

    public function unlock(string $name): void;
}
