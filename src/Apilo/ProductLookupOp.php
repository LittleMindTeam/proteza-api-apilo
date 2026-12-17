<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

/**
 * Lookup produktu w magazynie Apilo — port `ProductLookupAgent`
 * (`GET /rest/api/warehouse/product/?sku=`).
 *
 * Wiedza przeniesiona 1:1 z oryginalnego wzorca:
 *  - filtr `sku` w API jest CASE-SENSITIVE — zapytanie zawsze z wielkich
 *    liter, tak jak leży SKU w koszyku;
 *  - duplikat bezpieczeństwa: porównanie SKU po stronie kodu (zmiana
 *    zachowania API nie może sprzedać innego produktu);
 *  - tylko produkty aktywne (status 1); 0 = nieaktywny, 8 = archiwum;
 *  - `found=false + error=true` = problem API, nie „brak produktu".
 *
 * Odczyt synchroniczny (bez kolejki) — wołany z trasy `GET /products/{sku}`.
 */
final class ProductLookupOp
{
    /**
     * Szuka produktu po SKU.
     *
     * @param string $sku SKU (dowolna wielkość liter — normalizowane do góry).
     * @return array{found:bool, product?:array, error?:bool, code?:int, message?:string}
     *         error=true → problem transportu/API (nie mylić z brakiem produktu).
     */
    public static function find(ApiloRest $rest, string $sku): array
    {
        $sku = strtoupper(trim($sku));
        if ('' === $sku) {
            return ['found' => false];
        }

        $res = $rest->request('GET', '/rest/api/warehouse/product/?sku=' . rawurlencode($sku));

        if (empty($res['success'])) {
            // error => problem API — inaczej trafilibyśmy w fałszywy
            // „brak produktu" przy awarii transportu.
            return [
                'found'   => false,
                'error'   => true,
                'code'    => (int) $res['code'],
                'message' => (string) ($res['message'] ?? ''),
            ];
        }

        $rows = [];
        if (is_array($res['data'] ?? null)
            && isset($res['data']['products'])
            && is_array($res['data']['products'])
        ) {
            $rows = $res['data']['products'];
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // Duplikat bezpieczeństwa: filtr API zwraca dokładnie zadane
            // sku, ale porównanie i tak delegujemy (wzorzec oryginału).
            if (strtoupper(trim((string) ($row['sku'] ?? ''))) !== $sku) {
                continue;
            }
            // Tylko aktywne (status 1) — 0 = nieaktywny, 8 = archiwum.
            if (1 !== (int) ($row['status'] ?? 0)) {
                continue;
            }
            return [
                'found'   => true,
                'product' => $row,
            ];
        }

        return ['found' => false];
    }
}
