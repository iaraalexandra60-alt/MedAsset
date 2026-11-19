<?php

/*
 * MedAsset web entry point.
 *
 * The web server's document root is public/. Application code, views and
 * private configuration stay outside it. Routes are an explicit allowlist
 * (src/web/handlers.php); user input never selects a file to include.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/src/bootstrap.php';

use function MedAsset\Web\handle_request;
use function MedAsset\Web\open_environment_database;
use function MedAsset\Web\render;

try {
    $pdo = null;
    $openDatabase = function () use (&$pdo, $projectRoot): PDO {
        return $pdo ??= open_environment_database($projectRoot);
    };

    handle_request($openDatabase);
} catch (Throwable $exception) {
    // Internal details go to the server log only, never to the response.
    error_log('MedAsset request failed: ' . get_class($exception) . ' in '
        . $exception->getFile() . ':' . $exception->getLine());

    if (!headers_sent()) {
        render('error', [
            'title' => 'Something went wrong',
            'message' => 'The request could not be completed. Please try again later.',
        ], 500);
    }
}
