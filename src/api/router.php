<?php

/*
 * REST API request handling (D021, D023). Separate from the web routes
 * in src/web/handlers.php: no session, cookies, CSRF or HTML.
 *
 * Order of the checks for every request:
 *   1. HTTPS in production (403 https_required);
 *   2. at least one configured key (503 service_unavailable);
 *   3. a valid X-API-Key header (401 unauthorized);
 *   4. a known path (404 not_found) and an allowed method
 *      (405 method_not_allowed, with an Allow header);
 *   5. the handler.
 * Authentication comes before routing, so clients without a key cannot
 * discover which paths exist.
 */

declare(strict_types=1);

namespace MedAsset\Api;

use function MedAsset\Web\current_environment;
use function MedAsset\Web\is_https_request;
use function MedAsset\Web\load_environment_config;

/** Version prefix of every API path. */
const API_VERSION = 'v1';

/**
 * Allowlist of paths (after the API prefix) and methods. The equipment
 * endpoint uses a provisional contract (API.md, D025).
 */
/**
 * Path => method => [handler, permission the client needs (null: any
 * authenticated client)]. The permission comes from the client of the
 * API key (api_client_can(), D028).
 */
const API_ROUTES = [
    'v1/status' => ['GET' => ['show_status', null]],
    'v1/equipment' => ['GET' => ['show_equipment', API_PERMISSION_READ_EQUIPMENT]],
    'v1/fault-reports' => ['POST' => ['create_fault_report', API_PERMISSION_REPORT_FAULTS]],
];

/**
 * The requested API path without slashes at the ends, for example
 * "v1/status". It comes from PATH_INFO: /api.php/v1/status directly, or
 * /api/v1/status when the server rewrites it to api.php/v1/status.
 */
function requested_api_path(): string
{
    $pathInfo = $_SERVER['PATH_INFO'] ?? '';

    return is_string($pathInfo) ? trim($pathInfo, '/') : '';
}

/**
 * Handles one API request. $openDatabase opens the connection lazily,
 * only for handlers that need it.
 */
function handle_api_request(string $projectRoot, callable $openDatabase): void
{
    send_api_headers();

    $environment = current_environment($projectRoot);
    $transportError = transport_error($environment, is_https_request());
    if ($transportError !== null) {
        send_error($transportError);
        return;
    }

    $keys = configured_api_keys(load_environment_config($projectRoot, $environment), $environment);
    if ($keys === []) {
        send_error(ApiError::ServiceUnavailable);
        return;
    }
    $client = authenticated_api_client($_SERVER['HTTP_X_API_KEY'] ?? null, $keys);
    if ($client === null) {
        send_error(ApiError::Unauthorized);
        return;
    }

    $path = requested_api_path();
    if (!array_key_exists($path, API_ROUTES)) {
        send_error(ApiError::NotFound);
        return;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $route = API_ROUTES[$path][$method] ?? null;
    if ($route === null) {
        header('Allow: ' . implode(', ', array_keys(API_ROUTES[$path])));
        send_error(ApiError::MethodNotAllowed);
        return;
    }
    [$handler, $permission] = $route;
    if ($permission !== null && !api_client_can($client, $permission)) {
        send_error(ApiError::Forbidden);
        return;
    }

    (__NAMESPACE__ . '\\' . $handler)($openDatabase, $client);
}

/**
 * GET /api/v1/status: confirms that the API answers and that the key is
 * valid. It does not use the database. Technical endpoint of MedAsset,
 * not part of the agreed contracts (API.md).
 */
function show_status(callable $openDatabase, string $client): void
{
    send_json(['status' => 'ok', 'api_version' => API_VERSION]);
}
