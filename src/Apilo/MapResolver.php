<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

/**
 * Wspólne rozpoznawanie wpisu klienta w słowniku Apilo (id / key / nazwa).
 *
 * Port `Support\MapResolver` z wtyczki — kody błędów, komunikaty i klucz
 * encji w wyniku narzuca wzywający; resolver jest mechaniką, nie polityką.
 *
 * Kolejność kroków (identyczna jak we wtyczce):
 *  1. id (liczba albo same cyfry) — trafienie; nieznane id przy
 *     nieświeżym cache = jedno ponowne pobranie słownika (`retry`),
 *     żeby 422 nie był fałszywy;
 *  2. key (bez rozróżniania wielkości liter);
 *  3. nazwa po normalizacji (bez ogonków, małe litery);
 *  4. unikalny fragment nazwy — TYLKO w jedną stronę (nazwa zawiera
 *     wpis; odwrotne porównanie zgadywałoby);
 *  5. otherwise: `unknown_*` (albo `invalid_*` dla wejścia nienapisowego).
 *
 * Wieloznaczność NIGDY nie jest rozstrzygana — dostajemy `ambiguous_*`
 * z kandydatami (maks. 10), decyzja należy do klienta.
 */
final class MapResolver
{
    /**
     * Rozpoznanie wpisu w słowniku.
     *
     * @param array $a Argumenty:
     *   input    mixed — wpis klienta (id, key, nazwa, fragment);
     *   items    array — słownik pozycji [{id, key, name}, …];
     *   field    string — klucz encji w wyniku ('paymentType', 'status', 'tag');
     *   kind     string — prefiks kodów ('status' → invalid/unknown/ambiguous_status);
     *   fresh    bool — czy słownik właśnie przyszedł z Apilo (true = brak retry);
     *   retry    callable|null — ponowne resolve z odświeżonym słownikiem;
     *   messages array{invalid:string, unknown:string, ambiguous:string}
     *            — teksty z placeholderami {shown} i {count}.
     * @return array{ok:bool, <field>:?array, code:string, http:int,
     *               message:string, candidates?:list<array>}
     */
    public static function resolve(array $a): array
    {
        $field = (string) ($a['field'] ?? 'item');
        $kind = (string) ($a['kind'] ?? 'item');
        $items = is_array($a['items'] ?? null) ? array_values($a['items']) : [];
        $msg = is_array($a['messages'] ?? null) ? $a['messages'] : [];
        $input = $a['input'] ?? null;
        $fresh = !empty($a['fresh']);
        $retry = (isset($a['retry']) && is_callable($a['retry'])) ? $a['retry'] : null;

        $mk = static function (bool $ok, $item, string $code, int $http, string $message, array $extra = []) use ($field): array {
            return array_merge([
                $field => $item,
                'ok'      => $ok,
                'code'    => $code,
                'http'    => $http,
                'message' => $message,
            ], $extra);
        };

        $shownOf = static fn ($value): string => is_scalar($value) ? self::shown((string) $value) : '';

        // 1) id (liczba albo same cyfry).
        if (is_int($input) || (is_string($input) && 1 === preg_match('/^\d+$/', trim($input)))) {
            $id = (int) $input;
            foreach ($items as $it) {
                if (isset($it['id']) && (int) $it['id'] === $id) {
                    return $mk(true, $it, 'ok', 200, '');
                }
            }
            // Nieznane id w cache'ach: mogło wejść w Apilo po ostatnim
            // pobraniu (TTL 1 h) — jedno ponowne pobranie, żeby 422 nie
            // był fałszywy (backoff MapCache i tak nie pozwala strzelić
            // w padający upstream). `fresh=true` = przed chwilą pobraliśmy
            // z Apilo, więc id naprawdę nie istnieje — drugi strzał bez sensu.
            if (!$fresh && null !== $retry) {
                $again = $retry($input);
                if (is_array($again)) {
                    return $again;
                }
            }
            return $mk(
                false,
                null,
                'unknown_' . $kind,
                422,
                strtr((string) ($msg['unknown'] ?? ''), ['{shown}' => $shownOf($input)])
            );
        }

        // Wejście nienapisowe i nie-numeryczne (tablica, bool, null, float).
        if (!is_string($input) || '' === trim($input)) {
            return $mk(false, null, 'invalid_' . $kind, 422, (string) ($msg['invalid'] ?? ''));
        }

        $raw = trim($input);

        // 2) key (bez rozróżniania wielkości liter).
        $byKey = [];
        foreach ($items as $it) {
            if (isset($it['key']) && 0 === strcasecmp((string) $it['key'], $raw)) {
                $byKey[] = $it;
            }
        }
        if (1 === count($byKey)) {
            return $mk(true, $byKey[0], 'ok', 200, '');
        }
        if (count($byKey) > 1) {
            return self::ambiguous($mk, $msg, $raw, $byKey, $kind);
        }

        // 3) + 4) nazwa znormalizowana i unikalny fragment nazwy — jeden
        //    przebieg po słowniku (normalizacja potrafi być droga).
        $needle = self::norm($raw);
        $byName = [];
        foreach ($items as $it) {
            $name = isset($it['name']) ? self::norm((string) $it['name']) : '';
            $byName[$name][] = $it;
        }

        $exact = ('' !== $needle && isset($byName[$needle])) ? $byName[$needle] : [];
        if (1 === count($exact)) {
            return $mk(true, $exact[0], 'ok', 200, '');
        }
        if (count($exact) > 1) {
            return self::ambiguous($mk, $msg, $raw, $exact, $kind);
        }

        // 4. unikalny fragment wpisany przez klienta — TYLKO w jedną stronę.
        $partial = [];
        if ('' !== $needle) {
            foreach ($byName as $normName => $group) {
                if ('' !== $normName && false !== strpos((string) $normName, $needle)) {
                    foreach ($group as $it) {
                        $partial[] = $it;
                    }
                }
            }
        }
        if (1 === count($partial)) {
            return $mk(true, $partial[0], 'ok', 200, '');
        }
        if (count($partial) > 1) {
            return self::ambiguous($mk, $msg, $raw, $partial, $kind);
        }

        return $mk(
            false,
            null,
            'unknown_' . $kind,
            422,
            strtr((string) ($msg['unknown'] ?? ''), ['{shown}' => $shownOf($raw)])
        );
    }

