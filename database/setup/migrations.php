<?php

/*
 * Database migrations (D022, D028).
 *
 * migrate_schema() converts a database to the current structure by
 * applying, in order, the migrations it does not have yet:
 * - Assignment 2 structure: 001 then 002;
 * - Assignment 3 structure before 002 (migration_001): 002.
 * Guarantees:
 * - one transaction for all of them; if anything fails, nothing changes;
 * - a transaction-level advisory lock, so two runs cannot overlap;
 * - the state is checked again inside the transaction;
 * - the result is checked against database/schema.sql before committing;
 * - a database already in the current structure is left unchanged;
 * - with $commit = false (dry run), the same migrations run and are then
 *   rolled back, so the real SQL is checked without keeping any change.
 *
 * It never applies a migration to an empty or unknown structure.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema_setup.php';

const MIGRATION_001_PATH = __DIR__ . '/../migrations/001_departments_and_equipment_types.sql';
const MIGRATION_002_PATH = __DIR__ . '/../migrations/002_external_fault_reports.sql';

/** Migrations still to apply, by starting state. */
const PENDING_MIGRATIONS = [
    SCHEMA_STATE_ASSIGNMENT2 => [MIGRATION_001_PATH, MIGRATION_002_PATH],
    SCHEMA_STATE_MIGRATION_001 => [MIGRATION_002_PATH],
];

/** Arbitrary constant key for pg_advisory_xact_lock (MedAsset migrations). */
const MIGRATION_LOCK_KEY = 720240501;

/**
 * @return string "applied", "already_current" or, in a dry run, "would_apply"
 */
function migrate_schema(PDO $pdo, string $schema = 'public', bool $commit = true): string
{
    $quoted = \MedAsset\Data\quote_schema_name($schema);

    $pdo->beginTransaction();
    try {
        $pdo->exec('SELECT pg_advisory_xact_lock(' . MIGRATION_LOCK_KEY . ')');

        $state = schema_state($pdo, $schema);
        if ($state === SCHEMA_STATE_CURRENT) {
            $pdo->commit();
            return 'already_current';
        }
        if (!array_key_exists($state, PENDING_MIGRATIONS)) {
            throw new RuntimeException(
                "The schema {$schema} is not in a structure that can be migrated (state: {$state}). No changes made."
            );
        }

        // The migrations use unqualified names: they resolve only in the
        // target schema, for this transaction.
        $pdo->exec('SET LOCAL search_path TO ' . $quoted);
        foreach (PENDING_MIGRATIONS[$state] as $path) {
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException('Could not read a migration file. No changes made.');
            }
            $pdo->exec($sql);
        }

        if (schema_state($pdo, $schema) !== SCHEMA_STATE_CURRENT) {
            throw new RuntimeException('The migrated structure differs from database/schema.sql. No changes made.');
        }
        if (!$commit) {
            $pdo->rollBack();
            return 'would_apply';
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return 'applied';
}
