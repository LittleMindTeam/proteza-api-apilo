<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\MapResolver;

/** MapResolver: id → key → nazwa → fragment, ambiguity z kandydatami. */
final class MapResolverTest extends TestCase
{
    private const ITEMS = [
        ['id' => 9, 'key' => 'STATUS_9', 'name' => 'W realizacji'],
        ['id' => 17, 'key' => 'STATUS_17', 'name' => 'Zduplikowane'],
        ['id' => 2, 'key' => 'STATUS_2', 'name' => 'Nowe'],
        ['id' => 3, 'key' => 'STATUS_3', 'name' => 'Nowe (test)'],
    ];

    private const MESSAGES = [
        'invalid'   => 'invalid-status-msg',
        'unknown'   => 'Nie rozpoznano statusu "{shown}".',
        'ambiguous' => 'Status "{shown}" pasuje do {count} pozycji.',
    ];

    private function resolve(mixed $input, array $extra = []): array
    {
        return MapResolver::resolve($merge = array_merge([
            'input'    => $input,
            'items'    => self::ITEMS,
            'field'    => 'status',
            'kind'     => 'status',
            'fresh'    => true,
            'messages' => self::MESSAGES,
        ], $extra));
    }

    public function testResolvesNumericId(): void
    {
        $r = $this->resolve(9);
        self::assertTrue($r['ok']);
        self::assertSame('STATUS_9', $r['status']['key']);
        self::assertSame('status', array_key_exists('status', $r) ? 'status' : '', 'klucz encji wg field');
    }

    public function testResolvesIdAsDigitString(): void
    {
        $r = $this->resolve('17');
        self::assertTrue($r['ok']);
        self::assertSame(17, $r['status']['id']);
    }

    public function testUnknownIdRetriesWhenCacheNotFresh(): void
    {
        $retried = null;
        $r = $this->resolve('99', [
            'fresh' => false,
            'retry' => function ($in) use (&$retried): array {
                $retried = $in;
                return ['ok' => true, 'status' => self::ITEMS[0], 'code' => 'ok', 'http' => 200, 'message' => ''];
            },
        ]);

        self::assertTrue($r['ok'], 'ponowne pobranie rozstrzyga');
        self::assertSame('99', $retried, 'retry wołany z wejściem');
    }

    public function testUnknownIdNoRetryWhenFresh(): void
    {
        $retried = false;
        $r = $this->resolve('99', [
            'fresh' => true,
            'retry' => function () use (&$retried): array {
                $retried = true;
                return [];
            },
        ]);

        self::assertFalse($r['ok']);
        self::assertSame('unknown_status', $r['code']);
        self::assertSame(422, $r['http']);
        self::assertFalse($retried, 'świeży słownik = drugi strzał bez sensu');
        self::assertStringContainsString('Nie rozpoznano statusu "99"', $r['message']);
    }

    public function testResolvesKeyCaseInsensitively(): void
    {
        $r = $this->resolve('status_9');
        self::assertTrue($r['ok']);
        self::assertSame(9, $r['status']['id']);
    }

    public function testResolvesNormalizedNameWithoutAccents(): void
    {
        $r = $this->resolve('W REALIZACJI');
        self::assertTrue($r['ok']);
        self::assertSame(9, $r['status']['id']);

        // pisownia bez ogonków
        $items = [['id' => 5, 'key' => 'S5', 'name' => 'Zakończone']];
        $r2 = MapResolver::resolve([
            'input' => 'zakonczone', 'items' => $items, 'field' => 'status',
            'kind' => 'status', 'fresh' => true, 'messages' => self::MESSAGES,
        ]);
        self::assertTrue($r2['ok'], 'normalizacja akcentów: Zakończone == zakonczone');
    }

    public function testUniqueSubstringMatches(): void
    {
        $r = $this->resolve('realizacji'); // fragment "W realizacji"
        self::assertTrue($r['ok']);
        self::assertSame(9, $r['status']['id']);
    }

    public function testSubstringOnlyOneDirection(): void
    {
        // wpis NIE zawarty w nazwie → unknown, nie zgadywanie
        $r = $this->resolve('wyslane kurierem');
        self::assertFalse($r['ok']);
        self::assertSame('unknown_status', $r['code']);
    }

    public function testAmbiguousNameWithCandidates(): void
    {
        // Dwa wpisy o nazwie normalizującej się identycznie („Nowe" i
        // „NOWE ") = jednoznaczny trafienie niemożliwe → ambiguity.
        $r = $this->resolve('Nowe', ['items' => [
            ['id' => 2, 'key' => 'STATUS_2', 'name' => 'Nowe'],
            ['id' => 11, 'key' => 'STATUS_11', 'name' => 'NOWE '],
            ['id' => 9, 'key' => 'STATUS_9', 'name' => 'W realizacji'],
        ]]);

        self::assertFalse($r['ok']);
        self::assertSame('ambiguous_status', $r['code']);
        self::assertSame(422, $r['http']);
        self::assertArrayHasKey('candidates', $r);
        self::assertCount(2, $r['candidates']);
        self::assertSame(2, $r['candidates'][0]['id']);
        self::assertStringContainsString('pasuje do 2 pozycji', $r['message']);
    }

    public function testAmbiguousSubstring(): void
    {
        $r = $this->resolve('owe'); // fragment obu "Nowe*"
        self::assertSame('ambiguous_status', $r['code']);
        self::assertCount(2, $r['candidates']);
    }

    public function testInvalidInputs(): void
    {
        foreach ([null, true, 1.5, [], '', '   '] as $bad) {
            $r = $this->resolve($bad);
            self::assertFalse($r['ok']);
            self::assertSame('invalid_status', $r['code'], 'wejście: ' . json_encode($bad));
            self::assertSame(422, $r['http']);
        }
    }

    public function testShownSanitizesInput(): void
    {
        $r = $this->resolve("<script>alert('x')</script>\r\n" . str_repeat('a', 300));

        self::assertSame('unknown_status', $r['code']);
        self::assertStringNotContainsString('<script>', $r['message']);
        self::assertLessThanOrEqual(150, mb_strlen($r['message']), 'sanityzacja + ucięcie wejścia do 120 znaków');
    }

    public function testNormStripsTagsAndCollapsesWhitespace(): void
    {
        self::assertSame('w realizacji', MapResolver::norm('  W   <b>realizacji</b>  '));
        // NBSP i półpauza w normalizacji = separator (spójnie po obu stronach
        // porównania — liczy się identyczny wynik, nie zachowanie znaku).
        self::assertSame('a b c', MapResolver::norm("A\u{00A0}\u{2013}B    C"));
    }
}
