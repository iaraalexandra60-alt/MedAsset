<?php

/*
 * Private backup and reset of the demonstration activity (fault reports
 * and work orders) of the production database (FEUP), schema from
 * config/local.production.php (D019). Run on the server, from the
 * private application folder, only after the developer has authorized it.
 *
 * Usage:
 *   php database/setup/reset_production_demo_activity.php --backup
 *       Read-only towards the database. Writes the current fault reports
 *       and work orders to a new private file backups/demo-activity-*.jsonl
 *       (mode 600, folder mode 700) and prints the same rows (no accounts,
 *       passwords or hashes) for the delivery document.
 *   php database/setup/reset_production_demo_activity.php --reset
 *       Writes a new backup first, then deletes every fault report and work
 *       order of the MedAsset schema and restarts their identifiers, in one
 *       transaction. Accounts, passwords and equipment are kept.
 *
 * Without an option it only prints this usage. Nothing outside the
 * MedAsset schema is read for the backup or changed by the reset.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/schema_setup.php';
require_once __DIR__ . '/demo_activity.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Web\assert_environment_config;

const ACTIVITY_CONFIG_PATH = __DIR__ . '/../../config/local.production.php';
const ACTIVITY_BACKUP_DIR = __DIR__ . '/../../backups';

$mode = array_values(array_intersect(array_slice($argv, 1), ['--backup', '--reset']));
if (count($mode) !== 1) {
    fwrite(STDERR, "Usage: php database/setup/reset_production_demo_activity.php --backup | --reset\nNo changes made.\n");
    exit(1);
}
$mode = $mode[0];

try {
    if (!is_file(ACTIVITY_CONFIG_PATH)) {
        throw new RuntimeException('config/local.production.php was not found. No changes made.');
    }
    $config = require ACTIVITY_CONFIG_PATH;
    $db = load_database_config(ACTIVITY_CONFIG_PATH);
    assert_environment_config('production', is_array($config) ? $config : [], $db);
    $schema = $db['schema'];

    $pdo = connect_database($db);
    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    if ($database !== $db['name'] || $user !== $db['user']) {
        throw new RuntimeException('Effective connection identity differs from the configuration. No changes made.');
    }
    echo 'Connected to the configured production database; schema ' . $schema . '.' . PHP_EOL;

    // Backup (both modes), read-only towards the database.
    if (!is_dir(ACTIVITY_BACKUP_DIR) && !mkdir(ACTIVITY_BACKUP_DIR, 0700)) {
        throw new RuntimeException('The private backups folder cannot be created. No changes made.');
    }
    chmod(ACTIVITY_BACKUP_DIR, 0700);
    $pdo->beginTransaction();
    $pdo->exec('SET TRANSACTION READ ONLY');
    $export = export_demo_activity($pdo, $schema);
    $pdo->commit();
    // Random suffix: two runs in the same second never share a file name.
    $file = 'demo-activity-' . gmdate('Ymd-His') . 'Z-' . bin2hex(random_bytes(3)) . '.jsonl';
    write_demo_activity_backup($export, ACTIVITY_BACKUP_DIR . '/' . $file);
    echo sprintf(
        'Backup written: backups/%s (mode 600): %d fault reports, %d work orders, %d external report records.',
        $file,
        count($export['fault_reports']),
        count($export['work_orders']),
        count($export['external_fault_reports'])
    ) . PHP_EOL;

    if ($mode === '--backup') {
        echo '--- Rows for the delivery document (no accounts, passwords or hashes) ---' . PHP_EOL;
        echo file_get_contents(ACTIVITY_BACKUP_DIR . '/' . $file);
        echo '--- End. No database changes made. ---' . PHP_EOL;
        exit(0);
    }

    $result = reset_demo_activity($pdo, $schema);
    echo sprintf(
        'Reset done: %d fault reports, %d work orders and %d external report records deleted; identifiers restart at 1. '
        . 'Kept: %d accounts (passwords unchanged) and %d equipment items, all Available.',
        $result['deleted_fault_reports'],
        $result['deleted_work_orders'],
        $result['deleted_external_fault_reports'],
        $result['users'],
        $result['equipment']
    ) . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
