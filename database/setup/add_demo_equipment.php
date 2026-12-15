<?php

/*
 * Adds the missing demonstration equipment items (D022) to the
 * development or production database, after migration 001.
 *
 * Usage:
 *   php database/setup/add_demo_equipment.php --environment=development --dry-run
 *   php database/setup/add_demo_equipment.php --environment=development
 *
 * --environment is required: development or production (the test database
 * must stay without demonstration data). The configuration is checked
 * before connecting and the connection identity after connecting.
 *
 * Only items whose code does not exist are created. Existing equipment,
 * accounts, fault reports and work orders are never changed, so a second
 * run creates nothing. --dry-run rolls the transaction back.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/schema_setup.php';
require_once __DIR__ . '/demo_data.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Web\assert_environment_config;
use function MedAsset\Web\load_environment_config;

use const MedAsset\Web\ENVIRONMENTS;

$projectRoot = dirname(__DIR__, 2);
$options = getopt('', ['environment:', 'dry-run']);
$environment = is_string($options['environment'] ?? null) ? $options['environment'] : '';
$dryRun = array_key_exists('dry-run', $options);

if (!in_array($environment, ['development', 'production'], true)) {
    fwrite(STDERR, "Usage: php database/setup/add_demo_equipment.php --environment=development|production [--dry-run]\nNo changes made.\n");
    exit(1);
}

try {
    $config = load_environment_config($projectRoot, $environment);
    $db = load_database_config($projectRoot . '/' . ENVIRONMENTS[$environment]['config']);
    assert_environment_config($environment, $config, $db);
    $schema = $db['schema'] ?? 'public';

    $pdo = connect_database($db);
    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    if ($database !== $db['name'] || $user !== $db['user']) {
        throw new RuntimeException('Effective connection identity differs from the configuration. No changes made.');
    }
    echo "Connected to the {$environment} database; schema {$schema}." . PHP_EOL;

    if (schema_state($pdo, $schema) !== SCHEMA_STATE_CURRENT) {
        throw new RuntimeException('The database is not in the current structure. Run migrate_database.php first. No changes made.');
    }

    $pdo->beginTransaction();
    $created = create_missing_demo_equipment($pdo);
    $total = (int) $pdo->query('SELECT count(*) FROM equipment')->fetchColumn();
    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: {$created} equipment item(s) would be created. Rolled back; no changes made." . PHP_EOL;
    } else {
        $pdo->commit();
        echo "Equipment created: {$created}; equipment items in total: {$total}." . PHP_EOL;
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
