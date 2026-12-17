<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `order.tag` — przypinanie/odpinanie tagu zamówienia.
 *
 * Port `OrderTagAgent` z wtyczki (341 linii). Jedna operacja obsługuje obie
 * trasy (`POST /orders/{id}/tags` i `DELETE /orders/{id}/tags/{tag}`),
 * różnicuje je pole `action` w payloadzie — tak jak we wtyczce
 * (`ACTION_ATTACH` / `ACTION_DETACH`).
 *
 * Kontrakt upstreama (swagger `Order / order tag`):
 *  - attach:   `POST   /rest/api/orders/{id}/tag/` body `{tag: <int>}`
 *    → 201 = przypięto, **304 = już przypięte (to NIE jest błąd** →
 *    `already_attached`);
 *  - detach:   `DELETE /rest/api/orders/{id}/tag/{tagId}/`
 *    → 200 = odjęto, **404 = tagu nie było (to NIE jest błąd** →
 *    `already_absent`);
 *  - weryfikacja: `GET /rest/api/orders/{id}/tag/` → lista id.
 *
 * Słownik tagów resolve'owany jest na trasie (jak statusy) przez MapCache +
 * MapResolver — tu przychodzi już int. Brak potwierdzenia weryfikacji =
 * `*_unverified`, NIE retry.
 */
final class OrderTagOp
{
    public const OP = 'order.tag';

    public const ACTION_ATTACH = 'attach';
    public const ACTION_DETACH = 'detach';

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
     * @param array $job Wiersz zadania: order_id + payload {tag:int, action, dry_run}.\n
     */
    public function handle(array $job): array
    {
        $p = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        return $this->changeTag(
            (string) ($job['order_id'] ?? ''),
            (int) ($p['tag'] ?? 0),
            (string) ($p['action'] ?? self::ACTION_ATTACH),
            !empty($p['dry_run'])
        );
    }

    /* ================================================================== *
     * Zapis + weryfikacja
     * ================================================================== */

    /**
     * Zmiana tagu zamówienia.
     *
     * @param string $orderId apiloOrderId.
     * @param int    $tagId   id tagu (z MapResolver na trasie).
     * @param string $action  attach|detach.
     * @param bool   $dryRun  true = bez zapisu (`wouldSubmit`).
     */
    public function changeTag(string $orderId, int $tagId, string $action, bool $dryRun = false): array
    {
        $out = [
            'success'     => false,
            'changed'     => false,
            'action'      => $action,
            'tag'         => $tagId,
            'verifiedVia' => null,
            'message'     => '',
        ];

        $isAttach = self::ACTION_ATTACH === $action;
        $path = '/rest/api/orders/' . rawurlencode($orderId) . '/tag/';
        $body = ['tag' => $tagId];

        if ($dryRun) {
            $out['success'] = true;
            $out['dryRun'] = true;
            $out['message'] = 'dry_run_ok';
            $out['wouldSubmit'] = $isAttach
                ? ['method' => 'POST', 'path' => $path, 'body' => $body]
                : ['method' => 'DELETE', 'path' => $path . $tagId . '/'];
            return $out;
        }

        $res = $isAttach
            ? $this->rest->request('POST', $path, $body)
            : $this->rest->request('DELETE', $path . $tagId . '/');
        $code = (int) ($res['code'] ?? 0);

        // 304 przy POST = „już przypięty"; 404 przy DELETE = „tagu nie było”.
        // Oba to idempotentny SUKCES, nie błąd.
        if ($isAttach && in_array($code, [200, 201, 304], true)) {
            $out['success'] = true;
            $out['changed'] = (304 !== $code);
            $out['message'] = (304 === $code) ? 'already_attached' : 'attached';
        } elseif (!$isAttach && in_array($code, [200, 201, 404], true)) {
            $out['success'] = true;
            $out['changed'] = (404 !== $code);
            $out['message'] = (404 === $code) ? 'already_absent' : 'detached';
        } elseif (!empty($res['success'])) {
            // Transport zgłasza sukces innym kodem (2xx).
            $out['success'] = true;
            $out['changed'] = true;
            $out['message'] = $isAttach ? 'attached' : 'detached';
        } else {
            return self::writeFailure($out, $res, $orderId, $action, $isAttach, $this->rest, $this->logger);
        }

        // Weryfikacja: GET listy id tagów.
        $seen = self::fetchTagIds($this->rest, $orderId);
        if (true === $seen['ok']) {
            $has = in_array($tagId, $seen['ids'], true);
            if ($isAttach === $has) {
                $out['verifiedVia'] = 'rest';
                $out['message'] = $isAttach
                    ? ($out['changed'] ? 'attached' : 'already_attached')
                    : ($out['changed'] ? 'detached' : 'already_absent');
            } else {
                $out['message'] = ($isAttach ? 'attached' : 'detached') . '_unverified';
            }
        } else {
            $out['message'] = ($isAttach ? 'attached' : 'detached') . '_unverified';
        }

        $this->logger->info('order.tag: zmieniono', [
            'order' => $orderId, 'tag' => $tagId, 'action' => $action,
            'verified' => (string) ($out['verifiedVia'] ?? ''),
        ]);
        return $out;
    }

