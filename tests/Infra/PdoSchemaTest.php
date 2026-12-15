<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Storage\PdoStorage;

/**
 * Testy schematu i walidacji BEZ połączenia z bazą (statyczne DDL +
 * walidacja identyfikatorów). Integracja na żywo: PdoIntegrationTest,
 * bramkowana env PROTEZA_TEST_DSN.
 */
final class PdoSchemaTest extends TestCase
{
    public function testJobsSchemaMatchesStorageContract(): void
    {
        $sql = PdoStorage::schema('moja_tabela');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `moja_tabela`', $sql);
        self::assertStringContainsString('PRIMARY KEY (`id`)', $sql);
        self::assertStringContainsString('UNIQUE KEY `uq_moja_tabela_idem`', $sql, 'idempotencja = UNIQUE');
        self::assertStringContainsString('CHAR(19)', $sql, 'czasy = stringi UTC, zero konwersji timezone');
        self::assertStringContainsString("`state` VARCHAR(16)", $sql);
        self::assertStringContainsString("KEY `idx_moja_tabela_state_created`", $sql, 'sweep pyta po state+created_at');
        self::assertStringContainsString('ENGINE=InnoDB', $sql);
    }

    public function testSettingsSchemaIsSimpleKeyValue(): void
    {
        $sql = PdoSettings::schema('kv');
        self::assertStringContainsString('PRIMARY KEY (`k`)', $sql);
        self::assertStringContainsString('ENGINE=InnoDB', $sql);
    }

    public function testIdentifierValidation(): void
    {
        foreach (['proteza_jobs', '_x', 'a1_b2'] as $ok) {
            PdoStorage::assertIdentifier($ok); // nie wybucha
            self::assertTrue(true);
        }

        foreach ([
            'zlepka; DROP TABLE x',      // SQL injection
            'tab`ela',                   // backtick
            '123',                       // cyfra na początku
            str_repeat('a', 65),         // za długa
            'a-b', '', ' mapa',
        ] as $bad) {
            try {
                PdoStorage::assertIdentifier($bad);
                self::fail('przyjęto identyfikator: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                self::assertTrue(true);
            }
        }
    }

    public function testColumnsWhitelistIsExactlyTheContract(): void
    {
        self::assertSame([
            'id', 'operation', 'order_id', 'payload', 'state', 'attempts',
            'idempotency_key', 'result', 'error', 'created_at', 'started_at',
            'finished_at', 'next_run_at',
        ], PdoStorage::COLUMNS, 'whitelist = kontrakt wiersza StorageInterface');
    }
}
