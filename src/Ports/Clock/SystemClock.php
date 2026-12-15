<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Clock;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }

    public function sleep(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    public function sleepMs(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
