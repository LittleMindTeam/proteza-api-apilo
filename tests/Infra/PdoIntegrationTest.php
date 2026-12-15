<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Clock\SystemClock;
use ProtezaApi\Queue\JobRepository;

/**
 * Integracja PdoStorage/PdoSettings na żywym MySQL.
 *
 * Bramka: env PROTEZA_TEST_DSN (np. mysql:host=127.0.0.1;dbname=proteza_test).
 * Brak env = skip (lokalnie bez bazy); w CI uruchamia job z services: mysql.
 *
 * Tabele testowe (proteza_*_test) są czyszczone przed każdym testem.
 */
final class PdoIntegrationTest extends TestCase
{
    private const JOBS = 'proteza_jobs_test';
    private const SETTINGS = 'proteza_settings_test';

    private static ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $dsn = getenv('PROTEZA_TEST_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('PROTEZA_TEST_DSN nieustawione — integracja MySQL tylko w CI');
        }
        self::$pdo ??= new \PDO($dsn, getenv('PROTEZA_TEST_USER') ?: 'root', getenv('PROTEZA_TEST_PASS') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        (new PdoStorage(self::$pdo, self::JOBS))->install();
        PdoSettings::installTo(self::$pdo, self::SETTINGS);
        self::$pdo->exec('TRUNCATE `' . self::JOBS . '`');
        self::$pdo->exec('TRUNCATE `' . self::SETTINGS . '`');
    }

    private function storage(): PdoStorage
    {
        return new PdoStorage(self::$pdo, self::JOBS);
    }

