<?php

declare(strict_types=1);

namespace ProtezaApi\Http\Limits;

use ProtezaApi\Ports\Clock\ClockInterface;

/**
 * Rate-limit w pamięci procesu — okno ślizgające (lista trafień per
 * bucket:key). Wystarcza przy jednym workerze; przy wielu podmień
 * implementację na dzieloną (ta sama sygnatura).
 */
final class ArrayRateLimiter implements RateLimiterInterface
{
    /** @var array<string, list<int>> klucz: "{bucket}|{key}" → znaczniki */
    private array $hits = [];

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function hit(string $bucket, string $key, int $limit, int $windowSeconds): bool
    {
        $now = $this->clock->now();
        $k = $bucket . '|' . $key;
        $edge = $now - $windowSeconds;

        $recent = array_values(array_filter($this->hits[$k] ?? [], static fn (int $ts): bool => $ts > $edge));
        if (count($recent) >= $limit) {
            $this->hits[$k] = $recent;
            return false;
        }
        $recent[] = $now;
        $this->hits[$k] = $recent;
        return true;
    }

    public function reset(string $bucket, string $key): void
    {
        unset($this->hits[$bucket . '|' . $key]);
    }
}
