<?php

/*
 * Example private configuration for the production environment (FEUP).
 *
 * Copy to config/local.production.php in the private application folder
 * on the server and replace every placeholder. The real file is excluded
 * from version control and must never be placed under public_html.
 * Never put real credentials in this example file.
 */

return [
    // Required: confirms that this file is meant for production.
    'environment' => 'production',

    'db' => [
        'host' => 'database-host.example',
        'port' => 5432,
        'name' => 'database_name',
        'user' => 'database_user',
        'password' => 'replace-with-local-password',
        // Required in production: the only schema where MedAsset keeps and
        // looks for its tables (D019). Never "public".
        'schema' => 'medasset',
    ],

    'app' => [
        // Optional: private log file for technical failures. Used only if
        // its folder exists and is writable by the web server's PHP.
        'error_log' => '/home/your-user/medasset_app/logs/php-errors.log',
    ],
];
