<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Settings;

use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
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
 * czytanie: pamięć (odświeżana — patrz FRESH_TTL) → default; zapis: pamięć +
 * REPLACE INTO (stan widoczny od razu dla tego procesu i trwały dla
 * kolejnych). `delete()` kasuje wiersz — potem get() wraca do defaulta.
 *
 * **Odświeżanie (FRESH_TTL):** długie procesy (queue:work) nie mogą czytać
 * snapshotu ze startu — webhook dopisuje `sms.inbox`, bramka zmienia
 * `gate.*` w procesie FPM. Overlay jest więc cache'em z TTL: starszy niż
 * FRESH_TTL odczyt przeładowuje tabelę (mała, kilka kluczy).
 *
 * **locked():** ekskluzywny MySQL GET_LOCK na połączeniu — pod lockiem
 * wykonywany jest read-modify-write (ring buffer SMS), zawsze na świeżym
 * odczycie (`refresh()`).
 */
final class PdoSettings implements LockableSettingsInterface
{
    /** Wiek overlaya, po którym get() przeładowuje tabelę z bazy (sek.). */
    public const FRESH_TTL = 0.5;

    /** @var array<string, mixed> dekodowane wiersze (overlay nad defaultami) */
    private array $values = [];

    private readonly string $table;

    /** microtime(true) ostatniego wczytania tabeli. */
    private float $loadedAt;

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
        $this->reload();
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

    /** Wymuszone przeładowanie overlaya z bazy (pod lockiem: zawsze świeże). */
    public function refresh(): void
    {
        $this->reload();
    }

    public function locked(string $lockKey, callable $fn, int $timeoutSeconds = 5): mixed
    {
        // Nazwa locka: max 64 znaki w MySQL — prefiks + klucz z kropkami.
        $name = 'proteza:' . substr(str_replace('.', '_', $lockKey), 0, 55);
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([$name, max(0, $timeoutSeconds)]);
        if (1 !== (int) $stmt->fetchColumn()) {
            throw new \RuntimeException('settings: nie zdobyto locka "' . $lockKey . '" (inny proces trzyma)');
        }
        try {
            $this->reload(); // pod lockem zawsze czytamy aktualny stan
            return $fn();
        } finally {
            $rel = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $rel->execute([$name]);
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->freshen();
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        return $this->defaults->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        // JSON_INVALID_UTF8_SUBSTITUTE: zły UTF-8 (np. SMS w złym kodowaniu)
        // zostaje podmieniony na U+FFFD zamiast zwrócić false i — po staremu —
        // zapisać '' w miejsce całej wartości (kasowanie klucza przy odczycie).
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (false === $json) {
            throw new \RuntimeException('settings: nieprawidłowa wartość JSON dla klucza ' . $key);
        }
        $stmt = $this->pdo->prepare(
            'REPLACE INTO `' . $this->table . '` (`k`, `v`) VALUES (?, ?)'
        );
        $stmt->execute([$key, $json]);
        $this->values[$key] = $value;
        $this->loadedAt = microtime(true); // świeży zapis = świeży odczyt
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
        $this->loadedAt = microtime(true);
    }

    /** Overlay starszy niż FRESH_TTL → przeładowanie z bazy. */
    private function freshen(): void
    {
        if ((microtime(true) - $this->loadedAt) >= self::FRESH_TTL) {
            $this->reload();
        }
    }

    private function reload(): void
    {
        $values = [];
        foreach ($this->pdo->query('SELECT `k`, `v` FROM `' . $this->table . '`') as $row) {
            $decoded = json_decode((string) $row['v'], true);
            $values[(string) $row['k']] = json_last_error() === JSON_ERROR_NONE
                ? $decoded
                : (string) $row['v']; // stary surowy string — czytamy jak jest
        }
        $this->values = $values;
        $this->loadedAt = microtime(true);
    }
}
