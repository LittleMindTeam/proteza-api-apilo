<?php

declare(strict_types=1);

/**
 * Konfiguracja kontenera — WYŁĄCZNIE ze zmiennych środowiskowych.
 * Zero sekretów w pliku: wszystkie PROTEZA_* (i MySQL z compose) przychodzą
 * z env; brak = wartość pusta (serwis startuje, ale np. brak auth.secret
 * zatrzyma wejście HTTP z czytelnym błędem).
 *
 * Wzór dokumentacji sekcji: config/proteza.example.php.
 */
return [
    'server' => [
        'host' => '0.0.0.0',
        'port' => 80,
    ],

    'app' => [
        'env'      => getenv('PROTEZA_ENV') ?: 'prod',
        'base_url' => getenv('PROTEZA_BASE_URL') ?: '',
    ],

    'mail' => [
        'from'  => getenv('PROTEZA_MAIL_FROM') ?: 'proteza@localhost',
        'admin' => getenv('PROTEZA_MAIL_ADMIN') ?: '',
    ],

    'auth' => [
        'secret'         => getenv('PROTEZA_SECRET') ?: '',
        'internal_secret' => getenv('PROTEZA_INTERNAL_SECRET') ?: '',
    ],

    'storage' => [
        'dsn'  => getenv('PROTEZA_DB_DSN') ?: '',
        'user' => getenv('PROTEZA_DB_USER') ?: '',
        'pass' => getenv('PROTEZA_DB_PASS') ?: '',
        'jobs_table'     => 'proteza_jobs',
        'settings_table' => 'proteza_settings',
    ],

    'apilo' => [
        'panel_base'   => getenv('PROTEZA_APILO_PANEL_BASE') ?: '',
        'ui_login'     => getenv('PROTEZA_APILO_UI_LOGIN') ?: '',
        'ui_password'  => getenv('PROTEZA_APILO_UI_PASSWORD') ?: '',
        'api_endpoint' => getenv('PROTEZA_APILO_API_ENDPOINT') ?: '',
        'access_token' => getenv('PROTEZA_APILO_ACCESS_TOKEN') ?: '',
        'rest_client_id'     => getenv('PROTEZA_APILO_CLIENT_ID') ?: '',
        'rest_client_secret' => getenv('PROTEZA_APILO_CLIENT_SECRET') ?: '',
        'refresh_token'      => getenv('PROTEZA_APILO_REFRESH_TOKEN') ?: '',
    ],

    'sms' => [
        'driver'         => 'webhook',
        'webhook_secret' => getenv('PROTEZA_SMS_WEBHOOK_SECRET') ?: '',
        'sender'         => getenv('PROTEZA_SMS_SENDER') ?: 'Apilo',
        'code_pattern'   => getenv('PROTEZA_SMS_CODE_PATTERN') ?: '/kod\s+weryfikacyjny\s+to\s*(\d{6})\b/iu',
        'max_age_seconds' => 300,
        'wait_seconds'    => 25,
        'inbox_max'       => 100,
    ],

    'limits' => [
        'global' => [180, 60],
        'health' => [120, 60],
        'twofa'  => [10, 600],
    ],

    'queue' => [
        'sweep_on_request' => true,
        'inline_budget_s'  => 55,
        'spawn_timeout_ms' => 250,
    ],

    'gate' => [
        'alerts' => true,
    ],

    'keepalive' => [
        'enabled' => true,
    ],

    'session' => [
        'mode' => 'own', // w instalacji bez WP własna sesja (patrz SessionStore)
    ],

    'features' => [
        'sms_bridge' => true,
        'document'   => false,
    ],
];
