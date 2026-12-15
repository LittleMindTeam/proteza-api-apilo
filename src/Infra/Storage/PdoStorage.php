<?php

declare(strict_types=1);

namespace ProtezaApi\Infra\Storage;

use ProtezaApi\Ports\Storage\StorageInterface;

/**
 * Storage kolejki na PDO/MySQL — odpowiednik tabeli `apilo_proteza_jobs`.
 *
 * Kontrakt StorageInterface (raw wiersze, czasy jako stringi UTC
 * 'Y-m-d H:i:s' w CHAR(19) — ZERO konwersji stref/timezone serwera,
 * dokładnie jak ArrayStorage):
 *
 *  - INSERT z obsługą naruszenia UNIQUE na `idempotency_key`
 *    (SQLSTATE 23000/23505 → false; wołający robi dedup),
 *  - `claim()` = ATOMICZNY UPDATE `... WHERE state='queued'`
 *    (rowCount=1 tylko dla jednego procesu),
 *  - lock = MySQL `GET_LOCK` na połączeniu (znika z nim, jak
 *    rejestracja w JobRunner — drugi proces nie wykonuje tego joba),
 *  - `update()` NIE pozwala ruszyć kolumn spoza whitelisty (konstruktor
 *    waliduje identyfikator tabeli, kolumny idą przez stałą COLUMNS).
 *
 * Niezależność od trybu fetcha: ustawiamy FETCH_ASSOC w konstruktorze,
 * a klucze czytamy po nazwach — natywne/emulowane przygotowanie
 * zapytań nie zmienia kontraktu (wszystko poza attempts to stringi).
 */
final class PdoStorage implements StorageInterface
{
    /** Whitelist kolumn — jedyny słownik dla insert()/update(). */
    public const COLUMNS = [
        'id', 'operation', 'order_id', 'payload', 'state', 'attempts',
        'idempotency_key', 'result', 'error', 'created_at', 'started_at',
        'finished_at', 'next_run_at',
    ];

    private readonly string $table;

    public function __construct(
        private readonly \PDO $pdo,
        string $table = 'proteza_jobs',
    ) {
        self::assertIdentifier($table);
        $this->table = $table;
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
    }

