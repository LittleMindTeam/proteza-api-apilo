<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `proteza maps:refresh [name]` — wymuszone pobranie słowników Apilo
 * (bez nazwy: wszystkie cztery). Przy błędzie upstreama wraca kopia
 * długoterminowa — komunikat mówi, co się dzieje.
 */
#[AsCommand(name: 'maps:refresh', description: 'Wymusza odświeżenie słowników Apilo (status/payment/tags/docTypes)')]
final class MapsRefreshCommand extends BootedCommand
{
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'Jeden słownik: statuses|payment|tags|docTypes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->ctx();
        $only = (string) ($input->getArgument('name') ?? '');
        $names = '' === $only ? array_keys((array) $ctx->maps) : [$only];

        // Pusty kontekst (brak map w bootcie) = porażka, nie SUCCESS —
        // inaczej cron/operator widziałby „OK" bez jednego wyjścia.
        if ([] === $names) {
            $output->writeln('<error>brak słowników w kontekście — sprawdź konfigurację (features/maps)</error>');
            return self::FAILURE;
        }

        $failed = 0;
        foreach ($names as $name) {
            $map = is_array($ctx->maps) ? ($ctx->maps[$name] ?? null) : null;
            if (null === $map) {
                $output->writeln("<error>nieznany słownik: $name</error>");
                ++$failed;
                continue;
            }
            try {
                $res = $map->get(true); // refresh=true pomina swiezy cache
                if (!empty($res['ok'])) {
                    $output->writeln(sprintf(
                        '<info>%s:</info> %d pozycji%s',
                        $name,
                        count($res['items'] ?? []),
                        !empty($res['stale']) ? ' (stale pobledzie upstreama)' : ''
                    ));
                } else {
                    $output->writeln(sprintf(
                        '<comment>%s:</comment> %s (http %d) — serwuje dluzsza kopie, jesli jest',
                        $name,
                        (string) ($res['code'] ?? '?'),
                        (int) ($res['http'] ?? 0)
                    ));
                    ++$failed;
                }
            } catch (\Throwable $e) {
                $output->writeln("<error>$name: " . $e->getMessage() . '</error>');
                ++$failed;
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
