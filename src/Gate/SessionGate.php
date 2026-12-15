<?php

declare(strict_types=1);

namespace ProtezaApi\Gate;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Mailer\MailerInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * SessionGate — JEDYNA bramka logowań do panelu (port 1:1 z wtyczki,
 * tam: Session/SessionGate.php).
 *
 * Po co: bez bramki kolejka 5 jobów w retry = 5 × POST logowania z rzędu,
 * a to prosta ścieżka do lockoutu Apilo („2-3 złe logowania"). Wszystkie
 * ścieżki logowania przechodzą TUŻ PRZED kontaktem z panelem przez tę
 * klasę (begin → praca → end zawsze, także przy wyjątku).
 *
 * Model wyników `end()`:
 *  - `reject` — Apilo ODRZUCIŁO próbę: escalating cooldown 5 → 15 → 60 min,
 *                4. reject = BLOCKED (do ręcznego unblock(), auto po 24 h);
 *  - `infra`  — awaria po NASZEJ stronie: stały cooldown 5 min, licznik
 *                reject nietknięty (Apilo nie zobaczyło odrzucenia);
 *  - `none`   — brak kontaktu z panelem: tylko zwolnienie locka;
 *  - `ok`     — sukces / przyjęte hasło: zeruje licznik i cooldown.
 *
 * Single-flight: lock 240 s z tokenem własności (`ts:hex`); end() kasuje
 * lock tylko przy zgodnym tokenie — proces, który przejął wygasły lock,
 * nie traci go przez spóźnione end() cudzego procesu. TTL ≥ maksymalnego
 * handshakeu (5×28 s HTTP + 25 s SMS ≈ 165 s + zapas).
 *
 * Tryb `shared` (domyślny): czytamy okna POS-a (`gate.pos_lock`,
 * `gate.pos_fail` — tylko ODCZYT), żeby nie startować handshakeu, gdy
 * POS właśnie swój robi. W instalacji bez WP integrujący pisze te klucze
 * sam (adaptor czytający opcje WP albo pominięcie).
 *
 * Stan w Settings (w produkcji: implementacja PDO/plikowa — klucze
 * `gate.*`). ArraySettings = testy.
 */
final class SessionGate
{
    /** Single-flight lock: `{ts}:{token}`. */
    public const LOCK_KEY = 'gate.lock';

    /** Consecutive reject Apilo (złe hasło / zły kod 2FA). */
    public const REJECTS_KEY = 'gate.rejects';

    /** Timestamp, do którego logowanie wzbronione. */
    public const COOLDOWN_KEY = 'gate.cooldown';

    /** Timestamp blokady (0 = brak) — 4. reject; ręczny unblock(). */
    public const BLOCKED_KEY = 'gate.blocked';

    /** Lock POS-a (shared, tylko odczyt). */
    public const POS_LOCK_KEY = 'gate.pos_lock';

    /** Cooldown POS-a po nieudanym handshakeu (shared, tylko odczyt). */
    public const POS_FAIL_KEY = 'gate.pos_fail';

    public const LOCK_TTL = 240;
    public const POS_LOCK_TTL = 90;
    public const POS_FAIL_COOLDOWN_S = 1800;

    /** Cooldown po reject: indeks = kolejny reject (1., 2., 3.). */
    public const REJECT_COOLDOWNS = [300, 900, 3600];

    public const INFRA_COOLDOWN = 300;
    public const BLOCK_AT = 4;
    public const BLOCK_AUTO_S = 86400;

    /** Token locka należącego do TEGO obiektu ('' = brak). */
    private string $heldToken = '';

    public function __construct(
        private readonly SettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?MailerInterface $mailer = null,
        private readonly string $adminEmail = '',
        private readonly string $unblockHint = 'POST /session/unblock (Bearer sekret serwisu)',
    ) {
    }

    /**
     * Czy wolno zacząć próbę logowania — i jeśli tak, przejmuję lock.
     *
     * @param string $source 'relogin' | 'handshake' (tylko do logów).
     * @return array{code:string,message:string,nextAttemptAt:int}|null
     *         null = ZEZWOLONO (wywołujący MUSI wołać end());
     *         tablica = ODMOWA (end() NIEpotrzebne).
     */
    public function begin(string $source): ?array
    {
        $now = $this->clock->now();

        // 1) Twarda blokada (reject #4) — auto-wygaśnięcie po 24 h.
        $blockedUntil = (int) $this->settings->get(self::BLOCKED_KEY, 0);
        if ($blockedUntil > $now) {
            return $this->refuse('login_blocked', self::message('login_blocked'));
        }
        if ($blockedUntil > 0) {
            $this->settings->delete(self::BLOCKED_KEY);
        }

        // 2) Escalating / infra cooldown.
        $cooldown = (int) $this->settings->get(self::COOLDOWN_KEY, 0);
        if ($cooldown > $now) {
            return $this->refuse('login_cooldown', self::message('login_cooldown'));
        }

        // 3) Shared: POS właśnie loguje (ich lock) albo świeżo po błędzie.
        if ('shared' === $this->mode()) {
            $posLock = (int) $this->settings->get(self::POS_LOCK_KEY, 0);
            if ($posLock > 0 && ($now - $posLock) < self::POS_LOCK_TTL) {
                return $this->refuse('login_busy', self::message('login_busy'));
            }
            $posFail = (int) $this->settings->get(self::POS_FAIL_KEY, 0);
            if ($posFail > 0 && ($now - $posFail) < self::POS_FAIL_COOLDOWN_S) {
                return $this->refuse('login_cooldown', self::message('login_cooldown'));
            }
        }

        // 4) Single-flight: lock z tokenem własności. add (set-if-absent)
        //    NIE jest atomowy w Settings — dlatego PO zdobyciu weryfikujemy
        //    odczytem, że wartość to NASZ token, a end() kasuje lock
        //    wyłącznie przy zgodnym tokenie (spóźnione end() cudzego
        //    procesu kasuje tylko „swojego" locka).
        $token = $now . ':' . bin2hex(random_bytes(6));
        if ($this->acquireLock($token, $now)) {
            $this->heldToken = $token;
            $this->logger->debug('gate lock przejęty', ['source' => $source]);
            return null;
        }
        return $this->refuse('login_busy', self::message('login_busy'));
    }

    /** Próba zdobycia locka + weryfikacja własności. */
    private function acquireLock(string $token, int $now): bool
    {
        if (!$this->settings->has(self::LOCK_KEY)) {
            $this->settings->set(self::LOCK_KEY, $token);
            if ($this->ownLock($token)) {
                return true;
            }
        }
        $held = (string) $this->settings->get(self::LOCK_KEY, '');
        $heldTs = (int) explode(':', $held)[0];
        if ($heldTs > 0 && ($now - $heldTs) < self::LOCK_TTL) {
            return false; // cudzy, świeży lock
        }
        // Lock wygasły (proces padł) — przejmij i zweryfikuj własność.
        $this->settings->delete(self::LOCK_KEY);
        $this->settings->set(self::LOCK_KEY, $token);
        return $this->ownLock($token);
    }

    private function ownLock(string $token): bool
    {
        return '' !== $token && (string) $this->settings->get(self::LOCK_KEY, '') === $token;
    }

    private function releaseLock(): void
    {
        if ('' !== $this->heldToken && $this->ownLock($this->heldToken)) {
            $this->settings->delete(self::LOCK_KEY);
        }
        $this->heldToken = '';
    }

    /**
     * Zamknięcie próby (ZAWSZE po begin() === null, także przy wyjątku).
     *
     * @param string $outcome 'ok' | 'reject' | 'infra' | 'none'.
     */
    public function end(string $outcome): void
    {
        $now = $this->clock->now();
        $this->releaseLock();

        if ('none' === $outcome) {
            return; // brak kontaktu z panelem — nic nie zmieniamy
        }
        if ('ok' === $outcome) {
            $this->settings->delete(self::REJECTS_KEY);
            $this->settings->delete(self::COOLDOWN_KEY);
            return;
        }
        if ('infra' === $outcome) {
            $this->settings->set(self::COOLDOWN_KEY, $now + self::INFRA_COOLDOWN);
            return;
        }

        // reject: escalating cooldown → blokada.
        $rejects = (int) $this->settings->get(self::REJECTS_KEY, 0) + 1;
        $this->settings->set(self::REJECTS_KEY, $rejects);

        if ($rejects >= self::BLOCK_AT) {
            $wasBlocked = (int) $this->settings->get(self::BLOCKED_KEY, 0) > $now;
            $this->settings->set(self::BLOCKED_KEY, $now + self::BLOCK_AUTO_S);
            $this->settings->delete(self::COOLDOWN_KEY);
            $this->logger->error('gate: blokada logowania', [
                'event' => 'blocked', 'rejects' => $rejects, 'auto_unblock_s' => self::BLOCK_AUTO_S,
            ]);
            if (!$wasBlocked) {
                $this->sendBlockedAlert($rejects);
            }
            return;
        }
        $idx = min($rejects, count(self::REJECT_COOLDOWNS)) - 1;
        $window = (int) self::REJECT_COOLDOWNS[$idx];
        $this->settings->set(self::COOLDOWN_KEY, $now + $window);
        $this->logger->error('gate: reject logowania', [
            'event' => 'reject', 'rejects' => $rejects, 'cooldown_s' => $window,
        ]);
    }

    /**
     * Alert (D6): blokada NIE może być cicha — mail + log.
     * Wyłączalne konfiguracją `gate.alerts` (false = bez maili).
     */
    private function sendBlockedAlert(int $rejects): void
    {
        if (!(bool) $this->settings->get('gate.alerts', true)) {
            return;
        }
        $until = (int) $this->settings->get(self::BLOCKED_KEY, 0);
        $body = implode("\n", [
            'Proteza API wstrzymała logowanie do panelu Apilo po ' . $rejects . ' odrzuconych próbach (lockout protection).',
            '',
            'Blokada do: ' . ($until ? gmdate('Y-m-d H:i:s', $until) . ' UTC (samoczynnie wygasa po 24 h)' : '—'),
            '',
            'Aby wrócić do normalnej pracy:',
            '1. najczęstsza przyczyna: zmienione hasło konta agenta w Apilo — zaktualizuj je w konfiguracji (apilo.ui_login / ui_password),',
            '2. odblokuj logowanie: ' . $this->unblockHint . ',',
            '3. auto-handshake sam odzyska sesję po poprawnym haśle.',
        ]);
        $sent = ('' !== $this->adminEmail && null !== $this->mailer)
            ? $this->mailer->send($this->adminEmail, '[Proteza API] Logowanie do panelu Apilo zablokowane', $body)
            : false;
        $this->logger->log($sent ? 'info' : 'error', 'gate: alert blokady', [
            'event' => 'alert_sent', 'success' => $sent,
        ]);
    }

    /** Kanoniczny komunikat dla kodu odmowy (REST /session/2fa). */
    public static function message(string $code): string
    {
        return match ($code) {
            'login_blocked' => 'Zbyt wiele odrzuconych prób logowania do Apilo — logowanie wstrzymane. Wymagane ręczne odblokowanie (albo samo po 24 h).',
            'login_busy'    => 'Trwa równoległa próba logowania — spróbuj ponownie za chwilę.',
            default          => 'Logowanie do Apilo wstrzymane po wcześniejszych próbach — spróbuj ponownie później.',
        };
    }

    /**
     * Odblokowanie po lockoucie (D6) — jedyny legalny powrót do normalnej
     * pracy (obok auto-po 24 h i sukcesu logowania). Alert tylko gdy
     * faktycznie było `blocked`.
     *
     * @param string $via 'manual' | 'rest' | 'panel' | 'cli'.
     */
    public function unblock(string $via = 'manual'): void
    {
        $before = $this->status();
        $this->settings->delete(self::BLOCKED_KEY);
        $this->settings->delete(self::REJECTS_KEY);
        $this->settings->delete(self::COOLDOWN_KEY);
        $this->logger->info('gate: odblokowanie', [
            'event' => 'unblocked', 'via' => $via,
            'was' => (string) ($before['reason'] ?? ''), 'rejects' => (int) ($before['rejects'] ?? 0),
        ]);

        if (!empty($before['blocked'])) {
            $this->sendUnblockAlert($via, $before);
        }
    }

    private function sendUnblockAlert(string $via, array $before): void
    {
        if (!(bool) $this->settings->get('gate.alerts', true)) {
            return;
        }
        $sent = ('' !== $this->adminEmail && null !== $this->mailer)
            ? $this->mailer->send(
                $this->adminEmail,
                '[Proteza API] Odblokowano logowanie do panelu Apilo',
                implode("\n", [
                    'Zdjęto blokadę logowania do Apilo (wcześniej: ' . (string) ($before['reason'] ?? '')
                        . ', odrzuceń: ' . (int) ($before['rejects'] ?? 0) . ').',
                    'Sposób: ' . $via . '.',
                    '',
                    'Auto-handshake sam odzyska sesję przy najbliższym szczycie (co 15 min), gdy hasło konta jest poprawne.',
                ])
            )
            : false;
        $this->logger->log($sent ? 'info' : 'error', 'gate: alert odblokowania', [
            'event' => 'unblock_alert_sent', 'via' => $via, 'success' => $sent,
        ]);
    }

    /**
     * Stan bramki — dla /session/status i panelu.
     *
     * `reason` = który z warunków zamyka bramkę (kod zgodny z 429 REST),
     * pre-check w HTTP odmawia po !allowed i musi wiedzieć JAKIE odmówił.
     *
     * @return array{allowed:bool, blocked:bool, rejects:int, cooldownUntil:int,
     *               nextAttemptAt:int, lockHeld:bool, posBusyUntil:int, reason:string}
     */
    public function status(): array
    {
        $now = $this->clock->now();
        $blockedUntil = (int) $this->settings->get(self::BLOCKED_KEY, 0);
        $cooldown = (int) $this->settings->get(self::COOLDOWN_KEY, 0);
        $lock = (string) $this->settings->get(self::LOCK_KEY, '');
        $lockTs = (int) explode(':', $lock)[0];
        $blocked = $blockedUntil > $now;
        $cooldown = ($cooldown > $now) ? $cooldown : 0;
        $lockHeld = $lockTs > 0 && ($now - $lockTs) < self::LOCK_TTL;

        $posUntil = 0;
        $posCode = '';
        if ('shared' === $this->mode()) {
            $posLock = (int) $this->settings->get(self::POS_LOCK_KEY, 0);
            if ($posLock > 0 && ($now - $posLock) < self::POS_LOCK_TTL) {
                $posUntil = $posLock + self::POS_LOCK_TTL;
                $posCode = 'login_busy';
            }
            $posFail = (int) $this->settings->get(self::POS_FAIL_KEY, 0);
            if ($posFail > 0 && ($now - $posFail) < self::POS_FAIL_COOLDOWN_S) {
                $failUntil = $posFail + self::POS_FAIL_COOLDOWN_S;
                if (0 === $posUntil || $failUntil < $posUntil) {
                    $posUntil = $failUntil;
                    $posCode = 'login_cooldown';
                }
            }
        }

        if ($blocked) {
            $next = $blockedUntil;
            $reason = 'login_blocked';
        } elseif ($cooldown > 0) {
            $next = $cooldown;
            $reason = 'login_cooldown';
        } elseif ($posUntil > 0) {
            $next = $posUntil;
            $reason = $posCode;
        } elseif ($lockHeld) {
            $next = $lockTs + self::LOCK_TTL;
            $reason = 'login_busy';
        } else {
            $next = 0;
            $reason = '';
        }

        return [
            'allowed'       => !$blocked && 0 === $cooldown && !$lockHeld && 0 === $posUntil,
            'blocked'       => $blocked,
            'rejects'       => (int) $this->settings->get(self::REJECTS_KEY, 0),
            'cooldownUntil' => $cooldown,
            'nextAttemptAt' => $next,
            'lockHeld'      => $lockHeld,
            'posBusyUntil'  => $posUntil,
            'reason'        => $reason,
        ];
    }

    /** Odmowa begin() — nextAttemptAt = kiedy wolno spróbować. */
    private function refuse(string $code, string $message): array
    {
        return [
            'code'          => $code,
            'message'       => $message,
            'nextAttemptAt' => (int) $this->status()['nextAttemptAt'],
        ];
    }

    private function mode(): string
    {
        $mode = (string) $this->settings->get('session.mode', 'shared');
        return in_array($mode, ['shared', 'own'], true) ? $mode : 'shared';
    }
}
