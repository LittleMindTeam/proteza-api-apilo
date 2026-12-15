<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/** Most SMS: filtr nadawcy, wzorzec, świeżość, filtr since (CODE_SKEW). */
final class SmsOtpBridgeTest extends TestCase
{
    private ArraySettings $settings;
    private FakeClock $clock;
    private FakeSmsSource $source;
    private SmsOtpBridge $bridge;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings(['sms' => ['sender' => 'Apilo']]);
        $this->clock = new FakeClock();
        $this->source = new FakeSmsSource();
        $this->bridge = new SmsOtpBridge($this->source, $this->settings, $this->clock);
    }

    public function testExtractCodeMatchesNarrowPattern(): void
    {
        self::assertSame('123456', $this->bridge->extractCode('Apilo', 'Kod weryfikacyjny to 123456. Nie udostępniaj go.'));
        self::assertSame('123456', $this->bridge->extractCode('Apilo Polska', 'kod weryfikacyjny to 123456'));
    }

    public function testExtractCodeRejectsOtherSendersAndTexts(): void
    {
        // inny nadawca (np. OTP banku na tej samej skrzynce)
        self::assertSame('', $this->bridge->extractCode('BankXYZ', 'Kod weryfikacyjny to 123456'));
        // inna treść
        self::assertSame('', $this->bridge->extractCode('Apilo', 'Twoje zamówienie 123456 zostało przyjęte'));
        // za dużo cyfr
        self::assertSame('', $this->bridge->extractCode('Apilo', 'kod weryfikacyjny to 123456789'));
    }

    public function testCustomPatternAndSenderFromSettings(): void
    {
        $this->settings->set('sms.sender', 'LittleOTP');
        $this->settings->set('sms.code_pattern', '/pin:\s*(\d{6})\b/iu');

        self::assertSame('654321', $this->bridge->extractCode('LittleOTP', 'pin: 654321'));
        self::assertSame('', $this->bridge->extractCode('Apilo', 'pin: 654321'));
    }

    public function testBestCodePicksNewestFreshCode(): void
    {
        $now = $this->clock->now();
        $this->source->add('Apilo', 'kod weryfikacyjny to 111111', $now - 100);
        $this->source->add('Apilo', 'kod weryfikacyjny to 222222', $now - 5);
        $this->source->add('Inny', 'kod weryfikacyjny to 999999', $now - 1);

        $best = $this->bridge->bestCode();

        self::assertNotNull($best);
        self::assertSame('222222', $best['code'], 'najnowszy ŚWIEŻY kod wygrywa');
    }

    public function testBestCodeSkipsStaleAndFuture(): void
    {
        $now = $this->clock->now();
        // starszy niż max_age (300 s) → odrzucony
        $this->source->add('Apilo', 'kod weryfikacyjny to 111111', $now - 301);
        // z przyszłości (>60 s) → odrzucony
        $this->source->add('Apilo', 'kod weryfikacyjny to 222222', $now + 120);

        self::assertNull($this->bridge->bestCode());
    }

    public function testSinceFilterRejectsOlderThanSkew(): void
    {
        $now = $this->clock->now();
        // kod z poprzedniej próby: starszy niż since - 15 → pomijany
        $this->source->add('Apilo', 'kod weryfikacyjny to 111111', $now - 60);

        self::assertNull($this->bridge->bestCode($now), 'stary kod nie wygra wyścigu z nadjeżdżającym');

        // mieści się w tolerancji skew → dopuszczony
        $this->source->add('Apilo', 'kod weryfikacyjny to 222222', $now - 10);
        $best = $this->bridge->bestCode($now);
        self::assertSame('222222', $best['code']);
    }

    public function testWaitForCodeReturnsImmediatelyWhenPresent(): void
    {
        $now = $this->clock->now();
        $this->source->add('Apilo', 'kod weryfikacyjny to 444555', $now - 2);

        $hit = $this->bridge->waitForCode(25, 0);

        self::assertNotNull($hit);
        self::assertSame('444555', $hit['code']);
    }

    public function testWaitForCodeTimesOut(): void
    {
        self::assertNull($this->bridge->waitForCode(0, 0), 'puste źródło = timeout');
    }
}
