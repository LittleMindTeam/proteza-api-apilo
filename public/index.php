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

$app = Bootstrap::app();

$request = ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
$app->run($request);
