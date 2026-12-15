<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use ProtezaApi\Ports\Sms\SmsSourceInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Most 2FA panelu Apilo ↔ skrzynka SMS (port z wtyczki SmsOtpBridge).
 *
 * Zamiast transjenta WP + tabeli lm-sms + pull-inboxu wtyczki: JEDNO
 * źródło prawdy — `SmsSourceInterface::since()` (webhook / pull / stara
 * tabela — co wybierze integrujący). Most tylko filtruje i wybiera
 * najnowszy świeży kod:
 *
 *   - filtr nadawcy (`sms.sender`, domyślnie „Apilo"),
 *   - wąski wzorzec treści (`sms.code_pattern`,
 *     „kod weryfikacyjny to NNNNNN") — nie łapiemy OTP z innych SMS-ów,
 *   - świeżość `sms.max_age_seconds` (300 s — OTP Apilo żyje < 8 min),
 *   - tolerancja CODE_SKEW (15 s) na wyprzedzenie triggera przez webhook.
 *
 * Kod STARSZY niż `since - CODE_SKEW` jest pomijany: stary, ale świeży
 * kod z poprzedniej próby wygrywałby wyścig z nadjeżdżającym SMS-em
 * (Apilo: invalid_code + palony cooldown bramki).
 */
final class SmsOtpBridge
{
    /** Tolerancja (s) względem chwili startu próby 2FA. */
    public const CODE_SKEW = 15;

    /** Interwał odpytywania źródła w pętli czekania (ms). */
    public const POLL_MS = 500;

    public function __construct(
        private readonly SmsSourceInterface $source,
        private readonly SettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @return string Nadawca SMS z kodem panelu. */
    public function sender(): string
    {
        return (string) $this->settings->get('sms.sender', 'Apilo');
    }

    /** @return string Wzorzec treści z grupą 1 na 6-cyfrowy kod. */
    public function pattern(): string
    {
        $pattern = (string) $this->settings->get('sms.code_pattern', '');
        return '' !== $pattern ? $pattern : '/kod\s+weryfikacyjny\s+to\s*(\d{6})\b/iu';
    }

    public function maxAge(): int
    {
        return max(1, (int) $this->settings->get('sms.max_age_seconds', 300));
    }

    /**
     * Wyciąga 6-cyfrowy kod z treści SMS od Apilo ('' = to nie jest nasz kod).
     */
    public function extractCode(string $from, string $text): string
    {
        $sender = $this->sender();
        if ('' === $sender || false === stripos($from, $sender)) {
            return '';
        }
        if (!preg_match($this->pattern(), $text, $m)) {
            return '';
        }
        return (string) $m[1];
    }

    /**
     * Czeka na świeży kod Apilo, odpytując źródło co POLL_MS.
     *
     * @param int $timeout sekundy oczekiwania (0 = jeden strzał).
     * @param int $since   chwila startu próby 2FA (0 = bez filtru).
     * @return array{code:string, at:int}|null null = timeout.
     */
    public function waitForCode(int $timeout, int $since = 0): ?array
    {
        $deadline = microtime(true) + max(0, $timeout);
        do {
            $best = $this->bestCode($since);
            if (null !== $best) {
                $this->logger->info('most SMS: kod odebrany', ['age' => $this->clock->now() - (int) $best['at']]);
                return $best;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->clock->sleepMs(self::POLL_MS);
        } while (true);

        $this->logger->error('most SMS: timeout', ['timeout' => $timeout, 'since' => $since]);
        return null;
    }

    /**
     * Jeden przebieg skanu: najnowszy świeży kod >= since - CODE_SKEW.
     *
     * @return array{code:string, at:int}|null
     */
    public function bestCode(int $since = 0): ?array
    {
        $now = $this->clock->now();
        $min = $since > 0 ? max(0, $since - self::CODE_SKEW) : 0;

        $best = null;
        foreach ($this->source->since($min) as $sms) {
            $code = $this->extractCode($sms->from, $sms->text);
            if ('' === $code) {
                continue;
            }
            $at = $sms->receivedAt;
            // świeżość: nie starszy niż max_age, nie z przyszłości (>60 s)
            if ($at < $now - $this->maxAge() || $at > $now + 60) {
                continue;
            }
            if (null === $best || $at > $best['at']) {
                $best = ['code' => $code, 'at' => $at];
            }
        }
        return $best;
    }
}
