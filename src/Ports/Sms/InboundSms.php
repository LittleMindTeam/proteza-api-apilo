<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Sms;

/**
 * SMS odebrany przez webhook albo pull od dostawcy — kanon wejścia
 * warstwy OTP. Skąd przyszedł (webhook / tabela / API dostawcy) wie
 * tylko implementacja SmsSourceInterface.
 */
final class InboundSms
{
    public function __construct(
        public readonly string $from,
        public readonly string $text,
        public readonly int $receivedAt,
        public readonly string $source = 'webhook',
    ) {
    }
}
