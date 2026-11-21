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
 *      that it declares 'environment' => 'production', does not point
 *      to a local database (medasset_dev, medasset_test) and names a
 *      MedAsset schema other than "public" (D019).
 *   2. Connect and confirm that the effective database and user are the
 *      configured ones.
 *   3. --check: report the PostgreSQL version, the state of the MedAsset
 *      schema (exists, owner, access by other roles) and which MedAsset
 *      tables exist in it (and whether their columns match), then stop.
 *      Nothing changes. Tables of other accounts in "public" are ignored.
 *   4. Otherwise: create the MedAsset schema owned by the current account
 *      if missing (stop if another role owns it), revoke all privileges of
 *      PUBLIC on it, ensure the tables in it (apply only when no table
 *      exists; stop on partial tables or different columns), create the missing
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
    $schema = $db['schema'];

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
        $state = describe_owned_schema($pdo, $schema);
        echo 'MedAsset schema: ' . $schema . PHP_EOL;
        echo 'Schema exists: ' . ($state['exists'] ? 'yes' : 'no') . PHP_EOL;
        if ($state['exists']) {
            echo 'Schema owned by the configured user: ' . ($state['owned_by_current_user'] ? 'yes' : 'no') . PHP_EOL;
            echo 'Other roles (PUBLIC) have privileges on the schema: ' . ($state['public_has_privileges'] ? 'yes' : 'no') . PHP_EOL;
        }
        $existing = find_existing_schema_tables($pdo, $schema);
        echo 'MedAsset tables present in the schema: ' . ($existing === [] ? 'none' : implode(', ', $existing)) . PHP_EOL;
        if (count($existing) === count(SCHEMA_EXPECTED_COLUMNS)) {
            $differences = find_schema_differences($pdo, $schema);
            echo $differences === [] ? 'Columns match the schema.' . PHP_EOL : "Differences:\n  " . implode("\n  ", $differences) . PHP_EOL;
        }
        echo 'Check finished. No changes made.' . PHP_EOL;
        exit(0);
    }

    if (!can_write_private_file(PRODUCTION_CREDENTIALS_PATH)) {
        throw new RuntimeException('The private credentials file cannot be written. No changes made.');
    }

    // 4. Schema, tables and demonstration data.
    echo ensure_owned_schema($pdo, $schema) === 'created'
        ? 'Schema ' . $schema . ' created, owned by the configured user, without privileges for other roles.' . PHP_EOL
        : 'Schema ' . $schema . ' already owned by the configured user; privileges of other roles revoked.' . PHP_EOL;
    echo ensure_schema($pdo, $schema) === 'applied'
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
