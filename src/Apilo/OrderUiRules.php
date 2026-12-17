<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

/**
 * Czysta logika operacji panel-flow zamówień (ceny / pozycje / usuwanie /
 * adres faktury) — port 1:1 z `OrderUiAgent` wtyczki, bez sieci i sesji.
 *
 * Podział klas: `OrderUiRules` (to, co testowalne bez transportu),
 * `PanelForm` (parsowanie HTML/pól formularza), `OrderUiOp` (przepływy
 * z sesją panelu i kolejką).
 *
 * Walidatory payloadu (`parse*`) są tuż obok logiki, którą zasilają —
 * trasy wołają je PRZED koleijką i zwracają `null` = 422.
 */
final class OrderUiRules
{
    /** Tolerancja ceny (jak oryginał: PRICE_EPS = 0.005). */
    public const PRICE_EPS = 0.005;

    /* ================================================================== *
     * Walidatory payloadu (trasa → 422 PRZED koleijką)
     * ================================================================== */

    /**
     * `POST /orders/{id}/prices` — payload `{"items":[{sku|name, price, qty?, qtyModified?}]}`.
     *
     * @return list<array{name:string,sku:string,gross:float,qty?:int,added?:bool,qtyModified?:bool}>|null
     *         null = nieprawidłowe.
     */
    public static function parsePriceTargets(mixed $raw): ?array
    {
        if (!is_array($raw) || [] === $raw) {
            return null;
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                return null;
            }
            $sku   = trim((string) ($row['sku'] ?? ''));
            $name  = trim((string) ($row['name'] ?? ''));
            $price = $row['price'] ?? $row['gross'] ?? null;
            if ('' === $sku && '' === $name) {
                return null;
            }
            if (!is_numeric($price) || (float) $price < 0) {
                return null;
            }
            $item = [
                'name'  => $name,
                'sku'   => $sku,
                'gross' => (float) $price,
            ];
            if (isset($row['qty'])) {
                // Ilość musi być liczbą całkowitą ≥ 1 — ułamki (np. 0.5)
                // odrzucamy tu, zamiast cicho ucinać do 0: `(int)`-obcięcie
                // przeszłoby walidację, a plan (qty=0) nigdy by jej nie
                // pchnął — klient dostałby „sukces" bez zmiany ilości.
                if (!is_numeric($row['qty']) || (float) $row['qty'] < 1) {
                    return null;
                }
                $item['qty'] = (int) $row['qty'];
            }
            if (!empty($row['added'])) {
                $item['added'] = true;
            }
            if (!empty($row['qtyModified'])) {
                if (!isset($item['qty'])) {
                    return null; // qtyModified bez qty nie ma czego pilnować
                }
                $item['qtyModified'] = true;
            }
            $out[] = $item;
        }
        return [] !== $out ? $out : null;
    }

    /**
     * `POST /orders/{id}/items` — payload `{"items":[{sku|name, price, qty?}]}`.
     *
     * @return list<array{name:string,sku:string,gross:float,qty:int,added:true}>|null
     *         null = nieprawidłowe.
     */
    public static function parseAddItems(mixed $raw): ?array
    {
        if (!is_array($raw) || [] === $raw) {
            return null;
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                return null;
            }
            $sku  = trim((string) ($row['sku'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ('' === $sku && '' === $name) {
                return null;
            }
            // Dodawanie idzie przez szukajkę panelu PO SKU — bez sku (i bez
            // powiązania w zamówieniu) wiersz nie ma skąd wziąć productId.
            $price = $row['price'] ?? $row['gross'] ?? null;
            if (!is_numeric($price) || (float) $price < 0) {
                return null;
            }
            $qty = $row['qty'] ?? 1;
            if (!is_numeric($qty) || (float) $qty <= 0) {
                return null;
            }
            $out[] = [
                'name'  => $name,
                'sku'   => $sku,
                'gross' => (float) $price,
                'qty'   => max(1, (int) round((float) $qty)),
                // Linie z tego endpointu to ZAMIAR dopisania — flaga `added`
                // steruje uncovered_added_items (bez niej linia byłaby traktowana
                // jak oryginalna i nigdy nie zgłoszona do dodania).
                'added' => true,
            ];
        }
        return [] !== $out ? $out : null;
    }

    /**
     * `POST /orders/{id}/items:remove` — payload `{"targets":[{sku|name, index?, qty?}]}`.
     *
     * @return list<array{name:string,sku:string,index?:int,qty?:int}>|null
     *         null = nieprawidłowe.
     */
    public static function parseRemoveTargets(mixed $raw): ?array
    {
        if (!is_array($raw) || [] === $raw) {
            return null;
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                return null;
            }
            $sku  = trim((string) ($row['sku'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ('' === $sku && '' === $name) {
                return null;
            }
            $item = [
                'name' => $name,
                'sku'  => $sku,
            ];
            if (isset($row['index'])) {
                if (!is_numeric($row['index']) || (int) $row['index'] < 0) {
                    return null;
                }
                $item['index'] = (int) $row['index'];
            }
            if (isset($row['qty'])) {
                if (!is_numeric($row['qty']) || (int) $row['qty'] < 0) {
                    return null;
                }
                $item['qty'] = (int) $row['qty'];
            }
            $out[] = $item;
        }
        return [] !== $out ? $out : null;
    }

    /** Klucze `order[addressInvoice][…]` rozpoznawane w kontrakcie. */
    public static function invoiceAddrKeys(): array
    {
        return [
            'type',
            'name',
            'companyName',
            'companyTaxNumber',
            'streetName',
            'streetNumber',
            'zipCode',
            'city',
            'country',
            'email',
            'phone',
        ];
    }

    /**
     * `POST /orders/{id}/invoice-address` — payload `{"addr":{…}}`.
     *
     * @return array<string,string>|null null = nieprawidłowe (pusty / obce klucze).
     */
    public static function parseInvoiceAddr(mixed $raw): ?array
    {
        if (!is_array($raw) || [] === $raw) {
            return null;
        }
        $allowed = self::invoiceAddrKeys();
        $out     = [];
        foreach ($raw as $key => $value) {
            if (!in_array((string) $key, $allowed, true)) {
                return null; // obcy klucz = literówka w kliencie, nie zgadujemy
            }
            if (is_array($value) || is_object($value)) {
                return null;
            }
            $value = trim((string) $value);
            if ('' !== $value) {
                $out[(string) $key] = $value;
            }
        }
        return [] !== $out ? $out : null;
    }

    /* ================================================================== *
     * Formatowanie / normalizacja
     * ================================================================== */

    /** Kwota w formacie panelu Apilo: przecinek, 2 miejsca ("2632,00"). */
    public static function formatPriceDe(float $value): string
    {
        return str_replace('.', ',', number_format($value, 2, '.', ''));
    }

    /**
     * Ilość do pola `quantity` formularza panelu.
     *
     * @param string $existing Aktualna wartość pola — źródło formatu separatora.
     */
    public static function formatQty(float $qty, string $existing = ''): string
    {
        if (abs($qty - round($qty)) < 0.001) {
            return (string) (int) round($qty);
        }
        $dec = false !== strpos($existing, ',') ? ',' : '.';
        $num = rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
        return str_replace('.', $dec, $num);
    }

    /** Cena z formularza/REST: "2632,00" albo "2799.99" → float. */
    public static function parsePriceEu(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $s = trim((string) $value);
        if ('' === $s) {
            return 0.0;
        }
        // Separator tysięcy (spacja / nbsp / "'") — inaczej "1 234,56"
        // zeszłoby do 1.0 i dało fałszywy mismatch.
        $s = str_replace(["\xC2\xA0", ' ', "'"], '', $s);
        return (float) str_replace(',', '.', $s);
    }

    /**
     * Normalizacja nazwy DO PORÓWNYWANIA (bez wpływu na wartości zwracane):
     * zero-width space, BOM, soft hyphen, NBSP → spacja.
     *
     * Dlaczego: nazwy z Magento bywają z prefiksem ZWSP, a Apilo po imporcie
     * go nie ma — surowe porównanie nie parowało pozycji i dawało sprzeczne
     * werdykty przy tych samych danych.
     */
    public static function normName(string $name): string
    {
        $out = preg_replace('/[\x{200B}-\x{200F}\x{FEFF}\x{00AD}]+/u', '', $name);
        if (null === $out) {
            // Nie-UTF-8 w danych wejściowych → fallback na znaki bajtowe.
            $out = str_replace(
                [
                    "\xE2\x80\x8B",
                    "\xE2\x80\x8C",
                    "\xE2\x80\x8D",
                    "\xE2\x80\x8E",
                    "\xE2\x80\x8F",
                    "\xEF\xBB\xBF",
                    "\xC2\xAD",
                ],
                '',
                $name
            );
        }
        return trim(str_replace("\xC2\xA0", ' ', $out));
    }

    /** Normalizacja SKU do porównywania — wielkie litery + trim (konwencja kodu). */
    public static function normSku(string $sku): string
    {
        return strtoupper(trim($sku));
    }

    /* ================================================================== *
     * Parowanie pozycji
     * ================================================================== */

    /**
     * Pary target ↔ pozycja: (1) dokładna nazwa z guardem zgodności typu,
     * (2) fallback 1:1 tylko gdy zostaje dokładnie jedna para o zgodnych typach.
     *
     * @param list<array{name:string, type?:int|null}> $items
     * @param list<array{name:string, apilo_type?:int|null, type?:int|null}> $targets
     * @return array{pairs: array<int,int>, unmatched: list<int>}
     */
    public static function matchItems(array $items, array $targets): array
    {
        $pairs = [];
        $used  = [];

        foreach ($targets as $ti => $target) {
            $name = self::normName((string) ($target['name'] ?? ''));
            if ('' === $name) {
                continue;
            }
            foreach ($items as $ii => $item) {
                if (isset($used[$ii]) || self::normName((string) ($item['name'] ?? '')) !== $name) {
                    continue;
                }
                if (!self::typeCompatible($target, $item)) {
                    continue;
                }
                $pairs[$ti] = $ii;
                $used[$ii]  = 1;
                continue 2;
            }
        }

        $leftT = [];
        foreach (array_keys($targets) as $ti) {
            if (!isset($pairs[$ti])) {
                $leftT[] = $ti;
            }
        }
        $leftI = [];
        foreach (array_keys($items) as $ii) {
            if (!isset($used[$ii])) {
                $leftI[] = $ii;
            }
        }
        $unmatched = [];
        if (1 === count($leftT) && 1 === count($leftI)) {
            // Ostatnia deska: dokładnie 1:1 o zgodnych typach — paryjujemy.
            if (self::typeCompatible($targets[$leftT[0]], $items[$leftI[0]])) {
                $pairs[$leftT[0]] = $leftI[0];
            } else {
                $unmatched = $leftT;
            }
        } else {
            $unmatched = $leftT;
        }

        ksort($pairs);
        return [
            'pairs'     => $pairs,
            'unmatched' => $unmatched,
        ];
    }

    /** Zgodność typu przy parowaniu: gdy OBA boki znają typ (1/2), muszą być równe. */
    public static function typeCompatible(array $target, array $item): bool
    {
        $ttype = $target['apilo_type'] ?? $target['type'] ?? null;
        $itype = $item['type'] ?? null;
        if (null === $ttype || null === $itype || '' === (string) $ttype || '' === (string) $itype) {
            return true;
        }
        return (int) $ttype === (int) $itype;
    }

    /**
     * Rozbieżności cen koszyka z surowym zamówieniem REST.
     *
     * @param array<string,mixed>       $orderRaw Odpowiedź GET /orders/{id}/.
     * @param list<array<string,mixed>> $targets
     * @return list<array{index:int, name:string, expected:float, actual:float|null, reason:string}>
     *         reason: differs | missing | qty_differs.
     */
    public static function priceMismatches(array $orderRaw, array $targets): array
    {
        $items         = [];
        $serviceNames  = [];
        foreach ((array) ($orderRaw['orderItems'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['originalName'] ?? $row['name'] ?? ''));
            // Brak pola type ≠ „towar": null = brak wiedzy → typeCompatible
            // nie blokuje pary (guard działa tylko przy pełnej wiedzy obu stron).
            $type = isset($row['type']) && '' !== trim((string) $row['type'])
                ? (int) $row['type']
                : null;
            if (2 === $type && '' !== $name) {
                $serviceNames[] = self::normName($name);
            }
            $items[] = [
                'name'  => $name,
                'sku'   => self::normSku((string) ($row['sku'] ?? $row['originalCode'] ?? '')),
                'price' => self::parsePriceEu($row['originalPriceWithTax'] ?? 0),
                'type'  => $type,
                'qty'   => (float) ($row['quantity'] ?? 0),
            ];
        }

        // Dwie grupy: towary (type=1) i przesyłki/usługi (type=2) — koszyk POS
        // zawiera obie, a zmiana ceny dostawy też musi być wykrywana/pchana.
        $grouped = [
            'products' => ['targets' => [], 'items' => []],
            'services' => ['targets' => [], 'items' => []],
        ];
        foreach ($items as $ii => $item) {
            $grouped[2 === (int) $item['type'] ? 'services' : 'products']['items'][$ii] = $item;
        }
        foreach ($targets as $ti => $t) {
            $tname = self::normName((string) ($t['name'] ?? ''));
            $grp   = ('' !== $tname && in_array($tname, $serviceNames, true)) ? 'services' : 'products';
            $grouped[$grp]['targets'][$ti] = $t;
        }

        $pairs     = [];
        $unmatched = [];

        // Grupa towarów: najpierw po SKU (odporne na zmianę nazwy), potem
        // nazwa + fallback kolejnością.
        $used = [];
        foreach ($grouped['products']['targets'] as $ti => $t) {
            $sku = self::normSku((string) ($t['sku'] ?? ''));
            if ('' === $sku) {
                continue;
            }
            foreach ($grouped['products']['items'] as $ii => $item) {
                if (!isset($used[$ii]) && '' !== ($item['sku'] ?? '') && $item['sku'] === $sku) {
                    $pairs[$ti] = $ii;
                    $used[$ii]  = 1;
                    continue 2;
                }
            }
        }
        $restTargets = [];
        foreach ($grouped['products']['targets'] as $ti => $t) {
            if (!isset($pairs[$ti])) {
                $restTargets[$ti] = $t;
            }
        }
        $restItems = [];
        foreach ($grouped['products']['items'] as $ii => $item) {
            if (!isset($used[$ii])) {
                $restItems[$ii] = $item;
            }
        }
        $byName     = self::matchItems($restItems, $restTargets);
        $pairs     += $byName['pairs'];
        $unmatched  = array_merge($unmatched, $byName['unmatched']);

        // Grupa przesyłek/usług: po nazwie (sku zwykle puste).
        $byService  = self::matchItems($grouped['services']['items'], $grouped['services']['targets']);
        $pairs     += $byService['pairs'];
        $unmatched  = array_merge($unmatched, $byService['unmatched']);

        $mismatches = [];
        foreach ($pairs as $ti => $ii) {
            $expected = (float) ($targets[$ti]['gross'] ?? 0);
            $actual   = (float) ($items[$ii]['price'] ?? 0);

            // Qty tylko dla linii `added` i linii oznaczonych `qtyModified` —
            // rozjazd ilości trzeba pchnąć albo zgłosić.
            if ((!empty($targets[$ti]['added']) || !empty($targets[$ti]['qtyModified']))
                && (int) ($targets[$ti]['qty'] ?? 0) > 0
                && abs((float) ($items[$ii]['qty'] ?? 0) - (float) $targets[$ti]['qty']) >= 0.001
            ) {
                $mismatches[] = [
                    'index'    => (int) $ti,
                    'name'     => (string) ($targets[$ti]['name'] ?? ''),
                    'expected' => (float) $targets[$ti]['qty'],
                    'actual'   => (float) ($items[$ii]['qty'] ?? 0),
                    'reason'   => 'qty_differs',
                ];
                continue;
            }
            if (abs($expected - $actual) >= self::PRICE_EPS) {
                $mismatches[] = [
                    'index'    => (int) $ti,
                    'name'     => (string) ($targets[$ti]['name'] ?? ''),
                    'expected' => $expected,
                    'actual'   => $actual,
                    'reason'   => 'differs',
                ];
            }
        }
        foreach ($unmatched as $ti) {
            $mismatches[] = [
                'index'    => (int) $ti,
                'name'     => (string) ($targets[$ti]['name'] ?? ''),
                'expected' => (float) ($targets[$ti]['gross'] ?? 0),
                'actual'   => null,
                'reason'   => 'missing',
            ];
        }
        return $mismatches;
    }

    /**
     * Linie `added` bez pokrycia w surowym zamówieniu.
     *
     * @param array<string,mixed>       $orderRaw Odpowiedź GET /orders/{id}/.
     * @param list<array<string,mixed>> $items    Pozycje koszyka.
     * @return list<int> Indeksy linii `added`, dla których w order nie ma wiersza.
     */
    public static function uncoveredAddedItems(array $orderRaw, array $items): array
    {
        $rows = [];
        foreach ((array) ($orderRaw['orderItems'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'sku'  => strtoupper(trim((string) ($row['sku'] ?? $row['originalCode'] ?? ''))),
                'name' => trim((string) ($row['originalName'] ?? $row['name'] ?? '')),
                'qty'  => (float) ($row['quantity'] ?? 0),
                'used' => false,
            ];
        }

        $targets = [];
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $targets[] = [
                'index' => (int) $i,
                'sku'   => strtoupper(trim((string) ($item['sku'] ?? ''))),
                'name'  => trim((string) ($item['name'] ?? '')),
                'qty'   => (float) ($item['qty'] ?? 0),
                'added' => !empty($item['added']),
            ];
        }

        $matches = static function (array $row, array $t, bool $requireQty): bool {
            $skuHit  = '' !== $t['sku'] && $row['sku'] === $t['sku'];
            $nameHit = '' === $row['sku'] && '' !== $t['name']
                && self::normName($row['name']) === self::normName($t['name']);
            if (!$skuHit && !$nameHit) {
                return false;
            }
            return !$requireQty || abs($row['qty'] - $t['qty']) < 0.001;
        };

        // 1) Linie oryginalne — najpierw, żeby dodane brały wiersze pozostałe.
        foreach ($targets as $t) {
            if ($t['added']) {
                continue;
            }
            foreach ($rows as $ri => $row) {
                if (!$rows[$ri]['used'] && $matches($row, $t, true)) {
                    $rows[$ri]['used'] = true;
                    continue 2;
                }
            }
        }

        // 2) Linie dodane — pierwszy niewykorzystany wiersz danego sku.
        $missing = [];
        foreach ($targets as $t) {
            if (!$t['added']) {
                continue;
            }
            $hit = false;
            foreach ($rows as $ri => $row) {
                if (!$rows[$ri]['used'] && $matches($row, $t, false)) {
                    $rows[$ri]['used'] = true;
                    $hit               = true;
                    break;
                }
            }
            if (!$hit) {
                $missing[] = $t['index'];
            }
        }
        return $missing;
    }

    /* ================================================================== *
     * Usuwanie pozycji
     * ================================================================== */

    /** Normalizacja wierszy orderItems z REST (pozycja na liście = indeks). */
    public static function orderRowsNormalized(array $orderRaw): array
    {
        $rows = [];
        foreach ((array) ($orderRaw['orderItems'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'sku'     => strtoupper(trim((string) ($row['sku'] ?? $row['originalCode'] ?? ''))),
                'name'    => trim((string) ($row['originalName'] ?? $row['name'] ?? '')),
                'product' => isset($row['productId']) && is_numeric($row['productId']) && (int) $row['productId'] > 0
                    ? (int) $row['productId']
                    : null,
                'type'    => isset($row['type']) && '' !== trim((string) $row['type']) ? (int) $row['type'] : null,
            ];
        }
        return $rows;
    }

    /**
     * JEDYNA implementacja dopasowania celów `removed` do wierszy zamówienia —
     * bramki: service, ambiguous, absent.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $targets
     * @return array{remove: list<array<string,mixed>>, absent: int, service: bool,
     *               ambiguous: bool, ambiguous_name: string}
     */
    public static function matchRemovalTargets(array $rows, array $targets): array
    {
        $normalized = [];
        foreach ($rows as $i => $row) {
            $normalized[] = [
                'index'   => (int) $i,
                'sku'     => strtoupper(trim((string) ($row['sku'] ?? ''))),
                'name'    => trim((string) ($row['name'] ?? '')),
                'product' => isset($row['product']) && is_numeric($row['product']) ? (int) $row['product'] : null,
                'type'    => isset($row['type']) && null !== $row['type'] && '' !== (string) $row['type'] ? (int) $row['type'] : null,
            ];
        }

        $used    = [];
        $remove  = [];
        $absent  = 0;
        $service = false;

        foreach ($targets as $target) {
            $tSku  = strtoupper(trim((string) ($target['sku'] ?? '')));
            $tName = trim((string) ($target['name'] ?? ''));
            $tIdx  = isset($target['index']) && is_numeric($target['index']) ? (int) $target['index'] : -1;

            $hit = null;

            // 1) pozycja wg indexu z FE — sanityka sku/nazwa przed użyciem.
            if ($tIdx >= 0 && isset($normalized[$tIdx]) && !isset($used[$tIdx])) {
                $row = $normalized[$tIdx];
                $ok  = ('' !== $tSku && $row['sku'] === $tSku)
                    || ('' !== $tName && $row['name'] === $tName)
                    || ('' === $tSku && '' === $tName);
                if ($ok) {
                    $hit = $tIdx;
                }
            }

            // 2) sku (pierwszy niewykorzystany)
            if (null === $hit && '' !== $tSku) {
                foreach ($normalized as $ri => $row) {
                    if (!isset($used[$ri]) && '' !== $row['sku'] && $row['sku'] === $tSku) {
                        $hit = $ri;
                        break;
                    }
                }
            }

            // 3) nazwa
            if (null === $hit && '' !== $tName) {
                foreach ($normalized as $ri => $row) {
                    if (!isset($used[$ri]) && $row['name'] === $tName) {
                        $hit = $ri;
                        break;
                    }
                }
            }

            if (null === $hit) {
                ++$absent;
                continue;
            }
            if (2 === (int) $normalized[$hit]['type']) {
                // Usługa trafiona jednoznacznie (ten sam sanityka-match, którego
                // szuka pętla niejednoznaczności) — bez oznaczenia jako użyta
                // zostałaby zgłoszona jako ambiguous i bramka service_not_removable
                // nigdy nie odpaliła (wada oryginału: martwy kod).
                $service     = true;
                $used[$hit]  = 1;
                continue;
            }

            $used[$hit] = 1;
            $remove[]   = $normalized[$hit];
        }

        // Niewykorzystany wiersz pasujący do celu = niejednoznaczność, nie strzelamy.
        $ambiguous      = false;
        $ambiguousName  = '';
        foreach ($normalized as $ri => $row) {
            if (isset($used[$ri])) {
                continue;
            }
            foreach ($targets as $target) {
                $tSku  = strtoupper(trim((string) ($target['sku'] ?? '')));
                $tName = trim((string) ($target['name'] ?? ''));
                $match = ('' !== $tSku && $row['sku'] === $tSku)
                    || ('' !== $tName && $row['name'] === $tName);
                if ($match) {
                    $ambiguous     = true;
                    $ambiguousName = (string) $row['name'];
                    break 2;
                }
            }
        }

        return [
            'remove'         => $remove,
            'absent'         => $absent,
            'service'        => $service,
            'ambiguous'      => $ambiguous,
            'ambiguous_name' => $ambiguousName,
        ];
    }

    /** Plan usunięcia wierszy dla zamówienia z REST — normalizacja + wspólny matcher. */
    public static function removalPlan(array $orderRaw, array $targets): array
    {
        return self::matchRemovalTargets(self::orderRowsNormalized($orderRaw), $targets);
    }

    /**
     * Indeksy wierszy formularza panelu do skasowania dla planu.
     *
     * @param list<array<string,mixed>> $formItems
     * @param list<array<string,mixed>> $removeRows
     * @return array{indices: list<int>, unmatched: list<string>}
     */
    public static function formRowsForRemoval(array $formItems, array $removeRows): array
    {
        $used      = [];
        $indices   = [];
        $unmatched = [];

        foreach ($removeRows as $row) {
            $hit  = null;
            $prod = $row['product'] ?? null;

            // 1) po id produktu (gdy obie strony je znają)
            if (null !== $prod) {
                foreach ($formItems as $fi) {
                    $fiIdx = (int) $fi['index'];
                    if (isset($used[$fiIdx])) {
                        continue;
                    }
                    if (isset($fi['product']) && null !== $fi['product'] && (int) $fi['product'] === (int) $prod) {
                        $hit = $fiIdx;
                        break;
                    }
                }
            }

            // 2) po nazwie + typie
            if (null === $hit && '' !== (string) ($row['name'] ?? '')) {
                foreach ($formItems as $fi) {
                    $fiIdx = (int) $fi['index'];
                    if (isset($used[$fiIdx])) {
                        continue;
                    }
                    if (trim((string) ($fi['name'] ?? '')) !== (string) $row['name']) {
                        continue;
                    }
                    if (!self::typeCompatible(['type' => $row['type'] ?? null], $fi)) {
                        continue;
                    }
                    $hit = $fiIdx;
                    break;
                }
            }

            if (null === $hit) {
                $unmatched[] = (string) ($row['name'] ?? '');
                continue;
            }
            $used[$hit] = 1;
            $indices[]  = $hit;
        }

        return [
            'indices'   => $indices,
            'unmatched' => $unmatched,
        ];
    }

    /**
     * Zapasowe źródło produktu: powiązanie (productId) z innego wiersza tego
     * samego zamówienia — gdy szukajka panelu zawiodła, a produkt już tu był.
     *
     * @return array{id:int,name:string,tax:string,unit:string,type:int}|null
     */
    public static function productRefFromRaw(array $orderRaw, string $sku): ?array
    {
        if ('' === $sku) {
            return null;
        }
        foreach ((array) ($orderRaw['orderItems'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rSku = strtoupper(trim((string) ($row['sku'] ?? $row['originalCode'] ?? '')));
            if ($rSku !== $sku || (int) ($row['productId'] ?? 0) <= 0) {
                continue;
            }
            return [
                'id'   => (int) $row['productId'],
                'name' => trim((string) ($row['originalName'] ?? $row['name'] ?? '')),
                'tax'  => trim((string) ($row['tax'] ?? '')),
                'unit' => trim((string) ($row['unit'] ?? '')),
                'type' => isset($row['type']) && '' !== trim((string) $row['type']) ? (int) $row['type'] : 1,
            ];
        }
        return null;
    }

    /* ================================================================== *
     * Adres faktury
     * ================================================================== */

    /**
     * Dane nabywcy → pola formularza.
     *
     * @param array<string,string> $addr
     * @return array<string,string>
     */
    public static function invoiceTargetFields(array $addr): array
    {
        $target = [];
        foreach (self::invoiceAddrKeys() as $key) {
            $value = trim((string) ($addr[$key] ?? ''));
            if ('' !== $value) {
                $target['order[addressInvoice][' . $key . ']'] = $value;
            }
        }
        // „Zamówienie na fakturę" — flaga, od której zależy automat Apilo.
        $target['order[isInvoice]'] = '1';
        return $target;
    }
}
