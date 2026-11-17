<?php

/*
 * Example private configuration for the test environment.
 *
 * Copy this file to config/local.test.php and replace the placeholder
 * password. config/local.test.php is excluded from version control.
 * Never put real credentials in this example file.
 *
 * Tests must only use the separate test database.
 */

return [
    'db' => [
        'host' => 'localhost',
        'port' => 5432,
        'name' => 'medasset_test',
        'user' => 'medasset_test_app',
        'password' => 'replace-with-local-password',
    ],
];
