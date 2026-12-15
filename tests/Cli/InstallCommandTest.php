<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Cli;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Cli\InstallCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `proteza install` przy niedostępnej bazie musi dać czytelną polską
 * podpowiedź (dsn/user/pass + czy MySQL działa), a nie surowy SQLSTATE —
 * świeży developer bez MySQL-a nie wie, co zrobić dalej.
 */
final class InstallCommandTest extends TestCase
{
    private string $configFile;

    private string|false $oldConfig;

    protected function setUp(): void
    {
        $this->configFile = sys_get_temp_dir() . '/proteza-install-test-' . getmypid() . '.php';
        file_put_contents($this->configFile, <<<'PHP'
<?php
return [
    'storage' => [
        // Port 1 na localhost = connection refused (szybkie, bez MySQL).
        'dsn'            => 'mysql:host=127.0.0.1;port=1;dbname=proteza;charset=utf8mb4',
        'user'           => 'nobody',
        'pass'           => 'wrong',
        'jobs_table'     => 'proteza_jobs',
        'settings_table' => 'proteza_settings',
    ],
];
PHP);
        $this->oldConfig = getenv('PROTEZA_CONFIG');
        putenv('PROTEZA_CONFIG=' . $this->configFile);
    }

    protected function tearDown(): void
    {
        if (false === $this->oldConfig || null === $this->oldConfig) {
            putenv('PROTEZA_CONFIG');
        } else {
            putenv('PROTEZA_CONFIG=' . $this->oldConfig);
        }
        @unlink($this->configFile);
    }

    public function testConnectionFailureGivesHintInsteadOfRawSqlstate(): void
    {
        $tester = new CommandTester(new InstallCommand());
        $code = $tester->execute([]);
        $out = $tester->getDisplay();

        self::assertSame(1, $code, 'FAILURE przy braku połączenia — bez crasha');
        self::assertStringContainsString('Nie udało się połączyć z bazą', $out);
        self::assertStringContainsString('Sprawdź storage.dsn', $out);
        self::assertStringContainsString('PROTEZA_DB_DSN', $out, 'podpowiedź prowadzi też do env');
        self::assertStringNotContainsString('InstallCommand.php', $out, 'bez ścieżek plików w wyjściu');
    }
}
