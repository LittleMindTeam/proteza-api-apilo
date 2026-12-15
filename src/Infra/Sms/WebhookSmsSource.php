<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Sms;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
use ProtezaApi\Ports\Sms\InboundSms;
use ProtezaApi\Ports\Sms\SmsSourceInterface;

/**
 * Źródło SMS z webhooka — implementacja SmsSourceInterface dla
 * sterownika `sms.driver=webhook`.
 *
 * Skrzynka (ring buffer) mieszka w settings KV pod kluczem `sms.inbox`:
 * lista wpisów {from, text, at, source} najstarsze→najnowsze, przycięta
 * do `sms.inbox_max` (domyślnie 100). To ten sam magazyn co stan sesji —
 * przeżywa restart procesu (PdoSettings) i wystarcza na kilka godzin
 * prób 2FA (OTP żyje minutami, ring 100 wpisów = zapas na dni).
 *
 * Odczyt `since()` zwraca tylko wpisy >= $since — SmsOtpBridge filtruje
 * dalej (wzorzec, nadawca, świeżość), więc źródło jest głupie i szybkie:
 * zero reguł domenowych tutaj.
 */
final class WebhookSmsSource implements SmsSourceInterface
{
    public const INBOX_KEY = 'sms.inbox';
    public const DEFAULT_MAX = 100;

    public function __construct(
        private readonly LockableSettingsInterface $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return int Pojemność skrzynki (sms.inbox_max). */
    public function cap(): int
    {
        return max(1, (int) $this->settings->get('sms.inbox_max', self::DEFAULT_MAX));
    }

    /**
     * Dopisuje SMS do skrzynki (wywoływane przez trasę webhooka).
     *
     * Read-modify-write pod lockiem `sms.inbox` (LockableSettingsInterface):
     * dwa równoległe webhooki (typowe: dwa SMS-y w trakcie jednej próby
     * 2FA) nadpisałyby się nawzajem i przegrany kod = timeout 2FA.
     * Pod lockiem odczyt jest zawsze świeży (refresh w locked()).
     *
     * @return int Pozycja SMS-a w skrzynce (0 = najstarszy).
     */
    public function push(string $from, string $text, ?int $receivedAt = null): int
    {
        return (int) $this->settings->locked(
            self::INBOX_KEY,
            function () use ($from, $text, $receivedAt): int {
                $inbox = $this->inbox();
                $inbox[] = [
                    'from'   => $from,
                    'text'   => $text,
                    'at'     => $receivedAt ?? $this->clock->now(),
                    'source' => 'webhook',
                ];

                // Ring buffer: przycinamy od przodu (najstarsze wypadają).
                $cap = $this->cap();
                if (count($inbox) > $cap) {
                    $inbox = array_slice($inbox, -$cap);
                }

                $this->settings->set(self::INBOX_KEY, $inbox);
                return count($inbox) - 1;
            },
            5,
        );
    }

    public function since(int $since): iterable
    {
        $out = [];
        foreach ($this->inbox() as $row) {
            if ((int) ($row['at'] ?? 0) >= $since) {
                $out[] = new InboundSms(
                    (string) ($row['from'] ?? ''),
                    (string) ($row['text'] ?? ''),
                    (int) ($row['at'] ?? 0),
                    (string) ($row['source'] ?? 'webhook'),
                );
            }
        }
        return $out;
    }

    /** @return list<array{from:string, text:string, at:int, source:string}> */
    private function inbox(): array
    {
        $raw = $this->settings->get(self::INBOX_KEY, []);
        if (!is_array($raw)) {
            return [];
        }
        return array_values($raw);
    }
}
