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
];
