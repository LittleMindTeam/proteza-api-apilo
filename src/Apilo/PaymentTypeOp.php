<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Operacja `payment-type` — zmiana formy płatności przez panel UI.
 *
 * Port `PaymentTypeAgent` z wtyczki (633 linie): REST Apilo nie ma PUT
 * dla paymentType, więc lukę zamyka ta sama ścieżka, której używa panel:
 *
 *   GET /order/order/edit/{id}/ → parsowanie formularza (PanelForm) →
 *   de-dupe `already_set_in_form` → walidacja opcji w formularzu →
 *   [dry_run: wouldSubmit, ZERO zapisu] → POST z podmienionym
 *   `order[paymentType]` + `order[button]` (CSRF z formularza) →
 *   weryfikacja: REST GET → fallback GET formularza (`ui_form`).
 *
 * Walidacja id typu (resolve w słowniku payment/map) dzieje się PRZED
 * kolejką, w trasie HTTP — tu job dostaje już liczbowe `paymentType`.
 *
 * Różnice względem wtyczki (świadome, raportowane w docs/):
 *  - osobna warstwa credentials/bridge'u → konfiguracja panelu w
 *    `SettingsInterface` przez `ApiloClient::isConfigured()`
 *    (kod `not_configured` bez change logu wtyczki);
 *  - `no_curl` wycofane: transport jest wstrzykiwany (PanelTransportInterface),
 *    brak cURL nie jest osobnym stanem;
 *  - `Log::push` → PSR-3 LoggerInterface;
 *  - weryfikacja REST przez ApiloRest (refresh tokenu obsługuje sam
 *    через seam `$refresher`), bez wywołań klas spoza repo.
 *
 * Kody kontraktu (docs/API.md): `not_configured`, `edit_get_failed`,
 * `edit_field_missing`, `form_parse_failed`, `payment_option_missing:{id}`,
 * `save_http_{code}`, `updated`, `already_set_in_form`, `dry_run_ok`,
 * `mismatch_after_save`, `mismatch_after_save_ui`, `rest_verify_http_{code}`,
 * `transport_error`, `apilo_rest_unavailable`, `apilo_rest_not_connected`,
 * `2fa_required` (kod joba przy ścianie 2FA / zamkniętej bramce).
 */
final class PaymentTypeOp
{
    public const OP = 'payment-type';

