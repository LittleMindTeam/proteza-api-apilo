<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `order.document` — wystawienie dokumentu w Apilo (pełny
 * pipeline portowany 1:1 z `OrderDocumentAgent::issue_document`).
 *
 * Kolejność kroków (wzorzec oryginalny, discovery
 * `pos-apilo-documents-discovery.md`):
 *
 *   1. `print: null` (auto) → druk tylko dla paragonu (`E_RECEIPT`),
 *      `true` wymusza, `false` wyłącza;
 *   2. predykcja serii PA/FA (nieblokująca — tylko ostrzeżenie
 *      o rozjeździe ciągłości);
 *   3. brama płatności: paragon/faktura/korekta wymagają
 *      `paymentStatus = 2` — K1 FAIL-CLOSED: niezrozumiany typ (klucz `''`)
 *      TAKŻE przechodzi przez bramę (awaria słownika nie omija kontroli
 *      finansowej);
 *   4. lock per zamówienie (K2): dwa jobi z tego samego żądania bez
 *      Idempotency-Key zrobiłyby pre-check równolegle i wysłały DWA
 *      POST-y; drugi w kolejce czeka do 5 s — potem `document_in_progress`
 *      (retryable);
 *   5. pre-check listy dokumentów — istniejący z numerem = brak dubla
 *      (`document_already_exists`), istniejący bez numeru = tylko druk;
 *   6. POST `type` (+ `idExternal`), 409 = idempotencja upstreama
 *      (re-check listy); timeout/502/504 = niejednoznaczność (W1) →
 *      GET rozstrzyga, czy retry bezpieczny;
 *   7. weryfikacja listą (bez potwierdzenia `issued_unverified`,
 *      NIE retry — ponowienie wystawiłoby DRUGI dokument);
 *   8. druk fiskalny: `idExternal` wiersza = finance id →
 *      `POST /rest/api/finance/documents/{fid}/documents/`
 *      (`{idExternal:int, number:null, status:1, type:1}`) ze znacznikiem
 *      K2 (`guard.print.*`, 1 h) — druk NIE jest idempotentny;
 *   9. ciągłość numeracji: przewidywany vs faktyczny numer → warning.
 *
 * Lock i znacznik druku leżą w SettingsInterface (LockableSettingsInterface
 * = MySQL GET_LOCK; ArraySettings w testach = pass-through).
 */
final class OrderDocumentOp
{
    public const OP = 'order.document';

    /** `key` paragonu (druk fiskalny + brama płatności). */
    public const TYPE_RECEIPT = 'E_RECEIPT';

    /** `key` faktury sprzedaży (brama płatności). */
    public const TYPE_INVOICE = 'E_INVOICE';

    /** `key` faktury korygującej (brama płatności). */
    public const TYPE_INVOICE_CORRECTION = 'E_INVOICE_CORRECTION';

    /** TTL znacznika „druk wysłany" (K2) — godzina jak transient we wtyczce. */
    public const PRINT_GUARD_TTL = 3600;

