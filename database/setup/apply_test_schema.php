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
 *   3. Check which MedAsset tables already exist:
 *      - all of them: nothing is changed;
 *      - only some: stop without changes (manual review needed);
 *      - none: apply the schema in one transaction.
 *
 * Nothing is dropped or recreated.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/data/database.php';
require_once __DIR__ . '/../../tests/Support/test_database.php';

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\Tests\Support\TEST_DATABASE_NAME;
use const MedAsset\Tests\Support\TEST_DATABASE_USER;

const SCHEMA_TABLES = ['users', 'equipment', 'fault_reports', 'work_orders'];

try {
    $pdo = open_test_database();

    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    echo "Connected to {$database} as {$user}." . PHP_EOL;
    if ($database !== TEST_DATABASE_NAME || $user !== TEST_DATABASE_USER) {
        throw new RuntimeException('Effective connection identity is not the test environment. No changes made.');
    }

    $existing = [];
    $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
    foreach (SCHEMA_TABLES as $table) {
        $check->execute(['name' => 'public.' . $table]);
        if ($check->fetchColumn()) {
            $existing[] = $table;
        }
    }

    if (count($existing) === count(SCHEMA_TABLES)) {
        echo 'All schema tables already exist. No changes made.' . PHP_EOL;
        exit(0);
    }
    if ($existing !== []) {
        throw new RuntimeException(
            'Some schema tables already exist (' . implode(', ', $existing) . '). '
            . 'No changes made; review the database manually.'
        );
    }

    $sql = file_get_contents(__DIR__ . '/../schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Could not read database/schema.sql.');
    }

    $pdo->beginTransaction();
    $pdo->exec($sql);
    $pdo->commit();

    echo 'Schema applied: ' . implode(', ', SCHEMA_TABLES) . '.' . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Schema not applied: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
