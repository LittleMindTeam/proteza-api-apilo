<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

/** Fixture'y HTML panelu Apilo — skrajne przypadki ścian. */
final class PanelFixtures
{
    /** Strona logowania: CSRF + formularz hasła. */
    public static function loginPage(string $csrf = 'csrf-login'): string
    {
        return '<html><body><form method="post" action="/authorization/check/">'
            . '<input type="hidden" name="_csrf_token" value="' . $csrf . '" />'
            . '<input type="text" name="_username" />'
            . '<input type="password" name="_password" />'
            . '</form></body></html>';
    }

    /** Ściana 2FA: formularz OTP + pola sesji. */
    public static function twofaPage(string $csrf = 'csrf-2fa', string $auth = 'auth-1', string $trusted = ''): string
    {
        $trustedField = '' !== $trusted
            ? '<input type="hidden" name="_trusted" value="' . $trusted . '" />'
            : ''; // niezaznaczony checkbox nie wysyła value
        return '<html><body><form method="post" action="/authorization/2fa_check/">'
            . '<input type="text" name="_auth_code" />'
            . '<input type="hidden" name="_csrf_token" value="' . $csrf . '" />'
            . '<input type="hidden" name="_auth" value="' . $auth . '" />'
            . $trustedField
            . '<input type="checkbox" name="_trusted" />'
            . '</form></body></html>';
    }

    /** Zalogowany panel — bez markerów login/2FA. */
    public static function dashboard(): string
    {
        return '<html><body><h1>Panel Apilo</h1><table class="orders"></table></body></html>';
    }
}
