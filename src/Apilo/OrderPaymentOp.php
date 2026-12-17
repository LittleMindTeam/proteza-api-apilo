<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `order.payment` — rejestracja wpłaty na zamówieniu.
 *
 * Port `OrderPaymentAgent` z wtyczki (470 linii):
 *  - `POST /rest/api/orders/{id}/payment/` body `{type, amount, paymentDate,
 *    idExternal?, comment?}`; 201/200 = wpłata przyjęta (`data.updates`
 *    → `apiloUpdates`),
 *  - weryfikacja: `GET /rest/api/orders/{id}/` → lista `orderPayments`
 *    (idExternal, albo bez niego kwota ±0,01 + type) — brak potwierdzenia
 *    = `registered_unverified`, NIE retry (ponowienie zdublowałoby wiersz),
 *  - de-duplikat: `paymentStatus` z odczytu do wyniku.
 *
 * Decyzja W1 (2026-12-13, portowana 1:1): timeout/502/504 po POST =
 * niejednoznaczność → GET decyduje, czy retry bezpieczny:
 *  1. GET widzi wpłatę → sukces `verifiedVia: rest`;
 *  2. GET działa, wpłaty brak → retryable;
 *  3. GET też nie odpowiada → `payment_unverified`, `retryable: false`
 *     (komunikat celowo bez „Brak połączenia" / `apilo_rest_`, żeby
 *     JobRunner nie wymusił ponowienia i nie zdublował wpisu).
 */
final class OrderPaymentOp
{
    public const OP = 'order.payment';

    /** Progi kwoty z enum `amount` w swaggerze upstreama. */
    public const AMOUNT_MIN = 0.01;
    public const AMOUNT_MAX = 9999999.99;

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(JobRunner $runner, ApiloRest $rest, LoggerInterface $logger = new NullLogger()): void
    {
        $runner->register(self::OP, (new self($rest, $logger))->handle(...));
    }

    /**
     * Handler joba.
     *
     * @param array $job Wiersz zadania: order_id + payload
     *                   {type, amount, paymentDate, idExternal?, comment?, dry_run}.
     */
    public function handle(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        return $this->registerPayment(
            (string) ($job['order_id'] ?? ''),
            (int) ($p['type'] ?? 0),
            (string) ($p['amount'] ?? ''),
            (string) ($p['paymentDate'] ?? ''),
            (string) ($p['idExternal'] ?? ''),
            (string) ($p['comment'] ?? ''),
            !empty($p['dry_run'])
        );
    }

    /* ================================================================== *
     * Walidacja (bez sieci — trasa woła PRZED kolejką i PRZED słownikiem)
     * ================================================================== */

    /**
     * Kwota do payloadu upstreama: string z przecinkiem kropkowym.
     *
     * @return string|null null = odrzucona (typ / zakres).
     */
    public static function parseAmount(mixed $raw): ?string
    {
        if (is_int($raw)) {
            $v = (float) $raw;
        } elseif (is_float($raw)) {
            $v = $raw;
        } elseif (is_string($raw)) {
            $r = trim($raw);
            if ('' === $r || !is_numeric($r)) {
                return null;
            }
            $v = (float) $r;
        } else {
            return null;
        }
        if (!is_finite($v) || $v < self::AMOUNT_MIN || $v > self::AMOUNT_MAX) {
            return null;
        }
        return (string) round($v, 2);
    }

