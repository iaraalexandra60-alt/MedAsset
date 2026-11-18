<?php

/*
 * Test database helpers.
 *
 * Database tests must only use the separate test database.
 * The configuration is checked before any connection is opened.
 */

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use PDO;
use RuntimeException;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;

const TEST_DATABASE_NAME = 'medasset_test';
const TEST_DATABASE_USER = 'medasset_test_app';
const TEST_CONFIG_PATH = __DIR__ . '/../../config/local.test.php';

/**
 * Throws unless the configuration points to the test environment.
 * It never opens a connection.
 */
function assert_test_database_config(#[\SensitiveParameter] array $db): void
{
    if (($db['name'] ?? null) !== TEST_DATABASE_NAME) {
        throw new RuntimeException(sprintf(
            'Refusing to run database tests: configured database is "%s", expected "%s".',
            (string) ($db['name'] ?? ''),
            TEST_DATABASE_NAME
        ));
    }

    if (($db['user'] ?? null) !== TEST_DATABASE_USER) {
        throw new RuntimeException(sprintf(
            'Refusing to run database tests: configured user is "%s", expected "%s".',
            (string) ($db['user'] ?? ''),
            TEST_DATABASE_USER
        ));
    }
}

/**
 * Loads config/local.test.php, checks that it targets the test
 * environment, and only then opens the connection.
 */
function open_test_database(): PDO
{
    $db = load_database_config(TEST_CONFIG_PATH);
    assert_test_database_config($db);

    return connect_database($db);
}
