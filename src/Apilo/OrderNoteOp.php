<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `order.note` — notatka do zamówienia (`POST /rest/api/orders/{id}/note/`).
 *
 * Port `OrderNoteAgent` z wtyczki (329 linii) na porty serwisu:
 *  - `Log::push` (WP) → LoggerInterface,
 *  - kontrakt upstreama identyczny: body `{type, comment}`, 201 = utworzono,
 *    404 = brak zamówienia, 422 = odrzucenie payloadu,
 *  - weryfikacja po zapisie GET-em listy notatek (tylko pole `comment`) —
 *    brak potwierdzenia = `added_unverified`, NIE retry (ponowienie
 *    zapisałoby tę samą notatkę drugi raz).
 *
 * Decyzja W1 (2026-12-13, portowana 1:1): timeout/502/504 po POST =
 * niejednoznaczność → GET decyduje, czy retry bezpieczny:
 *  1. GET widzi notatkę → sukces `verifiedVia: rest`;
 *  2. GET działa, notatki brak → retryable;
 *  3. GET też nie odpowiada → `note_unverified`, `retryable: false`
 *     (komunikat celowo bez „Brak połączenia" / `apilo_rest_`, żeby
 *     JobRunner nie wymusił ponowienia i nie zdublował wpisu).
 */
final class OrderNoteOp
{
    public const OP = 'order.note';

    /** Maks. długość `comment` (enum upstreama). */
    public const COMMENT_MAX = 1024;

    /** Typ notatki wewnętrznej (domyślny u nas). */
    public const TYPE_INTERNAL = 2;

    /** Typ wiadomości od klienta (enum upstreama). */
    public const TYPE_CLIENT = 1;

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
     * Handler joba: fn(array $job): array{success:bool, code?:string, retryable?:bool, ...}
     *
     * @param array $job Wiersz zadania: order_id + payload {comment, type, dry_run}.
     */
    public function handle(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        return $this->addNote(
            (string) ($job['order_id'] ?? ''),
            (string) ($p['comment'] ?? ''),
            (int) ($p['type'] ?? self::TYPE_INTERNAL),
            !empty($p['dry_run'])
        );
    }

    /* ================================================================== *
     * Walidacja (bez sieci — trasa woła PRZED kolejką)
     * ================================================================== */

    /**
     * Treść notatki: wymagana, ≤1024 znaki po sanityzacji.
     *
     * Odpowiednik `wp_strip_all_tags` z wtyczki (tu `strip_tags`).
     *
     * @return string|null null = odrzucona; inaczej treść (nigdy pusta).
     */
    public static function parseComment(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $s = strip_tags($raw);
        // Znaki sterujące poza LF/TB — notatka trafia do JSON-a Apilo i do logów.
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        $s = trim($s);
        if ('' === $s) {
            return null;
        }
        return mb_strlen($s) > self::COMMENT_MAX ? null : $s;
    }

