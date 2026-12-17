<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

/**
 * Parser formularza edycji zamówienia w panelu Apilo — port 1:1 z wtyczki
 * (`PaymentTypeAgent::extract_order_form_fields` / `assign_field` /
 * `slice_order_form` / `form_has_payment_option`).
 *
 * Operacje panel-flow (payment-type, panel-fallback statusu, ceny/pozycje)
 * odczytują z formularza CSRF (`order[_token]`), bieżącą wartość i listę
 * dostępnych opcji, a następnie wysyłają go Z powrotem z podmienionym
 * polem — dlatego parser musi zachować dokładnie ten sam zestaw pól:
 *
 *  - `<input>`: bez `disabled`, bez submit/button/image/file;
 *    checkbox/radio TYLKO gdy `checked` (wartość pusta → `on`);
 *  - `<select>`: bez `disabled`; `multiple`/`name[]` = lista wybranych;
 *    bez `selected` dla selecta jednokrotnego — pierwsza opcja (rzadkie);
 *  - `<textarea>`: treść trim + entity;
 *  - slice: formularz `name="order"` albo okno wokół
 *    `id="order_paymentType"` + `name="order[_token]"`.
 */
final class PanelForm
{
    /**
     * Pola formularza zamówienia: nazwa => wartość (lub lista dla `[]`).
     *
     * @return array<string, string|list<string>>
     */
    public static function extractOrderFormFields(string $html): array
    {
        $formHtml = self::sliceOrderForm($html);
        if ('' === $formHtml) {
            return [];
        }

        $fields = [];

        if (preg_match_all('/<input\b([^>]*)>/i', $formHtml, $inputs)) {
            foreach ($inputs[1] as $attrs) {
                if (preg_match('/\bdisabled\b/i', $attrs)) {
                    continue;
                }
                $type = strtolower(ApiloClient::attr($attrs, 'type'));
                if ('' === $type) {
                    $type = 'text';
                }
                if (in_array($type, ['submit', 'button', 'image', 'file'], true)) {
                    continue;
                }
                $name = ApiloClient::attr($attrs, 'name');
                if ('' === $name) {
                    continue;
                }
                if (in_array($type, ['checkbox', 'radio'], true)) {
                    if (!preg_match('/\bchecked\b/i', $attrs)) {
                        continue;
                    }
                    $val = ApiloClient::attr($attrs, 'value');
                    self::assignField($fields, $name, '' !== $val ? $val : 'on');
                    continue;
                }
                self::assignField($fields, $name, ApiloClient::attr($attrs, 'value'));
            }
        }

        if (preg_match_all('/<select\b([^>]*)>(.*?)<\/select>/is', $formHtml, $selects, PREG_SET_ORDER)) {
            foreach ($selects as $sel) {
                $attrs = $sel[1];
                $inner = $sel[2];
                if (preg_match('/\bdisabled\b/i', $attrs)) {
                    continue;
                }
                $name = ApiloClient::attr($attrs, 'name');
                if ('' === $name) {
                    continue;
                }
                $isMulti = (bool) preg_match('/\bmultiple\b/i', $attrs) || substr($name, -2) === '[]';
                $selected = [];
                if (preg_match_all('/<option\b([^>]*)>(.*?)<\/option>/is', $inner, $opts, PREG_SET_ORDER)) {
                    foreach ($opts as $opt) {
                        $oattrs = $opt[1];
                        if (preg_match('/\bdisabled\b/i', $oattrs)) {
                            continue;
                        }
                        if (!preg_match('/\bselected\b/i', $oattrs)) {
                            continue;
                        }
                        $selected[] = ApiloClient::attr($oattrs, 'value');
                    }
                    // Bez selected (rzadkie): pierwsza opcja NIE dla multi
                    // (pierwsza w Apilo bywa „Do wysłania zagranica" → fałszywy tag).
                    if ([] === $selected && !$isMulti) {
                        foreach ($opts as $opt) {
                            $oattrs = $opt[1];
                            if (preg_match('/\bdisabled\b/i', $oattrs)) {
                                continue;
                            }
                            $selected[] = ApiloClient::attr($oattrs, 'value');
                            break;
                        }
                    }
                }
                if ($isMulti) {
                    $fields[$name] = $selected;
                } else {
                    $fields[$name] = $selected[0] ?? '';
                }
            }
        }

        if (preg_match_all('/<textarea\b([^>]*)>(.*?)<\/textarea>/is', $formHtml, $areas, PREG_SET_ORDER)) {
            foreach ($areas as $area) {
                $attrs = $area[1];
                if (preg_match('/\bdisabled\b/i', $attrs)) {
                    continue;
                }
                $name = ApiloClient::attr($attrs, 'name');
                if ('' === $name) {
                    continue;
                }
                $fields[$name] = html_entity_decode(trim($area[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $fields;
    }

    /**
     * Czy formularz zawiera opcję danej formy płatności (publikowana dla
     * testów i dla walidacji „usunięta opcja" operacji payment-type).
     */
    public static function hasPaymentOption(string $html, int $paymentTypeId): bool
    {
        return (bool) preg_match(
            '/id=["\']order_paymentType["\'][\s\S]*?<option[^>]*value=["\']' . preg_quote((string) $paymentTypeId, '/') . '["\']/',
            $html
        );
    }

    /**
     * Pozycje kolekcji ze sparsowanych pól formularza (towary + przesyłki).
     *
     * @param array<string, string|list<string>> $fields
     * @return list<array{index:int, name:string, price:float, tax:float,
     *                    type:int|null, product:int|null, qty:float}>
     */
    public static function extractFormItems(array $fields): array
    {
        $indices = [];
        foreach (array_keys($fields) as $key) {
            if (preg_match('/^order\[orderItems\]\[(\d+)\]\[originalName\]$/', (string) $key, $m)) {
                $indices[] = (int) $m[1];
            }
        }
        sort($indices);

        $items = [];
        foreach ($indices as $idx) {
            $typeRaw    = trim((string) ($fields['order[orderItems][' . $idx . '][type]'] ?? ''));
            $productRaw = trim((string) ($fields['order[orderItems][' . $idx . '][product]'] ?? ''));
            $items[]    = [
                'index'   => $idx,
                'name'    => trim((string) $fields['order[orderItems][' . $idx . '][originalName]']),
                'price'   => OrderUiRules::parsePriceEu($fields['order[orderItems][' . $idx . '][originalPriceWithTax]'] ?? ''),
                'tax'     => OrderUiRules::parsePriceEu($fields['order[orderItems][' . $idx . '][tax]'] ?? ''),
                'type'    => '' !== $typeRaw ? (int) $typeRaw : null,
                'product' => '' !== $productRaw && is_numeric($productRaw) ? (int) $productRaw : null,
                'qty'     => OrderUiRules::parsePriceEu($fields['order[orderItems][' . $idx . '][quantity]'] ?? ''),
            ];
        }
        return $items;
    }

    /**
     * Dostępne stawki VAT w formularzu (wartości `<option>` pól tax kolekcji).
     *
     * `array_keys` castuje "23" na int 23 — bez `strval` ostre porównanie
     * `in_array($tax, …, true)` ze stringiem nigdy by nie trafiło
     * (wada oryginału: `tax_option_missing` przy każdej poprawnej stawce).
     *
     * @return list<string>
     */
    public static function formTaxOptions(string $formHtml): array
    {
        $opts = [];
        if (!preg_match_all(
            '/<select[^>]*\bname=["\']order\[orderItems\]\[\d+\]\[tax\]["\'][^>]*>(.*?)<\/select>/is',
            $formHtml,
            $mm
        )) {
            return [];
        }
        foreach ($mm[1] as $inner) {
            if (!preg_match_all('/<option[^>]*\bvalue=["\']([^"\']*)["\']/i', $inner, $om)) {
                continue;
            }
            foreach ($om[1] as $v) {
                $opts[$v] = true;
            }
        }
        return array_map('strval', array_keys($opts));
    }

    /** @param array<string, string|list<string>> $fields */
    private static function assignField(array &$fields, string $name, string $value): void
    {
        if (substr($name, -2) === '[]') {
            if (!isset($fields[$name]) || !is_array($fields[$name])) {
                $fields[$name] = [];
            }
            $fields[$name][] = $value;
            return;
        }
        $fields[$name] = $value;
    }

    private static function sliceOrderForm(string $html): string
    {
        if (preg_match('/<form\b[^>]*\bname=["\']order["\'][^>]*>(.*)<\/form>/is', $html, $m)) {
            return $m[1];
        }
        $start = stripos($html, 'id="order_paymentType"');
        $token = stripos($html, 'name="order[_token]"');
        if (false === $start || false === $token) {
            return '';
        }
        $from = max(0, $start - 80000);
        $to = min(strlen($html), $token + 200);
        return substr($html, $from, $to - $from);
    }
}
