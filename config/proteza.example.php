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

    // Auth REST: Authorization: Bearer <secret>
    'auth' => [
        'secret' => getenv('PROTEZA_SECRET') ?: '',   // 'apa_' + 48 hex
        'internal_secret' => getenv('PROTEZA_INTERNAL_SECRET') ?: '',
    ],

    'storage' => [
        'dsn'  => getenv('PROTEZA_DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=proteza',
        'user' => getenv('PROTEZA_DB_USER') ?: 'proteza',
        'pass' => getenv('PROTEZA_DB_PASS') ?: '',
    ],

    'apilo' => [
        'panel_base' => '',        // np. https://twoj-panel.apilo.com
        'ui_login'   => '',
        'ui_password' => '',
        'rest_base'  => '',        // REST Apilo (OAuth2), gdy skonfigurowane
        'rest_client_id' => '',
        'rest_client_secret' => '',
    ],

    'sms' => [
        'driver'  => 'webhook',    // webhook | pull — sterownik źródła SMS
        'webhook_secret' => getenv('PROTEZA_SMS_WEBHOOK_SECRET') ?: '',
        'sender'  => 'Apilo',      // fragment nadawcy, którego szukamy
        'code_pattern' => '/kod\s+weryfikacyjny\s+to\s*(\d{6})\b/iu',
        'max_age_seconds' => 300,
        'wait_seconds' => 25,
    ],

    'features' => [
        'sms_bridge' => true,
        'document'   => false,
    ],
];