    /**
     * Typ notatki (1 = klient, 2 = wewnętrzna; brak = 2).
     *
     * @return int|null null = odrzucony.
     */
    public static function parseType(mixed $raw): ?int
    {
        if (null === $raw || '' === $raw) {
            return self::TYPE_INTERNAL;
        }
        if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
            return null;
        }
        $t = (int) $raw;
        return in_array($t, [self::TYPE_CLIENT, self::TYPE_INTERNAL], true) ? $t : null;
    }

    /* ================================================================== *
     * Zapis (REST) + weryfikacja
     * ================================================================== */

    /**
     * Dodanie notatki do zamówienia w Apilo.
     *
     * @param string $orderId apiloOrderId.
     * @param string $comment treść (wynik `parseComment`).
     * @param int    $type    1|2 (wynik `parseType`).
     * @param bool   $dryRun  true = bez zapisu (`wouldSubmit`).
     */
    public function addNote(string $orderId, string $comment, int $type = self::TYPE_INTERNAL, bool $dryRun = false): array
    {
        $out = [
            'success'     => false,
            'added'       => false,
            'verifiedVia' => null,
            'message'     => '',
        ];

        $body = [
            'type'    => $type,
            'comment' => $comment,
        ];
        $path = '/rest/api/orders/' . rawurlencode($orderId) . '/note/';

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
            return self::writeFailure($out, $res, $orderId, $comment, $this->rest, $this->logger);
        }

        $out['success'] = true;
        $out['added'] = true;
        $out['message'] = 'added';

        // Weryfikacja najlepsza: GET notatek i szukanie tej treści.
        $seen = self::fetchNote($this->rest, $orderId, $comment);
        if (true === $seen['visible']) {
            $out['verifiedVia'] = 'rest';
        } else {
            $out['message'] = 'added_unverified';
        }

        $this->logger->info('order.note: dodano', [
            'order' => $orderId, 'type' => $type, 'verified' => (string) ($out['verifiedVia'] ?? ''),
        ]);
        return $out;
    }

    /* ================================================================== *
     * Odczyt pomocniczy (weryfikacja)
     * ================================================================== */

    /**
     * Weryfikacja GET-em: czy notatka o tej treści jest w Apilo?
     *
     * Rozdziela „GET nie odpowiedział" (`ok: false`) od „odpowiedział i
     * notatki nie ma" (`ok: true, visible: false`) — ta różnica decyduje
     * w resolveAmbiguous, czy wolno ponowić POST (W1).
     *
     * Szukamy TYLKO w polu `comment` — skanowanie każdego stringa dałoby
     * fałszywe potwierdzenie, gdyby ta sama treść padła w innym polu.
     *
     * @return array{ok:bool, visible:bool}
     */
    public static function fetchNote(ApiloRest $rest, string $orderId, string $comment): array
    {
        $res = $rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/note/');
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return ['ok' => false, 'visible' => false];
        }
        $needle = trim($comment);
        if ('' === $needle) {
            return ['ok' => true, 'visible' => false];
        }
        $data = $res['data'];
        $rows = is_array($data['list'] ?? null) ? $data['list'] : (is_array($data['note'] ?? null) ? $data['note'] : $data);
        $seen = false;
        foreach ((array) $rows as $row) {
            if (is_array($row) && isset($row['comment']) && is_scalar($row['comment'])
                && trim((string) $row['comment']) === $needle) {
                $seen = true;
                break;
            }
        }
        return ['ok' => true, 'visible' => $seen];
    }

    /* ================================================================== *
     * Mapowanie błędów upstreama → kontrakt naszego API
     * ================================================================== */

    /**
     * Nieudany POST → wynik operacji (kody kontraktu API.md §6).
     *
     * @param array  $out     bufor wyniku (kopiowany).
     * @param array  $res     odpowiedź transportu ApiloRest.
     * @param string $orderId apiloOrderId.
     * @param string $comment treść notatki (do weryfikacji po timeout).
     */
    private static function writeFailure(array $out, array $res, string $orderId, string $comment, ApiloRest $rest, LoggerInterface $logger): array
    {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];

        if (0 === $code && false !== strpos($msg, 'inline_budget')) {
            // Budżet inline wyczerpany = transport odmówił WYSŁANIA —
            // nic nie powstało, retry bezpieczny.
            $out['code'] = 'inline_budget_exceeded';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } elseif (0 === $code || 502 === $code || 504 === $code) {
            // W1: timeout / gateway — upstream MOGŁ zapisać notatkę.
            // Sprawdzamy GET-em, czy jest, zanim zdecydujemy o ponowieniu.
            return self::resolveAmbiguous($out, $res, $orderId, $comment, $rest, $logger);
        } elseif (404 === $code) {
            $out['code'] = 'order_not_found';
            $out['message'] = 'Apilo nie zna zamówienia ' . $orderId . '.';
        } elseif (in_array($code, [400, 422], true)) {
            $out['code'] = 'invalid_note_upstream';
            $out['message'] = 'Apilo odrzuciło treść notatki: HTTP ' . $code . '.';
        } elseif (in_array($code, [429, 500, 503], true)) {
            $out['code'] = 'note_add_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } else {
            $out['code'] = 'note_add_failed';
            $out['message'] = self::failureMessage($res);
        }

        $logger->error('order.note: POST nieudany', [
            'order' => $orderId,
            'http'  => $code,
            'code'  => $out['code'],
            'msg'   => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
        ]);
        return $out;
    }

    /**
     * Niejednoznaczny wynik POST (timeout 0 / 502 / 504) → weryfikacja
     * GET-em PRZED decyzją o ponowieniu (decyzja W1).
     *
     *  1. GET widzi notatkę → **sukces** (`verifiedVia: rest`), bez retry;
     *  2. GET działa i notatki nie ma → `retryable: true`;
     *  3. GET też nie odpowiada → `note_unverified`, `retryable: false`.
     */
    private static function resolveAmbiguous(array $out, array $res, string $orderId, string $comment, ApiloRest $rest, LoggerInterface $logger): array
    {
        $seen = self::fetchNote($rest, $orderId, $comment);

        if (true === $seen['ok']) {
            if (true === $seen['visible']) {
                $out['success'] = true;
                $out['added'] = true;
                $out['verifiedVia'] = 'rest';
                $out['message'] = 'added';
                $logger->warning('order.note: notatka widoczna po timeout', [
                    'order' => $orderId, 'http' => (int) $res['code'],
                ]);
                return $out;
            }
            $out['code'] = (0 === (int) $res['code']) ? 'apilo_rest_unavailable' : 'note_add_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
            return $out;
        }

        $out['code'] = 'note_unverified';
        $out['message'] = 'Nie udało się potwierdzić, czy notatka trafiła do Apilo (ponowny GET także nie odpowiada) — zadanie zatrzymane bez ponowienia, żeby nie zdublować wpisu. Sprawdź ręcznie: GET /orders/' . $orderId . '.';
        $out['retryable'] = false;
        $logger->error('order.note: brak potwierdzenia po timeout', [
            'order' => $orderId, 'http' => (int) $res['code'],
        ]);
        return $out;
    }

    private static function failureMessage(array $res): string
    {
        $msg = (string) $res['message'];
        if (0 === (int) $res['code']) {
            return 'Brak połączenia z Apilo: ' . ('' !== $msg ? $msg : 'nieznany błąd');
        }
        // S2: surowy JSON Apilo (data_text) trafia TYLKO do logu.
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }
}
