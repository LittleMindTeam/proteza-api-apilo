<?php

declare(strict_types=1);

namespace ProtezaApi;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Gate\Keepalive;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Http\App;
use ProtezaApi\Http\Ctx;
use ProtezaApi\Http\Limits\ArrayRateLimiter;
use ProtezaApi\Infra\Http\CurlPanelTransport;
use ProtezaApi\Infra\Http\GuzzleHttpClient;
use ProtezaApi\Infra\Log\ErrorLogLogger;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Sms\WebhookSmsSource;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Clock\SystemClock;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Ports\Settings\SettingsInterface;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\LoggerInterface;

/**
 * Złożenie serwisu z konfiguracji — jedyne miejsce, które zna concrete
 * implementacje portów (w testach Ctx buduje się wprost na fake'ach).
 *
 * Tryby:
 *  - `storage.dsn` ustawione → PdoSettings + PdoStorage (MySQL, stan
 *    trwały; brak tabel = czytelny błąd „proteza install");
 *  - puste → ArraySettings + ArrayStorage (dev/testy, stan per proces).
 *
 * Sekcje konfiguracji: server, app, mail, auth, storage, apilo, sms,
 * limits, queue, gate, keepalive, session, features (config/proteza.example.php).
 */
final class Bootstrap
{
    /**
     * Wczytaj konfigurację: ścieżka z argumentu → env PROTEZA_CONFIG →
     * config/proteza.php przy repo. Brak pliku = czytelny błąd.
     */
    public static function config(?string $file = null): array
    {
        $file = $file
            ?: (getenv('PROTEZA_CONFIG') ?: dirname(__DIR__) . '/config/proteza.php');

        if (!is_file($file)) {
            throw new \RuntimeException(
                'Brak konfiguracji: ' . $file
                . "\nSkopiuj config/proteza.example.php → config/proteza.php (albo ustaw env PROTEZA_CONFIG)."
            );
        }
        $config = require $file;
        if (!is_array($config)) {
            throw new \RuntimeException('Konfiguracja musi zwracać tablicę: ' . $file);
        }
        return $config;
    }

    /** Konfiguracja + Ctx z pełnym okablowaniem. */
    public static function boot(array $config): Ctx
    {
        $logger = self::logger($config);
        $clock = new SystemClock();
        $pdo = self::pdo($config, $logger);
        $settings = self::settings($config, $pdo);
        $storage = self::storage($config, $pdo);

        $jobs = new JobRepository($storage, $clock);
        $runner = new JobRunner($jobs, $clock, $settings, $logger, self::spawner($config, $logger));

        $store = new SessionStore($settings);
        $gate = new SessionGate(
            $settings,
            $clock,
            $logger,
            new Infra\Mailer\NativeMailer((string) $settings->get('mail.from', 'proteza@localhost')),
            (string) $settings->get('mail.admin', ''),
        );
        $keepalive = new Keepalive($settings, $clock, $logger);

        // Źródło SMS: webhook (jedyny zaimplementowany sterownik —
        // `sms.driver=pull` to świadka luka, patrz README).
        $smsDriver = (string) $settings->get('sms.driver', 'webhook');
        $smsSource = null;
        if ('webhook' === $smsDriver) {
            $smsSource = new WebhookSmsSource($settings, $clock);
        } else {
            $logger->warning('sms.driver=' . $smsDriver . ' niezaimplementowany — most SMS wyłączony');
        }

        $client = new ApiloClient(
            $settings,
            new CurlPanelTransport(),
            $store,
            $gate,
            $clock,
            $logger,
            null !== $smsSource ? new SmsOtpBridge($smsSource, $settings, $clock, $logger) : null,
        );

        $rest = new ApiloRest(new GuzzleHttpClient(), $settings, $logger);
        $rest->tokenProvider = static fn (): string => (string) $settings->get('apilo.access_token', '');
        // OAuth refresh: brak znanego endpointu tokena w kontrakcie —
        // seam zostaje pusty (401 = pojedynczy retry bez odświeżenia).

        $maps = self::maps($rest, $settings, $clock, $logger);
        OrderStatusOp::register($runner, $rest, $settings, $maps['statuses'] ?? null, $logger);

        $secret = (string) $settings->get('auth.secret', '');
        $internal = (string) $settings->get('auth.internal_secret', '');

        return new Ctx(
            settings: $settings,
            clock: $clock,
            jobs: $jobs,
            runner: $runner,
            gate: $gate,
            keepalive: $keepalive,
            store: $store,
            limiter: new ArrayRateLimiter($clock),
            logger: $logger,
            secret: $secret,
            internalSecret: $internal,
            twoFactor: static fn (string $code = ''): array => $client->twoFactor($code),
            probe: static fn (): array => $client->probe(),
            spawn: null, // loopback jest w $runner (spawner), nie w Ctx
            rest: $rest,
            maps: $maps,
            sms: $smsSource,
        );
    }

    /** Konfiguracja + Ctx + aplikacja Slim (punkt wejścia HTTP). */
    public static function app(?string $file = null): \Slim\App
    {
        $ctx = self::boot(self::config($file));
        // Fail-fast na wejściu HTTP (CLI go nie potrzebuje — komendy
        // bez sekretu działają, HTTP bez sekretu = wszystko 401).
        if ('' === $ctx->secret) {
            throw new \RuntimeException(
                'auth.secret jest pusty — generuj sekret: php -r \'echo "apa_".bin2hex(random_bytes(24));\''
                . ' (i internal: api_ + 48 hex)'
            );
        }
        return App::create($ctx);
    }

