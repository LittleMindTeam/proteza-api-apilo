<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Settings;

/**
 * Konfiguracja i sekrety systemu.
 *
 * Klucze z kropką = ścieżka zagnieżdżona, np. `features.document`,
 * `sms.sender`, `apilo.panel_base` (odpowiednik opcji WP w wtyczce).
 * Sekrety (Bearer, sekret webhooka SMS) TEŻ tu mieszkają — implementacja
 * decyduje, czy wartość idzie do pliku, env czy tabeli.
 */
interface SettingsInterface
{
    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function has(string $key): bool;

    public function delete(string $key): void;
}