    public function __construct(
        private readonly ApiloClient $client,
        private readonly ApiloRest $rest,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Rejestruje handler operacji w runnerze kolejki. */
    public static function register(
        JobRunner $runner,
        ApiloClient $client,
        ApiloRest $rest,
        LoggerInterface $logger = new NullLogger(),
    ): void {
        $runner->register(self::OP, (new self($client, $rest, $logger))->handle(...));
    }

    /**
     * Handler joba: fn(array $job): array{success:bool, code?:string, ...}
     *
     * @param array $job Wiersz zadania: order_id + payload {paymentType, dry_run?}.
     */
    public function handle(array $job): array
    {
        $orderId = trim((string) ($job['order_id'] ?? ''));
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        return $this->ensurePaymentType(
            $orderId,
            (int) ($payload['paymentType'] ?? 0),
            !empty($payload['dry_run'])
        );
    }

    /**
     * Zmiana formy płatności zamówienia w panelu Apilo.
     *
     * @param string $orderId      id zamówienia w Apilo.
     * @param int    $paymentTypeId docelowy typ (id z payment/map, resolve przed kolejką).
     * @param bool   $dryRun       true = bez zapisu (podgląd).
     * @return array{success:bool, updated:bool, paymentType:int,
     *               verifiedVia:?string, message:string, code?:string,
     *               dryRun?:bool, wouldSubmit?:array}
     */
    public function ensurePaymentType(string $orderId, int $paymentTypeId, bool $dryRun): array
    {
        $out = [
            'success'     => false,
            'updated'     => false,
            'paymentType' => 0,
            'verifiedVia' => null,
            'message'     => '',
        ];
        if ($dryRun) {
            $out['dryRun'] = true;
        }

        // Guard: konfiguracja panelu (login/hasło/base) — bez niej ani
        // re-logowanie, ani zapis formularza nie mają sensu.
        if ('' === $orderId || $paymentTypeId < 1 || !$this->client->isConfigured()) {
            $out['message'] = 'not_configured';
            $this->logger->error('payment-type: brak konfiguracji', [
                'order' => $orderId, 'step' => 'guard', 'to' => $paymentTypeId,
            ]);
            return $out;
        }

        $base = $this->client->credentials()['base'];
        $result = $this->client->withSession(
            fn (ApiloClient $client): array => $this->runFlow($client, $orderId, $paymentTypeId, $dryRun, $base)
        );

        if (!is_array($result) || !array_key_exists('success', $result)) {
            // withSession sygnalizuje tylko brak cookie (reszta to wynik runFlow).
            $out['message'] = is_array($result) ? (string) ($result['message'] ?? 'agent_failed') : 'agent_failed';
            return $out;
        }
        return $result;
    }

    /**
     * Przepływ operacji (wykonywany W sesji cookie).
     *
     * Kolejność jak we wtyczce: GET edycji → detekcja ścian → parsowanie
     * formularza → de-dupe (already_set) → walidacja opcji → [dry_run: stop]
     * → POST zapisu → weryfikacja (REST → fallback UI).
     *
     * @param string $base Panel Apilo (https://…).
     */
    private function runFlow(ApiloClient $client, string $orderId, int $paymentTypeId, bool $dryRun, string $base): array
    {
        $out = [
            'success'     => false,
            'updated'     => false,
            'paymentType' => 0,
            'verifiedVia' => null,
            'message'     => '',
        ];
        if ($dryRun) {
            $out['dryRun'] = true;
        }

        $editUrl = rtrim($base, '/') . '/order/order/edit/' . rawurlencode($orderId) . '/';
        $page = $client->fetchPageWithRellogin($editUrl);
        $body = (string) $page['body'];

        if (200 !== (int) $page['code'] || '' === $body) {
            $out['message'] = $this->sessionMessage($page, 'edit_get_failed');
            if ('' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required'; // bramka zamknięta — brak logowania
            }
            $this->logger->error('payment-type: GET edycji nieudany', [
                'order' => $orderId, 'step' => 'edit_get', 'code' => (int) $page['code'], 'msg' => $out['message'],
            ]);
            return $out;
        }

        if (false === stripos($body, 'order_paymentType')) {
            $out['message'] = $this->sessionMessage($page, 'edit_field_missing');
            if (ApiloClient::looksLike2faPage($body, (string) $page['redirect']) || '' !== (string) ($page['gate'] ?? '')) {
                $out['code'] = '2fa_required'; // dialog 2FA u klienta albo zamknięta bramka
            }
            $this->logger->error('payment-type: brak pola formularza', [
                'order' => $orderId, 'step' => 'edit_missing_field', 'msg' => $out['message'],
            ]);
            return $out;
        }

        $fields = PanelForm::extractOrderFormFields($body);
        if ([] === $fields || !array_key_exists('order[paymentType]', $fields)) {
            $out['message'] = 'form_parse_failed';
            $this->logger->error('payment-type: parsowanie formularza nieudane', [
                'order' => $orderId, 'step' => 'parse_form',
            ]);
            return $out;
        }

        $current = (int) $fields['order[paymentType]'];
        $out['paymentType'] = $current;

        // Już ustawione — zero zapisu (idempotentne ponawianie).
        if ($current === $paymentTypeId) {
            $out['success'] = true;
            $out['updated'] = !$dryRun; // kontrakt: updated=true przy stanie docelowym
            $out['message'] = 'already_set_in_form';
            $this->logger->info('payment-type: już ustawione', [
                'order' => $orderId, 'to' => $paymentTypeId, 'step' => 'already_set',
            ]);
            return $out;
        }

        if (!PanelForm::hasPaymentOption($body, $paymentTypeId)) {
            $out['message'] = 'payment_option_missing:' . $paymentTypeId;
            $this->logger->error('payment-type: opcja nieobecna w formularzu', [
                'order' => $orderId, 'to' => $paymentTypeId, 'step' => 'option_missing',
            ]);
            return $out;
        }

        // Suchy przebieg: decyzja podjęta, formularz odczytany — NIE zapisujemy.
        if ($dryRun) {
            $out['success'] = true;
            $out['message'] = 'dry_run_ok';
            $out['wouldSubmit'] = [
                'orderId'     => $orderId,
                'from'        => $current,
                'to'          => $paymentTypeId,
                'field'       => 'order[paymentType]',
                'action'      => $editUrl,
                'csrfPresent' => '' !== (string) ($fields['order[_token]'] ?? ''),
            ];
            $this->logger->info('payment-type: dry-run', [
                'order' => $orderId, 'from' => $current, 'to' => $paymentTypeId, 'step' => 'dry_run',
            ]);
            return $out;
        }

        // --- zapis formularza (pełny tryb) ---
        $fields['order[paymentType]'] = (string) $paymentTypeId;
        $fields['order[button]'] = '';

        $save = $client->request('POST', $editUrl, $fields);
        $code = (int) ($save['code'] ?? 0);
        if ($code < 200 || $code >= 400) {
            $out['message'] = 'save_http_' . $code;
            $this->logger->error('payment-type: POST zapisu nieudany', [
                'order' => $orderId, 'step' => 'save', 'code' => $code,
            ]);
            return $out;
        }

        $verified = $this->verifyPaymentType($orderId, $paymentTypeId, $editUrl, $client);
        $out['paymentType'] = (int) ($verified['paymentType'] ?? 0);
        $out['success'] = !empty($verified['success']);
        $out['updated'] = $out['success'];
        $out['verifiedVia'] = $out['success'] ? ($verified['via'] ?? null) : null;
        $out['message'] = $out['success']
            ? 'updated'
            : (string) ($verified['message'] ?? 'verify_failed');

        $this->logger->log(
            $out['success'] ? 'info' : 'error',
            'payment-type: zapis ' . ($out['success'] ? 'zatwierdzony' : 'niepotwierdzony'),
            [
                'order' => $orderId, 'from' => $current, 'to' => $paymentTypeId,
                'via' => (string) ($verified['via'] ?? ''), 'msg' => (string) $out['message'],
            ]
        );
        return $out;
    }

    /**
     * Weryfikacja po zapisie: REST Apilo (`verifiedVia: "rest"`), fallback =
     * ponowny GET formularza w sesji UI (`verifiedVia: "ui_form"`).
     */
    private function verifyPaymentType(string $orderId, int $expected, string $editUrl, ApiloClient $client): array
    {
        $rest = $this->verifyViaRest($orderId, $expected);
        if (!empty($rest['success'])) {
            $rest['via'] = 'rest';
            return $rest;
        }

        // Fallback: ponowny GET edycji w tej samej sesji UI (gdy REST
        // nie rozstrzyga — awaria albo rozjazd).
        $edit = $client->request('GET', $editUrl);
        if (200 === (int) ($edit['code'] ?? 0) && !empty($edit['body'])) {
            $fields = PanelForm::extractOrderFormFields((string) $edit['body']);
            $type = (int) ($fields['order[paymentType]'] ?? 0);
            if ($type === $expected) {
                return ['success' => true, 'paymentType' => $type, 'message' => 'ok', 'via' => 'ui_form'];
            }
            return ['success' => false, 'paymentType' => $type, 'message' => 'mismatch_after_save_ui', 'via' => 'ui_form'];
        }

        $rest['via'] = 'rest';
        return $rest;
    }

    /**
     * Weryfikacja niezależnym GET REST Apilo (port `verify_via_rest`).
     *
     * Refresh 401/403 obsługuje sam ApiloRest przez seam `$refresher` —
     * tu nie ma drugiego ponowienia.
     *
     * @return array{success:bool, paymentType:int, message:string}
     */
    private function verifyViaRest(string $orderId, int $expected): array
    {
        $res = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        $code = (int) $res['code'];

        if (0 === $code) {
            // Kod 0: brak endpointu/tokena (apilo_rest_unavailable — kod
            // stabilny z kontraktu) albo transport/budżet → transport_error.
            $msg = (string) $res['message'];
            if (in_array($msg, ['transport_failed', 'inline_budget_exceeded'], true)) {
                $msg = 'transport_error';
            }
            return ['success' => false, 'paymentType' => 0, 'message' => $msg];
        }

        $type = is_array($res['data'] ?? null) ? (int) ($res['data']['paymentType'] ?? 0) : 0;

        if ($code < 200 || $code >= 300) {
            return ['success' => false, 'paymentType' => $type, 'message' => 'rest_verify_http_' . $code];
        }

        return [
            'success'     => $type === $expected,
            'paymentType' => $type,
            'message'     => $type === $expected ? 'ok' : 'mismatch_after_save',
        ];
    }

    /**
     * Komunikat z puli sesji: przyczyna nieudanego re-loginu / typ ściany.
     *
     * @param array<string, mixed> $page     Wynik fetchPageWithRellogin().
     * @param string               $fallback Gdy sesja nie jest podejrzewana.
     */
    private function sessionMessage(array $page, string $fallback): string
    {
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
