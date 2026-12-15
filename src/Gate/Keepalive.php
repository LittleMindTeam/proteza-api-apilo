<?php

declare(strict_types=1);

namespace ProtezaApi\Gate;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Keep-alive sesji panelu (port z wtyczki: Session/Keepalive.php).
 *
 * W wtyczce dwa triggerzy (on-request + WP-Cron 15 min), bo cron bywa
 * martwy. Tu zostaje RDZEŃ okien i auto-handshake — triggerem jest
 * serwer HTTP / worker / scheduler z fazy 6:
 *
 *  - sonda co 900 s (`probeDue`/`touchProbe`) — sonda = GET strony panelu
 *    na zachowanym jarze (zero logowań, ZERO SMS);
 *  - auto-handshake nie częściej niż co 900 s (`maybeHandshake`) — gdy
 *    sonda zwróci `dead`, pełny handshake 2FA ZAWSZE przez SessionGate
 *    (lock single-flight, escalating cooldown, blocked od 4. reject);
 *  - heartbeat: żywy log `session_alive` maksymalnie raz na godzinę —
 *    martwy stan logowany zawsze.
 *
 * Seam: zamiast bezpośredniego ApiloClient wołamy callabla
 * `handshaker(): array{success:bool, code?:string}` — domena Apilo
 * podpina się w fazie 5.
 */
final class Keepalive
{
    public const PROBE_INTERVAL = 900;
    public const HANDSHAKE_INTERVAL = 900;
    public const HEARTBEAT_INTERVAL = 3600;

    public function __construct(
        private readonly SettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Flaga systemowa — bez keepalive'u sonda ani handshake nie ruszają. */
    public function enabled(): bool
    {
        return (bool) $this->settings->get('keepalive.enabled', true);
    }

    /** Czy sonda jest due (minął interwał od ostatniej rezerwacji)? */
    public function probeDue(): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        return ($this->clock->now() - (int) $this->settings->get('keepalive.last_probe', 0))
            >= self::PROBE_INTERVAL;
    }

    /** Rezerwacja okna sondy — PRZED strzałem (wzorzec touch_fire). */
    public function touchProbe(): void
    {
        $this->settings->set('keepalive.last_probe', $this->clock->now());
    }

    /** Czy auto-handshake jest due (nie częściej niż raz na 15 min)? */
    public function handshakeDue(): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        return ($this->clock->now() - (int) $this->settings->get('keepalive.last_handshake', 0))
            >= self::HANDSHAKE_INTERVAL;
    }

    /** Rezerwacja okna handshakeu — WYWOŁYWAĆ przed próbą. */
    public function touchHandshake(): void
    {
        $this->settings->set('keepalive.last_handshake', $this->clock->now());
    }

    /**
     * Czy wolno teraz zalogować żywej sesji do logu (heartbeat max 1/h)?
     * Zwraca true i odświeża zegar; false = pomijamy wpis.
     */
    public function allowHeartbeat(): bool
    {
        if (($this->clock->now() - (int) $this->settings->get('keepalive.last_heartbeat', 0))
            < self::HEARTBEAT_INTERVAL
        ) {
            return false;
        }
        $this->settings->set('keepalive.last_heartbeat', $this->clock->now());
        return true;
    }

    /**
     * Auto-handshake, gdy sesja padła (`dead`).
     *
     * Cała protekcja (lock, cooldowny, licznik reject, okno POS) siedzi
     * w SessionGateie PO STRONIE handshakera — tu dokładamy tylko własny
     * interwał, żeby ręczne/wielokrotne wołanie nie mnożyło SMS-ów.
     *
     * @param string   $live      Wynik sondy: 'alive' | 'dead'.
     * @param callable $handshaker fn(): array{success:bool, code?:string}
     * @return array{attempted:bool, live:string, code?:string, success?:bool}
     */
    public function maybeHandshake(string $live, callable $handshaker): array
    {
        if ('dead' !== $live) {
            return ['attempted' => false, 'live' => $live];
        }
        if (!$this->handshakeDue()) {
            return ['attempted' => false, 'live' => $live, 'code' => 'throttled'];
        }
        $this->touchHandshake(); // przed próbą — kolejne wywołanie nie wyśle SMS

        $this->logger->info('keepalive: handshake_start');
        $result = $handshaker();
        $ok = !empty($result['success']);
        $code = (string) ($result['code'] ?? ($ok ? '' : 'apilo_2fa_failed'));
        $this->logger->log($ok ? 'info' : 'error', 'keepalive: handshake', [
            'event' => 'handshake', 'success' => $ok, 'code' => $code,
        ]);
        return [
            'attempted' => true,
            'live'      => $live,
            'success'   => $ok,
            'code'      => $code,
        ];
    }
}
