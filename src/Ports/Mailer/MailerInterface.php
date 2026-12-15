<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Mailer;

/**
 * Powiadomienia e-mail (np. alert o blokadzie logowania w SessionGate).
 */
interface MailerInterface
{
    public function send(string $to, string $subject, string $body): bool;
}
