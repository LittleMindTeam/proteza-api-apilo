<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Cache słowników proxy — cztery warstwy (port `Support\MapCache`).
 *
 * Ścieżka przy każdym żądaniu:
 *   1. świeży cache (TTL; pomijany przez `?refresh=1`),
 *   2. świeże pobranie z Apilo REST,
 *   3. długa kopia ostatniego dobrego słownika — serwowana, gdy świeże
 *      pobranie padnie, także PO wygaśnięciu cache'u (stale-while-error),
 *   4. dopiero gdy nie ma żadnego źródła — błąd (502/503).
 *
 * Po błędzie pobrania przez 60 s (backoff) kolejne żądania — łącznie
 * z `?refresh=1` — dostają zapamiętany błąd albo kopię stale, BEZ
 * nowych strzałów w padający upstream.
 *
 * Pusta mapa (200 bez pozycji) to `*_map_invalid` i NIE jest
 * cache'owana jako dobre pobranie (pustka nie zastępuje starej wiedzy).
 *
 * Warstwy trzymamy w SettingsInterface (zamiast transjentu/opcji WP):
 *   `{key}`     świeży cache = ['at' => ts, 'items' => [...]] (TTL liczymy
 *               zegarem — WP kasowało transjent samodzielnie),
 *   `{key}_last` długa kopia (bez TTL),
 *   `{key}_fail` zapamiętany błąd = ['code','http','message','at'].
 */
final class MapCache
{
    /** Domyślny TTL świeżej kopii (mapy słowników zmieniają się rzadko). */
    public const TTL = 3600;

    /** Backoff po błędzie pobrania — bez strzałów w padający upstream. */
    public const BACKOFF = 60;

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly SettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly string $path,
        private readonly string $key,
        private readonly string $prefix,
        private readonly string $emptyMessage,
        private readonly int $ttl = self::TTL,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Słownik: cache → świeże pobranie → długa kopia → błąd.
     *
     * @param bool $refresh true = pomiń świeży cache (`?refresh=1`);
     *                      backoff obowiązuje także przy refresh.
     * @return array{ok:bool, items:list<array{id:int, key:string, name:string,
     *               description:string}>, at:int, fresh:bool, stale:bool,
     *               code:string, http:int, message:string}
     */
    public function get(bool $refresh = false): array
    {
        $now = $this->clock->now();
        $cached = $this->cached($now);

        // 1. świeży cache (ważny dopóki `at + ttl` nie minęło).
        if (!$refresh && null !== $cached) {
            return $this->ok($cached['items'], (int) $cached['at'], false, false);
        }

        // Backoff: poprzednie pobranie padło — zwracamy to, co mamy
        // (stale), albo zapamiętany błąd, BEZ nowego strzału.
        $fail = $this->settings->get($this->key . '_fail', null);
        if (is_array($fail) && isset($fail['code'])
            && ($now - (int) ($fail['at'] ?? 0)) < self::BACKOFF
        ) {
            $stale = $this->stale($cached);
            if (null !== $stale) {
                $this->logger->warning('map: stale w backoffie', [
                    'key' => $this->key, 'event' => 'stale_backoff', 'http' => (int) ($fail['http'] ?? 0),
                ]);
                return $this->ok($stale['items'], (int) $stale['at'], false, true);
            }
            return $this->fail(
                (string) $fail['code'],
                (int) ($fail['http'] ?? 502),
                (string) ($fail['message'] ?? '')
            );
        }

        // 2. świeże pobranie.
        $res = $this->rest->request('GET', $this->path);
        if (empty($res['success'])) {
            $code = $this->failureCode((string) $res['message'], (int) $res['code']);
            $http = $this->failureHttp($code);
            $msg = $this->failureMessage($res);
            $this->rememberFailure($code, $http, $msg, $now);
            $this->logger->error('map: pobranie nieudane', [
                'key'      => $this->key,
                'http'     => (int) $res['code'],
                'data_text' => mb_substr((string) ($res['data_text'] ?? ''), 0, 300),
            ]);
            // Stale-while-error: upstream padł, ale kiedyś mieliśmy mapę.
            $stale = $this->stale($cached);
            if (null !== $stale) {
                $this->logger->warning('map: serwujemy stale po błędzie', [
                    'key' => $this->key, 'event' => 'stale_cache', 'http' => (int) $res['code'],
                ]);
                return $this->ok($stale['items'], (int) $stale['at'], false, true);
            }
            return $this->fail($code, $http, $msg);
        }

        // 3. normalizacja — pusta/źle ułożona mapa to błąd, nie sukces.
        $items = $this->normalize($res['data'] ?? null);
        if (null === $items) {
            $this->rememberFailure($this->prefix . '_map_invalid', 502, $this->emptyMessage, $now);
            $stale = $this->stale($cached);
            if (null !== $stale) {
                return $this->ok($stale['items'], (int) $stale['at'], false, true);
            }
            return $this->fail($this->prefix . '_map_invalid', 502, $this->emptyMessage);
        }

        // 4. obie warstwy + zdjęcie backoffu.
        $at = $now;
        if ($this->ttl > 0) {
            $this->settings->set($this->key, ['at' => $at, 'items' => $items]);
        } elseif (null !== $this->settings->get($this->key, null)) {
            // ttl=0 = „bez świeżego cache'u, tylko długa kopia".
            $this->settings->delete($this->key);
        }
        $this->settings->set($this->key . '_last', ['at' => $at, 'items' => $items]);
        $this->settings->delete($this->key . '_fail');

        return $this->ok($items, $at, true, false);
    }

