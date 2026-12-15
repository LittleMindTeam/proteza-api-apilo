<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Settings;

/**
 * Konfiguracja w pamięci — testy i tryb `--dry-run` CLI.
 * Ścieżki z kropką działają jak w implementacji produkcyjnej.
 *
 * `locked()` = pass-through: jeden proces, zero współbieżności.
 */
final class ArraySettings implements LockableSettingsInterface
{
    public function locked(string $lockKey, callable $fn, int $timeoutSeconds = 5): mixed
    {
        return $fn();
    }

    /** @param array<string, mixed> $values */
    public function __construct(private array $values = [])
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $value = $this->values;
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $target = &$this->values;
        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $target[$segment] = $value;
                return;
            }
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
    }

    public function has(string $key): bool
    {
        $sentinel = new \stdClass();
        return $this->get($key, $sentinel) !== $sentinel;
    }

    public function delete(string $key): void
    {
        $segments = explode('.', $key);
        $last = array_pop($segments);
        $target = &$this->values;
        foreach ($segments as $segment) {
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                return;
            }
            $target = &$target[$segment];
        }
        unset($target[$last]);
    }
}
