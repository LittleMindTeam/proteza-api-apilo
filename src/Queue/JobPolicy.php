<?php

declare(strict_types=1);

namespace ProtezaApi\Queue;

/**
 * Polityka kolejki — jedyne miejsca z twardymi liczbami.
 * Wartości przeniesione 1:1 ze wtyczki (tam: Jobs/Schema.php).
 */
final class JobPolicy
{
    /** Ile razy można ponowić zadanie, zanim uznamy je za poległe. */
    public const MAX_ATTEMPTS = 3;

    /**
     * Budżet żądania `?wait=1` (kontrakt 55 s — nginx zrywa po 60 s,
     * 5 s zapasu na spakowanie odpowiedzi).
     */
    public const INLINE_BUDGET_S = 55;

    /** Retencja kolejki: done/failed starsze niż N dni. */
    public const RETENTION_DAYS = 30;

    /** Throttle purgi: raz na N sekund. */
    public const PURGE_INTERVAL_S = 6 * 3600;

    /**
     * Backoff ponowienia (R9): po nieudanej próbie nr $attempts czekamy
     * tyle sekund zanim kolejny strzał. Cel: przy przyczynowej awarii
     * Apilo NIE strzelać 3 razy w kilka sekund — 1 → 5 s, 2 → 15 s,
     * 3+ → 40 s rozkłada strzały na ~20-45 s.
     */
    public static function backoffSeconds(int $attempts): int
    {
        $map = [5, 15, 40];
        return $map[max(1, $attempts) - 1] ?? 40;
    }
}
