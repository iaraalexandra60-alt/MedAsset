<?php

/*
 * Example private configuration for the development environment.
 *
 * Copy this file to config/local.php and replace the placeholder
 * password. config/local.php is excluded from version control.
 * Never put real credentials in this example file.
 */

return [
    'db' => [
        'host' => 'localhost',
        'port' => 5432,
        'name' => 'medasset_dev',
        'user' => 'medasset_app',
        'password' => 'replace-with-local-password',
    ],

    // Optional: REST API keys (D021, D023), to call the API locally.
    // Without a valid key (at least 32 characters, not "replace-with..."),
    // the API answers 503 service_unavailable. The automated tests use a
    // fictional key of their own and do not need this section.
    'api' => [
        'keys' => [
            'local' => 'replace-with-a-random-key-of-at-least-32-characters',
        ],
    ],

    // Optional: PharmaFlow API client (D026), for the "Medication-related
    // equipment demand" section of the dashboard. Without a valid key the
    // section shows that the connection is not configured. Plain HTTP is
    // accepted only for a local test server (127.0.0.1 or localhost), and
    // the dashboard then marks the numbers as not real PharmaFlow data.
    'pharmaflow' => [
        'base_url' => 'https://gnomo.fe.up.pt/~pharmaflow-user/pharmaflow/public/api/v1',
        'api_key' => 'replace-with-the-key-given-by-pharmaflow',
    ],
];
