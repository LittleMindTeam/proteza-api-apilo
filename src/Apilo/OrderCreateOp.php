<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Settings\SettingsInterface;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `create` — utworzenie zamówienia (`POST /rest/api/orders/`).
 *
 * Port `OrderCreateAgent` z wtyczki (586 linii), 1:1:
 *  - walidacja żądania PRZED kolejką (`parseOrder`, czysta — bez sieci),
 *  - `dry_run` buduje pełny payload jako `wouldSubmit` BEZ kontaktu
 *    z Apilo (podgląd przed zmianą),
 *  - real: POST → wyciągnięcie id (różne warianty odpowiedzi, brak =
 *    `create_no_id`) → niezależny GET weryfikujący (`verifiedVia: rest` |
 *    `null`).
 *
 * Ustawienia integracji czytane z `SettingsInterface` pod prefiksem
 * `orders.create.*` (platform_id, carrier_account, status, currency,
 * payment_cash, payment_card); brak `platform_id >= 1` = `settings_missing`
 * bez dalszych kroków — kontrakt jak we wtyczce.
 *
 * Mapowanie błędów POST-a (`map_post_failure`) portowane 1:1:
 *  - msg `apilo_rest_unavailable` / `apilo_rest_not_connected` → kod = msg,
 *    retryable,
 *  - 401/403 → `order_create_unauthorized`,
 *  - 422 → `order_create_rejected`,
 *  - >=500 albo 0 → `order_create_failed` retryable,
 *  - pozostałe → `order_create_failed`.
 * Surowy `data_text` upstreama idzie TYLKO do logu (S2).
 */
final class OrderCreateOp
{
    /** Operacja w kolejce (tak jak w wtyczce — bez prefiksu `order.`). */
    public const OP = 'create';

    /** Prefiks ustawień integracji w SettingsInterface. */
    public const SETTINGS_PREFIX = 'orders.create.';

    /** Dozwolone stawki VAT (enum `RestOrderItemsDTO.tax`). */
    public const TAXES = [
        '27.00', '25.00', '24.00', '23.00', '22.00', '21.00', '20.00',
        '19.00', '18.00', '17.00', '16.00', '8.00', '7.00', '5.00',
        '0.00', '-1.00', '',
    ];

