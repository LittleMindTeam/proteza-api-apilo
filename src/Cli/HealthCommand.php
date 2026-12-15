<?php

declare(strict_types=1);

namespace ProtezaApi\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `proteza health` — stan serwisu bez HTTP (to samo co /health, szerzej):
 * sesja/bramka, kolejka, słowniki, skrzynka SMS.
 */
#[AsCommand(name: 'health', description: 'Stan serwisu: sesja, bramka, kolejka, słowniki, SMS')]
final class HealthCommand extends BootedCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->ctx();
        $s = $ctx->settings;

        $output->writeln(sprintf(
            '<info>środowisko</info> %s | storage: %s',
            (string) $s->get('app.env', 'prod'),
            $this->volatile() ? '<comment>array (per proces!)</comment>' : 'mysql'
        ));

        // Sesja / bramka.
        $configured = '' !== (string) $s->get('apilo.ui_login', '');
        $gate = $ctx->gate->status();
        $output->writeln(sprintf(
            '<info>sesja</info> %s | bramka: %s%s',
            $configured ? ('stan=' . ((string) $s->get('session.state', '?'))) : 'nie skonfigurowana',
            $gate['allowed'] ? '<info>wolna</info>' : '<comment>zamknięta (' . ($gate['reason'] ?? '?') . ')</comment>',
            isset($gate['nextAttemptAt']) && $gate['nextAttemptAt'] ? ' do ' . $gate['nextAttemptAt'] : ''
        ));

        // Kolejka.
        $counts = $ctx->jobs->stateCounts();
        $output->writeln('<info>kolejka</info> ' . implode(' ', array_map(
            static fn (string $k, int $v): string => $k . '=' . $v,
            array_keys($counts),
            $counts
        )));

        // Słowniki (wiek kopii — `{key}_last` to {at, items}).
        $now = $ctx->clock->now();
        $maps = [];
        foreach (['statuses', 'payment', 'tags', 'docTypes'] as $name) {
            $last = $s->get('cache.maps.' . $name . '_last', null);
            $at = is_array($last) ? (int) ($last['at'] ?? 0) : (int) $last;
            $maps[] = $name . '=' . ($at > 0 ? max(0, $now - $at) . 's' : 'nie pobrano');
        }
        $output->writeln('<info>słowniki</info> (wiek) ' . implode(' ', $maps));

        // SMS.
        $inbox = $s->get('sms.inbox', []);
        $output->writeln(sprintf(
            '<info>sms</info> driver=%s | skrzynka=%d',
            (string) $s->get('sms.driver', 'webhook'),
            is_array($inbox) ? count($inbox) : 0
        ));

        return self::SUCCESS;
    }
}
