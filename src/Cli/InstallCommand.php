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

        $output->writeln('<comment>Gotowe (idempotentne — ponowne uruchomienie nic nie psuje).</comment>');
        return self::SUCCESS;
    }
}
