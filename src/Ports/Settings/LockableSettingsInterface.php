<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Settings;

/**
 * Ustawienia z ekskluzywnym lockiem na klucz — pod `locked()` wykonywany
 * jest read-modify-write (np. dopisanie SMS-a do ring buffera): bez locka
 * dwa równoległe requesty nadpisałyby się nawzajem i kod 2FA by ginął.
 *
 * Implementacje: PdoSettings (MySQL GET_LOCK na połączeniu), ArraySettings
 * (jeden proces — pass-through).
 */
interface LockableSettingsInterface extends SettingsInterface
{
    /**
     * Wykonuje $fn pod wyłącznym lockiem $lockKey; zwraca wynik $fn.
     *
     * @param int $timeoutSeconds ile sekund czekać na lock (0 = natychmiast).
     * @throws \RuntimeException gdy locka nie zdobyto (inny proces trzyma).
     */
    public function locked(string $lockKey, callable $fn, int $timeoutSeconds = 5): mixed;
}