    private readonly SeriesOp $series;
    private readonly DocumentReads $reads;

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly LockableSettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly ?MapCache $docTypes = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->series = new SeriesOp($rest, $settings, $clock, $logger);
        $this->reads = new DocumentReads($rest, $this->series, $docTypes, $logger);
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloRest $rest,
        LockableSettingsInterface $settings,
        ClockInterface $clock,
        ?MapCache $docTypes = null,
        LoggerInterface $logger = new NullLogger(),
    ): void {
        $runner->register(self::OP, (new self($rest, $settings, $clock, $docTypes, $logger))->handle(...));
    }

    /**
     * Handler joba.
     *
     * @param array $job Wiersz zadania: order_id + payload
     *                   {docType, docKey?, idExternal?, print?, dry_run}.
     */
    public function handle(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        $print = null;
        if (array_key_exists('print', $p) && is_bool($p['print'])) {
            $print = $p['print'];
        }

        return $this->issue(
            (string) ($job['order_id'] ?? ''),
            (int) ($p['docType'] ?? 0),
            (string) ($p['idExternal'] ?? ''),
            !empty($p['dry_run']),
            $print,
            (string) ($p['docKey'] ?? '')
        );
    }

    /* ================================================================== *
     * Walidacja (bez sieci — trasa woła PRZED słownikiem)
     * ================================================================== */

    /**
     * Ref dokumentu w Apilo (≤36 znaków — enum upstreama).
     *
     * @param mixed $raw Wartość z body.
     * @return string|null null = za długi po sanityzacji; '' = brak pola.
     */
    public static function parseIdExternal(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $s = (string) preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) $raw);
        if ('' === $s) {
            return '';
        }
        return strlen($s) > 36 ? null : $s;
    }

    /* ================================================================== *
     * Pipeline wystawiania
     * ================================================================== */

    /**
     * Wystawienie dokumentu w Apilo — pełny pipeline (A2: z drukiem
     * fiskalnym). Za flagą `features.document` (trasa odmawia 403 przed
     * walidacją), więc tu nie ma drugiego guardu.
     *
     * @param string  $orderId    apiloOrderId.
     * @param int     $docType    id typu z mapy (resolve na trasie).
     * @param string  $idExternal ref dokumentu ('' = brak — wtedy upstream
     *                            sam numeruje).
     * @param bool    $dryRun     true = bez zapisu (`wouldSubmit`).
     * @param bool|null $print    null = auto (druk dla paragonu),
     *                            true = wymuś, false = bez druku.
     * @param string  $docKey     key typu rozpoznany na trasie (K1:
     *                            eliminuje rozjazd cache'u mapy 12 h);
     *                            '' = lookup po id.
     */
    public function issue(
        string $orderId,
        int $docType,
        string $idExternal = '',
        bool $dryRun = false,
        ?bool $print = null,
        string $docKey = '',
    ): array {
        $out = [
            'success'     => false,
            'issued'      => false,
            'verifiedVia' => null,
            'message'     => '',
        ];

        // K1: klucz z payloadu trasy (rozpoznał typ tym samym katalogiem),
        // fallback = lookup w cache. Gdy klucza NIE MA — brama płatności
        // startuje mimo wszystko (fail-closed).
        $key = ('' !== $docKey) ? strtoupper(trim($docKey)) : $this->typeKey($docType);
        if ('' === $key) {
            $this->logger->warning('order.document: brak keya typu', [
                'order' => $orderId, 'type' => $docType,
            ]);
        }
        $wantPrint = (null === $print) ? (self::TYPE_RECEIPT === $key) : $print;

        $body = ['type' => $docType];
        if ('' !== $idExternal) {
            $body['idExternal'] = $idExternal;
        }
        $path = '/rest/api/orders/' . rawurlencode($orderId) . '/documents/';

        if ($dryRun) {
            $out['success']     = true;
            $out['dryRun']      = true;
            $out['message']     = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'method' => 'POST',
                'path'   => $path,
                'body'   => $body,
                'print'  => $wantPrint,
            ];
            $this->logger->info('order.document: dry-run', [
                'order' => $orderId, 'type' => $docType, 'print' => $wantPrint,
            ]);
            return $out;
        }

        // 1. Predykcja serii — nieblokująca (tylko warning o ciągłości).
        $predicted = '';
        if (self::TYPE_RECEIPT === $key || self::TYPE_INVOICE === $key) {
            $p = $this->series->predict(self::TYPE_RECEIPT === $key ? 'PA' : 'FA');
            if (!empty($p['ok'])) {
                $predicted = (string) $p['predictedNumber'];
            }
            if ('' !== $predicted) {
                $out['predictedNumber'] = $predicted;
            }
        }

        // 2. Brama płatności (paragon/faktura/korekta). K1 fail-closed:
        //    '' (niezrozumiany typ) TAKŻE przechodzi przez bramę.
        if ('' === $key || self::paidGated($key)) {
            $gate = $this->paymentGate($orderId);
            if (null !== $gate) {
                return array_merge($out, $gate);
            }
        }

        // 3–8 pod lockiem per zamówienie (K2). `$fn` zwraca wyniki jako
        //    tablice i NIE rzuca RuntimeException — wyjątek z `locked()`
        //    oznacza zatem wyłącznie: GET_LOCK niezdobyty (inny proces).
        try {
            return $this->settings->locked(
                'lock.document.' . md5($orderId),
                fn (): array => $this->issueLocked(
                    $orderId, $docType, $idExternal, $path, $body, $wantPrint, $predicted, $out
                ),
                5
            );
        } catch (\RuntimeException) {
            return array_merge($out, [
                'code'      => 'document_in_progress',
                'message'   => 'Inne zadanie wystawia dokument dla tego zamówienia — ponów za chwilę.',
                'retryable' => true,
            ]);
        }
    }

    /**
     * Część mutująca `issue()` (kroki 5–8) — wywoływana POD lockiem (K2).
     */
    private function issueLocked(
        string $orderId,
        int $docType,
        string $idExternal,
        string $path,
        array $body,
        bool $wantPrint,
        string $predicted,
        array $out,
    ): array {
        // 5. Pre-check: dokument tego typu już istnieje?
        $existing = $this->findExistingDocument($orderId, $docType);
        if (!empty($existing['ok'])) {
            if (null !== $existing['document']) {
                return $this->handleExistingDocument($orderId, $docType, $existing['document'], $wantPrint, $predicted, $out);
            }
        } else {
            // Lista nie odpowiadała — NIE ryzykujemy POST (mógłby
            // wystawić drugi dokument).
            return array_merge($out, $existing['fail']);
        }

        // 6. POST — utworzenie dokumentu.
        $res = $this->rest->request('POST', $path, $body);
        if (empty($res['success'])) {
            // 409 = idempotencja upstreama (wyścig z pre-checkiem).
            if (409 === (int) $res['code']) {
                $again = $this->findExistingDocument($orderId, $docType);
                if (!empty($again['ok']) && null !== $again['document']) {
                    return $this->handleExistingDocument($orderId, $docType, $again['document'], $wantPrint, $predicted, $out);
                }
            }
            // K3: nieudany POST rozstrzyga `resolveAmbiguous` — przy
            // „dokument powstał mimo timeout/5xx" to ON domyka druk
            // ($wantPrint), więc tu nic dokładamy.
            return $this->writeFailure($out, $res, $orderId, $docType, $idExternal, $wantPrint, $predicted);
        }

        $created       = is_array($res['data'] ?? null) ? $res['data'] : [];
        $out['success'] = true;
        $out['issued']  = true;
        $out['message'] = 'issued';

        // 7. Weryfikacja najlepsza: lista dokumentów zawiera typ (i ref),
        //    o który prosiliśmy — bez potwierdzenia `issued_unverified`,
        //    NIE retry.
        $seen = $this->fetchDocument($orderId, $docType, $idExternal);
        if (true === $seen['visible']) {
            $out['verifiedVia'] = 'rest';
        } else {
            $out['message'] = 'issued_unverified';
        }

        $this->logger->info('order.document: POST ok', [
            'order' => $orderId, 'http' => (int) $res['code'], 'type' => $docType,
            'verified' => (string) ($out['verifiedVia'] ?? ''),
        ]);

        // 8. Druk fiskalny (gdy zaplanowany).
        if ($wantPrint) {
            // S1: wiersz z weryfikacji zamiast drugiego GET listy
            // (`resolveFinanceId` i tak re-fetchuje, gdy ref nienumerowy).
            $financeId = $this->resolveFinanceId(
                $orderId,
                $docType,
                is_array($seen['document'] ?? null) ? $seen['document'] : $created
            );
            if ('' === $financeId) {
                $out['success']   = false;
                $out['code']      = 'document_finance_id_unresolved';
                $out['message']   = self::unresolvedFinanceMessage($orderId);
                $out['retryable'] = false;
                $this->logger->error('order.document: brak finance id', [
                    'order' => $orderId, 'type' => $docType,
                ]);
                return $out;
            }
            return array_merge($out, $this->runPrint($orderId, $financeId, $predicted));
        }

        return self::withContinuity($out, $predicted, (string) ($created['number'] ?? ''));
    }

    /* ================================================================== *
     * Brama płatności (fail-closed)
     * ================================================================== */

    /** Typy wymagające opłacenia zamówienia (`paymentStatus = 2`). */
    public static function paidGated(string $key): bool
    {
        return in_array($key, [self::TYPE_RECEIPT, self::TYPE_INVOICE, self::TYPE_INVOICE_CORRECTION], true);
    }

    /**
     * Brama płatności: paragon/faktura tylko dla opłaconego zamówienia.
     *
     * @return array|null null = wpuszczono; tablica = wynik do zwrócenia.
     */
    private function paymentGate(string $orderId): ?array
    {
        $res = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            $code = (int) $res['code'];
            $msg = (string) $res['message'];
            // W3: 404 = brak zamówienia (nie „brak autoryzacji"), 401/403 =
            // dopiero autoryzacja, 0/5xx = transport lub błąd upstreama.
            $gateCode = (404 === $code)
                ? 'order_not_found'
                : ((0 === $code || in_array($code, [500, 502, 503, 504], true))
                    ? ((false !== strpos($msg, 'apilo_rest_unavailable')
                        || false !== strpos($msg, 'apilo_rest_not_connected')
                        || false !== strpos($msg, 'Brak połączenia'))
                        ? 'apilo_rest_unavailable'
                        : 'order_fetch_failed')
                    : (in_array($code, [401, 403], true) ? 'order_fetch_unauthorized' : 'order_fetch_failed'));

            return [
                'success'     => false,
                'issued'      => false,
                'verifiedVia' => null,
                'code'        => $gateCode,
                'message'     => 'Nie udało się odczytać zamówienia z Apilo przed wystawieniem: '
                    . ('' !== $msg ? $msg : 'HTTP ' . $code),
                'retryable'   => in_array($gateCode, ['apilo_rest_unavailable', 'order_fetch_failed'], true),
            ];
        }

        $payment = (int) ($res['data']['paymentStatus'] ?? -1);
        if (2 !== $payment) {
            return [
                'success'     => false,
                'issued'      => false,
                'verifiedVia' => null,
                'code'        => 'document_payment_required',
                'message'     => sprintf(
                    'Zamówienie nie jest opłacone (paymentStatus=%d) — wymagane paymentStatus=2 przed wystawieniem dokumentu.',
                    $payment
                ),
            ];
        }
        return null;
    }

    /* ================================================================== *
     * Pre-check / weryfikacja listy dokumentów
     * ================================================================== */

    /**
     * Pre-check: pierwszy dokument wybranego typu na zamówieniu (bez
     * względu na ref).
     *
     * @return array{ok:bool, document:?array, fail?:array}
     */
    private function findExistingDocument(string $orderId, int $docType): array
    {
        $list = $this->reads->listDocuments($orderId);
        if (empty($list['success'])) {
            $code = (string) $list['code'];
            return [
                'ok'       => false,
                'document' => null,
                'fail'     => [
                    'success'     => false,
                    'issued'      => false,
                    'verifiedVia' => null,
                    'code'        => $code,
                    'message'     => 'Nie udało się pobrać listy dokumentów zamówienia: ' . (string) $list['message'],
                    // Transport/awaria = nie wiemy, czy dokument już nie
                    // istnieje — ponówka bezpieczna tylko wtedy, gdy GET
                    // nie doszedł (nic nie wystawiliśmy).
                    'retryable'   => in_array($code, ['apilo_rest_unavailable', 'order_fetch_failed'], true),
                ],
            ];
        }
        foreach ($list['documents'] as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $dt = $doc['type'] ?? null;
            $dt = is_array($dt) ? (int) ($dt['id'] ?? 0) : (int) $dt;
            if ($dt === $docType) {
                return ['ok' => true, 'document' => $doc];
            }
        }
        return ['ok' => true, 'document' => null];
    }

    /**
     * Weryfikacja GET-em: czy dokument o tym typie (i refie) jest już
     * na liście zamówienia?
     *
     * Rozdziela „GET nie odpowiedział" (`ok: false`) od „odpowiedział, ale
     * dokumentu nie ma" (`ok: true, visible: false`) — ta różnica decyduje
     * w resolveAmbiguous, czy wolno ponowić POST (W1). Bez id_external
     * szukamy samego typu.
     *
     * @return array{ok:bool, visible:bool, document:?array}
     */
    private function fetchDocument(string $orderId, int $docType, string $idExternal): array
    {
        $list = $this->reads->listDocuments($orderId);
        $found = null;
        if (true === $list['success']) {
            foreach ($list['documents'] as $doc) {
                if (!is_array($doc)) {
                    continue;
                }
                $dt = $doc['type'] ?? null;
                $dt = is_array($dt) ? (int) ($dt['id'] ?? 0) : (int) $dt;
                $sameRef = ('' === $idExternal)
                    || (isset($doc['idExternal']) && (string) $doc['idExternal'] === $idExternal);
                if ($dt === $docType && $sameRef) {
                    $found = $doc;
                    break;
                }
            }
        }
        return [
            // S1: zwracamy dopasowany wiersz — `resolveFinanceId` nie
            // musi pobierać tej samej listy drugi raz tuż przed drukiem.
            'ok'       => (bool) $list['success'],
            'visible'  => (null !== $found),
            'document' => $found,
        ];
    }

    /**
     * Istniejący dokument: z numerem = nie ruszamy (bez re-printu),
     * bez numeru = tylko druk, gdy zaplanowany.
     */
    private function handleExistingDocument(
        string $orderId,
        int $docType,
        array $doc,
        bool $wantPrint,
        string $predicted,
        array $out,
    ): array {
        $number = trim((string) ($doc['number'] ?? ''));

        if ('' !== $number) {
            // Już wystawiony i numerowany — idempotentny skip (bez
            // ponownego druku).
            $out['success']        = true;
            $out['documentExists'] = true;
            $out['verifiedVia']    = 'rest';
            $out['message']        = 'document_already_exists';
            $this->logger->info('order.document: idempotent skip', [
                'order' => $orderId, 'type' => $docType, 'number' => $number,
            ]);
            return self::withContinuity($out, $predicted, $number);
        }

        if (!$wantPrint) {
            $out['success']        = true;
            $out['documentExists'] = true;
            $out['verifiedVia']    = 'rest';
            $out['message']        = 'document_already_exists';
            return $out;
        }

        // Dokument jest, ale nieudrukowany → tylko druk.
        $financeId = $this->resolveFinanceId($orderId, $docType, $doc);
        if ('' === $financeId) {
            $out['code']      = 'document_finance_id_unresolved';
            $out['message']   = self::unresolvedFinanceMessage($orderId);
            $out['retryable'] = false;
            return $out;
        }
        $out['documentExists'] = true;
        return array_merge($out, $this->runPrint($orderId, $financeId, $predicted));
    }

    /**
     * Key typu z (cache'owanego) katalogu — '' gdy katalog niedostępny
     * albo id nie występuje. Przy '' brama płatności startuje mimo
     * wszystko (K1 fail-closed); auto-druk nie startuje.
     */
    private function typeKey(int $docType): string
    {
        if (!$this->docTypes instanceof MapCache) {
            return '';
        }
        $cat = $this->docTypes->get(false);
        if (empty($cat['ok'])) {
            return '';
        }
        foreach ($cat['items'] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) === $docType) {
                return (string) ($row['key'] ?? '');
            }
        }
        return '';
    }

    /* ================================================================== *
     * Druk fiskalny (K2: znacznik wysyłki)
     * ================================================================== */

    /**
     * Komunikat dla `document_finance_id_unresolved` (W2): Apilo zachował
     * nienumerowy ref w `idExternal` albo nie ma go wcale — ponowienie POST
     * NIE pomoże (ten sam ref wróci), więc nie obiecujemy „ponów i druknie".
     */
    private static function unresolvedFinanceMessage(string $orderId): string
    {
        return 'Dokument wystawiony, ale brak numerycznego idExternal (finance id) — druk niemożliwy do odwołania. '
            . 'Apilo mógł zachować nasz ref w idExternal; sprawdź GET /orders/' . $orderId
            . '/documents i wywołaj druk ręcznie albo użyj cyfrowego idExternal.';
    }

    /**
     * Finance id dokumentu: `idExternal` wiersza = id w warstwie finance
     * (discovery: `idExternal: "145701"` ↔ finance `id: 145701`).
     * Łańcuch: wiersz → re-GET listy → GET detalu.
     */
    private function resolveFinanceId(string $orderId, int $docType, array $orderDoc): string
    {
        $candidate = trim((string) ($orderDoc['idExternal'] ?? ''));
        if ('' !== $candidate && ctype_digit($candidate)) {
            return $candidate;
        }

        $refetch = $this->findExistingDocument($orderId, $docType);
        $doc = is_array($refetch['document'] ?? null) ? $refetch['document'] : $orderDoc;
        $candidate = trim((string) ($doc['idExternal'] ?? ''));
        if ('' !== $candidate && ctype_digit($candidate)) {
            return $candidate;
        }

        $docId = (int) ($doc['id'] ?? ($orderDoc['id'] ?? 0));
        if ($docId <= 0) {
            return '';
        }
        $detail = $this->rest->request(
            'GET',
            '/rest/api/orders/' . rawurlencode($orderId) . '/documents/' . $docId . '/'
        );
        if (!empty($detail['success']) && is_array($detail['data'] ?? null)) {
            $candidate = trim((string) ($detail['data']['idExternal'] ?? ''));
            if ('' !== $candidate && ctype_digit($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * Druk fiskalny: `POST /rest/api/finance/documents/{fid}/documents/`.
     *
     * Druk jest NIEIDEMPOTENTNY (ponowny POST = drugi wydruk), dlatego
     * timeout/5xx = `document_print_unverified` bez retry; jedyne
     * bezpieczne retry to odrzucenie nic nie wykonało (429) albo
     * niewysłane żądanie (`inline_budget_exceeded` / transport).
     *
     * K2 (znacznik wysyłki): `guard.print.*` ustawiany ZANIM wyślemy POST
     * i kasowany tylko w gałęziach „na pewno nie doszło". Zamyka trzy
     * dziury podwójnego wydruku: wyjątek po wysłaniu (retry), odzyskanie
     * `stale_running` i ręczny retry po `document_print_unverified`.
     */
    private function runPrint(string $orderId, string $financeId, string $predicted): array
    {
        $guardKey = 'guard.print.' . md5($orderId . '|' . $financeId);
        $sentAt = $this->settings->get($guardKey, null);
        if (null !== $sentAt && ($this->clock->now() - (int) $sentAt) < self::PRINT_GUARD_TTL) {
            $this->logger->warning('order.document: druk już wysłany', [
                'order' => $orderId, 'financeId' => $financeId,
            ]);
            return [
                'success'     => false,
                'issued'      => true,
                'verifiedVia' => null,
                'code'        => 'document_print_unverified',
                'message'     => 'Druk dla ' . $financeId . ' był już wysłany wcześniej — nie ponawiam, żeby nie '
                    . 'wydrukować drugi raz. Sprawdź drukarkę i: GET /orders/' . $orderId . '/documents.',
                'retryable'   => false,
            ];
        }
        $this->settings->set($guardKey, $this->clock->now());

        $path = '/rest/api/finance/documents/' . rawurlencode($financeId) . '/documents/';
        $body = [
            // Defensywnie: `resolveFinanceId` zwraca wyłącznie cyfry,
            // ale gdyby kiedyś wrócił inny format, nie wpadajmy na TypeError.
            'idExternal' => ctype_digit($financeId) ? (int) $financeId : abs(crc32($financeId)),
            'number'     => null,
            'status'     => 1,
            'type'       => 1, // PRINT_TYPE_PRINTED — wyzwole drukarki
        ];

        $res = $this->rest->request('POST', $path, $body);
        $code = (int) $res['code'];

        if (empty($res['success'])) {
            $msg = (string) $res['message'];
            // S3: kody, przy których żądanie NA PEWNO nie opuściło naszej
            // strony (ApiloRest zwraca je przed siecią) → wyczyść znacznik
            // i pozwól na retry. Dokładne wartości, nie strpos.
            $notSent = in_array($msg, [
                'inline_budget_exceeded',
                'apilo_rest_unavailable',
                'apilo_rest_not_connected',
                'transport_returned_non_array',
            ], true);
            $out = [
                'success'     => false,
                'issued'      => true,
                'verifiedVia' => null,
                'message'     => '',
            ];
            if ($notSent) {
                $this->settings->delete($guardKey);
                $out['code']      = ('inline_budget_exceeded' === $msg) ? 'inline_budget_exceeded' : 'document_print_failed';
                $out['message']   = 'Żądanie druku nie zostało wysłane (' . $msg . ') — ponów, dokument już istnieje.';
                $out['retryable'] = true;
            } elseif (429 === $code) {
                // Odrzucenie limitem zapytań = nic nie wykonano.
                $this->settings->delete($guardKey);
                $out['code']      = 'document_print_failed';
                $out['message']   = 'Apilo odrzuciło druk z powodu limitu zapytań (429) — nic nie wydrukowano, ponów.';
                $out['retryable'] = true;
            } elseif (0 === $code || in_array($code, [500, 502, 504], true)) {
                // Nie wiemy, czy druk ruszył — NIE ponawiamy (podwójny wydruk).
                $out['code']      = 'document_print_unverified';
                $out['message']   = 'Nie udało się potwierdzić druku (timeout/błąd upstreama) — zadanie zatrzymane bez '
                    . 'ponowienia, żeby nie wydrukować drugi raz. Sprawdź ręcznie drukarkę i: GET /orders/'
                    . $orderId . '/documents.';
                $out['retryable'] = false;
            } elseif (404 === $code) {
                // Nic nie wydrukowano, ale retry nic nie da (brak fid).
                $out['code']      = 'document_print_failed';
                $out['message']   = 'Apilo nie zna dokumentu finansowego ' . $financeId . ' (404) — druk niemożliwy.';
                $out['retryable'] = false;
            } else {
                $out['code']      = 'document_print_failed';
                $out['message']   = 'Apilo odrzuciło wydruk fiskalny (HTTP ' . $code . ').';
                $out['retryable'] = false;
            }
            $this->logger->error('order.document: druk nieudany', [
                'order' => $orderId, 'http' => $code, 'financeId' => $financeId, 'code' => $out['code'],
            ]);
            return $out;
        }

        $receipt = is_array($res['data'] ?? null) ? (string) ($res['data']['number'] ?? '') : '';
        $out = [
            'success'     => true,
            'issued'      => true,
            'printed'     => true,
            'verifiedVia' => 'rest',
            'message'     => 'issued_printed',
        ];
        if ('' !== $receipt) {
            $out['receiptNumber'] = $receipt;
        }
        $this->logger->info('order.document: druk ok', [
            'order' => $orderId, 'http' => $code, 'financeId' => $financeId, 'number' => $receipt,
        ]);

        return self::withContinuity($out, $predicted, $receipt);
    }

    /* ================================================================== *
     * Mapowanie błędów POST → kontrakt
     * ================================================================== */

    /**
     * Nieudany POST dokumentu → wynik operacji (kod = kontrakt API.md §6).
     */
    private function writeFailure(
        array $out,
        array $res,
        string $orderId,
        int $docType,
        string $idExternal,
        bool $wantPrint,
        string $predicted,
    ): array {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];

        if (0 === $code && false !== strpos($msg, 'inline_budget')) {
            // Budżet inline wyczerpany = transport odmówił WYSŁANIA —
            // nic nie powstało, retry bezpieczny.
            $out['code']      = 'inline_budget_exceeded';
            $out['message']   = self::failureMessage($res);
            $out['retryable'] = true;
        } elseif (0 === $code || 502 === $code || 504 === $code) {
            // W1: timeout / gateway — upstream MOGŁ wystawić dokument,
            // a ponowienie dałoby DRUGI. Sprawdzamy listę dokumentów.
            return $this->resolveAmbiguous($out, $res, $orderId, $docType, $idExternal, $wantPrint, $predicted);
        } elseif (404 === $code) {
            $out['code']    = 'order_not_found';
            $out['message'] = 'Apilo nie zna zamówienia ' . $orderId . '.';
        } elseif (in_array($code, [400, 422], true)) {
            $out['code']    = 'invalid_document_upstream';
            $out['message'] = 'Apilo odrzuciło wystawienie dokumentu (typ ' . $docType . '): HTTP ' . $code . '.';
        } elseif (in_array($code, [429, 500, 503], true)) {
            // Limit / błąd wewnętrzny upstreama — odpowiedź mówi wyraźnie,
            // że nic nie przyjęto, retry bezpieczny.
            $out['code']      = 'document_issue_failed';
            $out['message']   = self::failureMessage($res);
            $out['retryable'] = true;
        } else {
            $out['code']    = 'document_issue_failed';
            $out['message'] = self::failureMessage($res);
        }

        $this->logger->error('order.document: POST nieudany', [
            'order' => $orderId, 'http' => $code, 'type' => $docType, 'code' => $out['code'],
            'msg' => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
        ]);
        return $out;
    }

    /**
     * Niejednoznaczny wynik POST (timeout 0 / 502 / 504) → weryfikacja
     * GET-em PRZED decyzją o ponowieniu (decyzja W1).
     *
     *  1. Lista dokumentów zawiera nasz typ (i ref) → **sukces**
     *     (`verifiedVia: rest`) + domknięcie druku, gdy zaplanowany (K3);
     *  2. GET działa i dokumentu nie ma → `retryable: true`;
     *  3. GET też nie odpowiada → `document_unverified`, `retryable: false`
     *     (komunikat bez „Brak połączenia" / `apilo_rest_`, żeby JobRunner
     *     nie wymusił retry po wyczerpaniu Deadline).
     */
    private function resolveAmbiguous(
        array $out,
        array $res,
        string $orderId,
        int $docType,
        string $idExternal,
        bool $wantPrint = false,
        string $predicted = '',
    ): array {
        $seen = $this->fetchDocument($orderId, $docType, $idExternal);

        if (true === $seen['ok']) {
            if (true === $seen['visible']) {
                $out['success']     = true;
                $out['issued']      = true;
                $out['verifiedVia'] = 'rest';
                $out['message']     = 'issued';
                $this->logger->warning('order.document: dokument widoczny po timeout', [
                    'order' => $orderId, 'http' => (int) $res['code'], 'type' => $docType,
                ]);
                // K3: dokument powstał mimo timeout/5xx na POST — domykamy
                // druk jak na głównej ścieżce (`success:true` bez `printed`
                // zniósłby ponowienie, a paragon zostałby nieudrukowany).
                if ($wantPrint) {
                    $financeId = $this->resolveFinanceId(
                        $orderId,
                        $docType,
                        is_array($seen['document']) ? $seen['document'] : []
                    );
                    if ('' === $financeId) {
                        $out['success']   = false;
                        $out['code']      = 'document_finance_id_unresolved';
                        $out['message']   = self::unresolvedFinanceMessage($orderId);
                        $out['retryable'] = false;
                        return $out;
                    }
                    return array_merge($out, $this->runPrint($orderId, $financeId, $predicted));
                }
                return $out;
            }
            $out['code']      = (0 === (int) $res['code']) ? 'apilo_rest_unavailable' : 'document_issue_failed';
            $out['message']   = self::failureMessage($res);
            $out['retryable'] = true;
            return $out;
        }

        $out['code']      = 'document_unverified';
        $out['message']   = 'Nie udało się potwierdzić, czy dokument (typ ' . $docType . ') trafił do Apilo '
            . '(ponowny GET także nie odpowiada) — zadanie zatrzymane bez ponowienia, żeby nie wystawić drugiego. '
            . 'Sprawdź ręcznie: GET /orders/' . $orderId . '/documents.';
        $out['retryable'] = false;
        $this->logger->error('order.document: brak potwierdzenia po timeout', [
            'order' => $orderId, 'http' => (int) $res['code'], 'type' => $docType,
        ]);
        return $out;
    }

    /**
     * Ostrzeżenie o ciągłości numeracji: przewidywany vs faktyczny numer
     * (nigdy nie blokuje).
     */
    private static function withContinuity(array $out, string $predicted, string $actual): array
    {
        if ('' === $predicted || '' === $actual) {
            return $out;
        }
        $check = SeriesOp::validateContinuity($predicted, $actual);
        if (empty($check['ok']) && !empty($check['warning'])) {
            $warnings = isset($out['warnings']) && is_array($out['warnings']) ? $out['warnings'] : [];
            $warnings[] = (string) $check['warning'];
            $out['warnings'] = $warnings;
        }
        return $out;
    }

    private static function failureMessage(array $res): string
    {
        $msg = (string) $res['message'];
        if (0 === (int) $res['code']) {
            return 'Brak połączenia z Apilo: ' . ('' !== $msg ? $msg : 'nieznany błąd');
        }
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }
}
