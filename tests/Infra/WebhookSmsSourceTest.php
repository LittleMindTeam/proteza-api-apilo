<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Sms\WebhookSmsSource;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

final class WebhookSmsSourceTest extends TestCase
{
    private ArraySettings $settings;
    private FakeClock $clock;
    private WebhookSmsSource $source;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings([]);
        $this->clock = new FakeClock(1_700_000_000);
        $this->source = new WebhookSmsSource($this->settings, $this->clock);
    }

    public function testPushAndSinceRoundTrip(): void
    {
        $this->source->push('+48500111222', 'kod weryfikacyjny to 123456');
        $this->clock->advance(30);
        $this->source->push('+48500111222', 'kod weryfikacyjny to 654321');

        $all = iterator_to_array($this->source->since(0), false);
        self::assertCount(2, $all);
        self::assertSame('kod weryfikacyjny to 123456', $all[0]->text);
        self::assertSame('kod weryfikacyjny to 654321', $all[1]->text);
        self::assertSame(1_700_000_000, $all[0]->receivedAt);
        self::assertSame(1_700_000_030, $all[1]->receivedAt);
        self::assertSame('webhook', $all[0]->source);

        // Filtrowanie po czasie: tylko drugi SMS.
        $late = iterator_to_array($this->source->since(1_700_000_015), false);
        self::assertCount(1, $late);
        self::assertStringEndsWith('654321', $late[0]->text);
    }

    public function testExplicitReceivedAtOverridesClock(): void
    {
        $this->source->push('+48111', 'tekst', 1_699_999_000);
        $all = iterator_to_array($this->source->since(0), false);
        self::assertSame(1_699_999_000, $all[0]->receivedAt);
    }

    public function testRingBufferTrimsOldestToCap(): void
    {
        $this->settings->set('sms.inbox_max', 3);
        foreach (range(1, 5) as $i) {
            $this->source->push('+48111', 'sms-' . $i, 1_700_000_000 + $i);
        }

        $all = iterator_to_array($this->source->since(0), false);
        self::assertCount(3, $all, 'ring buffer przycięty do sms.inbox_max');
        self::assertSame('sms-3', $all[0]->text, 'wypadły sms-1 i sms-2');
        self::assertSame('sms-5', $all[2]->text);
    }

    public function testCapDefaultsTo100AndIsAtLeastOne(): void
    {
        self::assertSame(100, $this->source->cap());
        $this->settings->set('sms.inbox_max', 0);
        self::assertSame(1, $this->source->cap(), 'cap nie może być < 1');
    }

    public function testEmptyOrCorruptInboxReadsAsEmpty(): void
    {
        self::assertSame([], iterator_to_array($this->source->since(0), false));
        $this->settings->set(WebhookSmsSource::INBOX_KEY, 'zepsute-dane');
        self::assertSame([], iterator_to_array($this->source->since(0), false), 'uszkodzony wpis = pusta skrzynka, nie crash');
    }

    public function testInboxSurvivesThroughSettingsPersistence(): void
    {
        // Nowa instancja źródła na tych samych ustawieniach = nowy proces.
        $this->source->push('+48500111222', 'kod weryfikacyjny to 999999');
        $fresh = new WebhookSmsSource($this->settings, $this->clock);

        $all = iterator_to_array($fresh->since(0), false);
        self::assertCount(1, $all);
        self::assertStringContainsString('999999', $all[0]->text);
    }
}