    /** Rozpoznawalne klucze adresu (RestOrderAddressDTO). */
    public const ADDR_KEYS = [
        'name', 'phone', 'email', 'streetName', 'streetNumber', 'city',
        'zipCode', 'country', 'companyName', 'companyTaxNumber',
        'parcelIdExternal', 'parcelName',
    ];

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly SettingsInterface $settings,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloRest $rest,
        SettingsInterface $settings,
        LoggerInterface $logger = new NullLogger(),
    ): void {
        $runner->register(self::OP, (new self($rest, $settings, $logger))->handle(...));
    }

    /**
     * Handler joba.
     *
     * @param array $job Wiersz zadania: payload {order: draft, dry_run: bool}.
     */
    public function handle(array $job): array
    {
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $draft = is_array($payload['order'] ?? null) ? $payload['order'] : [];

        return $this->run($draft, !empty($payload['dry_run']));
    }

    /* ================================================================== *
     * Walidacja żądania (przed kolejką) — czysta, bez sieci
     * ================================================================== */

    /**
     * Parsuje body `POST /orders` do znormalizowanego draftu.
     *
     * @return array{success:true, draft:array}|array{success:false, message:string}
     */
    public static function parseOrder(mixed $raw): array
    {
        $err = static fn (string $message): array => ['success' => false, 'message' => $message];

        if (!is_array($raw) || [] === $raw) {
            return $err('Oczekiwano obiektu zamówienia w body: {items, customer, ...}.');
        }

        // --- pozycje (wymagane, niepusta lista) -----------------------------
        $itemsRaw = $raw['items'] ?? null;
        if (!is_array($itemsRaw) || [] === $itemsRaw) {
            return $err('Pole "items" musi być niepustą listą pozycji: {name|sku, price, qty?, tax?}.');
        }

        $items = [];
        foreach (array_values($itemsRaw) as $i => $it) {
            if (!is_array($it)) {
                return $err("items[{$i}]: pozycja musi być obiektem.");
            }
            $name = self::cleanText($it['name'] ?? ($it['sku'] ?? ''));
            if ('' === $name) {
                $name = self::cleanText($it['sku'] ?? '');
            }
            if ('' === $name) {
                return $err("items[{$i}]: wymagane pole \"name\" (lub \"sku\").");
            }

            $priceRaw = $it['price'] ?? null;
            if (!is_int($priceRaw) && !is_float($priceRaw) && !(is_string($priceRaw) && is_numeric($priceRaw))) {
                return $err("items[{$i}]: \"price\" musi być liczbą >= 0 (cena brutto).");
            }
            $price = (float) $priceRaw;
            if ($price < 0) {
                return $err("items[{$i}]: \"price\" nie może być ujemna.");
            }

            $qtyRaw = $it['qty'] ?? 1;
            if (!is_int($qtyRaw) && !(is_string($qtyRaw) && ctype_digit((string) $qtyRaw))) {
                return $err("items[{$i}]: \"qty\" musi być liczbą całkowitą >= 1.");
            }
            $qty = (int) $qtyRaw;
            if ($qty < 1) {
                return $err("items[{$i}]: \"qty\" musi być >= 1.");
            }

            $tax = self::normalizeTax($it['tax'] ?? '23.00');
            if (null === $tax) {
                return $err('items[' . $i . ']: "tax" musi być jedną ze stawek Apilo (np. "23.00", "8.00", "0.00").');
            }

            $items[] = [
                'name'  => $name,
                'sku'   => self::cleanText($it['sku'] ?? ''),
                'ean'   => (string) preg_replace('/[^0-9]/', '', (string) ($it['ean'] ?? '')),
                'price' => round($price, 2),
                'qty'   => $qty,
                'tax'   => $tax,
            ];
        }

        // --- adres nabywcy (name REQUIRED w RestOrderWriteDTO) --------------
        $customerRaw = $raw['customer'] ?? null;
        if (!is_array($customerRaw)) {
            return $err('Pole "customer" musi być obiektem z polem "name" (wymagane w Apilo).');
        }
        $customer = self::parseAddr($customerRaw);
        if (null === $customer) {
            return $err('customer: rozpoznawane klucze to ' . implode(', ', self::ADDR_KEYS) . '.');
        }
        if ('' === (string) ($customer['name'] ?? '')) {
            return $err('customer.name jest wymagane (Apilo odmawia zamówienia bez odbiorcy).');
        }

        // --- adres dostawy (opcjonalny; domyślnie = nabywca) ----------------
        $delivery = null;
        if (isset($raw['delivery'])) {
            if (!is_array($raw['delivery'])) {
                return $err('Pole "delivery" musi być obiektem adresu.');
            }
            $delivery = self::parseAddr($raw['delivery']);
            if (null === $delivery) {
                return $err('delivery: rozpoznawane klucze to ' . implode(', ', self::ADDR_KEYS) . '.');
            }
        }

        // --- adres na fakturę (aliasy invoice / invoiceAddress / addressInvoice)
        $invoice = null;
        $invoiceRaw = $raw['invoice'] ?? $raw['invoiceAddress'] ?? $raw['addressInvoice'] ?? null;
        if (null !== $invoiceRaw) {
            if (!is_array($invoiceRaw)) {
                return $err('Pole "invoice" (aliasy: invoiceAddress / addressInvoice) musi być obiektem adresu.');
            }
            $invoice = self::parseAddr($invoiceRaw);
            if (null === $invoice) {
                return $err('invoice: rozpoznawane klucze to ' . implode(', ', self::ADDR_KEYS) . '.');
            }
            // Osoba albo firma (przypadek B2B) — wymagamy tylko jakiegoś
            // właściciela adresu, inaczej pole leciałoby do Apilo puste.
            $invName = (string) ($invoice['name'] ?? '');
            $invFirm = (string) ($invoice['companyName'] ?? '');
            if ('' === $invName && '' === $invFirm) {
                return $err('invoice: podaj "name" albo "companyName" (inaczej adres na fakturę nie ma właściciela).');
            }
        }

        // --- płatność -------------------------------------------------------
        $payment = null;
        $paymentType = null;
        if (isset($raw['payment'])) {
            $p = (string) $raw['payment'];
            if (!in_array($p, ['cash', 'card'], true)) {
                return $err('payment musi być "cash" albo "card" (albo podaj paymentType jako liczbę).');
            }
            $payment = $p;
        }
        if (isset($raw['paymentType'])) {
            $pt = $raw['paymentType'];
            if ((!is_int($pt) && !(is_string($pt) && ctype_digit($pt))) || (int) $pt < 1) {
                return $err('paymentType musi być dodatnią liczbą (id formy płatności w Apilo).');
            }
            $paymentType = (int) $pt;
        }

        $paymentStatus = 0;
        if (isset($raw['paymentStatus'])) {
            $ps = $raw['paymentStatus'];
            if ((!is_int($ps) && !(is_string($ps) && ctype_digit($ps))) || !in_array((int) $ps, [0, 1, 2, 3], true)) {
                return $err('paymentStatus musi być jedną z wartości 0|1|2|3 (0 = brak płatności).');
            }
            $paymentStatus = (int) $ps;
        }

        // --- proste pola -----------------------------------------------------
        $isInvoice = !empty($raw['isInvoice']);
        if (isset($raw['isInvoice']) && !is_bool($raw['isInvoice'])) {
            return $err('isInvoice musi być prawdziwym/fałszywym (true/false).');
        }

        $currency = 'PLN';
        if (isset($raw['currency'])) {
            $currency = strtoupper(trim((string) $raw['currency']));
            if (1 !== preg_match('/^[A-Z]{3}$/', $currency)) {
                return $err('currency musi być kodem ISO 4217 (np. "PLN").');
            }
        }

        $note = '';
        if (isset($raw['note'])) {
            $note = self::cleanTextarea($raw['note']);
            if (strlen($note) > 1000) {
                return $err('note jest za długie (max 1000 znaków).');
            }
        }

        $idExternal = '';
        if (isset($raw['idExternal'])) {
            $idExternal = (string) preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) $raw['idExternal']);
            if ('' === $idExternal || strlen($idExternal) > 64) {
                return $err('idExternal: 1–64 znaków [a-zA-Z0-9_-.] (zewnętrzny identyfikator zamówienia).');
            }
        }

        $orderedAt = '';
        if (isset($raw['orderedAt'])) {
            $ts = strtotime((string) $raw['orderedAt']);
            if (false === $ts) {
                return $err('orderedAt musi być datą (ISO 8601, np. 2026-12-11T12:00:00Z).');
            }
            $orderedAt = gmdate('c', $ts);
        }

        return [
            'success' => true,
            'draft'   => [
                'items'         => $items,
                'customer'      => $customer,
                'delivery'      => $delivery,
                'invoice'       => $invoice,
                'payment'       => $payment,
                'paymentType'   => $paymentType,
                'paymentStatus' => $paymentStatus,
                'isInvoice'     => $isInvoice,
                'currency'      => $currency,
                'note'          => $note,
                'idExternal'    => $idExternal,
                'orderedAt'     => $orderedAt,
            ],
        ];
    }

    /**
     * Normalizacja stawki VAT do enumu Apilo: "23" → "23.00".
     *
     * @return string|null null = stawka spoza enumu.
     */
    public static function normalizeTax(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ('' === $raw) {
            return '';
        }
        // "23" | "23.0" | "23,00" → "23.00"
        if (is_numeric(str_replace(',', '.', $raw))) {
            $raw = number_format((float) str_replace(',', '.', $raw), 2, '.', '');
        }
        return in_array($raw, self::TAXES, true) ? $raw : null;
    }

    /** Adres z body: tylko rozpoznawane klucze, wartości tekstowe. */
    private static function parseAddr(array $raw): ?array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (!in_array($k, self::ADDR_KEYS, true)) {
                return null; // obcy klucz → błąd u wywołującego
            }
            $v = self::cleanText($v);
            if (strlen($v) > 255) {
                return null;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** Odpowiednik `sanitize_text_field` (bez WP): tagi + kontrolne → spacja. */
    private static function cleanText(mixed $raw): string
    {
        $s = strip_tags((string) $raw);
        $s = (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s);
        $s = (string) preg_replace('/\s+/u', ' ', $s);
        return trim($s);
    }

    /** Odpowiednik `sanitize_textarea_field` (bez WP): tagi i kontrolne wypadają, \n zostaje. */
    private static function cleanTextarea(mixed $raw): string
    {
        $s = strip_tags((string) $raw);
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        return trim($s);
    }

    /* ================================================================== *
     * Budowa payloadu `POST /rest/api/orders/` (czysta, bez sieci)
     * ================================================================== */

    /**
     * Draft → payload RestOrderWriteDTO.
     *
     * @return array|null null = brak ustawień integracji (nic nie zbudujemy).
     */
    public function buildPayload(array $draft): ?array
    {
        $settings = $this->createSettings();
        if (null === $settings) {
            return null;
        }

        // Pozycje + sumy (netto liczony ze stawki, brutto = cena z żądania).
        $orderItems = [];
        $totalNet = 0.0;
        $totalGross = 0.0;

        foreach (($draft['items'] ?? []) as $it) {
            $gross = (float) $it['price'];
            $rate = ('' !== $it['tax'] && '-1.00' !== $it['tax']) ? ((float) $it['tax'] / 100) : 0.0;
            $net = $rate > 0 ? round($gross / (1 + $rate), 2) : round($gross, 2);
            $qty = (int) $it['qty'];
            $sku = '' !== $it['sku'] ? $it['sku'] : $it['name'];

            $totalNet += $net * $qty;
            $totalGross += $gross * $qty;

            $line = [
                'sku'                     => $sku,
                'originalName'            => $it['name'],
                'originalCode'            => $sku,
                'originalPriceWithoutTax' => (string) round($net, 2),
                'originalPriceWithTax'    => (string) round($gross, 2),
                'quantity'                => $qty,
                'tax'                     => $it['tax'],
                'type'                    => 1,   // produkt (enum: 1|2|3)
                'status'                  => 1,
                'unit'                    => 'szt.',
            ];
            if ('' !== $it['ean']) {
                $line['ean'] = $it['ean'];
            }
            $orderItems[] = $line;
        }

        // Płatność: 'cash'|'card' albo jawne paymentType.
        $paymentType = $draft['paymentType'] ?? null;
        if (null === $paymentType) {
            $paymentType = ('card' === ($draft['payment'] ?? null))
                ? $settings['payment_card']
                : $settings['payment_cash'];
        }

        // Zapłata: 0 = brak płatności (czat/proforma), 2 = opłacone
        // (paid = brutto — wzorzec payloadu).
        $paid = 0.0;
        if (2 === (int) ($draft['paymentStatus'] ?? 0)) {
            $paid = round($totalGross, 2);
        }

        $customer = self::withCountry($draft['customer'] ?? []);
        $delivery = null !== ($draft['delivery'] ?? null)
            ? self::withCountry($draft['delivery'])
            : $customer; // brak osobnego adresu dostawy → wysyłka do nabywcy

        $payload = [
            'platformId'                    => $settings['platform_id'],
            'isInvoice'                     => (bool) ($draft['isInvoice'] ?? false),
            'paymentStatus'                 => (int) ($draft['paymentStatus'] ?? 0),
            'paymentType'                   => (int) $paymentType,
            'originalCurrency'              => $draft['currency'] ?? 'PLN',
            'originalAmountTotalWithoutTax' => (string) round($totalNet, 2),
            'originalAmountTotalWithTax'    => (string) round($totalGross, 2),
            'originalAmountTotalPaid'       => (string) $paid,
            'orderItems'                    => $orderItems,
            'addressCustomer'               => $customer,
            'addressDelivery'               => $delivery,
            'carrierAccount'                => $settings['carrier_account'],
            'orderedAt'                     => '' !== ($draft['orderedAt'] ?? '') ? $draft['orderedAt'] : gmdate('c'),
            'status'                        => $settings['status'],
        ];

        if ('' !== ($draft['idExternal'] ?? '')) {
            $payload['idExternal'] = $draft['idExternal'];
        }
        // Adres na fakturę tylko wtedy, gdy klient podał osobny — bez pola
        // Apilo samo powiela `addressCustomer`.
        if (is_array($draft['invoice'] ?? null) && [] !== $draft['invoice']) {
            $payload['addressInvoice'] = self::withCountry($draft['invoice']);
        }
        if ('' !== ($draft['note'] ?? '')) {
            $payload['orderNotes'] = [
                ['type' => 2, 'comment' => $draft['note']],
            ];
        }
        return $payload;
    }

    /** Adres z domyślnym krajem PL (Apilo oczekuje kodu ISO). */
    private static function withCountry(array $addr): array
    {
        if ('' === (string) ($addr['country'] ?? '')) {
            $addr['country'] = 'PL';
        }
        return $addr;
    }

    /**
     * Ustawienia integracji pod `orders.create.*`.
     *
     * @return array{platform_id:int, carrier_account:int, status:int, currency:string, payment_cash:int, payment_card:int}|null
     */
    private function createSettings(): ?array
    {
        $p = self::SETTINGS_PREFIX;
        if ((int) $this->settings->get($p . 'platform_id', 0) < 1) {
            return null;
        }
        return [
            'platform_id'    => (int) $this->settings->get($p . 'platform_id', 0),
            'carrier_account' => (int) $this->settings->get($p . 'carrier_account', 0),
            'status'         => (int) $this->settings->get($p . 'status', 0),
            'currency'       => strtoupper((string) $this->settings->get($p . 'currency', 'PLN')),
            'payment_cash'   => (int) $this->settings->get($p . 'payment_cash', 0),
            'payment_card'   => (int) $this->settings->get($p . 'payment_card', 0),
        ];
    }

    /* ================================================================== *
     * Wykonanie: dry_run (bez sieci) / real (POST + weryfikacja GET)
     * ================================================================== */

    /**
     * @param array $draft  Wynik `parseOrder` (draft).
     * @param bool  $dryRun true = tylko wouldSubmit, zero sieci.
     */
    public function run(array $draft, bool $dryRun = false): array
    {
        $payload = $this->buildPayload($draft);
        if (null === $payload) {
            return [
                'success' => false,
                'code'    => 'settings_missing',
                'message' => 'Brak ustawień integracji (orders.create.platform_id) — nie zbuduję zamówienia.',
            ];
        }

        // --- dry_run: podgląd payloadu, ZERO kontaktu z Apilo ---------------
        if ($dryRun) {
            $this->logger->info('create: dry_run', ['items' => count($payload['orderItems'])]);
            return [
                'success'     => true,
                'dryRun'      => true,
                'message'     => 'dry_run_ok',
                'wouldSubmit' => $payload,
            ];
        }

        // --- real: POST utworzenia ------------------------------------------
        $post = $this->rest->request('POST', '/rest/api/orders/', $payload);
        if (empty($post['success'])) {
            $out = self::mapPostFailure($post, $this->logger);
            $this->logger->error('create: POST nieudany', [
                'step' => 'post', 'code' => (int) $post['code'], 'msg' => $out['message'],
            ]);
            return $out;
        }

        $orderId = self::extractOrderId($post['data']);
        if ('' === $orderId) {
            $this->logger->error('create: brak id w odpowiedzi', ['step' => 'post', 'code' => (int) $post['code']]);
            return [
                'success' => false,
                'code'    => 'create_no_id',
                'message' => 'Apilo przyjęło zamówienie, ale nie zwróciło jego id — sprawdź panel przed ponowieniem.',
            ];
        }

        // --- weryfikacja: niezależny GET stanu po zmianie ---------------------
        $get = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        $valid = !empty($get['success']);

        $this->logger->info('create: zamówienie utworzone', [
            'order' => $orderId, 'verified' => $valid ? 'rest' : '',
        ]);

        return [
            'success'     => true,
            'orderId'     => $orderId,
            'verifiedVia' => $valid ? 'rest' : null,
            'message'     => $valid ? 'created_verified' : 'created_unverified',
        ];
    }

    /* ================================================================== *
     * Mapowanie błędów upstreama → kontrakt naszego API
     * ================================================================== */

    /** Nieudany POST → wynik operacji (kody kontraktu API). */
    private static function mapPostFailure(array $post, LoggerInterface $logger): array
    {
        $msg = (string) $post['message'];
        if (in_array($msg, ['apilo_rest_unavailable', 'apilo_rest_not_connected'], true)) {
            return ['success' => false, 'code' => $msg, 'retryable' => true, 'message' => $msg];
        }

        $code = (int) $post['code'];
        // S2: surowy data_text upstream (do 300 znaków) TYLKO do logu —
        // klient dostaje nasz kod + komunikat, bez odpowiedzi serwisu
        // trzeciej strony.
        if ('' !== (string) ($post['data_text'] ?? '')) {
            $logger->error('create: odpowiedź upstreama', [
                'http' => $code, 'data_text' => mb_substr((string) $post['data_text'], 0, 300),
            ]);
        }

        if (in_array($code, [401, 403], true)) {
            return [
                'success' => false,
                'code'    => 'order_create_unauthorized',
                'message' => "Apilo odmówiło autoryzacji (HTTP {$code}).",
            ];
        }
        if (422 === $code) {
            return [
                'success' => false,
                'code'    => 'order_create_rejected',
                'message' => 'Apilo odrzuciło payload (HTTP 422).',
            ];
        }
        if ($code >= 500 || 0 === $code) {
            return [
                'success'   => false,
                'code'      => 'order_create_failed',
                'retryable' => true,
                'message'   => 0 === $code
                    ? 'Brak połączenia z Apilo: ' . $msg
                    : "Błąd Apilo (HTTP {$code}).",
            ];
        }
        return [
            'success' => false,
            'code'    => 'order_create_failed',
            'message' => "Apilo zwróciło HTTP {$code}.",
        ];
    }

    /** Id nowego zamówienia z odpowiedzi POST (różne warianty odpowiedzi). */
    public static function extractOrderId(array $data): string
    {
        foreach (['id', 'orderId', 'number'] as $key) {
            if (isset($data[$key]) && '' !== (string) $data[$key] && !is_array($data[$key])) {
                return (string) $data[$key];
            }
        }
        if (is_array($data['order'] ?? null) && isset($data['order']['id'])) {
            return (string) $data['order']['id'];
        }
        return '';
    }
}
