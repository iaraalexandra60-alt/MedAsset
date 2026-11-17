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
];
