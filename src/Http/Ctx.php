<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

use ProtezaApi\Gate\Keepalive;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Http\Limits\RateLimiterInterface;
use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;

/**
 * Kontekst serwisu HTTP — wszystko, czego dotykają trasy i middleware,
 * zebrane w jednym miejscu (zamiast globali WP).
 *
 * Seamy domenowe (faza 5):
 *  - $twoFactor: fn(string $code): array{success:bool, code?:string,
 *    gateOutcome?:'ok'|'reject'|'infra'|'none', state?:string}
 *    — domknięcie 2FA przez panel; '' = auto-handshake z keepalive'u;
 *    null (niepodpięte) → 503 login_unavailable.
 *  - $probe: fn(): array{result:string, state:string} — sonda sesji na
 *    zachowanym jarze; null → 'not_configured'.
 *
 * $spawn: nieblokujące uruchomienie joba (loopback do
 * /internal/jobs/{id}/run) — false/brak = dispatch schodzi inline.
 *
 * Warstwa REST (faza 5b):
 *  - $rest: ApiloRest — proxy odczytów `/orders*`; null (niepodpięte)
 *    → trasy REST zwracają 503 apilo_rest_unavailable.
 *  - $maps: array<string, MapCache> — słowniki pod trasy
 *    /orders/statuses|payment-types|tags|documents/map;
 *    klucze: statuses, payment, tags, docTypes.
 *
 * Warstwa SMS (faza 6):
 *  - $sms: SmsSourceInterface — skrzynka webhooka (trasa
 *    POST /webhook/sms dopisuje, most 2FA czyta przez since());
 *    null (niepodpięte) → webhook zwraca 503 sms_bridge_unavailable.
 */
final class Ctx
{
    /**
     * @param callable|null $twoFactor seam 2FA — patrz klasa wyżej.
     * @param callable|null $probe      seam sondy sesji.
     * @param callable|null $spawn      nieblokujący spawn joba (loopback).
     */
    public function __construct(
        public readonly SettingsInterface $settings,
        public readonly ClockInterface $clock,
        public readonly JobRepository $jobs,
        public readonly JobRunner $runner,
        public readonly SessionGate $gate,
        public readonly Keepalive $keepalive,
        public readonly SessionStore $store,
        public readonly RateLimiterInterface $limiter,
        public readonly LoggerInterface $logger,
        public readonly string $secret,
        public readonly string $internalSecret,
        public $twoFactor = null,
        public $probe = null,
        public $spawn = null,
        public $rest = null,
        public $maps = null,
        public $sms = null,
    ) {
    }
}
