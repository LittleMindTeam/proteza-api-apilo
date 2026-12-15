<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Clock;

/**
 * Zegar — cały czas w kodzie domenowym płynie przez ten port.
 * W testach: FakeClock (ręczne przesuwanie), w serwisie: SystemClock.
 */
interface ClockInterface
{
    /** Aktualny czas jako unix timestamp (sekundy). */
    public function now(): int;

    /** Zatrzymaj wątek zadaną liczbę sekund. */
    public function sleep(int $seconds): void;

    /** Zatrzymaj wątek zadaną liczbą milisekund (np. polling OTP). */
    public function sleepMs(int $milliseconds): void;
}
