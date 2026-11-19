<?php

/*
 * Applies database/schema.sql to the test database (medasset_test).
 *
 * Usage (from the project root):
 *   php database/setup/apply_test_schema.php
 *
 * Safety steps, in order:
 *   1. Check that config/local.test.php targets the test environment
 *      before opening any connection.
 *   2. Confirm the effective database and user of the connection.
 *   3. Apply the schema only when no MedAsset table exists; change
 *      nothing when all tables exist with the expected columns; stop
 *      without changes otherwise (see schema_setup.php).
 *
 * Nothing is dropped or recreated.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/data/database.php';
require_once __DIR__ . '/../../tests/Support/test_database.php';
require_once __DIR__ . '/schema_setup.php';

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\Tests\Support\TEST_DATABASE_NAME;
use const MedAsset\Tests\Support\TEST_DATABASE_USER;

try {
    $pdo = open_test_database();

    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    echo "Connected to {$database} as {$user}." . PHP_EOL;
    if ($database !== TEST_DATABASE_NAME || $user !== TEST_DATABASE_USER) {
        throw new RuntimeException('Effective connection identity is not the test environment. No changes made.');
    }

    $result = ensure_schema($pdo);
    echo $result === 'applied'
        ? 'Schema applied: users, equipment, fault_reports, work_orders.' . PHP_EOL
        : 'All schema tables already exist. No changes made.' . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Schema not applied: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
