<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\OrderUiRules;

/**
 * Czyste reguły panel-flow (`OrderUiRules`) — brzegi trudne do zbudowania
 * przez HTTP harness (parsery 422, paryowanie, plan usunięcia).
 *
 * Zakres:
 *  - parseery payloadu: qty < 1 w prices (ucinanie do 0 = fałszywy sukces),
 *    qtyModified bez qty, ujemne ceny/indexy, obce klucze adresu;
 *  - `matchItems`: guard zgodności typu, fallback 1:1, normalizacja ZWSP;
 *  - `priceMismatches`: differs / missing / qty_differs (tylko przy flagach
 *    added|qtyModified) i grupowanie usług;
 *  - `removalPlan`: service / ambiguous / absent;
 *  - `uncoveredAddedItems`: linie added bez pokrycia, kolejność oryginalne→added;
 *  - formatowanie (formatPriceDe / formatQty / parsePriceEu).
 *
 * Zero sieci i zero frameworka — to czyste funkcje statyczne.
 */
final class OrderUiRulesTest extends TestCase
{
    /* ====================== parsePriceTargets ============================ */

    public function testPriceTargetRejectsFractionalQty(): void
    {
        // qty 0.5 bez rejectu zostałoby (int)-obcięte do 0 i plan „ sukces"
        // bez zmiany ilości — stąd twarde null (review fix).
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10, 'qty' => 0.5]]));
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10, 'qty' => 0]]));
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => 10, 'qty' => 'abc']]));
    }

    public function testPriceTargetRejectsBadRows(): void
    {
        self::assertNull(OrderUiRules::parsePriceTargets(null));
        self::assertNull(OrderUiRules::parsePriceTargets([]));
        self::assertNull(OrderUiRules::parsePriceTargets(['nie-tablica']));
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => '', 'name' => '', 'price' => 1]]));
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => -1]]));
        // "12,50" to nie liczba po angielsku — bez round-tripu z formatem DE.
        self::assertNull(OrderUiRules::parsePriceTargets([['sku' => 'A', 'price' => '12,50']]));
        // qtyModified bez qty nie ma czego pilnować.
        self::assertNull(OrderUiRules::parsePriceTargets([
            ['sku' => 'A', 'price' => 1, 'qtyModified' => true],
        ]));
    }

    public function testPriceTargetNormalizesValidRow(): void
    {
        $out = OrderUiRules::parsePriceTargets([[
            'sku' => '  a1 ', 'name' => 'Wiertarko-wkrętarka', 'price' => '12.50',
            'qty' => 3, 'added' => 1, 'qtyModified' => true,
        ]]);

        self::assertNotNull($out);
        self::assertSame('a1', $out[0]['sku'] ?? '', 'SKU trim');
        self::assertSame(12.5, $out[0]['gross']);
        self::assertSame(3, $out[0]['qty']);
        self::assertTrue($out[0]['added'] ?? false);
        self::assertTrue($out[0]['qtyModified'] ?? false);
    }

    /* ======================= parseAddItems =============================== */

    public function testAddItemsRejectsNonPositiveQtyAndPrice(): void
    {
        self::assertNull(OrderUiRules::parseAddItems([]));
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A', 'price' => 1, 'qty' => 0]]));
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A', 'price' => 1, 'qty' => -2]]));
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A']]));
        self::assertNull(OrderUiRules::parseAddItems([['sku' => 'A', 'price' => -0.01]]));
    }

    public function testAddItemsAlwaysFlagsAddedAndRoundsQty(): void
    {
        $out = OrderUiRules::parseAddItems([['sku' => 'A', 'name' => 'X', 'price' => 9.99, 'qty' => 0.6]]);

        self::assertNotNull($out);
        self::assertSame(1, $out[0]['qty'], '0.6 → min. 1 sztuka');
        self::assertTrue($out[0]['added'], 'linia z tego endpointu to ZAMIAR dopisania');
    }

    /* ====================== parseRemoveTargets =========================== */

    public function testRemoveTargetsValidateIndexAndQty(): void
    {
        self::assertNull(OrderUiRules::parseRemoveTargets([]));
        self::assertNull(OrderUiRules::parseRemoveTargets([['sku' => 'A', 'index' => -1]]));
        self::assertNull(OrderUiRules::parseRemoveTargets([['sku' => 'A', 'qty' => -1]]));
        self::assertNull(OrderUiRules::parseRemoveTargets([['name' => '', 'sku' => '  ']]));

        $out = OrderUiRules::parseRemoveTargets([['sku' => 'A', 'index' => 2, 'qty' => 0]]);
        self::assertNotNull($out);
        self::assertSame(2, $out[0]['index']);
        self::assertSame(0, $out[0]['qty'], 'qty 0 = usuń cały wiersz');
    }

    /* ====================== parseInvoiceAddr ============================= */

    public function testInvoiceAddrRejectsForeignKeysAndEmpty(): void
    {
        self::assertNull(OrderUiRules::parseInvoiceAddr(null));
        self::assertNull(OrderUiRules::parseInvoiceAddr([]));
        self::assertNull(OrderUiRules::parseInvoiceAddr(['firma' => 'X']), 'obcy klucz = literówka');
        self::assertNull(OrderUiRules::parseInvoiceAddr(['name' => []]), 'wartość-tablica');
        self::assertNull(OrderUiRules::parseInvoiceAddr(['name' => '   ']), 'wszystko puste po trimie');
    }

    public function testInvoiceAddrKeepsOnlyRecognizedTrimmedKeys(): void
    {
        $out = OrderUiRules::parseInvoiceAddr([
            'name'    => '  Jan Kowalski ',
            'city'    => 'Poznań',
            'unknown' => 'x',
        ]);

        self::assertNull($out, 'Jeden obcy klucz unieważnia cały payload');
        $out = OrderUiRules::parseInvoiceAddr(['name' => '  Jan Kowalski ', 'city' => 'Poznań']);
        self::assertSame(['name' => 'Jan Kowalski', 'city' => 'Poznań'], $out);
        self::assertContains('companyTaxNumber', OrderUiRules::invoiceAddrKeys());
    }

    /* ========================= matchItems ================================ */

    public function testMatchItemsPairsByExactNameWithTypGuard(): void
    {
        // Oba boki znają typ i różnią się → bez pary (także fallback 1:1).
        $m = OrderUiRules::matchItems(
            [['name' => 'Widget', 'type' => 1]],
            [['name' => 'Widget', 'type' => 2]]
        );
        self::assertSame([], $m['pairs']);
        self::assertSame([0], $m['unmatched']);

        // Brak wiedzy o typie (null) nie blokuje pary.
        $m = OrderUiRules::matchItems(
            [['name' => 'Widget', 'type' => null]],
            [['name' => 'Widget', 'type' => 2]]
        );
        self::assertSame([0 => 0], $m['pairs']);
    }

    public function testMatchItemsFallbackOneToOneOnlyWhenExactlyOneLeft(): void
    {
        // Różne nazwy, dokładnie jedna para po lewej → fallback parytuje.
        $m = OrderUiRules::matchItems(
            [['name' => 'Inna nazwa', 'type' => 1]],
            [['name' => 'Widget', 'type' => 1]]
        );
        self::assertSame([0 => 0], $m['pairs']);

        // Dwie pary po lewej → bez zgadywania.
        $m = OrderUiRules::matchItems(
            [['name' => 'A', 'type' => 1], ['name' => 'B', 'type' => 1]],
            [['name' => 'X', 'type' => 1], ['name' => 'Y', 'type' => 1]]
        );
        self::assertSame([], $m['pairs']);
        self::assertSame([0, 1], $m['unmatched']);
    }

    public function testMatchItemsNormalizesZeroWidthCharacters(): void
    {
        // Magento daje ZWSP w nazwie, Apilo po imporcie nie — surowe
        // porównanie nie sparowało pozycji.
        $m = OrderUiRules::matchItems(
            [['name' => 'Widget']],
            [["\u{200B}Widget"]]
        );
        self::assertSame([0 => 0], $m['pairs'], 'ZWSP/BOM/soft hyphen w nazwie nie psuje pary');
    }

    /* ======================= priceMismatches ============================= */

    /** Wiersze zamówienia REST (orderItems) jako fixture. */
    private function orderRaw(array ...$rows): array
    {
        return ['orderItems' => $rows];
    }

    public function testPriceMismatchDetectsDiffersMissingAndEqual(): void
    {
        $raw = $this->orderRaw(
            ['sku' => 'A', 'originalName' => 'Widget', 'originalPriceWithTax' => '10,00', 'quantity' => 1],
            ['sku' => 'S', 'originalName' => 'Dostawa', 'type' => '2', 'originalPriceWithTax' => '15.00', 'quantity' => 1],
        );

        $mm = OrderUiRules::priceMismatches($raw, [
            ['sku' => 'A', 'name' => 'Widget', 'gross' => 12.5], // differs
            ['sku' => 'S', 'name' => 'Dostawa', 'gross' => 15.0], // zgodna
            ['sku' => 'B', 'name' => 'Brak', 'gross' => 5.0],     // missing
        ]);

        $byReason = array_column($mm, 'reason', 'index');
        self::assertSame(['differs', 'missing'], array_values($byReason));
        self::assertSame(12.5, $mm[0]['expected']);
        self::assertSame(10.0, $mm[0]['actual'], 'format DE "10,00" sparsowany na 10.0');
        self::assertNull(OrderUiRules::priceMismatches($raw, [
            ['sku' => 'A', 'name' => 'Widget', 'gross' => 10.0],
        ])[0] ?? null, 'zgodna cena = zero rozbieżności');
    }

    public function testPriceMismatchQtyOnlyWithFlags(): void
    {
        $raw = $this->orderRaw(['sku' => 'A', 'originalName' => 'Widget', 'originalPriceWithTax' => 10, 'quantity' => 2]);

        // Bez flagi added/qtyModified rozjazd ilości jest IGNOROWANY
        // (zmiany ceny nie dotyczy).
        $mm = OrderUiRules::priceMismatches($raw, [
            ['sku' => 'A', 'name' => 'Widget', 'gross' => 10.0, 'qty' => 5],
        ]);
        self::assertSame([], $mm);

        // Z flagą qtyModified → qty_differs, expected = ILOŚĆ (nie cena).
        $mm = OrderUiRules::priceMismatches($raw, [
            ['sku' => 'A', 'name' => 'Widget', 'gross' => 10.0, 'qty' => 5, 'qtyModified' => true],
        ]);
        self::assertCount(1, $mm);
        self::assertSame('qty_differs', $mm[0]['reason']);
        self::assertSame(5.0, $mm[0]['expected'], 'przy qty_differs expected to ilość');
        self::assertSame(2.0, $mm[0]['actual']);
    }

    public function testPriceMismatchKeepsServiceTargetsInServiceGroup(): void
    {
        // Ta sama nazwa występuje i jako towar, i jako usługa — grupowanie
        // musi trzymać cel usługi przy wierszu type=2 (koszyk POS).
        $raw = $this->orderRaw(
            ['sku' => 'P1', 'originalName' => 'Dostawa', 'originalPriceWithTax' => 10, 'quantity' => 1],
            ['sku' => '', 'originalName' => 'Dostawa', 'type' => '2', 'originalPriceWithTax' => 20, 'quantity' => 1],
        );
        $mm = OrderUiRules::priceMismatches($raw, [
            ['sku' => '', 'name' => 'Dostawa', 'gross' => 25.0],
        ]);

        self::assertCount(1, $mm);
        self::assertSame(20.0, $mm[0]['actual'], 'para z wierszem type=2, nie z towarem P1');
        self::assertSame('differs', $mm[0]['reason']);
    }

    /* ===================== uncoveredAddedItems =========================== */

    public function testUncoveredAddedItemsMatchesOriginalsFirstThenAdded(): void
    {
        $raw = $this->orderRaw(
            ['sku' => 'A', 'originalName' => 'Widget', 'quantity' => 2],
            ['sku' => 'C', 'originalName' => 'Kabel', 'quantity' => 1],
        );
        $items = [
            // oryginał z zgodną ilością zjada wiersz A
            ['sku' => 'A', 'name' => 'Widget', 'qty' => 2, 'added' => false],
            // dodany C jest już w zamówieniu → pokryte
            ['sku' => 'C', 'name' => 'Kabel', 'qty' => 1, 'added' => true],
            // dodany B nie ma wiersza → zgłoszony
            ['sku' => 'B', 'name' => 'Nowy', 'qty' => 1, 'added' => true],
        ];

        self::assertSame([2], OrderUiRules::uncoveredAddedItems($raw, $items));
    }

    public function testUncoveredAddedItemsRequiresQtyForOriginalsOnly(): void
    {
        // Oryginał z inną ilością nie zjada wiersza (requireQty=true),
        // ale added dopasowuje po samym sku (requireQty=false).
        $raw = $this->orderRaw(['sku' => 'A', 'originalName' => 'Widget', 'quantity' => 3]);
        $items = [
            ['sku' => 'A', 'name' => 'Widget', 'qty' => 5, 'added' => false],
            ['sku' => 'A', 'name' => 'Widget', 'qty' => 9, 'added' => true],
        ];

        self::assertSame([], OrderUiRules::uncoveredAddedItems($raw, $items));
    }

    /* ========================= removalPlan =============================== */

    public function testRemovalPlanFlagsServiceAbsentAndAmbiguous(): void
    {
        // Usługa (type=2) trafia bramką service_not_removable.
        $plan = OrderUiRules::removalPlan(
            $this->orderRaw(['sku' => 'S', 'originalName' => 'Dostawa', 'type' => '2', 'productId' => 5]),
            [['sku' => 'S', 'name' => 'Dostawa']]
        );
        self::assertTrue($plan['service']);
        self::assertSame([], $plan['remove']);

        // Cel nieobecny → absent (bez strzału do panelu).
        $plan = OrderUiRules::removalPlan(
            $this->orderRaw(['sku' => 'A', 'originalName' => 'Widget', 'productId' => 1]),
            [['sku' => 'ZZZ', 'name' => 'Ktoś inny']]
        );
        self::assertSame(1, $plan['absent']);
        self::assertSame([], $plan['remove']);

        // Dwa wiersze tego samego sku, jeden cel → drugi wiersz czyni
        // dopasowanie niejednoznacznym (nie strzelamy w ciemno).
        $plan = OrderUiRules::removalPlan(
            $this->orderRaw(
                ['sku' => 'A', 'originalName' => 'Widget', 'productId' => 1],
                ['sku' => 'A', 'originalName' => 'Widget', 'productId' => 2],
            ),
            [['sku' => 'A', 'name' => 'Widget']]
        );
        self::assertTrue($plan['ambiguous'], 'drugi wiersz A nie został użyty');
        self::assertCount(1, $plan['remove'], 'pierwszy wiersz pozostaje w planie');
    }

    /* ======================== formatowanie =============================== */

    public function testFormatters(): void
    {
        self::assertSame('2632,00', OrderUiRules::formatPriceDe(2632.0));
        self::assertSame('2799,99', OrderUiRules::formatPriceDe(2799.99));

        self::assertSame('3', OrderUiRules::formatQty(3.0));
        self::assertSame('2,5', OrderUiRules::formatQty(2.5, '2,5'), 'separator z istniejącego pola');
        self::assertSame('2.5', OrderUiRules::formatQty(2.5, '2.5'), 'separator kropkowy bez zmian');

        self::assertSame(1234.56, OrderUiRules::parsePriceEu('1 234,56'));
        self::assertSame(1234.56, OrderUiRules::parsePriceEu("1\u{00A0}234,56"), 'nbsp jako separator tysięcy');
        self::assertSame(2799.99, OrderUiRules::parsePriceEu('2799.99'));
        self::assertSame(0.0, OrderUiRules::parsePriceEu(''));
    }
}
