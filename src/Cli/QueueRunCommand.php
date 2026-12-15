<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `proteza queue:run <id>` — wykonaj jedno zadanie w tej chwili. */
#[AsCommand(name: 'queue:run', description: 'Wykonuje jedno zadanie z kolejki (po id)')]
final class QueueRunCommand extends BootedCommand
{
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Identyfikator joba (apa_… / uuid)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->ctx();
        $id = (string) $input->getArgument('id');

        $state = $ctx->runner->run($id);
        if (null === $state) {
            $output->writeln("<error>nie znaleziono joba: $id</error>");
            return self::FAILURE;
        }

        $output->writeln(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
        return 'failed' === ($state['state'] ?? '') ? self::FAILURE : self::SUCCESS;
    }
}
