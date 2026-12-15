<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Gate;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Ports\Settings\ArraySettings;

final class SessionStoreTest extends TestCase
{
    private ArraySettings $settings;
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->settings = new ArraySettings();
        $this->store = new SessionStore($this->settings);
    }

    public function testModeDefaultsToSharedAndValidatesInput(): void
    {
        self::assertSame('shared', $this->store->mode());
        $this->settings->set('session.mode', 'own');
        self::assertSame('own', $this->store->mode());
        $this->settings->set('session.mode', 'bogus');
        self::assertSame('shared', $this->store->mode(), 'nieznany tryb = bezpieczny domyślny');
    }

    public function testSaveLoadRoundtripPerLogin(): void
    {
        $jar = "# Netscape HTTP Cookie File\n.apilo.com\tTRUE /\tTRUE\t0\tsid\tabc";
        $this->store->save('Agent@Firma.Pl', $jar);

        self::assertTrue($this->store->exists('agent@firma.pl'), 'klucz zależy od loginu po trim+lowercase');
        self::assertSame($jar, $this->store->load('agent@firma.pl'));
        self::assertFalse($this->store->exists('inny@firma.pl'));
    }

    public function testSaveEmptyClears(): void
    {
        $this->store->save('a@b.pl', 'jar');
        $this->store->save('a@b.pl', '');

        self::assertFalse($this->store->exists('a@b.pl'));
    }

    /** Straż R11: tryb own NIGDY nie kasze wspólnego klucza (sesji cudzej integracji). */
    public function testClearInOwnModeNeverTouchesSharedKey(): void
    {
        $sharedKey = SessionStore::SHARED_PREFIX . md5('a@b.pl');
        $ownKey = SessionStore::OWN_PREFIX . md5('a@b.pl');
        $this->settings->set($sharedKey, 'cudza sesja');
        $this->settings->set($ownKey, 'nasza sesja');

        $this->settings->set('session.mode', 'own');
        $this->store->clear('a@b.pl');

        self::assertSame('cudza sesja', $this->settings->get($sharedKey), 'R11: shared nietknięty');
        self::assertFalse($this->settings->has($ownKey));
    }

    public function testClearInSharedModeRemovesBothKeys(): void
    {
        $sharedKey = SessionStore::SHARED_PREFIX . md5('a@b.pl');
        $ownKey = SessionStore::OWN_PREFIX . md5('a@b.pl');
        $this->settings->set($sharedKey, 'x');
        $this->settings->set($ownKey, 'porzucony');

        $this->store->clear('a@b.pl');

        self::assertFalse($this->settings->has($sharedKey));
        self::assertFalse($this->settings->has($ownKey), 'porzucony own posprzątany po powrocie do shared');
    }
}
