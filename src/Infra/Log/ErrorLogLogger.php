<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Log;

use Psr\Log\AbstractLogger;

/**
 * Minimalny logger PSR-3 na error_log PHP (bez Monologa — zero zależności).
 *
 * Format: `[proteza] poziom: komunikat {kontekst json}`. Próg: dev =
 * wszystko (od debug), prod = notice i wyżej (mniej szumu w logu
 * systemowym). Wyjątki w kontekście skracane do klasy + komunikatu.
 */
final class ErrorLogLogger extends AbstractLogger
{
    private const LEVELS = [
        'debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300,
        'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600,
    ];

    private readonly string $prefix;
    private readonly int $minLevel;

    public function __construct(string $env = 'prod', string $prefix = 'proteza')
    {
        $this->prefix = $prefix;
        $this->minLevel = 'dev' === strtolower($env)
            ? self::LEVELS['debug']
            : self::LEVELS['notice'];
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $rank = self::LEVELS[(string) $level] ?? self::LEVELS['info'];
        if ($rank < $this->minLevel) {
            return;
        }

        $ctx = [];
        foreach ($context as $k => $v) {
            $ctx[(string) $k] = $v instanceof \Throwable
                ? get_class($v) . ': ' . $v->getMessage()
                : $v;
        }

        error_log(sprintf(
            '[%s] %s: %s%s',
            $this->prefix,
            (string) $level,
            (string) $message,
            [] === $ctx ? '' : ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ));
    }
}
