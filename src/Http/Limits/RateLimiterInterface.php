<?php

declare(strict_types=1);

namespace ProtezaApi\Http\Limits;

/**
 * Rate-limiterikontrakt (S1): bucket + klucz (IP) + limit w oknie.
 *
 * Implementacje: ArrayRateLimiter (proces serwisu — okno ślizgające),
 * docelowo dzielona (Redis/MEMORY tabelka), gdy serwis stanie w więcej
 * niż jednym workerze.
 */
interface RateLimiterInterface
{
    /** Zarejestrowuj trafienie. false = limit przekroczony (429). */
    public function hit(string $bucket, string $key, int $limit, int $windowSeconds): bool;

    /** Zeruje licznik (udane logowanie 2FA kasuje swoje próby). */
    public function reset(string $bucket, string $key): void;
}