    /**
     * Data płatności do payloadu upstreama (`date-time` w UTC).
     *
     * Akceptuje datę (`2026-12-12`) i pełny znacznik ISO 8601 — ale TYLKO
     * w tym formacie: `strtotime()` na dowolnym tekście rozwiązywałby
     * „wczoraj" na datę systemową i zapisywałoby płatność w przeszłości.
     *
     * @return string|null null = odrzucona.
     */
    public static function parseDate(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $s = trim((string) $raw);
        if ('' === $s || strlen($s) > 40) {
            return null;
        }
        if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            $ts = strtotime($s . ' UTC'); // sama data → północ UTC
        } elseif (1 === preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $s)) {
            $ts = strtotime($s);
        } else {
            return null;
        }
        if (false === $ts) {
            return null;
        }
        return gmdate('c', $ts);
    }

    /**
     * Komentarz do wpłaty (≤128 znaków po sanityzacji).
     *
     * @return string|null null = za długi / niesprawdzalny; '' = brak pola.
     */
    public static function parseComment(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $s = strip_tags($raw);
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        $s = trim($s);
        if ('' === $s) {
            return '';
        }
        return mb_strlen($s) > 128 ? null : $s;
    }

    /**
     * Id zewnętrzne wpłaty (≤64 znaki, ten sam alfabet co w create).
     *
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
        return strlen($s) > 64 ? null : $s;
    }

    /* ================================================================== *
     * Zapis (REST) + weryfikacja
     * ================================================================== */

    /**
     * Rejestracja płatności w Apilo.
     *
     * @param string $orderId    apiloOrderId.
     * @param int    $type       id formy z `payment/map` (resolve na trasie).
     * @param string $amount     kwota (wynik `parseAmount`).
     * @param string $paymentDate data (wynik `parseDate`).
     * @param string $idExternal id zewnętrzne ('' = brak).
     * @param string $comment    komentarz ('' = brak).
     * @param bool   $dryRun     true = bez zapisu (`wouldSubmit`).
     */
    public function registerPayment(
        string $orderId,
        int $type,
        string $amount,
        string $paymentDate,
        string $idExternal = '',
        string $comment = '',
        bool $dryRun = false,
    ): array {
        $out = [
            'success'       => false,
            'registered'    => false,
            'apiloUpdates'  => 0,
            'paymentStatus' => null,
            'verifiedVia'   => null,
            'message'       => '',
        ];

        $body = [
            'type'        => $type,
            'amount'      => $amount,
            'paymentDate' => $paymentDate,
        ];
        if ('' !== $idExternal) {
            $body['idExternal'] = $idExternal;
        }
        if ('' !== $comment) {
            $body['comment'] = $comment;
        }

        $path = '/rest/api/orders/' . rawurlencode($orderId) . '/payment/';

        if ($dryRun) {
            $out['success'] = true;
            $out['dryRun'] = true;
            $out['message'] = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'method' => 'POST',
                'path'   => $path,
                'body'   => $body,
            ];
            return $out;
        }

        $res = $this->rest->request('POST', $path, $body);
        if (empty($res['success'])) {
            return self::writeFailure($out, $res, $orderId, $type, $amount, $idExternal, $this->rest, $this->logger);
        }

        $out['success'] = true;
        $out['registered'] = true;
        $out['apiloUpdates'] = isset($res['data']['updates']) ? (int) $res['data']['updates'] : 1;
        $out['message'] = 'registered';

        // Weryfikacja najlepsza: GET zamówienia → lista `orderPayments`.
        // NIE jest to warunek sukcesu — po 201 retry = zdublowany wiersz.
        $after = self::fetchPayments($this->rest, $orderId);
        if (true === $after['ok']) {
            $out['paymentStatus'] = $after['paymentStatus'];
            if (null !== self::findPayment($after['payments'], $idExternal, $amount, $type)) {
                $out['verifiedVia'] = 'rest';
            } else {
                $out['message'] = 'registered_unverified';
            }
        } else {
            $out['message'] = 'registered_unverified';
        }

        $this->logger->info('order.payment: zapisano', [
            'order' => $orderId, 'type' => $type, 'amount' => $amount,
            'updates' => $out['apiloUpdates'], 'verified' => (string) ($out['verifiedVia'] ?? ''),
        ]);
        return $out;
    }

    /* ================================================================== *
     * Odczyt pomocniczy (weryfikacja)
     * ================================================================== */

    /**
     * Lista wpłat z zamówienia (najlepsza — bez sieci nie do sprawdzenia).
     *
     * @return array{ok:bool, payments:list<array>, paymentStatus:?int}
     */
    public static function fetchPayments(ApiloRest $rest, string $orderId): array
    {
        $res = $rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return ['ok' => false, 'payments' => [], 'paymentStatus' => null];
        }
        $data = $res['data'];
        $ps = $data['paymentStatus'] ?? null;
        return [
            'ok'            => true,
            'payments'      => is_array($data['orderPayments'] ?? null) ? array_values($data['orderPayments']) : [],
            'paymentStatus' => (null !== $ps && '' !== (string) $ps) ? (int) $ps : null,
        ];
    }

    /**
     * Szuka wpłaty pasującej do tego, co wysłaliśmy.
     *
     * Priorytet: `idExternal` (jedyne niezawodne pole, gdy Apilo nie zwraca
     * id nowego wiersza) — bez niego: zgodność kwoty (±0,01) i formy.
     *
     * @return array|null znaleziony wiersz albo null.
     */
    public static function findPayment(array $payments, string $idExternal, string $amount, int $type): ?array
    {
        $amountF = (float) $amount;
        foreach ($payments as $p) {
            if (!is_array($p)) {
                continue;
            }
            if ('' !== $idExternal) {
                if (isset($p['idExternal']) && (string) $p['idExternal'] === $idExternal) {
                    return $p;
                }
                continue;
            }
            $sameAmount = isset($p['amount']) && abs((float) $p['amount'] - $amountF) < 0.01;
            $sameType = isset($p['type']) && (int) $p['type'] === $type;
            if ($sameAmount && $sameType) {
                return $p;
            }
        }
        return null;
    }

    /* ================================================================== *
     * Mapowanie błędów upstreama → kontrakt naszego API
     * ================================================================== */

    /**
     * Nieudany POST → wynik operacji (kody kontraktu API.md §6).
     *
     * @param array $res odpowiedź transportu ApiloRest.
     */
    private static function writeFailure(
        array $out,
        array $res,
        string $orderId,
        int $type,
        string $amount,
        string $idExternal,
        ApiloRest $rest,
        LoggerInterface $logger,
    ): array {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];

        if (0 === $code && false !== strpos($msg, 'inline_budget')) {
            // Budżet inline wyczerpany = transport odmówił WYSŁANIA —
            // nic nie powstało, retry bezpieczny.
            $out['code'] = 'inline_budget_exceeded';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } elseif (0 === $code || 502 === $code || 504 === $code) {
            // W1: upstream MOGŁ zapisać wpłatę — GET decyduje o ponowieniu.
            return self::resolveAmbiguous($out, $res, $orderId, $type, $amount, $idExternal, $rest, $logger);
        } elseif (404 === $code) {
            $out['code'] = 'order_not_found';
            $out['message'] = 'Apilo nie zna zamówienia ' . $orderId . '.';
        } elseif (in_array($code, [400, 422], true)) {
            $out['code'] = 'invalid_payment_upstream';
            $out['message'] = 'Apilo odrzuciło rejestrację płatności ' . $amount . ': HTTP ' . $code . '.';
        } elseif (in_array($code, [429, 500, 503], true)) {
            // Limit / błąd wewnętrzny upstreama — odpowiedź mówi wyraźnie,
            // że nic nie przyjęto, retry bezpieczny (backoff JobPolicy).
            $out['code'] = 'payment_register_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } else {
            $out['code'] = 'payment_register_failed';
            $out['message'] = self::failureMessage($res);
        }

        $logger->error('order.payment: POST nieudany', [
            'order' => $orderId, 'http' => $code, 'code' => $out['code'],
            'msg' => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
        ]);
        return $out;
    }

    /**
     * Niejednoznaczny wynik POST (timeout 0 / 502 / 504) → weryfikacja
     * GET-em PRZED decyzją o ponowieniu (decyzja W1).
     *
     *  1. GET widzi wpłatę → **sukces** (`verifiedVia: rest`);
     *  2. GET działa i wpłaty nie ma → `retryable: true`;
     *  3. GET też nie odpowiada → `payment_unverified`, `retryable: false`.
     */
    private static function resolveAmbiguous(
        array $out,
        array $res,
        string $orderId,
        int $type,
        string $amount,
        string $idExternal,
        ApiloRest $rest,
        LoggerInterface $logger,
    ): array {
        $after = self::fetchPayments($rest, $orderId);

        if (true === $after['ok']) {
            if (null !== self::findPayment($after['payments'], $idExternal, $amount, $type)) {
                // Wpłata JEST w Apilo — timeout zjadł tylko odpowiedź.
                $out['success'] = true;
                $out['registered'] = true;
                $out['verifiedVia'] = 'rest';
                $out['paymentStatus'] = $after['paymentStatus'];
                $out['message'] = 'registered';
                $logger->warning('order.payment: wpłata widoczna po timeout', [
                    'order' => $orderId, 'http' => (int) $res['code'], 'amount' => $amount,
                ]);
                return $out;
            }
            // GET działa, wpłaty nie ma → nic nie powstało.
            $out['code'] = (0 === (int) $res['code']) ? 'apilo_rest_unavailable' : 'payment_register_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
            return $out;
        }

        $out['code'] = 'payment_unverified';
        $out['message'] = 'Nie udało się potwierdzić, czy wpłata ' . $amount . ' trafiła do Apilo (ponowny GET także nie odpowiada) — zadanie zatrzymane bez ponowienia, żeby nie zdublować wpisu. Sprawdź ręcznie: GET /orders/' . $orderId . '.';
        $out['retryable'] = false;
        $logger->error('order.payment: brak potwierdzenia po timeout', [
            'order' => $orderId, 'http' => (int) $res['code'], 'amount' => $amount,
        ]);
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
