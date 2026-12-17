<?php

declare(strict_types=1);

/**
 * Przykład konfiguracji protezy (skopiuj do config/proteza.php i uzupełnij).
 * Sekrety MOGĄ iść z env (PROTEZA_*), plik nie może trafiać do gita.
 */
return [
    'server' => [
        'host' => '127.0.0.1',
        'port' => 8080,
    ],

    'app' => [
        'env'      => getenv('PROTEZA_ENV') ?: 'prod',   // prod | dev (w /health)
        // Adres serwisu dla NIEBLOKUJĄCEGO loopbacka spawnera jobów
        // (POST {base_url}/internal/jobs/{id}/run). Puste = dispatch inline.
        'base_url' => getenv('PROTEZA_BASE_URL') ?: '',
    ],

    'mail' => [
        // Nadawca alertów SessionGate (NativeMailer = mail()).
        'from'  => getenv('PROTEZA_MAIL_FROM') ?: 'proteza@localhost',
        // Odbiorca alertów o blokadzie logowania; pusty = maile wyłączone.
        'admin' => getenv('PROTEZA_MAIL_ADMIN') ?: '',
    ],

    // Auth REST: Authorization: Bearer <secret>
    'auth' => [
        'secret' => getenv('PROTEZA_SECRET') ?: '',   // 'apa_' + 48 hex
        'internal_secret' => getenv('PROTEZA_INTERNAL_SECRET') ?: '',
    ],

    'storage' => [
        'dsn'  => getenv('PROTEZA_DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=proteza;charset=utf8mb4',
        'user' => getenv('PROTEZA_DB_USER') ?: 'proteza',
        'pass' => getenv('PROTEZA_DB_PASS') ?: '',
        // Nazwy tabel (walidowane przez PdoStorage/PdoSettings).
        'jobs_table'     => 'proteza_jobs',
        'settings_table' => 'proteza_settings',
        // Brak storage.dsn = tryb ArrayStorage/PdoSettings-off (dev/testy).
    ],

    'apilo' => [
        'panel_base' => '',        // np. https://twoj-panel.apilo.com
        'ui_login'   => '',
        'ui_password' => '',
        // Host REST BEZ sufiksu /rest/api (jak apilo_connect_api_endpoint
        // we wtyczce): kod dokleja ścieżki '/rest/api/orders/...'.
        'api_endpoint' => getenv('PROTEZA_APILO_API_ENDPOINT') ?: '',
        // OAuth2 Apilo — token dostarczają seamy ApiloRest::tokenProvider /
        // ::refresher podpięte w bootstrapie (faza E: OAuthRefresher).
        'access_token' => getenv('PROTEZA_APILO_ACCESS_TOKEN') ?: '',
        'rest_client_id' => getenv('PROTEZA_APILO_CLIENT_ID') ?: '',
        'rest_client_secret' => getenv('PROTEZA_APILO_CLIENT_SECRET') ?: '',
        // Refresh token (rotacja przy każdym odświeżeniu) — gdy pusty,
        // refresher zwraca false bez żądania.
        'refresh_token' => getenv('PROTEZA_APILO_REFRESH_TOKEN') ?: '',
    ],

    'sms' => [
        'driver'  => 'webhook',    // webhook | pull — sterownik źródła SMS
        'webhook_secret' => getenv('PROTEZA_SMS_WEBHOOK_SECRET') ?: '',
        'sender'  => 'Apilo',      // fragment nadawcy, którego szukamy
        'code_pattern' => '/kod\s+weryfikacyjny\s+to\s*(\d{6})\b/iu',
        'max_age_seconds' => 300,
        'wait_seconds' => 25,
        'inbox_max'    => 100,     // pojemność skrzynki webhooka (ring buffer)
    ],

    // Rate-limity [limit, okno_s] per REMOTE_ADDR (API §5)
    'limits' => [
        'global' => [180, 60],
        'health' => [120, 60],
        'twofa'  => [10, 600],     // POST /session/2fa (po bramce)
    ],

    'queue' => [
        'sweep_on_request' => true, // queued >3 s odbierane przy żądaniu z Bearerem
        'inline_budget_s'  => 55,   // budżet ?wait=1 (nginx zrywa po 60 s)
        'spawn_timeout_ms' => 250,  // ile client czeka na loopback /internal/jobs (0 = bez spawnu)
    ],

    'gate' => [
        'alerts' => true,           // maile alert/blocked i alert/unblock
    ],

    'keepalive' => [
        'enabled' => true,          // co 15 min: sonda sesji + auto-handshake
    ],

    'session' => [
        'mode' => 'shared',         // shared | own — klucz jar cookies
    ],

    'features' => [
        'sms_bridge' => true,
        'document'   => false,
    ],
];
