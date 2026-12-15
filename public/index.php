<?php

declare(strict_types=1);

/**
 * Front controller — punkt wejścia HTTP serwisu (nginx/php-fpm → ten plik).
 *
 *   nginx:  try_files $uri $uri/ /index.php?$query_string;
 *   dev:    composer serve  (php -S 127.0.0.1:8080 -t public)
 *
 * Konfiguracja: env PROTEZA_CONFIG albo config/proteza.php.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use ProtezaApi\Bootstrap;
use Slim\Factory\ServerRequestCreatorFactory;

// Boot potrafi rzucić (brak configu, pusty auth.secret, brak tabel) —
// SUROWY wyjątek wyciekałby w display_errors=On ze ścieżkami i stackiem.
// Na zewnątrz stabilny kod, treść do error_log.
try {
    $app = Bootstrap::app();
} catch (\Throwable $e) {
    error_log('[proteza] boot failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error'   => ['code' => 'boot_failed', 'message' => 'Błąd konfiguracji serwisu.', 'status' => 500],
    ]);
    exit;
}

$request = ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
$app->run($request);