    /**
     * Wynik `ambiguous_*` z kandydatami (maks. 10) i komunikatem.
     *
     * @param callable $mk       builder wyniku z resolve().
     * @param array    $msg      mapy komunikatów (placeholdery).
     * @param string   $raw      wpis klienta (do pokazania).
     * @param array    $matches  dopasowane pozycje.
     * @param string   $kind     prefiks kodu.
     */
    private static function ambiguous(callable $mk, array $msg, string $raw, array $matches, string $kind): array
    {
        $candidates = [];
        foreach (array_slice($matches, 0, 10) as $it) {
            $candidates[] = [
                'id'   => isset($it['id']) ? (int) $it['id'] : 0,
                'key'  => isset($it['key']) ? (string) $it['key'] : '',
                'name' => isset($it['name']) ? (string) $it['name'] : '',
            ];
        }
        return $mk(
            false,
            null,
            'ambiguous_' . $kind,
            422,
            strtr((string) ($msg['ambiguous'] ?? ''), [
                '{shown}' => self::shown($raw),
                '{count}' => (string) count($matches),
            ]),
            ['candidates' => $candidates]
        );
    }

    /**
     * Bezpieczny wycinek surowego wejścia klienta do komunikatu błędu.
     *
     * Bez HTML, bez znaków sterujących (CRLF), maks. 120 znaków —
     * komunikat może polecieć kiedyś do HTML/logu/debuga.
     */
    public static function shown(string $input): string
    {
        $shown = self::stripTags($input);
        $shown = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $shown));
        return mb_substr($shown, 0, 120);
    }

    /** Normalizacja etykiety: bez HTML, bez ogonków, małe litery, pojedyncze spacje. */
    public static function norm(string $value): string
    {
        $value = self::stripTags($value);
        $value = self::foldAccents($value);
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[\s\p{Pd}._]+/u', ' ', $value);
        return trim((string) $value);
    }

    /** Usuwanie tagów HTML (odpowiednik wp_strip_all_tags bez WP). */
    private static function stripTags(string $value): string
    {
        $value = preg_replace('#<script\b[^>]*>.*?</script>#is', ' ', $value) ?? $value;
        $value = preg_replace('#<style\b[^>]*>.*?</style>#is', ' ', $value) ?? $value;
        return (string) preg_replace('/<[^>]*>/', ' ', $value);
    }

    /**
     * Zgięcie akcentów (odpowiednik wp_remove_accents bez WP).
     *
     * Deterministyczna mapa znaków (PL + popularne łacińskie) — bez
     * iconv/locales, żeby wynik normalizacji był identyczny na każdym
     * hoście (inaczej resolve rozjechałby się między środowiskami).
     */
    private static function foldAccents(string $value): string
    {
        static $map = [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
            'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u',
            'ý' => 'y', 'ÿ' => 'y', 'č' => 'c', 'ď' => 'd', 'ě' => 'e',
            'ň' => 'n', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ů' => 'u',
            'ž' => 'z', 'ą' => 'a', 'ų' => 'u', 'į' => 'i', 'ė' => 'e',
            'ă' => 'a', 'ș' => 's', 'ț' => 't',
        ];
        return strtr($value, $map);
    }
}
