<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Support;

use ProtezaApi\Ports\Mailer\MailerInterface;

/** Przechwytuje maile — testy alertów bramki (bez faktycznego SMTP). */
final class FakeMailer implements MailerInterface
{
    /** @var list<array{to:string,subject:string,body:string}> */
    public array $sent = [];

    public function send(string $to, string $subject, string $body): bool
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        return true;
    }
}
