<?php

/*
 * Prepares the production database (FEUP) for the published application.
 * Run on the server, from the private application folder, only after the
 * developer has authorized it.
 *
 * Usage:
 *   php database/setup/setup_production_database.php --check   # read-only
 *   php database/setup/setup_production_database.php           # applies
 *
 * Steps, in order:
 *   1. Load config/local.production.php and check, before connecting,
 *      that it declares 'environment' => 'production' and does not point
 *      to a local database (medasset_dev, medasset_test).
 *   2. Connect and confirm that the effective database and user are the
 *      configured ones.
 *   3. --check: report the PostgreSQL version and which MedAsset tables
 *      exist (and whether their columns match), then stop. Nothing changes.
 *   4. Otherwise: ensure the schema (apply only when no table exists; stop
 *      on partial tables or different columns), create the missing
 *      demonstration accounts and equipment, append their passwords to the
 *      private file config/local.production-demo-accounts.txt, and create
 *      the demonstration fault report once.
 *
 * Nothing is dropped or recreated. Passwords are never printed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/schema_setup.php';
require_once __DIR__ . '/demo_data.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Web\assert_environment_config;

const PRODUCTION_CONFIG_PATH = __DIR__ . '/../../config/local.production.php';
const PRODUCTION_CREDENTIALS_PATH = __DIR__ . '/../../config/local.production-demo-accounts.txt';

$checkOnly = in_array('--check', array_slice($argv, 1), true);

try {
    // 1. Configuration, before connecting.
    if (!is_file(PRODUCTION_CONFIG_PATH)) {
        throw new RuntimeException('config/local.production.php was not found. No changes made.');
    }
    $config = require PRODUCTION_CONFIG_PATH;
    if (!is_array($config)) {
        throw new RuntimeException('config/local.production.php is invalid. No changes made.');
    }
    $db = load_database_config(PRODUCTION_CONFIG_PATH);
    assert_environment_config('production', $config, $db);

    // 2. Effective identity.
    $pdo = connect_database($db);
    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    echo 'Connected to the configured production database.' . PHP_EOL;
    if ($database !== $db['name'] || $user !== $db['user']) {
        throw new RuntimeException('Effective connection identity differs from the configuration. No changes made.');
    }

    // 3. Read-only check.
    if ($checkOnly) {
        $pdo->exec('SET default_transaction_read_only = on');
        echo 'PostgreSQL: ' . $pdo->query('SHOW server_version')->fetchColumn() . PHP_EOL;
        $existing = [];
        $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
        foreach (array_keys(SCHEMA_EXPECTED_COLUMNS) as $table) {
            $check->execute(['name' => 'public.' . $table]);
            if ($check->fetchColumn()) {
                $existing[] = $table;
            }
        }
        echo 'MedAsset tables present: ' . ($existing === [] ? 'none' : implode(', ', $existing)) . PHP_EOL;
        if (count($existing) === count(SCHEMA_EXPECTED_COLUMNS)) {
            $differences = find_schema_differences($pdo);
            echo $differences === [] ? 'Columns match the schema.' . PHP_EOL : "Differences:\n  " . implode("\n  ", $differences) . PHP_EOL;
        }
        echo 'Check finished. No changes made.' . PHP_EOL;
        exit(0);
    }

    if (!can_write_private_file(PRODUCTION_CREDENTIALS_PATH)) {
        throw new RuntimeException('The private credentials file cannot be written. No changes made.');
    }

    // 4. Schema and demonstration data.
    echo ensure_schema($pdo) === 'applied'
        ? 'Schema applied.' . PHP_EOL
        : 'Schema already present and compatible. No schema changes.' . PHP_EOL;
    run_demo_data_setup($pdo, PRODUCTION_CREDENTIALS_PATH, 'production');

    echo 'Production database ready.' . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Setup stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