    /** Walidacja nazwy tabeli/klucza (bez interpolacji surowych danych). */
    public static function assertIdentifier(string $table): void
    {
        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $table)) {
            throw new \InvalidArgumentException('Niepoprawna nazwa tabeli: ' . $table);
        }
    }

    /** DDL tabeli zadań (idempotencja = UNIQUE, stany = indeks zapytań sweepu). */
    public static function schema(string $table = 'proteza_jobs'): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . $table . '` (
  `id` CHAR(23) NOT NULL,
  `operation` VARCHAR(64) NOT NULL,
  `order_id` VARCHAR(32) NOT NULL DEFAULT \'\',
  `payload` LONGTEXT NOT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT \'queued\',
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `idempotency_key` CHAR(64) NULL DEFAULT NULL,
  `result` LONGTEXT NULL DEFAULT NULL,
  `error` VARCHAR(1900) NULL DEFAULT NULL,
  `created_at` CHAR(19) NOT NULL,
  `started_at` CHAR(19) NULL DEFAULT NULL,
  `finished_at` CHAR(19) NULL DEFAULT NULL,
  `next_run_at` CHAR(19) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_' . $table . '_idem` (`idempotency_key`),
  KEY `idx_' . $table . '_state_created` (`state`, `created_at`),
  KEY `idx_' . $table . '_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    /** Tworzy tabelę, jeśli nie istnieje (komenda `proteza install`). */
    public function install(): void
    {
        $this->pdo->exec(self::schema($this->table));
    }

    public function insert(array $job): bool
    {
        $cols = [];
        $values = [];
        foreach (self::COLUMNS as $col) {
            if (array_key_exists($col, $job)) {
                $cols[] = '`' . $col . '`';
                $values[] = $job[$col];
            }
        }
        $sql = 'INSERT INTO `' . $this->table . '` (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')';

        try {
            $this->run($sql, $values);
            return true;
        } catch (\PDOException $e) {
            // UNIQUE na idempotency_key (wyścig dwóch żądań) → false;
            // każdy inny błąd schematu/SQL musi wybuchnąć (nie ukrywamy go).
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                return false;
            }
            throw $e;
        }
    }

    public function find(string $id): ?array
    {
        $row = $this->run('SELECT * FROM `' . $this->table . '` WHERE `id` = ?', [$id])->fetch();
        return is_array($row) ? $row : null;
    }

    public function findByIdempotencyKey(string $storedKey): ?array
    {
        $row = $this->run(
            'SELECT * FROM `' . $this->table . '` WHERE `idempotency_key` = ? LIMIT 1',
            [$storedKey]
        )->fetch();
        return is_array($row) ? $row : null;
    }

    public function update(string $id, array $fields): void
    {
        $sets = [];
        $values = [];
        foreach ($fields as $col => $value) {
            if (!in_array($col, self::COLUMNS, true)) {
                throw new \InvalidArgumentException('Nieznana kolumna do aktualizacji: ' . (string) $col);
            }
            $sets[] = '`' . $col . '` = ?';
            $values[] = $value;
        }
        if ([] === $sets) {
            return;
        }
        $values[] = $id;
        $this->run('UPDATE `' . $this->table . '` SET ' . implode(', ', $sets) . ' WHERE `id` = ?', $values);
    }

    public function claim(string $id, int $now): bool
    {
        $res = $this->run(
            'UPDATE `' . $this->table . '` SET `state` = \'running\', `started_at` = ?, '
            . '`attempts` = `attempts` + 1 WHERE `id` = ? AND `state` = \'queued\'',
            [gmdate('Y-m-d H:i:s', $now), $id]
        );
        return 1 === $res->rowCount(); // tylko jeden proces widzi queued
    }

    public function recoverStaleRunning(string $id): bool
    {
        $res = $this->run(
            'UPDATE `' . $this->table . '` SET `state` = \'queued\', `started_at` = NULL '
            . 'WHERE `id` = ? AND `state` = \'running\'',
            [$id]
        );
        return $res->rowCount() > 0;
    }

    public function staleQueued(int $olderThanSeconds, int $limit, int $now): array
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        $nowS = gmdate('Y-m-d H:i:s', $now);
        return $this->run(
            'SELECT * FROM `' . $this->table . '` WHERE `state` = \'queued\' AND `created_at` < ? '
            . 'AND (`next_run_at` IS NULL OR `next_run_at` <= ?) '
            . 'ORDER BY `created_at` ASC LIMIT ' . max(1, $limit),
            [$edge, $nowS]
        )->fetchAll();
    }

    public function staleRunning(int $olderThanSeconds, int $limit, int $now): array
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        return $this->run(
            'SELECT * FROM `' . $this->table . '` WHERE `state` = \'running\' '
            . 'AND `started_at` IS NOT NULL AND `started_at` < ? '
            . 'ORDER BY `started_at` ASC LIMIT ' . max(1, $limit),
            [$edge]
        )->fetchAll();
    }

    public function countsByState(): array
    {
        $out = ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0];
        foreach ($this->run('SELECT `state`, COUNT(*) AS `c` FROM `' . $this->table . '` GROUP BY `state`') as $row) {
            $out[(string) $row['state']] = (int) $row['c'];
        }
        return $out;
    }

    public function recent(int $limit, string $state = ''): array
    {
        if ('' !== $state) {
            return $this->run(
                'SELECT * FROM `' . $this->table . '` WHERE `state` = ? '
                . 'ORDER BY `created_at` DESC, `id` DESC LIMIT ' . max(1, $limit),
                [$state]
            )->fetchAll();
        }
        return $this->run(
            'SELECT * FROM `' . $this->table . '` ORDER BY `created_at` DESC, `id` DESC LIMIT ' . max(1, $limit)
        )->fetchAll();
    }

    public function purgeFinished(int $olderThanSeconds, int $now): int
    {
        $edge = gmdate('Y-m-d H:i:s', $now - $olderThanSeconds);
        $res = $this->run(
            'DELETE FROM `' . $this->table . '` WHERE `state` IN (\'done\', \'failed\') '
            . 'AND `finished_at` IS NOT NULL AND `finished_at` < ?',
            [$edge]
        );
        return $res->rowCount();
    }

    public function delete(string $id): void
    {
        $this->run('DELETE FROM `' . $this->table . '` WHERE `id` = ?', [$id]);
    }

    public function deleteByOperation(string $operation): void
    {
        $this->run('DELETE FROM `' . $this->table . '` WHERE `operation` = ?', [$operation]);
    }

    public function lock(string $name): bool
    {
        if (strlen($name) > 64) {
            throw new \InvalidArgumentException('Nazwa locka > 64 znaków (limit MySQL GET_LOCK).');
        }
        $res = $this->run('SELECT GET_LOCK(?, 0) AS `l`', [$name]);
        $row = $res->fetch();
        return '1' === (string) ($row['l'] ?? '');
    }

    public function unlock(string $name): void
    {
        $this->run('SELECT RELEASE_LOCK(?)', [$name])->fetch();
    }

    /** @param list<mixed> $values */
    private function run(string $sql, array $values = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt;
    }
}
