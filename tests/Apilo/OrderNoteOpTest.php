<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\OrderNoteOp;

/**
 * Kontrakt czystych walidatorów `order.note` (API §3.3): sanityzacja
 * komentarza i enum typu notatki — bez sieci i bez kolejki.
 */
final class OrderNoteOpTest extends TestCase
{
    public function testParseCommentStripsMarkupAndControlChars(): void
    {
        $out = OrderNoteOp::parseComment("  <b>Uwaga</b>\x07\x08 — tekst\nlinia  ");

        self::assertSame("Uwaga — tekst\nlinia", $out);
    }

    public function testParseCommentRejectsEmptyOrTooLong(): void
    {
        self::assertNull(OrderNoteOp::parseComment(null), 'pole wymagane');
        self::assertNull(OrderNoteOp::parseComment(42), 'tylko tekst');
        self::assertNull(OrderNoteOp::parseComment('   '), 'po sanityzacji puste');
        self::assertNull(OrderNoteOp::parseComment('<i></i>'), 'zostały tylko tagi');
        self::assertNull(
            OrderNoteOp::parseComment(str_repeat('a', OrderNoteOp::COMMENT_MAX + 1)),
            'powyżej enum upstreama'
        );
    }

    public function testParseCommentAcceptsBoundaryLength(): void
    {
        $exact = str_repeat('a', OrderNoteOp::COMMENT_MAX);
        self::assertSame($exact, OrderNoteOp::parseComment($exact));
    }

    public function testParseTypeDefaultsToInternal(): void
    {
        self::assertSame(OrderNoteOp::TYPE_INTERNAL, OrderNoteOp::parseType(null));
        self::assertSame(OrderNoteOp::TYPE_INTERNAL, OrderNoteOp::parseType(''));
        self::assertSame(OrderNoteOp::TYPE_CLIENT, OrderNoteOp::parseType(1));
        self::assertSame(OrderNoteOp::TYPE_INTERNAL, OrderNoteOp::parseType('2'), 'cyfry jako string');
    }

    public function testParseTypeRejectsOtherValues(): void
    {
        self::assertNull(OrderNoteOp::parseType(3));
        self::assertNull(OrderNoteOp::parseType('1a'));
        self::assertNull(OrderNoteOp::parseType(true));
        self::assertNull(OrderNoteOp::parseType(['2']));
    }
}
