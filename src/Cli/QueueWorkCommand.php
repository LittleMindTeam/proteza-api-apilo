<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `proteza queue:work` — pętla workera: sweep (odbieranie queued/stale)
 * + sen. Sieć bezpieczeństwa dla loopbacka — cron to przyspieszenie,
 * nie jedyny mechanizm (wzorzec z wtyczki: WP-Cron bywa martwy).
 *
 * Uruchomienie: `php bin/proteza queue:work --once` (test) albo
 * `php bin/proteza queue:work` pod systemd/supervisord.
 */
#[AsCommand(name: 'queue:work', description: 'Pętla workera: sweep kolejki i wykonanie zadań')]
final class QueueWorkCommand extends BootedCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('once', 'o', InputOption::VALUE_NONE, 'Jeden przebieg (bez pętli)')
            ->addOption('sleep', 's', InputOption::VALUE_REQUIRED, 'Sen między przebiegami (s)', '2')
            ->addOption('max', 'm', InputOption::VALUE_REQUIRED, 'Maks. przebiegów (0 = bez końca)', '0')
            ->addOption('queued', null, InputOption::VALUE_REQUIRED, 'Ile queued odbierać na przebieg', '5')
            ->addOption('running', null, InputOption::VALUE_REQUIRED, 'Ile stale running odzyskiwać na przebieg', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->ctx();
        if ($this->volatile()) {
            $output->writeln('<comment>UWAGA: storage.dsn pusty (ArrayStorage) — stan żyje tylko w tym procesie.</comment>');
        }

        $sleep = max(0, (int) $input->getOption('sleep'));
        $max = max(0, (int) $input->getOption('max'));
        $queued = max(1, (int) $input->getOption('queued'));
        $running = max(1, (int) $input->getOption('running'));

        $pass = 0;
        while (true) {
            ++$pass;
            $done = $ctx->runner->sweep($queued, $running);
            if ($done > 0) {
                $output->writeln(sprintf('<info>przebieg %d:</info> wykonano %d zadań', $pass, $done));
            }
            if ($input->getOption('once')) {
                break;
            }
            if ($max > 0 && $pass >= $max) {
                break;
            }
            sleep($sleep);
        }

        return self::SUCCESS;
    }
}
