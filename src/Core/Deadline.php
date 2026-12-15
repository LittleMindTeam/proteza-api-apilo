<?php

declare(strict_types=1);

namespace ProtezaApi\Core;

/**
 * Budżet czasu żądania `?wait=1` (port poprawki R4 ze wtyczki).
 *
 * Kontrakt obiecuje limit 55 s na operację inline (nginx zrywa po 60 s).
 * Transporty czytają exhausted()/remaining(): nie startują zapytania,
 * gdy zabrakło czasu, i ograniczają timeout do resztki budżetu — operacja
 * wraca wtedy do kolejki (`state: queued`) zamiast wisieć do zerwania.
 *
 * Poza aktywnym budżetem (async, orphans, zwykłe wywołania) nic nie jest
 * limitowane. Stan jest procesowe-globalny (budżet = bieżące żądanie),
 * stąd API jak we wzorcu — setter w dispatch(), czytanie w transportach.
 */
final class Deadline
{
    /** Zapas (s): tyle musi zostać, żeby odpowiedź zdążyła wrócić przed nginx. */
    public const SLACK_S = 2;

    /** @var int znacznik czasu (time()); 0 = budżet nieaktywny. */
    private static int $at = 0;

    /** Uruchamia budżet od teraz o $seconds sekund (0 = wygasły od razu). */
    public static function set(int $seconds): void
    {
        self::$at = time() + max(0, $seconds);
    }

    /** Kasuje budżet — zawsze w finally dispatcha. */
    public static function clear(): void
    {
        self::$at = 0;
    }

    public static function active(): bool
    {
        return self::$at > 0;
    }

    /** Ile sekund zostało; PHP_INT_MAX, gdy budżet nieaktywny. */
    public static function remaining(): int
    {
        return self::$at > 0 ? max(0, self::$at - time()) : PHP_INT_MAX;
    }

    /**
     * Czy zabrakło czasu (mniej niż $min sekund do końca).
     *
     * @param int $min wymagany resztkowy zapas w sekundach.
     */
    public static function exhausted(int $min = self::SLACK_S): bool
    {
        return self::$at > 0 && self::remaining() <= $min;
    }
}
