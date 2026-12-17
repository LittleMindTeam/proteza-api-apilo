<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\OrderPaymentOp;

/**
 * Kontrakt czystych walidatorów `order.amount`/`order.payment`
 * (API §3.3): kwota z enum upstreama, data tylko w formacie daty/ISO,
 * sanityzacja idExternal i komentarza — bez sieci i bez kolejki.
 */
final class OrderPaymentOpTest extends TestCase
{
    public function testParseAmountAcceptsContractRange(): void
    {
        self::assertSame('0.01', OrderPaymentOp::parseAmount(0.01));
        self::assertSame('1259.98', OrderPaymentOp::parseAmount(1259.98));
        self::assertSame('1259.98', OrderPaymentOp::parseAmount('1259.98'));
        self::assertSame('10', OrderPaymentOp::parseAmount(10), 'round do 2 miejsc');
        self::assertSame('9999999.99', OrderPaymentOp::parseAmount('9999999.99'));
    }

    public function testParseAmountRejectsOutOfRange(): void
    {
        self::assertNull(OrderPaymentOp::parseAmount(0), 'poniżej progu 0.01');
        self::assertNull(OrderPaymentOp::parseAmount(10000000), 'powyżej 9999999.99');
        self::assertNull(OrderPaymentOp::parseAmount('12,50'), 'przecinek to nie liczba dla PHP');
        self::assertNull(OrderPaymentOp::parseAmount('abc'));
        self::assertNull(OrderPaymentOp::parseAmount(null));
        self::assertNull(OrderPaymentOp::parseAmount(['10']));
        self::assertNull(OrderPaymentOp::parseAmount(NAN));
    }

    public function testParseDateAcceptsDateAndIsoOnly(): void
    {
        self::assertSame('2026-12-12T00:00:00+00:00', OrderPaymentOp::parseDate('2026-12-12'));
        self::assertSame('2026-12-12T20:00:00+00:00', OrderPaymentOp::parseDate('2026-12-12T20:00:00Z'));
        self::assertSame('2026-12-12T19:00:00+00:00', OrderPaymentOp::parseDate('2026-12-12 20:00:00+01:00'), 'normalizacja do UTC');
    }

    public function testParseDateRejectsFreeText(): void
    {
        self::assertNull(OrderPaymentOp::parseDate('wczoraj'), 'strtotime na dowolnym tekście zapisywałby datę z przeszłości');
        self::assertNull(OrderPaymentOp::parseDate('12.12.2026'), 'inny format daty');
        self::assertNull(OrderPaymentOp::parseDate(''), 'puste');
        self::assertNull(OrderPaymentOp::parseDate(str_repeat('2026-12-12T20:00:00Z', 3)), 'za długie');
        self::assertNull(OrderPaymentOp::parseDate(true));
    }

    public function testParseCommentStripsMarkupAndEnforcesLimit(): void
    {
        self::assertSame('POD', OrderPaymentOp::parseComment(' POD '));
        self::assertSame('zwykly', OrderPaymentOp::parseComment('<b>zwykly</b>'));
        self::assertSame('', OrderPaymentOp::parseComment('<i></i>'), 'po sanityzacji puste = brak pola');
        self::assertNull(OrderPaymentOp::parseComment(str_repeat('a', 129)));
        self::assertSame(str_repeat('a', 128), OrderPaymentOp::parseComment(str_repeat('a', 128)));
        self::assertNull(OrderPaymentOp::parseComment(['x']), 'tablica to nie tekst');
    }

    public function testParseIdExternalScrubsAndLimits(): void
    {
        self::assertSame('EXT-1_a.b', OrderPaymentOp::parseIdExternal('EXT-1_a.b'));
        self::assertSame('abc123', OrderPaymentOp::parseIdExternal('abc123 !@#'), 'znaki spoza alfabetu kasowane');
        self::assertSame('', OrderPaymentOp::parseIdExternal('   '), 'brak pola');
        self::assertNull(OrderPaymentOp::parseIdExternal(str_repeat('a', 65)), 'za długie po sanityzacji');
        self::assertNull(OrderPaymentOp::parseIdExternal(['x']));
    }
}
