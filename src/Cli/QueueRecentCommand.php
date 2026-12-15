<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** `proteza queue:recent` — ostatnie joby (diagnostyka bez HTTP). */
#[AsCommand(name: 'queue:recent', description: 'Ostatnie zadania z kolejki')]
final class QueueRecentCommand extends BootedCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Ile wierszy', '25')
            ->addOption('state', null, InputOption::VALUE_REQUIRED, 'Filtr: queued|running|done|failed', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->ctx();
        $rows = $ctx->jobs->recent(max(1, (int) $input->getOption('limit')), (string) $input->getOption('state'));

        if ([] === $rows) {
            $output->writeln('<comment>brak zadań</comment>');
            return self::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['id', 'operation', 'order_id', 'state', 'attempts', 'created_at']);
        foreach ($rows as $row) {
            $table->addRow([
                (string) ($row['id'] ?? ''),
                (string) ($row['operation'] ?? ''),
                (string) ($row['order_id'] ?? ''),
                (string) ($row['state'] ?? ''),
                (string) ($row['attempts'] ?? ''),
                (string) ($row['created_at'] ?? ''),
            ]);
        }
        $table->render();
        return self::SUCCESS;
    }
}