    private function row(string $id = 'job1', ?string $idem = null): array
    {
        return [
            'id' => $id,
            'operation' => 'order.status',
            'order_id' => 'A1',
            'payload' => '{"status":"W"}',
            'state' => 'queued',
            'attempts' => 0,
            'idempotency_key' => $idem,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    public function testInstallIsIdempotent(): void
    {
        $this->storage()->install();
        $this->storage()->install(); // drugi raz nic nie psuje
        self::assertTrue(true);
    }

    public function testInsertFindAndRawPayload(): void
    {
        $s = $this->storage();
        self::assertTrue($s->insert($this->row()));

        $row = $s->find('job1');
        self::assertNotNull($row);
        self::assertSame('order.status', $row['operation']);
        self::assertSame('queued', $row['state']);
        // Payload surowy (JSON) — dekoduje JobRepository, nie storage.
        self::assertSame('{"status":"W"}', $row['payload']);
        self::assertNull($s->find('nie-ma'));
    }

    public function testUniqueIdempotencyKeyRejectsDuplicate(): void
    {
        $s = $this->storage();
        self::assertTrue($s->insert($this->row('a', 'k1')));
        self::assertFalse($s->insert($this->row('b', 'k1')), 'drugi insert na ten sam klucz = false');

        $found = $s->findByIdempotencyKey('k1');
        self::assertNotNull($found);
        self::assertSame('a', $found['id'], 'dedup czyta PIERWSZY wiersz');
        self::assertNull($s->findByIdempotencyKey('brak'));
    }

    public function testNullIdempotencyKeyDoesNotCollide(): void
    {
        $s = $this->storage();
        self::assertTrue($s->insert($this->row('n1', null)));
        self::assertTrue($s->insert($this->row('n2', null)), 'NULL != NULL w UNIQUE');
    }

    public function testClaimIsAtomicAndOneWinnerOnly(): void
    {
        $s = $this->storage();
        $s->insert($this->row());

        $now = time();
        self::assertTrue($s->claim('job1', $now), 'pierwszy claim wygrywa');
        self::assertFalse($s->claim('job1', $now), 'drugi claim = tylko queued wygrywa');

        $row = $s->find('job1');
        self::assertSame('running', $row['state']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame(gmdate('Y-m-d H:i:s', $now), $row['started_at']);

        // recoverStaleRunning: running → queued (odzyskanie po padnięciu).
        self::assertTrue($s->recoverStaleRunning('job1'));
        self::assertSame('queued', $s->find('job1')['state']);
        self::assertFalse($s->recoverStaleRunning('job1'), 'queued nie jest odzyskiwane');
    }

    public function testUpdateWhitelistRejectsUnknownColumn(): void
    {
        $s = $this->storage();
        $s->insert($this->row());

        $s->update('job1', ['state' => 'running', 'error' => 'x']);
        self::assertSame('running', $s->find('job1')['state']);

        $this->expectException(\InvalidArgumentException::class);
        $s->update('job1', ['state;' => 'pwn']);
    }

    public function testCountsRecentAndPurge(): void
    {
        $s = $this->storage();
        $s->insert($this->row('q1'));
        $s->insert($this->row('d1'));
        $s->update('d1', [
            'state' => 'done', 'finished_at' => gmdate('Y-m-d H:i:s', time() - 90 * 86400),
        ]);

        $counts = $s->countsByState();
        self::assertSame(1, $counts['queued']);
        self::assertSame(1, $counts['done']);

        self::assertCount(2, $s->recent(10));
        self::assertCount(1, $s->recent(10, 'done'));

        // Retencja: finished starsze niż 30 dni → usuwane.
        self::assertSame(1, $s->purgeFinished(30 * 86400, time()));
        self::assertNull($s->find('d1'));
        self::assertNotNull($s->find('q1'));
    }

    public function testStaleQueriesRespectNextRunBackoff(): void
    {
        $s = $this->storage();
        $s->insert($this->row('s1'));
        $old = gmdate('Y-m-d H:i:s', time() - 600);
        $s->update('s1', ['created_at' => $old]);

        $stale = $s->staleQueued(3, 10, time());
        self::assertCount(1, $stale, 'stare queued bez backoffu jest do odbioru');

        // Z backoffem w przyszłości sweep go NIE dotknie (R9).
        $s->update('s1', ['next_run_at' => gmdate('Y-m-d H:i:s', time() + 300)]);
        self::assertCount(0, $s->staleQueued(3, 10, time()), 'backoff chroni przed odbiorem');
    }

    public function testGetLockIsExclusivePerConnection(): void
    {
        $s = $this->storage();
        self::assertTrue($s->lock('probe_lock'));

        // Drugi "proces" = drugie połączenie.
        $dsn = getenv('PROTEZA_TEST_DSN');
        $other = new \PDO($dsn, getenv('PROTEZA_TEST_USER') ?: 'root', getenv('PROTEZA_TEST_PASS') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $otherStorage = new PdoStorage($other, self::JOBS);
        self::assertFalse($otherStorage->lock('probe_lock'), 'GET_LOCK: jeden zwycięzca');

        $s->unlock('probe_lock');
        self::assertTrue($otherStorage->lock('probe_lock'), 'po unlock drugi może wejść');
        $otherStorage->unlock('probe_lock');
    }

    public function testSettingsRoundTripPersistsAcrossInstances(): void
    {
        PdoSettings::installTo(self::$pdo, self::SETTINGS);

        // Defaulty z config są ZAGNIEŻDŻONE (jak plik konfiguracyjny) —
        // ArraySettings czyta ścieżki po kropkach, nie płaskie klucze.
        $defaults = ['mail' => ['admin' => 'default@example.test']];

        $a = new PdoSettings(self::$pdo, $defaults, self::SETTINGS);
        self::assertSame('default@example.test', $a->get('mail.admin'), 'default z config, brak wiersza');

        $a->set('gate.blocked', 123);
        $a->set('cache.maps.statuses', ['at' => 1, 'items' => [['id' => 1]]]);

        // Nowa instancja = nowy proces: stan czytany z bazy.
        $b = new PdoSettings(self::$pdo, $defaults, self::SETTINGS);
        self::assertSame(123, $b->get('gate.blocked'));
        self::assertSame(1, $b->get('cache.maps.statuses')['items'][0]['id']);
        self::assertTrue($b->has('gate.blocked'));

        $b->delete('gate.blocked');
        self::assertNull($b->get('gate.blocked'), 'po delete wraca default');
        $c = new PdoSettings(self::$pdo, [], self::SETTINGS);
        self::assertNull($c->get('gate.blocked'));
    }

    public function testJobRepositoryCycleOnPdo(): void
    {
        $repo = new JobRepository($this->storage(), new SystemClock());

        $created = $repo->create('order.status', 'ORD-1', ['status' => 'W'], 'idem-1');
        self::assertFalse($created['dedup']);
        $job = $created['job'];
        self::assertNotNull($job);
        self::assertSame('queued', $job['state']);

        // Ten sam klucz = dedup (nie respawn).
        $again = $repo->create('order.status', 'ORD-1', ['status' => 'W'], 'idem-1');
        self::assertTrue($again['dedup']);
        self::assertSame($job['id'], $again['job']['id'], 'idempotencja na MySQL');

        self::assertTrue($repo->claim($job['id']));
        $repo->finish($job['id'], ['success' => true]);

        $done = $repo->get($job['id']);
        self::assertSame('done', $done['state']);
        self::assertSame(['success' => true], $done['result'], 'hydrate dekoduje JSON wyniku');
        self::assertNotNull($done['finished_at']);
    }
}