    /* ------------------------------------------------------------------ */

    private static function logger(array $config): LoggerInterface
    {
        return new ErrorLogLogger((string) ($config['app']['env'] ?? 'prod'));
    }

    private static function pdo(array $config, LoggerInterface $logger): ?\PDO
    {
        $dsn = (string) ($config['storage']['dsn'] ?? '');
        if ('' === $dsn) {
            $logger->warning('storage.dsn pusty — tryb ArrayStorage (stan per proces, tylko dev/testy)');
            return null;
        }
        try {
            $pdo = new \PDO(
                $dsn,
                (string) ($config['storage']['user'] ?? ''),
                (string) ($config['storage']['pass'] ?? ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            throw new \RuntimeException('Brak połączenia z bazą: ' . $e->getMessage(), 0, $e);
        }
        return $pdo;
    }

    private static function settings(array $config, ?\PDO $pdo): SettingsInterface
    {
        if (null === $pdo) {
            return new ArraySettings($config);
        }
        $table = (string) ($config['storage']['settings_table'] ?? 'proteza_settings');
        try {
            return new PdoSettings($pdo, $config, $table);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Tabela ustawień `' . $table . '` nie istnieje — uruchom: php bin/proteza install', 0, $e
            );
        }
    }

    private static function storage(array $config, ?\PDO $pdo): \ProtezaApi\Ports\Storage\StorageInterface
    {
        if (null === $pdo) {
            return new ArrayStorage();
        }
        $table = (string) ($config['storage']['jobs_table'] ?? 'proteza_jobs');
        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $table)) {
            throw new \RuntimeException('storage.jobs_table: niepoprawna nazwa tabeli: ' . $table);
        }
        // Fail-fast: bez tabeli błąd wyszedłby przy pierwszym jobie.
        try {
            $pdo->query('SELECT 1 FROM `' . $table . '` LIMIT 1');
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Tabela zadań `' . $table . '` nie istnieje — uruchom: php bin/proteza install', 0, $e
            );
        }
        return new PdoStorage($pdo, $table);
    }

    /**
     * Nieblokujący spawner: POST {app.base_url}/internal/jobs/{id}/run
     * z sekretem wewnętrznym. Timeout żądania ~250 ms (klient odpuści,
     * serwer kończy job w tle); on-request sweep jest siecią bezpieczeństwa.
     * Bez base_url albo bez internal_secret → brak spawnu (dispatch inline).
     *
     * @return callable(string): bool|null
     */
    private static function spawner(array $config, LoggerInterface $logger): ?callable
    {
        $base = rtrim((string) ($config['app']['base_url'] ?? ''), '/');
        $secret = (string) ($config['auth']['internal_secret'] ?? '');
        if ('' === $base || '' === $secret) {
            return null;
        }

        $http = new GuzzleClient(['http_errors' => false, 'connect_timeout' => 5]);
        $timeoutMs = (int) ($config['queue']['spawn_timeout_ms'] ?? 250);

        return static function (string $id) use ($http, $base, $secret, $timeoutMs, $logger): bool {
            try {
                $http->request('POST', $base . '/internal/jobs/' . rawurlencode($id) . '/run', [
                    'headers' => ['Authorization' => 'Bearer ' . $secret],
                    'timeout' => $timeoutMs / 1000,
                    'connect_timeout' => min(5.0, $timeoutMs / 1000 + 1),
                ]);
                return true;
            } catch (GuzzleException $e) {
                // Timeout klienta („cURL error 28" / „timed out") = żądanie
                // poszło, serwer kończy job w tle → traktujemy jako sukces.
                if (str_contains($e->getMessage(), 'error 28') || str_contains($e->getMessage(), 'timed out')) {
                    return true;
                }
                $logger->warning('spawn loopback nieudany', ['jobId' => $id, 'error' => $e->getMessage()]);
                return false;
            }
        };
    }

    /**
     * Cztery słowniki Apilo pod trasy /orders/* (ścieżki i TTL jak
     * we wtyczce: status/payment/tag 1 h, dokumenty 12 h).
     *
     * @return array<string, MapCache>
     */
    private static function maps(ApiloRest $rest, SettingsInterface $settings, \ProtezaApi\Ports\Clock\ClockInterface $clock, LoggerInterface $logger): array
    {
        $spec = [
            // klucz => [ścieżka, key, prefiks, komunikat pustej mapy, TTL]
            'statuses' => ['/rest/api/orders/status/map/', 'cache.maps.statuses', 'status',
                'Apilo zwróciło pustą mapę statusów.', 3600],
            'payment' => ['/rest/api/orders/payment/map/', 'cache.maps.payment', 'payment',
                'Apilo zwróciło pustą mapę form płatności.', 3600],
            'tags' => ['/rest/api/orders/tag/map/', 'cache.maps.tags', 'tag',
                'Apilo zwróciło pustą mapę tagów.', 3600],
            'docTypes' => ['/rest/api/orders/documents/map/', 'cache.maps.docTypes', 'doc_type',
                'Apilo zwróciło pustą mapę typów dokumentów.', 43200],
        ];

        $maps = [];
        foreach ($spec as $name => [$path, $key, $prefix, $empty, $ttl]) {
            $maps[$name] = new MapCache($rest, $settings, $clock, $path, $key, $prefix, $empty, $ttl, $logger);
        }
        return $maps;
    }
}
