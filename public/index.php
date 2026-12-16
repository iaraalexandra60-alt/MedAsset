<?php

/*
 * MedAsset web entry point.
 *
 * Only this file and assets/ are public. Application code, views and
 * private configuration stay in a private folder:
 * - locally, the project folder (the parent of public/);
 * - on a server, the folder returned by app_root.php placed next to this
 *   file (see config/app_root.example.php and README.md).
 *
 * Routes are an explicit allowlist (src/web/handlers.php); user input
 * never selects a file to include.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

$projectRoot = (static function (): string {
    $appRootFile = __DIR__ . '/app_root.php';
    $root = is_file($appRootFile) ? require $appRootFile : dirname(__DIR__);

    return is_string($root) ? rtrim($root, '/\\') : '';
})();

if ($projectRoot === '' || !is_file($projectRoot . '/src/bootstrap.php')) {
    // The private application folder cannot be found: log a fixed line
    // (no paths) and show a generic page.
    error_log('MedAsset technical failure: operation=bootstrap application folder not found');
    http_response_code(500);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>MedAsset</title></head>'
        . '<body><h1>Something went wrong</h1><p>The application is not available. Please try again later.</p></body></html>';
    exit;
}

require_once $projectRoot . '/src/bootstrap.php';

use function MedAsset\log_technical_failure;
use function MedAsset\Web\apply_runtime_settings;
use function MedAsset\Web\handle_request;
use function MedAsset\Web\load_pharmaflow_settings;
use function MedAsset\Web\open_environment_database;
use function MedAsset\Web\render;

try {
    apply_runtime_settings($projectRoot);

    $pdo = null;
    $openDatabase = function () use (&$pdo, $projectRoot): PDO {
        return $pdo ??= open_environment_database($projectRoot);
    };

    $loadPharmaFlowSettings = fn () => load_pharmaflow_settings($projectRoot);

    handle_request($openDatabase, $loadPharmaFlowSettings);
} catch (Throwable $exception) {
    // Unexpected technical failure: a safe line in the private server log
    // (no message, no request data), and a generic page for the user.
    log_technical_failure('web request', $exception);

    if (!headers_sent()) {
        render('error', [
            'title' => 'Something went wrong',
            'message' => 'The request could not be completed. Please try again later.',
        ], 500);
    }
}
