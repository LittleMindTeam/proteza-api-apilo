<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Core;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Core\Envelope;

final class EnvelopeTest extends TestCase
{
    public function testSuccessShape(): void
    {
        $body = Envelope::success(['ok' => true, 'queue' => ['queued' => 0]]);

        self::assertTrue($body['success']);
        self::assertTrue($body['ok']);
        self::assertSame(['queued' => 0], $body['queue']);
    }

    public function testAcceptedCarriesJobId(): void
    {
        $body = Envelope::accepted('job-123', ['dry_run' => true]);

        self::assertTrue($body['success']);
        self::assertSame('job-123', $body['jobId']);
        self::assertTrue($body['dry_run']);
    }

    public function testErrorShapeIsPartOfContract(): void
    {
        $body = Envelope::error('invalid_token', 'Bad token', 401);

        self::assertFalse($body['success']);
        self::assertSame('invalid_token', $body['error']['code']);
        self::assertSame('Bad token', $body['error']['message']);
        self::assertSame(401, $body['error']['status']);
    }
}
