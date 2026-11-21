<?php

/*
 * Prepares the development database (medasset_dev) for local use.
 *
 * Usage (from the project root):
 *   php database/setup/setup_dev_database.php
 *
 * Steps, in order:
 *   1. Check that config/local.php targets medasset_dev with medasset_app
 *      before connecting, then confirm the effective connection identity.
 *   2. Ensure the schema (see schema_setup.php): apply it when no table
 *      exists, keep it when compatible, stop on any difference.
 *   3. Create the fictional demonstration accounts and equipment that are
 *      missing (see demo_data.php). Existing rows are never changed.
 *   4. Append the passwords of new accounts to the private file
 *      config/local.demo-accounts.txt (ignored by Git).
 *   5. Create one demonstration fault report, only if that equipment has
 *      no report yet.
 *
 * Passwords are never printed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/schema_setup.php';
require_once __DIR__ . '/demo_data.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;

const DEV_DATABASE_NAME = 'medasset_dev';
const DEV_DATABASE_USER = 'medasset_app';
const DEV_CONFIG_PATH = __DIR__ . '/../../config/local.php';
const DEV_CREDENTIALS_PATH = __DIR__ . '/../../config/local.demo-accounts.txt';

try {
    // 1. Configuration and identity.
    $db = load_database_config(DEV_CONFIG_PATH);
    if ($db['name'] !== DEV_DATABASE_NAME || $db['user'] !== DEV_DATABASE_USER) {
        throw new RuntimeException('config/local.php does not target medasset_dev with medasset_app. No changes made.');
    }
    $pdo = connect_database($db);
    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    echo "Connected to {$database} as {$user}." . PHP_EOL;
    if ($database !== DEV_DATABASE_NAME || $user !== DEV_DATABASE_USER) {
        throw new RuntimeException('Effective connection identity is not the development environment. No changes made.');
    }
    if (!can_write_private_file(DEV_CREDENTIALS_PATH)) {
        throw new RuntimeException('The private credentials file cannot be written. No changes made.');
    }

    // 2. Schema.
    echo ensure_schema($pdo) === 'applied'
        ? 'Schema applied.' . PHP_EOL
        : 'Schema already present and compatible. No schema changes.' . PHP_EOL;

    // 3 to 5. Demonstration data.
    run_demo_data_setup($pdo, DEV_CREDENTIALS_PATH, 'local');

    echo 'Development database ready.' . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Setup stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
