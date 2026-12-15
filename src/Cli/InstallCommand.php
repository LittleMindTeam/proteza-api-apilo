<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use ProtezaApi\Bootstrap;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Storage\PdoStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `proteza install` — DDL obu tabel (kolejka + ustawienia KV).
 * Idempotentne (CREATE TABLE IF NOT EXISTS).
 */
#[AsCommand(name: 'install', description: 'Tworzy tabele protezy (kolejka + ustawienia) w bazie z config/storage.dsn')]
final class InstallCommand extends BootedCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = Bootstrap::config();
        $dsn = (string) ($config['storage']['dsn'] ?? '');
        if ('' === $dsn) {
            $output->writeln('<error>storage.dsn pusty — nie ma czego instalować (tryb ArrayStorage).</error>');
            return self::FAILURE;
        }

        try {
            $pdo = new \PDO(
                $dsn,
                (string) ($config['storage']['user'] ?? ''),
                (string) ($config['storage']['pass'] ?? ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );

            $jobsTable = (string) ($config['storage']['jobs_table'] ?? 'proteza_jobs');
            $settingsTable = (string) ($config['storage']['settings_table'] ?? 'proteza_settings');

            (new PdoStorage($pdo, $jobsTable))->install();
            $output->writeln("<info>tabela zadań:</info> `$jobsTable`");

            PdoSettings::installTo($pdo, $settingsTable);
            $output->writeln("<info>tabela ustawień:</info> `$settingsTable`");
        } catch (\PDOException $e) {
            // Surowy SQLSTATE nic nie mówi devowi — dajemy diagnozę.
            $output->writeln('<error>Nie udało się połączyć z bazą: ' . $e->getMessage() . '</error>');
            $output->writeln('<comment>Sprawdź storage.dsn / storage.user / storage.pass w config/proteza.php'
                . ' (albo env PROTEZA_DB_DSN / PROTEZA_DB_USER / PROTEZA_DB_PASS)'
                . ' i czy serwis MySQL działa. Domyślny przykład: mysql:host=127.0.0.1;dbname=proteza, user proteza.</comment>');
            return self::FAILURE;
        }

        $output->writeln('<comment>Gotowe (idempotentne — ponowne uruchomienie nic nie psuje).</comment>');
        return self::SUCCESS;
    }
}
