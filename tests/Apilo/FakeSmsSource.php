<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use ProtezaApi\Ports\Sms\InboundSms;
use ProtezaApi\Ports\Sms\SmsSourceInterface;

/** Źródło SMS z ręcznie układaną listą wiadomości. */
final class FakeSmsSource implements SmsSourceInterface
{
    /** @var list<InboundSms> */
    private array $messages = [];

    public function add(string $from, string $text, int $receivedAt): void
    {
        $this->messages[] = new InboundSms($from, $text, $receivedAt, 'fake');
    }

    public function since(int $since): iterable
    {
        $out = [];
        foreach ($this->messages as $sms) {
            if ($sms->receivedAt >= $since) {
                $out[] = $sms;
            }
        }
        return $out;
    }
}
