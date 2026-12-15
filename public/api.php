<?php

/*
 * MedAsset REST API entry point (D021, D023).
 *
 * Separate from index.php: it never starts a session, sets cookies or
 * renders HTML. Requests reach it as /api.php/v1/... (PATH_INFO) or, when
 * the server rewrites URLs, as /api/v1/... (see DEPLOYMENT.md).
 *
 * The private application folder is found as in index.php (app_root.php
 * next to this file on the server, the project folder locally).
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
    error_log('MedAsset technical failure: operation=api bootstrap application folder not found');
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":{"code":"service_unavailable","message":"The API is not available."}}';
    exit;
}

require_once $projectRoot . '/src/bootstrap.php';

use MedAsset\Api\ApiError;

use function MedAsset\Api\handle_api_request;
use function MedAsset\Api\send_api_headers;
use function MedAsset\Api\send_error;
use function MedAsset\log_technical_failure;
use function MedAsset\Web\apply_runtime_settings;
use function MedAsset\Web\open_environment_database;

try {
    apply_runtime_settings($projectRoot);

    $pdo = null;
    $openDatabase = function () use (&$pdo, $projectRoot): PDO {
        return $pdo ??= open_environment_database($projectRoot);
    };

    handle_api_request($projectRoot, $openDatabase);
} catch (Throwable $exception) {
    // Safe line in the private log (no message, no request data, no key)
    // and a generic JSON error for the client.
    log_technical_failure('api request', $exception);

    if (!headers_sent()) {
        send_api_headers();
        send_error(ApiError::InternalError);
    }
}
