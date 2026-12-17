<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Core\Deadline;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacje panel-flow zamówień: `prices`, `items`, `items:remove`,
 * `invoice-address` — port 1:1 z `OrderUiAgent` wtyczki (1954 linie).
 *
 * Każda operacja: guard (budżet/konfiguracja) → PREFETCH REST (co wymaga
 * zmiany, bez logowania do panelu; de-dupe `already_*` przy zero żądań) →
 * `withSession`: GET formularza edycji → parsowanie (`PanelForm`) →
 * dopasowanie (`OrderUiRules`) → [dry_run: wouldSubmit, ZERO zapisu] →
 * POST całego formularza z `order[button]=''` → weryfikacja (REST albo
 * ponowny GET formularza dla adresu faktury).
 *
 * Walidacja payloadu (`OrderUiRules::parse*`) żyje w trasie HTTP i kończy
 * się 422 PRZED koleijką — tu job dostaje już znormalizowane dane.
 *
 * Świadome różnice względem wtyczki:
 *  - `no_curl` wycofane — transport jest wstrzyknięty (PanelTransportInterface);
 *  - `Credentials::resolve()` → `ApiloClient::isConfigured()`/`credentials()`;
 *  - `Log::push` → PSR-3 LoggerInterface;
 *  - prefetch/weryfikacja przez `ApiloRest` (seam `$refresher` obsługuje
 *    refresh 401/403); 2xx bez czytelnego JSON-a sygnalizowane jest
 *    flagą `invalid_json` i mapowane w `fetchOrderRaw` na
 *    `success=false, message=invalid_json` → `prefetch_failed` (jak
 *    `fetch_order_raw` we wtyczce — „200 bez danych" ≠ „200 nieczytelne");
 *  - `Deadline::exhausted(15)` → jedyny próg repozytorium (`Deadline::exhausted()`).
 *
 * Kody kontraktu (docs/API.md): `not_configured`, `inline_budget_exceeded`
 * (retryable), `prefetch_failed`, `missing_position:{name}`,
 * `already_in_sync`, `edit_get_failed`, `edit_missing_items`,
 * `parse_form_failed`, `no_position_match:{name}`, `product_not_found:{SKU}`,
 * `product_type_invalid:{SKU}`, `tax_option_missing:{tax}`,
 * `already_present`, `already_paid`, `ambiguous:{name}`,
 * `service_not_removable`, `already_absent`, `cannot_remove_last_item`,
 * `save_http_{code}`, `save_not_confirmed`, `updated`, `added`, `removed`,
 * `already_set_in_form`, `dry_run_ok`, `verify_unavailable`,
 * `verify_unconfirmed:{…}`, `remove_unconfirmed`, `2fa_required`.
 *
 * Kształt `not_configured` jest świadomie nierówny (jak we wtyczce):
 * `prices`/`remove`/`invoice` ustawiają TYLKO `message`, `items` ustawia
 * `code` i `message` — JobRunner bez `code` nie zachowuje wyniku joba.
 */
final class OrderUiOp
{
    /** Operacje kolejki (nazwy = operation w tabeli jobów). */
    public const PRICES   = 'prices';
    public const ITEMS    = 'items';
    public const REMOVE   = 'items:remove';
    public const INVOICE  = 'invoice-address';

    public function __construct(
        private readonly ApiloClient $client,
        private readonly ApiloRest $rest,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Rejestruje cztery handlery operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloClient $client,
        ApiloRest $rest,
        LoggerInterface $logger = new NullLogger(),
    ): void {
        $op = new self($client, $rest, $logger);
        $runner->register(self::PRICES, $op->handlePrices(...));
        $runner->register(self::ITEMS, $op->handleItems(...));
        $runner->register(self::REMOVE, $op->handleRemove(...));
        $runner->register(self::INVOICE, $op->handleInvoice(...));
    }

    /* ================================================================== *
     * Handlery kolejki
     * ================================================================== */

    /** @param array $job Wiersz zadania: order_id + payload {targets, dry_run?}. */
    public function handlePrices(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        return $this->ensureItemPrices(
            (string) ($job['order_id'] ?? ''),
            is_array($p['targets'] ?? null) ? $p['targets'] : [],
            !empty($p['dry_run'])
        );
    }

    /** @param array $job Wiersz zadania: order_id + payload {items, dry_run?}. */
    public function handleItems(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        return $this->ensureItemsAdded(
            (string) ($job['order_id'] ?? ''),
            is_array($p['items'] ?? null) ? $p['items'] : [],
            !empty($p['dry_run'])
        );
    }

    /** @param array $job Wiersz zadania: order_id + payload {targets, dry_run?}. */
    public function handleRemove(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        return $this->ensureItemsRemoved(
            (string) ($job['order_id'] ?? ''),
            is_array($p['targets'] ?? null) ? $p['targets'] : [],
            !empty($p['dry_run'])
        );
    }

    /** @param array $job Wiersz zadania: order_id + payload {addr, dry_run?}. */
    public function handleInvoice(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        return $this->ensureInvoiceAddress(
            (string) ($job['order_id'] ?? ''),
            is_array($p['addr'] ?? null) ? $p['addr'] : [],
            !empty($p['dry_run'])
        );
    }

    /* ================================================================== *
     * 1) CENY
     * ================================================================== */

