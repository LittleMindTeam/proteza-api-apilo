<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Sms\WebhookSmsSource;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Clock\SystemClock;

/**
 * Integracja PdoSettings: świeżość overlaya w długich procesach (🔴 review:
 * worker queue:work nie może czytać snapshotu ze startu), lock ekskluzywny
 * na dwóch połączeniach i bezpieczne kodowanie JSON.
 *
 * Bramka jak w PdoIntegrationTest: env PROTEZA_TEST_DSN (bez niego = skip).
 */
final class PdoSettingsTest extends TestCase
{
    private const SETTINGS = 'proteza_settings_fresh_test';

    private static ?\PDO $pdo = null;

    /** Drugie połączenie = symulacja drugiego procesu (FPM vs worker). */
    private static ?\PDO $pdo2 = null;

    private static string $dsn = '';

    protected function setUp(): void
    {
        $dsn = getenv('PROTEZA_TEST_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('PROTEZA_TEST_DSN nieustawione — integracja MySQL tylko w CI');
        }
        $user = getenv('PROTEZA_TEST_USER') ?: 'root';
        $pass = getenv('PROTEZA_TEST_PASS') ?: '';
        self::$dsn = (string) $dsn;
        self::$pdo ??= new \PDO($dsn, $user, $pass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        PdoSettings::installTo(self::$pdo, self::SETTINGS);
        self::$pdo->exec('TRUNCATE `' . self::SETTINGS . '`');
    }

    /**
     * Instancja ustawień. $process = 2 otwiera DRUGIE połączenie PDO —
     * GET_LOCK jest per-połączenie (per-proces), więc na jednym połączeniu
     * lock jest reentrancyjny i test ekskluzywności nic by nie sprawdzał.
     */
    private function instance(int $process = 1): PdoSettings
    {
        if (2 === $process) {
            self::$pdo2 ??= new \PDO(self::$dsn, getenv('PROTEZA_TEST_USER') ?: 'root', getenv('PROTEZA_TEST_PASS') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            return new PdoSettings(self::$pdo2, [], self::SETTINGS);
        }
        return new PdoSettings(self::$pdo, [], self::SETTINGS);
    }

    public function testCrossInstanceVisibilityRefreshAndTtl(): void
    {
        $a = $this->instance();
        $b = $this->instance(2);

        self::assertNull($b->get('cross.key'), 'B przed zapisem A');

        // (1) wymuszone odświeżenie widzi zapis A
        $a->set('cross.key', 'v1');
        $b->refresh();
        self::assertSame('v1', $b->get('cross.key'), 'refresh() pobiera aktualny stan');

        // (2) po minięciu FRESH_TTL get() przeładowuje SAM (bez refresh)
        $a->set('cross.key', 'v2');
        sleep((int) ceil(PdoSettings::FRESH_TTL) + 1);
        self::assertSame('v2', $b->get('cross.key'), 'TTL freshen: get() sam przeładowuje');
    }

    public function testLockedIsExclusiveAcrossConnections(): void
    {
        $a = $this->instance();
        $b = $this->instance(2); // osobne połączenie = osobny proces

        $probe = null;
        $result = $a->locked('sms.inbox', function () use ($b, &$probe): string {
            // Pod trzymanym lockiem A: próba B (timeout 0) musi odpaść.
            try {
                $b->locked('sms.inbox', static fn (): string => 'nie powinno przejść', 0);
                $probe = 'przeszło';
            } catch (\RuntimeException) {
                $probe = 'zablokowane';
            }
            return 'ok';
        }, 5);

        self::assertSame('ok', $result, 'locked() zwraca wynik $fn');
        self::assertSame('zablokowane', $probe, 'lock jest ekskluzywny między połączeniami');

        // Po release drugi proces wchodzi bez problemu.
        self::assertSame('ok2', $b->locked('sms.inbox', static fn (): string => 'ok2', 1));
    }

    public function testLockedReadsFreshStateUnderLock(): void
    {
        $a = $this->instance();
        $b = $this->instance(2);

        $a->set('gate.blocked', 1);
        // Pod lockiem B odczyt jest zawsze świeży (reload w locked()).
        $seen = $b->locked('gate.blocked', fn (): mixed => $b->get('gate.blocked'), 1);
        self::assertSame(1, $seen);
    }

    public function testInvalidUtf8IsSubstitutedInsteadOfWipingKey(): void
    {
        $a = $this->instance();
        $b = $this->instance();

        $a->set('sms.inbox', ['ok' => 1]);
        // Zły UTF-8 w wartości: JSON_INVALID_UTF8_SUBSTITUTE podmienia bajty
        // zamiast zwrócić false i zapisać '' (stary błąd kasował cały klucz).
        $a->set('sms.inbox', ['t' => "bad\xB1bytes"]);

        $b->refresh();
        $val = $b->get('sms.inbox');
        self::assertIsArray($val, 'klucz nie zostaje kasowany');
        self::assertArrayHasKey('t', $val);
        self::assertStringContainsString('bad', $val['t']);
    }

    public function testNonJsonValuableValueIsRejectedWithoutTouchingRow(): void
    {
        $a = $this->instance();
        $a->set('queue.inline_budget_s', ['keep' => true]);

        try {
            $a->set('queue.inline_budget_s', NAN);
            self::fail('json_encode(NAN) = false → powinien rzucić');
        } catch (\RuntimeException) {
            // oczekiwane
        }

        $b = $this->instance();
        self::assertSame(['keep' => true], $b->get('queue.inline_budget_s'), 'wiersz nietknięty');
    }

    public function testRingBufferKeepsBothMessagesAcrossInstances(): void
    {
        // Regresja 🔴+🟡 review: dwa webhooki w dwóch procesach — bez locka
        // z refreshem drugi nadpisałby pierwszego (utracony kod 2FA).
        $clock = new SystemClock();
        $a = new WebhookSmsSource($this->instance(), $clock);
        $b = new WebhookSmsSource($this->instance(2), $clock);

        self::assertSame(0, $a->push('+481', 'kod weryfikacyjny to 111111', 1000));
        self::assertSame(1, $b->push('+481', 'kod weryfikacyjny to 222222', 1001));

        $rows = iterator_to_array($b->since(1000), false);
        self::assertCount(2, $rows, 'obie instancje widzą oba SMS-y (lock + reload pod lockiem)');
        self::assertSame('111111', preg_match('/\d{6}/', $rows[0]->text, $m) ? $m[0] : '');
        self::assertSame('222222', preg_match('/\d{6}/', $rows[1]->text, $m) ? $m[0] : '');
    }
}
