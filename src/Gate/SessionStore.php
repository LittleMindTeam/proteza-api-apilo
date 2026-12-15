<?php

declare(strict_types=1);

namespace ProtezaApi\Gate;

use ProtezaApi\Ports\Settings\SettingsInterface;

/**
 * Trwały magazyn jar cookie sesji panelu (port z wtyczki: SessionStore).
 *
 * Klucz zależy od `session.mode`:
 *
 *  - 'shared' (domyślny) — wspólny klucz `session.jar.shared.{md5(login)}`:
 *    jedna sesja dla protezy i (w instalacji WP) POS-a, jedno logowanie.
 *    W instalacji bez WP ustaw `session.mode=own`, chyba że integrujący
 *    dopisuje się do wspólnego klucza świadomie.
 *  - 'own' — własny klucz, niezależna sesja (ryzyko: drugie logowanie
 *    może wylogować sesję współdzieloną).
 *
 * Straż R11 (tryb own): NIGDY nie kasujemy wspólnego klucza — to sesja
 * cudzej integracji, kasowanie = wylogowanie bez zgody.
 */
final class SessionStore
{
    public const SHARED_PREFIX = 'session.jar.shared.';
    public const OWN_PREFIX = 'session.jar.own.';

    public function __construct(private readonly SettingsInterface $settings)
    {
    }

    public function mode(): string
    {
        $mode = (string) $this->settings->get('session.mode', 'shared');
        return in_array($mode, ['shared', 'own'], true) ? $mode : 'shared';
    }

    /** Klucz magazynu jar sesji dla danego loginu. */
    public function optionKey(string $login): string
    {
        $prefix = ('own' === $this->mode()) ? self::OWN_PREFIX : self::SHARED_PREFIX;
        return $prefix . md5(strtolower(trim($login)));
    }

    public function load(string $login): string
    {
        return (string) $this->settings->get($this->optionKey($login), '');
    }

    /** Zapisuje jar sesji. Pusty string = wyczyszczenie wpisu. */
    public function save(string $login, string $content): void
    {
        $content = (string) $content;
        if ('' === $content) {
            $this->clear($login);
            return;
        }
        $this->settings->set($this->optionKey($login), $content);
    }

    public function exists(string $login): bool
    {
        return '' !== $this->load($login);
    }

    /**
     * Kasuje sesję (zmiana hasła / wylogowanie / reset stanu). Straż R11 —
     * patrz nagłówek klasy.
     */
    public function clear(string $login): void
    {
        $hash = md5(strtolower(trim($login)));
        $shared = self::SHARED_PREFIX . $hash;
        $own = self::OWN_PREFIX . $hash;

        if ('own' === $this->mode()) {
            $this->settings->delete($own);
            return; // R11: shared = klucz cudzej integracji — nie ruszamy
        }
        $this->settings->delete($shared);
        $this->settings->delete($own); // porzucony własny klucz po powrocie do shared
    }
}