    /**
     * Zmiana cen pozycji zamówienia.
     *
     * @param list<array<string,mixed>> $targets Znormalizowane przez OrderUiRules::parsePriceTargets().
     * @return array{success:bool, updated:bool, pending:int, verifiedVia:?string,
     *               message:string, code?:string, retryable?:bool, dryRun?:bool,
     *               wouldSubmit?:array, verify_error?:string}
     */
    public function ensureItemPrices(string $orderId, array $targets, bool $dryRun = false): array
    {
        $orderId = trim($orderId);
        $out     = $this->baseOut($dryRun, ['updated' => false, 'pending' => 0]);

        if ('' === $orderId || [] === $targets || !$this->client->isConfigured()) {
            // Jak we wtyczce: TYLKO message (bez code) — bez code JobRunner
            // nie zachowuje wyniku, klient czyta error z GET /jobs.
            $out['message'] = 'not_configured';
            $this->logger->error('prices: brak konfiguracji', ['order' => $orderId, 'step' => 'guard']);
            return $out;
        }
        if (Deadline::exhausted()) {
            $out['code']      = 'inline_budget_exceeded';
            $out['message']   = 'inline_budget_exceeded';
            $out['retryable'] = true;
            return $out;
        }

        // REST-first: co faktycznie wymaga zmiany — bez logowania do panelu.
        $current = $this->fetchOrderRaw($orderId);
        if (empty($current['success'])) {
            $out['code']    = 'prefetch_failed';
            $out['message'] = 'prefetch_failed';
            $this->logger->error('prices: prefetch REST nieudany', [
                'order' => $orderId, 'step' => 'prefetch', 'err' => $current['message'],
            ]);
            return $out;
        }

        $pending = [];
        foreach (OrderUiRules::priceMismatches($current['raw'], $targets) as $mm) {
            if ('missing' === $mm['reason']) {
                $out['code']    = 'missing_position';
                $out['message'] = 'missing_position:' . (string) $mm['name'];
                $this->logger->error('prices: pozycja nieobecna w zamówieniu', [
                    'order' => $orderId, 'step' => 'missing', 'name' => (string) $mm['name'],
                ]);
                return $out;
            }
            $idx          = (int) $mm['index'];
            $pending[$idx] = $targets[$idx];
            // Przy qty_differs `expected` to ILOŚĆ (nie cena) — gross zostaje
            // z targetu, inaczej wpisalibyśmy „ceną" ilość pozycji.
            if ('qty_differs' !== $mm['reason']) {
                $pending[$idx]['gross'] = (float) $mm['expected'];
            }
        }
        $pending        = array_values($pending);
        $out['pending'] = count($pending);
        if ([] === $pending) {
            $out['success'] = true;
            $out['message'] = 'already_in_sync';
            $this->logger->info('prices: ceny zgodne — zero żądań', [
                'order' => $orderId, 'step' => 'noop',
            ]);
            return $out;
        }

        $base   = $this->client->credentials()['base'];
        $result = $this->client->withSession(
            fn (ApiloClient $client): array => $this->pricesFlow($client, $orderId, $pending, $dryRun, $base)
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            // withSession sygnalizuje tylko brak cookie (reszta to wynik flow).
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }
        return $result;
    }

    /** Przepływ cen W sesji: GET formularza → dopasowanie → [dry_run stop] → POST → weryfikacja REST. */
    private function pricesFlow(ApiloClient $client, string $orderId, array $pending, bool $dryRun, string $base): array
    {
        $out = $this->baseOut($dryRun, ['updated' => false, 'pending' => count($pending)]);

        $editUrl = $this->editUrl($base, $orderId);
        $page    = $client->fetchPageWithRellogin($editUrl);
        $body    = (string) $page['body'];

        if (200 !== (int) $page['code'] || '' === $body) {
            $out['message'] = $this->sessionMessage($page, 'edit_get_failed');
            if ('' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required'; // bramka zamknięta — brak logowania
            }
            $this->logger->error('prices: GET edycji nieudany', [
                'order' => $orderId, 'step' => 'edit_get', 'code' => (int) $page['code'],
            ]);
            return $out;
        }
        if (false === stripos($body, 'orderItems')) {
            $out['message'] = $this->sessionMessage($page, 'edit_missing_items');
            if (ApiloClient::looksLike2faPage($body, (string) $page['redirect']) || '' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required'; // ściana 2FA albo zamknięta bramka
            }
            $this->logger->error('prices: brak kolekcji w formularzu', [
                'order' => $orderId, 'step' => 'edit_missing_items',
            ]);
            return $out;
        }

        $fields = PanelForm::extractOrderFormFields($body);
        if ([] === $fields || !array_key_exists('order[_token]', $fields)) {
            $out['message'] = 'parse_form_failed';
            $this->logger->error('prices: parsowanie formularza nieudane', [
                'order' => $orderId, 'step' => 'parse_form',
            ]);
            return $out;
        }

        $formItems = PanelForm::extractFormItems($fields);
        $match     = OrderUiRules::matchItems($formItems, $pending);
        if ([] !== $match['unmatched']) {
            $first          = (int) $match['unmatched'][0];
            $out['code']    = 'no_position_match';
            $out['message'] = 'no_position_match:' . (string) ($pending[$first]['name'] ?? '?');
            $this->logger->error('prices: brak pary target↔formularz', [
                'order' => $orderId, 'step' => 'match', 'unmatched' => $match['unmatched'],
            ]);
            return $out;
        }

        $changed = 0;
        $changes = [];
        foreach ($match['pairs'] as $tIdx => $fIdx) {
            $target = $pending[$tIdx];
            $item   = $formItems[$fIdx];
            $idx    = (int) $item['index'];

            // Ilość — pchana TYLKO gdy linia ma flagę qtyModified, przed
            // kontrolą ceny (inaczej `continue` przy zgodnej cenie by ją pominął).
            if (!empty($target['qtyModified'])) {
                $want = max(0, (int) round((float) ($target['qty'] ?? 0)));
                if ($want > 0 && abs((float) ($item['qty'] ?? 0) - $want) >= 0.001) {
                    $qkey            = 'order[orderItems][' . $idx . '][quantity]';
                    $fields[$qkey]   = OrderUiRules::formatQty((float) $want, (string) ($fields[$qkey] ?? ''));
                    $changes[]       = [
                        'field' => 'quantity',
                        'index' => $idx,
                        'to'    => $fields[$qkey],
                    ];
                    ++$changed;
                }
            }

            $gross = (float) $target['gross'];
            if (abs($item['price'] - $gross) < OrderUiRules::PRICE_EPS) {
                continue;
            }
            $fields['order[orderItems][' . $idx . '][originalPriceWithTax]'] = OrderUiRules::formatPriceDe($gross);
            $changes[] = [
                'field' => 'originalPriceWithTax',
                'index' => $idx,
                'to'    => OrderUiRules::formatPriceDe($gross),
            ];
            ++$changed;

            // Netto: tylko gdy w formularzu już było wypełnione (przy pustym
            // zostawiamy — Apilo wyliczy z tax przy zapisie).
            $netKey = 'order[orderItems][' . $idx . '][originalPriceWithoutTax]';
            if (isset($fields[$netKey]) && '' !== trim((string) $fields[$netKey])) {
                $rate              = (float) $item['tax'];
                $net               = $rate > 0 ? $gross / (1 + $rate / 100) : $gross;
                $fields[$netKey]   = OrderUiRules::formatPriceDe($net);
                $changes[]         = [
                    'field' => 'originalPriceWithoutTax',
                    'index' => $idx,
                    'to'    => $fields[$netKey],
                ];
            }
        }

        if (0 === $changed) {
            $out['success'] = true;
            $out['message']  = 'already_set_in_form';
            $this->logger->info('prices: już ustawione w formularzu', [
                'order' => $orderId, 'step' => 'already_set',
            ]);
            return $out;
        }

        // Suchy przebieg: decyzja podjęta, formularz odczytany — NIE zapisujemy.
        if ($dryRun) {
            $out['success']     = true;
            $out['message']     = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'orderId'     => $orderId,
                'action'      => $editUrl,
                'pending'     => count($pending),
                'changes'     => $changes,
                'csrfPresent' => '' !== (string) ($fields['order[_token]'] ?? ''),
            ];
            $this->logger->info('prices: dry-run', [
                'order' => $orderId, 'step' => 'dry_run', 'changes' => count($changes),
            ]);
            return $out;
        }

