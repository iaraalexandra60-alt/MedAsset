<?php

/*
 * Database migrations (D022).
 *
 * migrate_schema() converts a database in the Assignment 2 structure to
 * the current structure with database/migrations/001_*.sql:
 * - one transaction; if anything fails, nothing changes;
 * - a transaction-level advisory lock, so two runs cannot overlap;
 * - the state is checked again inside the transaction;
 * - the result is checked against database/schema.sql before committing;
 * - a database already in the current structure is left unchanged;
 * - with $commit = false (dry run), the same migration runs and is then
 *   rolled back, so the real SQL is checked without keeping any change.
 *
 * It never applies a migration to an empty or unknown structure.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema_setup.php';

const MIGRATION_001_PATH = __DIR__ . '/../migrations/001_departments_and_equipment_types.sql';

/** Arbitrary constant key for pg_advisory_xact_lock (MedAsset migrations). */
const MIGRATION_LOCK_KEY = 720240501;

/**
 * @return string "applied", "already_current" or, in a dry run, "would_apply"
 */
function migrate_schema(PDO $pdo, string $schema = 'public', bool $commit = true): string
{
    $quoted = \MedAsset\Data\quote_schema_name($schema);
    $sql = file_get_contents(MIGRATION_001_PATH);
    if ($sql === false) {
        throw new RuntimeException('Could not read the migration file. No changes made.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('SELECT pg_advisory_xact_lock(' . MIGRATION_LOCK_KEY . ')');

        $state = schema_state($pdo, $schema);
        if ($state === SCHEMA_STATE_CURRENT) {
            $pdo->commit();
            return 'already_current';
        }
        if ($state !== SCHEMA_STATE_ASSIGNMENT2) {
            throw new RuntimeException(
                "The schema {$schema} is not in the Assignment 2 structure (state: {$state}). No changes made."
            );
        }

        // The migration uses unqualified names: they resolve only in the
        // target schema, for this transaction.
        $pdo->exec('SET LOCAL search_path TO ' . $quoted);
        $pdo->exec($sql);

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
