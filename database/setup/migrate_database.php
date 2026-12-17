<?php

/*
 * Converts a MedAsset database in the Assignment 2 structure to the
 * current structure (migrations 001 and 002, D022 and D028). Run from the project root
 * (or, on the server, from the private application folder).
 *
 * Usage:
 *   php database/setup/migrate_database.php --environment=test --dry-run
 *   php database/setup/migrate_database.php --environment=test
 *
 * --environment is required: test, development or production. The
 * configuration of that environment is checked before connecting
 * (database name for test and development; declared environment, non-local
 * database and own schema for production), and the effective connection
 * identity is checked after connecting.
 *
 * --dry-run runs the migration and rolls it back: nothing is kept.
 * Without it, the migration is committed in one transaction. A database
 * already in the current structure is left unchanged. Nothing is dropped
 * except the old equipment.department column, after its values have been
 * converted to department codes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/migrations.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Web\assert_environment_config;
use function MedAsset\Web\load_environment_config;

use const MedAsset\Web\ENVIRONMENTS;

$projectRoot = dirname(__DIR__, 2);
$options = getopt('', ['environment:', 'dry-run']);
$environment = is_string($options['environment'] ?? null) ? $options['environment'] : '';
$dryRun = array_key_exists('dry-run', $options);

if (!array_key_exists($environment, ENVIRONMENTS)) {
    fwrite(STDERR, "Usage: php database/setup/migrate_database.php --environment=test|development|production [--dry-run]\nNo changes made.\n");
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
    $before = schema_state($pdo, $schema);
    echo 'Structure before: ' . $before . '.' . PHP_EOL;
    $pending = $before === SCHEMA_STATE_ASSIGNMENT2 ? 'migrations 001 and 002' : 'migration 002';

    $result = migrate_schema($pdo, $schema, commit: !$dryRun);
    echo match ($result) {
        'applied' => "Applied {$pending} (D022, D028).",
        'would_apply' => "Dry run: {$pending} would apply successfully. Rolled back; no changes made.",
        'already_current' => 'Already in the current structure. No changes made.',
    } . PHP_EOL;
    echo 'Structure after: ' . schema_state($pdo, $schema) . '.' . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Migration stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