    /** Usuwa WSZYSTKIE warstwy (testy / wymuszenie odświeżenia). */
    public function flush(): void
    {
        $this->settings->delete($this->key);
        $this->settings->delete($this->key . '_fail');
        $this->settings->delete($this->key . '_last');
    }

    /** @return array{at:int, items:array}|null null = brak/uszkodzony/wygasły. */
    private function cached(int $now): ?array
    {
        $layer = $this->readLayer($this->settings->get($this->key, null));
        if (null === $layer) {
            return null;
        }
        if ($this->ttl > 0 && ($now - $layer['at']) >= $this->ttl) {
            return null; // wygasł jak transjent WP
        }
        return $layer;
    }

    /**
     * Ostatni DOBRY słownik niezależnie od TTL: długa kopia, a gdy jej
     * nie ma — ewentualny jeszcze-ważny świeży cache.
     *
     * @return array{at:int, items:array}|null
     */
    private function stale(?array $cached): ?array
    {
        $long = $this->readLayer($this->settings->get($this->key . '_last', null));
        if (null !== $long) {
            return $long;
        }
        if (null !== $cached && [] !== $cached['items']) {
            return $cached;
        }
        return null;
    }

    /**
     * Odczyt jednej warstwy cache'u (wałek `at` + niepusta lista).
     *
     * @param mixed $layer Surowa zawartość warstwy.
     * @return array{at:int, items:array}|null null = brak/uszkodzony/pusta.
     */
    private function readLayer(mixed $layer): ?array
    {
        if (!is_array($layer) || !isset($layer['at'])) {
            return null;
        }
        $items = $layer['items'] ?? null;
        if (!is_array($items) || [] === $items) {
            return null;
        }
        return [
            'at'    => (int) $layer['at'],
            'items' => array_values($items),
        ];
    }

    /**
     * Normalizacja wierszy upstreama: id >= 1, niepusta nazwa; klucz
     * bez wartości = prefiks_Z_NP. `null` = „200 bez pozycji".
     *
     * @return list<array{id:int, key:string, name:string, description:string}>|null
     */
    private function normalize(mixed $rows): ?array
    {
        if (!is_array($rows) || [] === $rows) {
            return null;
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ('' === $name) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? ''));
            $items[] = [
                'id'          => $id,
                'key'         => ('' !== $key) ? $key : strtoupper($this->prefix) . '_' . $id,
                'name'        => $name,
                'description' => (string) ($row['description'] ?? ''),
            ];
        }
        if ([] === $items) {
            return null;
        }
        usort($items, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        return $items;
    }

    /**
     * Kod błędu: brak połączenia/tokena = `apilo_rest_unavailable`
     * (wspólny dla obu słowników), każdy inny HTTP upstreama = `*_map_failed`.
     */
    private function failureCode(string $message, int $code): string
    {
        if (0 === $code || false !== strpos($message, 'apilo_rest_')) {
            return 'apilo_rest_unavailable';
        }
        return $this->prefix . '_map_failed';
    }

    /**
     * HTTP odpowiedzi: 503 tylko dla „brak połączenia/tokena"; każdy
     * inny błąd upstreama = 502 (401/403 Apilo NIE jako 401 — inaczej
     * klient pomyliłby to z odrzuceniem naszego Bearera).
     */
    private function failureHttp(string $code): int
    {
        return ('apilo_rest_unavailable' === $code) ? 503 : 502;
    }

    /** Czytelny komunikat bez surowego JSON-a Apilo (ten idzie do logu). */
    private function failureMessage(array $res): string
    {
        $msg = (string) $res['message'];
        if (0 === (int) $res['code']) {
            return 'Brak połączenia z Apilo: ' . ('' !== $msg ? $msg : 'nieznany błąd');
        }
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }

    /** Zapamiętaj błąd na BACKOFF (bez kolejnych strzałów w upstream). */
    private function rememberFailure(string $code, int $http, string $message, int $now): void
    {
        $this->settings->set($this->key . '_fail', [
            'code'    => $code,
            'http'    => $http,
            'message' => $message,
            'at'      => $now,
        ]);
    }

    /** @param list<array> $items */
    private function ok(array $items, int $at, bool $fresh, bool $stale): array
    {
        return [
            'ok'      => true,
            'items'   => $items,
            'at'      => $at,
            'fresh'   => $fresh,
            'stale'   => $stale,
            'code'    => $stale ? 'stale_cache' : 'ok',
            'http'    => 200,
            'message' => '',
        ];
    }

    private function fail(string $code, int $http, string $message): array
    {
        return [
            'ok'      => false,
            'items'   => [],
            'at'      => 0,
            'fresh'   => false,
            'stale'   => false,
            'code'    => $code,
            'http'    => $http,
            'message' => $message,
        ];
    }
}
