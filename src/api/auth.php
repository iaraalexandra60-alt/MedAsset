<?php

/*
 * API authentication (D021, D023): the X-API-Key header compared with
 * the keys of the private configuration, and HTTPS in production.
 *
 * Keys are never logged or returned. A key shorter than
 * API_KEY_MIN_LENGTH, or still the example placeholder, is ignored, so a
 * copied example file cannot open the API.
 */

declare(strict_types=1);

namespace MedAsset\Api;

const API_KEY_MIN_LENGTH = 32;
const API_KEY_PLACEHOLDER_PREFIX = 'replace-with';

/**
 * Environment variable with a fictional key for the automated tests.
 * Read only when the environment is "test".
 */
const TEST_API_KEY_VARIABLE = 'MEDASSET_TEST_API_KEY';
/** Test environment only: a fictional client with no permission ("tests_limited"). */
const TEST_LIMITED_API_KEY_VARIABLE = 'MEDASSET_TEST_LIMITED_API_KEY';

/**
 * Accepted keys by client name, from 'api' => ['keys' => [...]] in the
 * private configuration of the environment. In the test environment, a
 * fictional key may also come from MEDASSET_TEST_API_KEY.
 *
 * @param array<string, mixed> $config
 * @return array<string, string>
 */
function configured_api_keys(array $config, string $environment): array
{
    $configured = $config['api']['keys'] ?? [];
    $keys = is_array($configured) ? $configured : [];

    if ($environment === 'test') {
        $testKey = getenv(TEST_API_KEY_VARIABLE);
        if (is_string($testKey)) {
            $keys['tests'] = $testKey;
        }
        $limitedKey = getenv(TEST_LIMITED_API_KEY_VARIABLE);
        if (is_string($limitedKey)) {
            $keys['tests_limited'] = $limitedKey;
        }
    }

    return array_filter(
        $keys,
        fn (mixed $key, mixed $client): bool => is_string($client)
            && is_string($key)
            && strlen($key) >= API_KEY_MIN_LENGTH
            && !str_starts_with($key, API_KEY_PLACEHOLDER_PREFIX),
        ARRAY_FILTER_USE_BOTH
    );
}

/**
 * The client whose key was provided (the key of $keys that matched), or
 * null. Uses hash_equals() and compares with every key, so the time does
 * not depend on which key matched. The client name decides what the
 * request may do (API_CLIENT_PERMISSIONS, D028); nothing sent in the
 * request body or headers can change it.
 *
 * @param array<string, string> $keys client => key
 */
function authenticated_api_client(mixed $provided, array $keys): ?string
{
    if (!is_string($provided) || $provided === '') {
        return null;
    }

    $client = null;
    foreach ($keys as $name => $key) {
        if (hash_equals($key, $provided) && $client === null) {
            $client = (string) $name;
        }
    }

    return $client;
}

/**
 * True when the provided key matches one of the accepted keys.
 *
 * @param array<string, string> $keys
 */
function is_valid_api_key(mixed $provided, array $keys): bool
{
    return authenticated_api_client($provided, $keys) !== null;
}

/** What an authenticated client may do (D028). */
const API_PERMISSION_READ_EQUIPMENT = 'read_equipment';
const API_PERMISSION_REPORT_FAULTS = 'report_faults';

/**
 * Permissions of each API client. A configured client that is not listed
 * here can only call GET /api/v1/status. "tests" is the fictional client
 * of the automated tests (MEDASSET_TEST_API_KEY, test environment only).
 */
const API_CLIENT_PERMISSIONS = [
    'pharmaflow' => [API_PERMISSION_READ_EQUIPMENT, API_PERMISSION_REPORT_FAULTS],
    'tests' => [API_PERMISSION_READ_EQUIPMENT, API_PERMISSION_REPORT_FAULTS],
];

function api_client_can(string $client, string $permission): bool
{
    return in_array($permission, API_CLIENT_PERMISSIONS[$client] ?? [], true);
}

/**
 * HTTPS is required in production. Local environments (development and
 * test) use plain HTTP on 127.0.0.1.
 */
function transport_error(string $environment, bool $isHttps): ?ApiError
{
    return $environment === 'production' && !$isHttps ? ApiError::HttpsRequired : null;
}
