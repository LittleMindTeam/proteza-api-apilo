<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Mailer;

use ProtezaApi\Ports\Mailer\MailerInterface;

/**
 * Mailer na natywnej mail() — alerty SessionGate (blokada logowania).
 *
 * Minimalny i przenośny: bez zależności, bez kolejki SMTP. Nagłówek
 * From adresowany przez `mail.from` z konfiguracji, temat kodowany
 * RFC 2047 (mb_encode_mimeheader), żeby polskie znaki przeżyły
 * nagłówek MIME. Treść prosta tekstowa (UTF-8) z nagłówkiem Content-Type.
 *
 * Zwraca dokładnie to, co mail() — false = nie wysłane (SessionGate
 * tylko loguje wynik, nie blokuje decyzji o bramce).
 */
final class NativeMailer implements MailerInterface
{
    /** @param string $from 'Proteza API <noreply@domena>' albo sam adres */
    public function __construct(private readonly string $from = 'proteza@localhost')
    {
    }

    public function send(string $to, string $subject, string $body): bool
    {
        if ('' === $to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $headers = implode("\r\n", [
            'From: ' . $this->from,
            'Reply-To: ' . $this->from,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ]);

        // Temat z polskimi znakami musi być zakodowany RFC 2047.
        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', '', "\r\n ");

        return @mail($to, $encodedSubject, $body, $headers);
    }
}
