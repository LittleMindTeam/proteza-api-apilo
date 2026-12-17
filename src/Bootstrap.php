<?php

declare(strict_types=1);

namespace ProtezaApi;

use ProtezaApi\Apilo\ApiloClient;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\MapCache;
use ProtezaApi\Apilo\OAuthRefresher;
use ProtezaApi\Apilo\OrderCreateOp;
use ProtezaApi\Apilo\OrderDocumentOp;
use ProtezaApi\Apilo\OrderNoteOp;
use ProtezaApi\Apilo\OrderPaymentOp;
use ProtezaApi\Apilo\OrderStatusOp;
use ProtezaApi\Apilo\OrderTagOp;
use ProtezaApi\Apilo\OrderUiOp;
use ProtezaApi\Apilo\PaymentTypeOp;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Gate\Keepalive;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Http\App;
use ProtezaApi\Http\Ctx;
use ProtezaApi\Http\Limits\ArrayRateLimiter;
use ProtezaApi\Infra\Http\CurlPanelTransport;
use ProtezaApi\Infra\Http\GuzzleHttpClient;
use ProtezaApi\Infra\Http\LoopbackSpawner;
use ProtezaApi\Infra\Log\ErrorLogLogger;
use ProtezaApi\Infra\Settings\PdoSettings;
use ProtezaApi\Infra\Sms\WebhookSmsSource;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Infra\Storage\PdoStorage;
use ProtezaApi\Ports\Clock\SystemClock;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Ports\Settings\LockableSettingsInterface;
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
        $runner = new JobRunner($jobs, $clock, $settings, $logger, self::spawner($settings, $logger));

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

        $http = new GuzzleHttpClient();
        $rest = new ApiloRest($http, $settings, $logger);
        $rest->tokenProvider = static fn (): string => (string) $settings->get('apilo.access_token', '');
        // OAuth refresh (faza E): 401/403 → refresh przez token endpoint
        // (`/rest/auth/token/`, rotacja refresh tokena) + pojedynczy retry
        // zapytania po stronie ApiloRest. Bez konfiguracji refresher
        // zwraca false bez żądania (status quo bez tych kluczy).
        $rest->refresher = new OAuthRefresher($http, $settings, $clock, $logger);

        $maps = self::maps($rest, $settings, $clock, $logger);
        // Kolejność jak w bootstrapie wtyczki: payment-type → prices →
        // items → items:remove → invoice-address → create → status →
        // payment → note → tag → document (panele UI przed REST).
        PaymentTypeOp::register($runner, $client, $rest, $logger);
        OrderUiOp::register($runner, $client, $rest, $logger);
        OrderCreateOp::register($runner, $rest, $settings, $logger);
        OrderStatusOp::register($runner, $rest, $settings, $maps['statuses'] ?? null, $logger, $client);
        OrderPaymentOp::register($runner, $rest, $logger);
        OrderNoteOp::register($runner, $rest, $logger);
        OrderTagOp::register($runner, $rest, $logger);
        OrderDocumentOp::register($runner, $rest, $settings, $clock, $maps['docTypes'] ?? null, $logger);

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
            // Tabele są utf8mb4 — bez NAMES na MariaDB/MySQL 5.7 (domyślne
            // latin1) polskie znaki w payloadach wchodziłyby jako mojibake
            // bez żadnego błędu. Twardo, niezależnie od DSN/operatora.
            if (str_contains(strtolower($dsn), 'mysql')) {
                $pdo->exec("SET NAMES utf8mb4");
            }
        } catch (\PDOException $e) {
            throw new \RuntimeException('Brak połączenia z bazą: ' . $e->getMessage(), 0, $e);
        }
        return $pdo;
    }

    private static function settings(array $config, ?\PDO $pdo): LockableSettingsInterface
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
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException('storage.settings_table: niepoprawna nazwa tabeli: ' . $table, 0, $e);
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
     * Nieblokujący spawner loopback (patrz LoopbackSpawner: 2xx = sukces,
     * read-timeout = sukces, reszta = false → dispatch inline).
     *
     * Sekret i base_url czytane ze SettingsInterface (overlay z bazy),
     * tak samo jak w Ctx — jedno źródło prawdy dla spawnera i AuthMiddleware.
     *
     * Bez base_url albo bez internal_secret → brak spawnu (dispatch inline).
     */
    private static function spawner(SettingsInterface $settings, LoggerInterface $logger): ?LoopbackSpawner
    {
        $base = rtrim((string) $settings->get('app.base_url', ''), '/');
        $secret = (string) $settings->get('auth.internal_secret', '');
        if ('' === $base || '' === $secret) {
            return null;
        }

        return new LoopbackSpawner(
            $base,
            $secret,
            (int) $settings->get('queue.spawn_timeout_ms', 250),
            $logger,
        );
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