        $fields['order[button]'] = '';
        $save                    = $client->request('POST', $editUrl, $fields);
        $code                    = (int) ($save['code'] ?? 0);
        if ($code < 200 || $code >= 400) {
            $out['message'] = 'save_http_' . $code;
            $this->logger->error('prices: POST zapisu nieudany', [
                'order' => $orderId, 'step' => 'save', 'code' => $code,
            ]);
            return $out;
        }

        $verify       = $this->fetchOrderRaw($orderId);
        $verifyFailed = empty($verify['success']);
        $left         = $verifyFailed
            ? [['name' => 'verify_unavailable']]
            : OrderUiRules::priceMismatches($verify['raw'], $pending);
        if ($verifyFailed) {
            $out['verify_error'] = $verify['message'];
        }
        $out['success']     = [] === $left;
        $out['updated']     = $out['success'];
        $out['verifiedVia'] = $verifyFailed ? null : 'rest';
        $out['message']     = $out['success']
            ? 'updated'
            : ($verifyFailed ? 'verify_unavailable' : 'verify_unconfirmed:' . (string) ($left[0]['name'] ?? '?'));

        $this->logger->log(
            $out['success'] ? 'info' : 'error',
            'prices: zapis ' . ($out['success'] ? 'zatwierdzony' : 'niepotwierdzony'),
            ['order' => $orderId, 'step' => 'save', 'changed' => $changed, 'msg' => (string) $out['message']]
        );
        return $out;
    }

    /* ================================================================== *
     * 2) DODAWANIE POZYCJI
     * ================================================================== */

    /**
     * Dopisanie pozycji do zamówienia.
     *
     * @param list<array<string,mixed>> $items Znormalizowane przez OrderUiRules::parseAddItems().
     * @return array{success:bool, added:int, verifiedVia:?string, message:string,
     *               code?:string, retryable?:bool, dryRun?:bool, wouldSubmit?:array,
     *               verify_error?:string}
     */
    public function ensureItemsAdded(string $orderId, array $items, bool $dryRun = false): array
    {
        $orderId = trim($orderId);
        $out     = $this->baseOut($dryRun, ['added' => 0]);

        if ('' === $orderId || [] === $items || !$this->client->isConfigured()) {
            // Jak we wtyczce: tutaj code+message (inaczej niż w prices/remove).
            $out['code']    = 'not_configured';
            $out['message'] = 'not_configured';
            $this->logger->error('items: brak konfiguracji', ['order' => $orderId, 'step' => 'guard']);
            return $out;
        }
        if (Deadline::exhausted()) {
            $out['code']      = 'inline_budget_exceeded';
            $out['message']   = 'inline_budget_exceeded';
            $out['retryable'] = true;
            return $out;
        }

        // Świeży odczyt REST = punkt odniesienia dla decyzji „dodaj czy już jest".
        $current = $this->fetchOrderRaw($orderId);
        if (empty($current['success'])) {
            $out['code']    = 'prefetch_failed';
            $out['message'] = 'prefetch_failed';
            $this->logger->error('items: prefetch REST nieudany', [
                'order' => $orderId, 'step' => 'prefetch', 'err' => $current['message'],
            ]);
            return $out;
        }

        $missingIdx = OrderUiRules::uncoveredAddedItems($current['raw'], $items);
        if ([] === $missingIdx) {
            // Idempotencja: wszystkie linie mają już wiersz (retry / ponowna finalizacja).
            $out['success'] = true;
            $out['code']    = '';
            $out['message'] = 'already_present';
            $this->logger->info('items: wszystkie linie już są — zero żądań', [
                'order' => $orderId, 'step' => 'noop', 'checked' => count($items),
            ]);
            return $out;
        }
        $plan = [];
        foreach ($missingIdx as $idx) {
            if (isset($items[$idx])) {
                $plan[] = $items[$idx];
            }
        }

        $base   = $this->client->credentials()['base'];
        $result = $this->client->withSession(
            fn (ApiloClient $client): array => $this->itemsFlow(
                $client, $orderId, $plan, $items, $missingIdx, $dryRun, $base, $current['raw']
            )
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }
        return $result;
    }

    /** Przepływ dopisywania wierszy W sesji. */
    private function itemsFlow(
        ApiloClient $client,
        string $orderId,
        array $plan,
        array $items,
        array $missingIdx,
        bool $dryRun,
        string $base,
        array $orderRaw
    ): array {
        $out = $this->baseOut($dryRun, ['added' => 0]);

        $editUrl = $this->editUrl($base, $orderId);
        $page    = $client->fetchPageWithRellogin($editUrl);
        $body    = (string) $page['body'];

        if (200 !== (int) $page['code'] || '' === $body) {
            $out['message'] = $this->sessionMessage($page, 'edit_get_failed');
            if ('' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required';
            }
            $this->logger->error('items: GET edycji nieudany', [
                'order' => $orderId, 'step' => 'edit_get', 'code' => (int) $page['code'],
            ]);
            return $out;
        }
        if (false === stripos($body, 'orderItems')) {
            $out['message'] = $this->sessionMessage($page, 'edit_missing_items');
            if (ApiloClient::looksLike2faPage($body, (string) $page['redirect']) || '' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required';
            }
            $this->logger->error('items: brak kolekcji w formularzu', [
                'order' => $orderId, 'step' => 'edit_missing_items',
            ]);
            return $out;
        }

        $fields = PanelForm::extractOrderFormFields($body);
        if ([] === $fields || !array_key_exists('order[_token]', $fields)) {
            $out['message'] = 'parse_form_failed';
            $this->logger->error('items: parsowanie formularza nieudane', [
                'order' => $orderId, 'step' => 'parse_form',
            ]);
            return $out;
        }

        $taxOptions = PanelForm::formTaxOptions($body);
        $nextIdx    = 0;
        foreach (PanelForm::extractFormItems($fields) as $fi) {
            $nextIdx = max($nextIdx, (int) $fi['index'] + 1);
        }

        $rows  = [];
        $added = 0;
        foreach ($plan as $target) {
            $sku   = OrderUiRules::normSku((string) ($target['sku'] ?? ''));
            $qty   = max(1, (int) round((float) ($target['qty'] ?? 1)));
            $gross = (float) ($target['gross'] ?? 0);
            $name  = trim((string) ($target['name'] ?? ''));

            // productId: najpierw szukajka panelu (w sesji logowania), potem
            // powiązanie z innego wiersza tego zamówienia.
            $prod = $this->findPanelProduct($client, $base, $sku);
            if (null === $prod) {
                $prod = OrderUiRules::productRefFromRaw($orderRaw, $sku);
            }
            if (null === $prod) {
                $out['code']    = 'product_not_found';
                $out['message'] = 'product_not_found:' . $sku;
                $this->logger->error('items: produkt nieznany', [
                    'order' => $orderId, 'step' => 'product', 'sku' => $sku,
                ]);
                return $out;
            }
            if (1 !== (int) $prod['type']) {
                $out['code']    = 'product_not_found';
                $out['message'] = 'product_type_invalid:' . $sku;
                $this->logger->error('items: produkt nie jest towarem', [
                    'order' => $orderId, 'step' => 'product_type', 'sku' => $sku,
                ]);
                return $out;
            }
            $tax = (string) $prod['tax'];
            if ([] !== $taxOptions && !in_array($tax, $taxOptions, true)) {
                $out['code']    = 'tax_option_missing';
                $out['message'] = 'tax_option_missing:' . $tax;
                $this->logger->error('items: stawka VAT spoza formularza', [
                    'order' => $orderId, 'step' => 'tax', 'sku' => $sku, 'tax' => $tax,
                ]);
                return $out;
            }

            $rate = is_numeric($tax) ? (float) $tax : 0.0;
            $net  = $rate > 0 ? $gross / (1 + $rate / 100) : $gross;
            $idx  = $nextIdx++;

            // Nazwa z payloadu: para z linią także wtedy, gdy REST nie zwróci
            // sku dla nowego wiersza (nazwa pokryta z targetem).
            $row = [
                'index'   => $idx,
                'name'    => '' !== $name ? $name : (string) $prod['name'],
                'product' => (int) $prod['id'],
                'type'    => '1',
                'qty'     => (string) $qty,
                'unit'    => (string) $prod['unit'],
                'tax'     => $tax,
                'gross'   => OrderUiRules::formatPriceDe($gross),
                'net'     => OrderUiRules::formatPriceDe($net),
            ];
            $rows[] = $row;

            $fields['order[orderItems][' . $idx . '][originalName]']           = $row['name'];
            $fields['order[orderItems][' . $idx . '][product]']                = (string) $row['product'];
            $fields['order[orderItems][' . $idx . '][productSet]']             = '';
            $fields['order[orderItems][' . $idx . '][type]']                   = '1';
            $fields['order[orderItems][' . $idx . '][quantity]']               = $row['qty'];
            $fields['order[orderItems][' . $idx . '][unit]']                   = $row['unit'];
            $fields['order[orderItems][' . $idx . '][tax]']                    = $row['tax'];
            $fields['order[orderItems][' . $idx . '][originalPriceWithTax]']    = $row['gross'];
            $fields['order[orderItems][' . $idx . '][originalPriceWithoutTax]'] = $row['net'];
            ++$added;
        }

        // Suchy przebieg: wiersze wyliczone, formularz odczytany — NIE zapisujemy.
        if ($dryRun) {
            $out['success']     = true;
            $out['message']     = 'dry_run_ok';
            $out['added']       = $added;
            $out['wouldSubmit'] = [
                'orderId'     => $orderId,
                'action'      => $editUrl,
                'rows'        => $rows,
                'csrfPresent' => '' !== (string) ($fields['order[_token]'] ?? ''),
            ];
            $this->logger->info('items: dry-run', ['order' => $orderId, 'step' => 'dry_run', 'added' => $added]);
            return $out;
        }

        $fields['order[button]'] = '';
        $save                    = $client->request('POST', $editUrl, $fields);
        $code                    = (int) ($save['code'] ?? 0);
        if ($code < 200 || $code >= 400) {
            $out['message'] = 'save_http_' . $code;
            $this->logger->error('items: POST zapisu nieudany', [
                'order' => $orderId, 'step' => 'save', 'code' => $code,
            ]);
            return $out;
        }

        $verify       = $this->fetchOrderRaw($orderId);
        $verifyFailed = empty($verify['success']);
        $left         = $verifyFailed ? $missingIdx : OrderUiRules::uncoveredAddedItems($verify['raw'], $items);
        if ($verifyFailed) {
            $out['verify_error'] = $verify['message'];
        }
        $out['success']     = [] === $left;
        $out['added']       = $added;
        $out['verifiedVia'] = $verifyFailed ? null : 'rest';
        $out['message']     = $out['success']
            ? 'added'
            : ($verifyFailed
                ? 'verify_unavailable'
                : 'verify_unconfirmed:' . (string) ($items[(int) $left[0]]['name'] ?? '?'));

        $this->logger->log(
            $out['success'] ? 'info' : 'error',
            'items: zapis ' . ($out['success'] ? 'zatwierdzony' : 'niepotwierdzony'),
            ['order' => $orderId, 'added' => $added, 'msg' => (string) $out['message']]
        );
        return $out;
    }

    /* ================================================================== *
     * 3) USUWANIE POZYCJI
     * ================================================================== */

    /**
     * Usunięcie pozycji zamówienia.
     *
     * @param list<array<string,mixed>> $targets Znormalizowane przez OrderUiRules::parseRemoveTargets().
     * @return array{success:bool, removed:int, absent?:int, verifiedVia:?string,
     *               message:string, code?:string, retryable?:bool, dryRun?:bool,
     *               wouldSubmit?:array, verify_error?:string}
     */
    public function ensureItemsRemoved(string $orderId, array $targets, bool $dryRun = false): array
    {
        $orderId = trim($orderId);
        // `code => ''` obecne od startu — jak we wtyczce (wynik joba zawsze
        // zachowywany; pusty kod = zwykły stan, nie identyfikator błędu).
        $out = $this->baseOut($dryRun, ['removed' => 0, 'code' => '']);

        if ('' === $orderId || [] === $targets || !$this->client->isConfigured()) {
            $out['message'] = 'not_configured';
            $this->logger->error('remove: brak konfiguracji', ['order' => $orderId, 'step' => 'guard']);
            return $out;
        }
        if (Deadline::exhausted()) {
            $out['code']      = 'inline_budget_exceeded';
            $out['message']   = 'inline_budget_exceeded';
            $out['retryable'] = true;
            return $out;
        }

        $current = $this->fetchOrderRaw($orderId);
        if (empty($current['success'])) {
            $out['code']    = 'prefetch_failed';
            $out['message'] = 'prefetch_failed';
            $this->logger->error('remove: prefetch REST nieudany', [
                'order' => $orderId, 'step' => 'prefetch', 'err' => $current['message'],
            ]);
            return $out;
        }

        $plan = OrderUiRules::removalPlan($current['raw'], $targets);
        // Świeży odczyt pod muteksem: jeśli zamówienie opłaciło się w oknie
        // między bramką a lockiem, usunięcia muszą zejść na „brak pushu".
        if (2 === (int) ($current['raw']['paymentStatus'] ?? 0)) {
            $out['code']    = 'already_paid';
            $out['message'] = 'already_paid';
            $this->logger->error('remove: zamówienie opłacone', ['order' => $orderId, 'step' => 'paid_recheck']);
            return $out;
        }
        if (!empty($plan['ambiguous'])) {
            $out['code']    = 'invalid_item';
            $out['message'] = 'ambiguous:' . (string) $plan['ambiguous_name'];
            $this->logger->error('remove: cel niejednoznaczny', [
                'order' => $orderId, 'step' => 'ambiguous', 'name' => (string) $plan['ambiguous_name'],
            ]);
            return $out;
        }
        if (!empty($plan['service'])) {
            $out['code']    = 'invalid_item';
            $out['message'] = 'service_not_removable';
            $this->logger->error('remove: usługa nieusuwalna', ['order' => $orderId, 'step' => 'service']);
            return $out;
        }
        if ([] === $plan['remove']) {
            $out['success'] = true;
            $out['removed'] = 0;
            $out['absent']  = (int) $plan['absent'];
            $out['message'] = 'already_absent';
            $this->logger->info('remove: brak pozycji do usunięcia', [
                'order' => $orderId, 'step' => 'noop', 'absent' => (int) $plan['absent'],
            ]);
            return $out;
        }

        // Guard: zamówienia nie wolno opróżnić (type=1 = towar; przesyłki nie
        // liczą się) — pusty odbiór nie ma sensu, a panel mógłby odrzucić zapis.
        $productsLeft = 0;
        foreach ((array) ($current['raw']['orderItems'] ?? []) as $row) {
            if (is_array($row) && 2 !== (isset($row['type']) ? (int) $row['type'] : 1)) {
                ++$productsLeft;
            }
        }
        $productsLeft -= count($plan['remove']);
        if ($productsLeft < 1) {
            $out['code']    = 'cannot_remove_last_item';
            $out['message'] = 'cannot_remove_last_item';
            $this->logger->error('remove: próba usunięcia ostatniego towaru', [
                'order' => $orderId, 'step' => 'last_item',
            ]);
            return $out;
        }

        $base   = $this->client->credentials()['base'];
        $result = $this->client->withSession(
            fn (ApiloClient $client): array => $this->removeFlow($client, $orderId, $plan, $targets, $dryRun, $base)
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }
        return $result;
    }

    /** Przepływ kasowania wierszy W sesji (POST CAŁEGO formularza bez pól wiersza). */
    private function removeFlow(
        ApiloClient $client,
        string $orderId,
        array $plan,
        array $targets,
        bool $dryRun,
        string $base
    ): array {
        $out = $this->baseOut($dryRun, [
            'removed' => 0,
            'code'    => '',
            'absent'  => (int) $plan['absent'],
        ]);

        $editUrl = $this->editUrl($base, $orderId);
        $page    = $client->fetchPageWithRellogin($editUrl);
        $body    = (string) $page['body'];

        if (200 !== (int) $page['code'] || '' === $body) {
            $out['message'] = $this->sessionMessage($page, 'edit_get_failed');
            if ('' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required';
            }
            $this->logger->error('remove: GET edycji nieudany', [
                'order' => $orderId, 'step' => 'edit_get', 'code' => (int) $page['code'],
            ]);
            return $out;
        }
        if (false === stripos($body, 'orderItems')) {
            $out['message'] = $this->sessionMessage($page, 'edit_missing_items');
            if (ApiloClient::looksLike2faPage($body, (string) $page['redirect']) || '' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required';
            }
            $this->logger->error('remove: brak kolekcji w formularzu', [
                'order' => $orderId, 'step' => 'edit_missing_items',
            ]);
            return $out;
        }

        $fields = PanelForm::extractOrderFormFields($body);
        if ([] === $fields || !array_key_exists('order[_token]', $fields)) {
            $out['message'] = 'parse_form_failed';
            $this->logger->error('remove: parsowanie formularza nieudane', [
                'order' => $orderId, 'step' => 'parse_form',
            ]);
            return $out;
        }

        $formItems = PanelForm::extractFormItems($fields);
        $match     = OrderUiRules::formRowsForRemoval($formItems, $plan['remove']);
        if ([] !== $match['unmatched']) {
            $out['code']    = 'no_position_match';
            $out['message'] = 'no_position_match:' . (string) $match['unmatched'][0];
            $this->logger->error('remove: brak pary cel↔formularz', [
                'order' => $orderId, 'step' => 'match', 'unmatched' => $match['unmatched'],
            ]);
            return $out;
        }

        // Suchy przebieg: wiersze wyliczone — NIE zapisujemy.
        if ($dryRun) {
            $rm = [];
            foreach ($match['indices'] as $rmIdx) {
                $rm[] = [
                    'index' => (int) $rmIdx,
                    'name'  => (string) ($formItems[$this->formItemPos($formItems, (int) $rmIdx)]['name'] ?? ''),
                ];
            }
            $out['success']     = true;
            $out['message']     = 'dry_run_ok';
            $out['removed']     = count($match['indices']);
            $out['wouldSubmit'] = [
                'orderId'     => $orderId,
                'action'      => $editUrl,
                'rows'        => $rm,
                'csrfPresent' => '' !== (string) ($fields['order[_token]'] ?? ''),
            ];
            $this->logger->info('remove: dry-run', ['order' => $orderId, 'step' => 'dry_run', 'rows' => count($rm)]);
            return $out;
        }

        // Skasowanie pól wierszy (bez renumeracji pozostałych).
        foreach ($match['indices'] as $rmIdx) {
            $prefix = 'order[orderItems][' . $rmIdx . ']';
            foreach (array_keys($fields) as $key) {
                if (0 === strpos((string) $key, $prefix)) {
                    unset($fields[$key]);
                }
            }
        }

        $fields['order[button]'] = '';
        $save                    = $client->request('POST', $editUrl, $fields);
        $code                    = (int) ($save['code'] ?? 0);
        if ($code < 200 || $code >= 400) {
            $out['message'] = 'save_http_' . $code;
            $this->logger->error('remove: POST zapisu nieudany', [
                'order' => $orderId, 'step' => 'save', 'code' => $code,
            ]);
            return $out;
        }

        $verify       = $this->fetchOrderRaw($orderId);
        $verifyFailed = empty($verify['success']);
        $stillThere   = [];
        if (!$verifyFailed) {
            $leftover    = OrderUiRules::removalPlan($verify['raw'], $targets);
            $stillThere  = array_map(
                static fn (array $row): string => (string) ($row['name'] ?? ''),
                $leftover['remove']
            );
        } else {
            $out['verify_error'] = $verify['message'];
        }
        $out['success']     = $verifyFailed ? false : [] === $stillThere;
        $out['removed']     = count($match['indices']);
        $out['absent']      = (int) $plan['absent'];
        $out['verifiedVia'] = (!$verifyFailed && $out['success']) ? 'rest' : null;
        if (!$verifyFailed && !$out['success']) {
            $out['code'] = 'remove_unconfirmed';
        }
        $out['message'] = $out['success']
            ? 'removed'
            : ($verifyFailed ? 'verify_unavailable' : 'verify_unconfirmed:' . (string) ($stillThere[0] ?? '?'));

        $this->logger->log(
            $out['success'] ? 'info' : 'error',
            'remove: zapis ' . ($out['success'] ? 'zatwierdzony' : 'niepotwierdzony'),
            [
                'order' => $orderId,
                'planned' => count($plan['remove']),
                'removed' => $out['removed'],
                'absent' => $out['absent'],
                'msg' => (string) $out['message'],
            ]
        );
        return $out;
    }

    /* ================================================================== *
     * 4) ADRES FAKTURY
     * ================================================================== */

    /**
     * Dane nabywcy na fakturę (bez prefetch REST — upstream nie ma
     * `addressInvoice`, cała operacja żyje w sesji UI).
     *
     * @param array<string,string> $addr Znormalizowane przez OrderUiRules::parseInvoiceAddr().
     * @return array{success:bool, updated:bool, verifiedVia:?string, message:string,
     *               code?:string, retryable?:bool, dryRun?:bool, wouldSubmit?:array}
     */
    public function ensureInvoiceAddress(string $orderId, array $addr, bool $dryRun = false): array
    {
        $orderId = trim($orderId);
        $out     = $this->baseOut($dryRun, ['updated' => false]);

        if ('' === $orderId || [] === $addr || !$this->client->isConfigured()) {
            $out['message'] = 'not_configured';
            $this->logger->error('invoice: brak konfiguracji', ['order' => $orderId, 'step' => 'guard']);
            return $out;
        }
        if (Deadline::exhausted()) {
            $out['code']      = 'inline_budget_exceeded';
            $out['message']   = 'inline_budget_exceeded';
            $out['retryable'] = true;
            return $out;
        }

        $base   = $this->client->credentials()['base'];
        $result = $this->client->withSession(
            fn (ApiloClient $client): array => $this->invoiceFlow($client, $orderId, $addr, $dryRun, $base)
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }
        return $result;
    }

    /** Przepływ danych nabywcy W sesji: GET → porównanie → [dry stop] → POST → redirect + weryfikacja formularza. */
    private function invoiceFlow(ApiloClient $client, string $orderId, array $addr, bool $dryRun, string $base): array
    {
        $out = $this->baseOut($dryRun, ['updated' => false]);

        $editUrl = $this->editUrl($base, $orderId);
        $page    = $client->fetchPageWithRellogin($editUrl);
        $body    = (string) $page['body'];

        if (200 !== (int) $page['code'] || '' === $body) {
            $out['message'] = $this->sessionMessage($page, 'edit_get_failed');
            if ('' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required';
            }
            $this->logger->error('invoice: GET edycji nieudany', [
                'order' => $orderId, 'step' => 'edit_get', 'code' => (int) $page['code'],
            ]);
            return $out;
        }
        // Detekcja 2FA osobną ścieżką (tu NIE ma strażnika orderItems).
        if (ApiloClient::looksLike2faPage($body, (string) $page['redirect']) || '' !== (string) ($page['gate'] ?? '')) {
            $out['code']    = '2fa_required';
            $out['message'] = '' !== (string) ($page['gate'] ?? '')
                ? $this->sessionMessage($page, 'edit_get_failed')
                : ApiloClient::message2faWall();
            return $out;
        }

        $fields = PanelForm::extractOrderFormFields($body);
        if ([] === $fields || !array_key_exists('order[_token]', $fields)) {
            $out['message'] = 'parse_form_failed';
            $this->logger->error('invoice: parsowanie formularza nieudane', [
                'order' => $orderId, 'step' => 'parse_form',
            ]);
            return $out;
        }

        $target = OrderUiRules::invoiceTargetFields($addr);

        // Idempotencja: porównaj tylko zarządzane pola. Nieuwzględnione
        // w $target pola formularza (np. telefon) zostają w POST zgodnie
        // z odczytaną wartością — nie czyścimy ich.
        $diff = [];
        foreach ($target as $key => $value) {
            $current = 'order[isInvoice]' === $key
                ? (isset($fields[$key]) ? (string) $fields[$key] : '')
                : (string) ($fields[$key] ?? '');
            if ($current !== (string) $value) {
                $diff[$key] = [
                    'from' => $current,
                    'to'   => (string) $value,
                ];
            }
        }
        if ([] === $diff) {
            $out['success'] = true;
            $out['message'] = 'already_set_in_form';
            $this->logger->info('invoice: dane już ustawione', ['order' => $orderId, 'step' => 'compare']);
            return $out;
        }

        // Suchy przebieg: decyzja podjęta, formularz odczytany — NIE zapisujemy.
        if ($dryRun) {
            $out['success']     = true;
            $out['message']     = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'orderId'     => $orderId,
                'action'      => $editUrl,
                'fields'      => $diff,
                'csrfPresent' => '' !== (string) ($fields['order[_token]'] ?? ''),
            ];
            $this->logger->info('invoice: dry-run', ['order' => $orderId, 'step' => 'dry_run', 'fields' => count($diff)]);
            return $out;
        }

        $fields                 = array_merge($fields, $target);
        $fields['order[button]'] = '';

        $save = $client->request('POST', $editUrl, $fields);
        $code = (int) ($save['code'] ?? 0);
        if ($code < 200 || $code >= 400) {
            $out['message'] = 'save_http_' . $code;
            $this->logger->error('invoice: POST zapisu nieudany', [
                'order' => $orderId, 'step' => 'save', 'code' => $code,
            ]);
            return $out;
        }

        // Sukces zapisu = redirect do widoku szczegółów. Przy błędzie
        // walidacji Symfony cofa się na edycję z formularzem — to fail.
        $effective = (string) ($save['redirect'] ?? '');
        if (false === stripos($effective, '/order/order/detail/')) {
            $out['message'] = 'save_not_confirmed';
            $this->logger->error('invoice: zapis niepotwierdzony redirectem', [
                'order' => $orderId, 'step' => 'save_not_confirmed',
            ]);
            return $out;
        }

        // Weryfikacja: ponowny GET edycji i porównanie pól docelowych.
        $re     = $client->request('GET', $editUrl);
        $reF    = (200 === (int) ($re['code'] ?? 0)) ? PanelForm::extractOrderFormFields((string) ($re['body'] ?? '')) : [];
        $failed = [];
        foreach ($target as $key => $value) {
            $current = 'order[isInvoice]' === $key
                ? (isset($reF[$key]) ? (string) $reF[$key] : '')
                : (string) ($reF[$key] ?? '');
            if ($current !== (string) $value) {
                $failed[] = $key;
            }
        }
        if ([] !== $failed) {
            $out['message'] = 'verify_unconfirmed:' . implode(',', $failed);
            $this->logger->error('invoice: weryfikacja niezgodna', [
                'order' => $orderId, 'step' => 'verify', 'fields' => $failed,
            ]);
            return $out;
        }

        $out['success']     = true;
        $out['updated']     = true;
        $out['verifiedVia'] = 'ui_form'; // oryginał weryfikuje formularzem (REST nie ma addressInvoice)
        $out['message']     = 'updated';
        $this->logger->info('invoice: zapis zatwierdzony', ['order' => $orderId, 'step' => 'save']);
        return $out;
    }

    /* ================================================================== *
     * Wspólne helpery
     * ================================================================== */

    /**
     * Odczyt REST zamówienia (prefetch / weryfikacja) — port `fetch_order_raw`
     * przez ApiloRest (refresh 401/403 obsługuje sam przez seam `$refresher`).
     *
     * @return array{success:bool, raw:array<string,mixed>, message:string}
     */
    private function fetchOrderRaw(string $orderId): array
    {
        $res  = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        $msg  = (string) ($res['message'] ?? '');
        if ('transport_failed' === $msg) {
            $msg = 'transport_error'; // stabilny kod z kontraktu (jak PaymentTypeOp)
        }
        // 2xx bez czytelnego JSON-a = nieudany odczyt (jak we wtyczce:
        // success = 2xx && is_array($data)) — inaczej puste `data`
        // wyglądałoby jak puste zamówienie i planowałoby mutacje.
        if (!empty($res['invalid_json'])) {
            return ['success' => false, 'raw' => [], 'message' => 'invalid_json'];
        }
        $ok = !empty($res['success']);
        return [
            'success' => $ok,
            'raw'     => $ok && is_array($res['data'] ?? null) ? $res['data'] : [],
            'message' => $ok ? '' : $msg,
        ];
    }

    /**
     * Wyszukiwarka produktów panelu Apilo (GET /warehouse/product/search/?q=…).
     * Wymaga sesji panelu — wywoływana wewnątrz withSession. Pierwsze DOKŁADNE
     * traf wg SKU.
     *
     * @return array{id:int,name:string,tax:string,unit:string,type:int}|null
     */
    private function findPanelProduct(ApiloClient $client, string $base, string $sku): ?array
    {
        $sku = OrderUiRules::normSku($sku);
        if ('' === $sku) {
            return null;
        }
        $res = $client->request('GET', rtrim($base, '/') . '/warehouse/product/search/?q=' . rawurlencode($sku));
        if (200 !== (int) ($res['code'] ?? 0)) {
            return null;
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data) || empty($data['items']) || !is_array($data['items'])) {
            return null;
        }
        foreach ($data['items'] as $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }
            if (OrderUiRules::normSku((string) ($row['sku'] ?? '')) !== $sku) {
                continue;
            }
            return [
                'id'   => (int) $row['id'],
                'name' => trim((string) ($row['name'] ?? '')),
                'tax'  => trim((string) ($row['tax'] ?? '')),
                'unit' => trim((string) ($row['unit'] ?? '')),
                'type' => (int) ($row['type'] ?? 1),
            ];
        }
        return null;
    }

    /** Pozycja wiersza na liście extractFormItems (po index) — dla wouldSubmit. */
    private function formItemPos(array $formItems, int $index): int
    {
        foreach ($formItems as $pos => $fi) {
            if ((int) ($fi['index'] ?? -1) === $index) {
                return $pos;
            }
        }
        return -1;
    }

    /** Szkielet wyniku operacji (dokładnie ten kształt czyta kontrakt). */
    private function baseOut(bool $dryRun, array $extra): array
    {
        $out = array_merge(
            [
                'success'     => false,
                'verifiedVia' => null,
                'message'     => '',
            ],
            $extra
        );
        if ($dryRun) {
            $out['dryRun'] = true;
        }
        return $out;
    }

    private function editUrl(string $base, string $orderId): string
    {
        return rtrim($base, '/') . '/order/order/edit/' . rawurlencode($orderId) . '/';
    }

    /**
     * Komunikat z puli sesji: przyczyna nieudanego re-loginu / typ ściany.
     *
     * @param array<string, mixed> $page     Wynik fetchPageWithRellogin().
     * @param string               $fallback Gdy sesja nie jest podejrzewana.
     */
    private function sessionMessage(array $page, string $fallback): string
    {
        if (!empty($page['budget'])) {
            return 'inline_budget_exceeded';
        }
        if (!empty($page['on_2fa'])) {
            return ApiloClient::message2faWall();
        }
        $reloginError = (string) ($page['relogin_error'] ?? '');
        if ('' !== $reloginError) {
            return $reloginError;
        }
        if (!empty($page['on_login'])) {
            return 'relogin_failed';
        }
        return $fallback;
    }
}
