<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Support;

use ProtezaApi\Ports\Clock\ClockInterface;

/** Zegar do testów: czas stoi, dopóki go nie przesuniesz. */
final class FakeClock implements ClockInterface
{
    public function __construct(private int $now = 1700000000)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function sleep(int $seconds): void
    {
        $this->now += max(0, $seconds);
    }

    public function sleepMs(int $milliseconds): void
    {
        $this->now += intdiv(max(0, $milliseconds), 1000);
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
