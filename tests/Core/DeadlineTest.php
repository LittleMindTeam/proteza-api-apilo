<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Core;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Core\Deadline;

final class DeadlineTest extends TestCase
{
    protected function tearDown(): void
    {
        Deadline::clear();
    }

    public function testInactiveByDefaultIsUnlimited(): void
    {
        self::assertFalse(Deadline::active());
        self::assertFalse(Deadline::exhausted());
        self::assertSame(PHP_INT_MAX, Deadline::remaining());
    }

    public function testActiveBudgetCountsDown(): void
    {
        Deadline::set(55);

        self::assertTrue(Deadline::active());
        self::assertLessThanOrEqual(55, Deadline::remaining());
        self::assertGreaterThan(50, Deadline::remaining());
        self::assertFalse(Deadline::exhausted());
    }

    public function testZeroBudgetIsExhaustedImmediately(): void
    {
        Deadline::set(0);

        self::assertTrue(Deadline::active());
        self::assertSame(0, Deadline::remaining());
        self::assertTrue(Deadline::exhausted());
        self::assertTrue(Deadline::exhausted(0));
    }

    public function testClearDeactivates(): void
    {
        Deadline::set(55);
        Deadline::clear();

        self::assertFalse(Deadline::active());
        self::assertFalse(Deadline::exhausted());
    }
}
