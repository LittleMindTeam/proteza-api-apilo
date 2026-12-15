<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use ProtezaApi\Bootstrap;
use ProtezaApi\Http\Ctx;
use Symfony\Component\Console\Command\Command;

/**
 * Baza komend CLI — leniwe złożenie Ctx z Bootstrap (jedna konfiguracja
 * PROTEZA_CONFIG / config/proteza.php dla CLI i HTTP).
 */
abstract class BootedCommand extends Command
{
    private static ?Ctx $ctx = null;

    private static ?bool $volatile = null;

    protected function ctx(): Ctx
    {
        return self::$ctx ??= Bootstrap::boot(Bootstrap::config());
    }

    /** true = storage.dsn pusty (ArrayStorage, stan per proces). */
    protected function volatile(): bool
    {
        // Cache: wczytywanie configu ponownie = drugi side-effect getenv
        // w pliku konfiguracyjnym przy każdym wywołaniu.
        return self::$volatile ??= ''
            === (string) (Bootstrap::config()['storage']['dsn'] ?? '');
    }
}
