<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Settings;

use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Settings\SettingsInterface;

/**
 * Ustawienia trwałe (KV w MySQL) + warstwa defaultów z pliku konfiguracji.
 *
 * Odpowiednik pary WP `get_option()/update_option()`, którą wtyczka
 * używała i do konfiguracji, i do stanu (jar sesji, cache map, liczniki
 * bramki). Tutaj:
 *
 *  - DEFAULTS = config/proteza.php (sekrety, endpointy — tylko odczyt),
 *  - OVERRIDE = tabela `proteza_settings` (klucz → JSON),
 *
 * czytanie: pamięć (wczytana przy starcie) → default; zapis: pamięć +
 * REPLACE INTO (stan widoczny od razu dla tego procesu i trwały dla
 * kolejnych). `delete()` kasuje wiersz — potem get() wraca do defaulta.
 *
 * Tabela jest mała (kilka kluczy stanu + wpisy jar/słowników), więc
 * eager-loading przy starcie jest tani i prosty: zero N+1 przy odczycie.
 */
final class PdoSettings implements SettingsInterface
{
    /** @var array<string, mixed> dekodowane wiersze (overlay nad defaultami) */
    private array $values = [];

    private readonly string $table;

    /** Defaulty z config/proteza.php — ścieżki z kropką jak w ArraySettings. */
    private readonly SettingsInterface $defaults;

    /**
     * @param array<string, mixed> $defaults Wartości z config/proteza.php.
     */
    public function __construct(
        private readonly \PDO $pdo,
        array $defaults = [],
        string $table = 'proteza_settings',
    ) {
        PdoStorage::assertIdentifier($table);
        $this->table = $table;
        $this->defaults = new ArraySettings($defaults);
        foreach ($this->pdo->query('SELECT `k`, `v` FROM `' . $table . '`') as $row) {
            $decoded = json_decode((string) $row['v'], true);
            $this->values[(string) $row['k']] = json_last_error() === JSON_ERROR_NONE
                ? $decoded
                : (string) $row['v']; // stary surowy string — czytamy jak jest
        }
    }

    public static function schema(string $table = 'proteza_settings'): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . $table . '` (
  `k` VARCHAR(191) NOT NULL,
  `v` LONGTEXT NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    /**
     * Tworzy tabelę BEZ konstruktora — konstruktor czyta tabelę, więc
     * dla nieistniejącej wpadłby w PDOException; ta ścieżka jest dla
     * `proteza install`.
     */
    public static function installTo(\PDO $pdo, string $table = 'proteza_settings'): void
    {
        PdoStorage::assertIdentifier($table);
        $pdo->exec(self::schema($table));
    }

    public function install(): void
    {
        $this->pdo->exec(self::schema($this->table));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        return $this->defaults->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
        $stmt = $this->pdo->prepare(
            'REPLACE INTO `' . $this->table . '` (`k`, `v`) VALUES (?, ?)'
        );
        $stmt->execute([$key, json_encode($value, JSON_UNESCAPED_UNICODE)]);
    }

    public function has(string $key): bool
    {
        $sentinel = new \stdClass();
        return $this->get($key, $sentinel) !== $sentinel;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->table . '` WHERE `k` = ?');
        $stmt->execute([$key]);
    }
}
