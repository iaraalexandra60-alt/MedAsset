<?php

/*
 * Migration rehearsal helper (DEPLOYMENT.md, phase 2 step 7), used by
 * deploy/restore_rehearsal.ps1. Works ONLY on the temporary local
 * PostgreSQL 17 instance of the rehearsal: host 127.0.0.1, port 5433,
 * database medasset_restore_check, and the server must report a local
 * address. It refuses anything else, so it can never touch production
 * (the production tunnel uses port 15432).
 *
 * Usage: php deploy/rehearsal_migrate.php <precheck|dry-run|migrate> <role>
 * The role connects without a password (trust, local instance only).
 * Prints one line per fact; no data.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../database/setup/migrations.php';
require_once __DIR__ . '/feup_a3_precheck.php';

const REHEARSAL_HOST = '127.0.0.1';
const REHEARSAL_PORT = 5433;
const REHEARSAL_DATABASE = 'medasset_restore_check';
const REHEARSAL_SCHEMA = 'medasset';

[$mode, $role] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!in_array($mode, ['precheck', 'dry-run', 'migrate'], true) || preg_match('/^[A-Za-z0-9._-]+$/', $role) !== 1) {
    fwrite(STDERR, "Usage: php deploy/rehearsal_migrate.php <precheck|dry-run|migrate> <role>\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', REHEARSAL_HOST, REHEARSAL_PORT, REHEARSAL_DATABASE),
        $role,
        null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $address = (string) $pdo->query('SELECT host(inet_server_addr())')->fetchColumn();
    if ($address !== REHEARSAL_HOST || $pdo->query('SELECT current_database()')->fetchColumn() !== REHEARSAL_DATABASE) {
        fwrite(STDERR, "Not the local rehearsal instance. Nothing was done.\n");
        exit(1);
    }

    if ($mode === 'precheck') {
        $report = production_precheck($pdo, REHEARSAL_SCHEMA);
        echo 'structure=', $report['structure'], PHP_EOL;
        echo 'migration_compatible=', $report['migration_compatible'] ? 'yes' : 'no', PHP_EOL;
        exit(0);
    }

    $result = migrate_schema($pdo, REHEARSAL_SCHEMA, $mode === 'migrate');
    echo 'migration=', $result, PHP_EOL;
    echo 'schema_state=', schema_state($pdo, REHEARSAL_SCHEMA), PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Rehearsal step failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