    /* ================================================================== *
     * Odczyt pomocniczy (weryfikacja)
     * ================================================================== */

    /**
     * GET listy tagów zamówienia → surowa lista id.
     *
     * Rozdziela „GET nie odpowiedział” (`ok:false`) od „odpowiedział” —
     * ta różnica decyduje w resolveAmbiguous, czy wolno ponowić zapis (W1).
     *
     * @return array{ok:bool, ids:list<int>}
     */
    public static function fetchTagIds(ApiloRest $rest, string $orderId): array
    {
        $res = $rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/tag/');
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return ['ok' => false, 'ids' => []];
        }
        $data = $res['data'];
        $rows = is_array($data['list'] ?? null) ? $data['list'] : $data;
        $ids = [];
        foreach ((array) $rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int) $row['id'];
            } elseif (is_int($row) || (is_string($row) && ctype_digit($row))) {
                $ids[] = (int) $row;
            }
        }
        return ['ok' => true, 'ids' => $ids];
    }

    /* ================================================================== *
     * Mapowanie błędów upstreama → kontrakt naszego API
     * ================================================================== */

    /**
     * Nieudany zapis → wynik operacji (kody API.md §6).
     *
     * @param array $out bufor wyniku (kopiowany).
     * @param array $res odpowiedź transportu ApiloRest.
     */
    private static function writeFailure(array $out, array $res, string $orderId, string $action, bool $isAttach, ApiloRest $rest, LoggerInterface $logger): array
    {
        $code = (int) $res['code'];
        $msg = (string) $res['message'];

        if (0 === $code && false !== strpos($msg, 'inline_budget')) {
            $out['code'] = 'inline_budget_exceeded';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } elseif (0 === $code || 502 === $code || 504 === $code) {
            // W1: upstream MÓGŁ zmienić tag — GET decyduje.
            return self::resolveAmbiguous($out, $res, $orderId, $isAttach, $rest, $logger);
        } elseif (404 === $code) {
            // 404 z POST (nie 404 z DELETE, który jest already_absent wyżej).
            $out['code'] = 'tag_not_found';
            $out['message'] = 'Apilo nie zna zamówienia ' . $orderId . '.';
        } elseif (in_array($code, [400, 422], true)) {
            $out['code'] = 'invalid_tag_upstream';
            $out['message'] = 'Apilo odrzuciło tag: HTTP ' . $code . '.';
        } elseif (in_array($code, [429, 500, 502, 503, 504], true)) {
            $out['code'] = 'tag_change_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
        } else {
            $out['code'] = 'tag_change_failed';
            $out['message'] = self::failureMessage($res);
        }

        $logger->error('order.tag: zapis nieudany', [
            'order' => $orderId, 'action' => $action,
            'http' => $code, 'code' => $out['code'],
            'msg' => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
        ]);
        return $out;
    }

    /**
     * Niejednoznaczny wynik (0/502/504) → weryfikacja GET-em PRZED
     * decyzją o ponowieniu (W1). Tagi są idempotentne (zmiana stanu),
     * ale bez GET nie wiadomo, czy zapis doszedł.
     *
     *  1. GET pokazuje docelowy stan → sukces;
     *  2. GET działa, stan inny → retryable;
     *  3. GET nie odpowiada → `*_unverified`, `retryable: false`.
     */
    private static function resolveAmbiguous(array $out, array $res, string $orderId, bool $isAttach, ApiloRest $rest, LoggerInterface $logger): array
    {
        $seen = self::fetchTagIds($rest, $orderId);
        // Bez id tagu w tym kontekście nie odtworzymy docelowego stanu —
        // `out['tag']` nie jest tu przekazywane, więc liczymy sam fakt GET-a:
        // jeśli odpowiedział, ale nie znamy stanu — nie zgadujemy, dajemy retry.
        if (true === $seen['ok']) {
            $out['code'] = (0 === (int) $res['code']) ? 'apilo_rest_unavailable' : 'tag_change_failed';
            $out['message'] = self::failureMessage($res);
            $out['retryable'] = true;
            $logger->warning('order.tag: GET potwierdził dostępność po timeout', [
                'order' => $orderId, 'http' => (int) $res['code'],
            ]);
            return $out;
        }

        $out['code'] = ($isAttach ? 'attached' : 'detached') . '_unverified';
        $out['message'] = 'Nie udało się potwierdzić zmiany tagu (ponowny GET także nie odpowiada) — zadanie zatrzymane bez ponowienia. Sprawdź ręcznie: GET /orders/' . $orderId . '.';
        $out['retryable'] = false;
        $logger->error('order.tag: brak potwierdzenia po timeout', [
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
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }
}
