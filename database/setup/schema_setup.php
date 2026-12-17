<?php

/*
 * Shared schema setup for the setup scripts.
 *
 * ensure_schema() never drops or recreates anything:
 * - no MedAsset tables: applies database/schema.sql in one transaction;
 * - all tables with the expected columns: changes nothing;
 * - the Assignment 2 structure, or the Assignment 3 structure before
 *   migration 002: throws without changes and points to
 *   database/setup/migrate_database.php (D022, D028);
 * - some tables, or different columns: throws without changes, so the
 *   difference can be reviewed before anything is altered.
 *
 * Every check names the PostgreSQL schema explicitly ("public" locally,
 * "medasset" in production, see D019), so a table with the same name in
 * another schema is never taken as a MedAsset table.
 */

declare(strict_types=1);

/** Current structure (database/schema.sql). */
const SCHEMA_EXPECTED_COLUMNS = [
    'schema_migrations' => ['version', 'applied_at'],
    'departments' => ['code', 'name'],
    'users' => ['id', 'username', 'full_name', 'role', 'password_hash'],
    'equipment' => ['id', 'code', 'name', 'location', 'department_code', 'equipment_type'],
    'fault_reports' => ['id', 'equipment_id', 'reported_by_user_id', 'description', 'submitted_at'],
    'work_orders' => [
        'id', 'fault_report_id', 'state', 'assigned_technician_id', 'assigned_by_manager_id', 'assigned_at',
        'started_at', 'corrective_actions', 'completed_at', 'approved_by_manager_id', 'approved_at',
    ],
    'external_fault_reports' => [
        'fault_report_id', 'client', 'idempotency_key', 'request_sha256', 'reporter_id', 'reporter_name',
        'reporter_role', 'department_code', 'received_at',
    ],
];

/**
 * Assignment 3 structure as published on 2026-12-17 (migration 001 only;
 * tests/Fixtures/assignment3_schema.sql), the input of migration 002.
 */
const ASSIGNMENT3_EXPECTED_COLUMNS = [
    'schema_migrations' => SCHEMA_EXPECTED_COLUMNS['schema_migrations'],
    'departments' => SCHEMA_EXPECTED_COLUMNS['departments'],
    'users' => SCHEMA_EXPECTED_COLUMNS['users'],
    'equipment' => SCHEMA_EXPECTED_COLUMNS['equipment'],
    'fault_reports' => SCHEMA_EXPECTED_COLUMNS['fault_reports'],
    'work_orders' => SCHEMA_EXPECTED_COLUMNS['work_orders'],
];

/** Assignment 2 structure (tests/Fixtures/assignment2_schema.sql), the input of migration 001. */
const ASSIGNMENT2_EXPECTED_COLUMNS = [
    'users' => ['id', 'username', 'full_name', 'role', 'password_hash'],
    'equipment' => ['id', 'code', 'name', 'department', 'location'],
    'fault_reports' => ['id', 'equipment_id', 'reported_by_user_id', 'description', 'submitted_at'],
    'work_orders' => [
        'id', 'fault_report_id', 'state', 'assigned_technician_id', 'assigned_by_manager_id', 'assigned_at',
        'started_at', 'corrective_actions', 'completed_at', 'approved_by_manager_id', 'approved_at',
    ],
];

/** Migrations included in database/schema.sql, in order (database/migrations/). */
const SCHEMA_MIGRATIONS = ['001_departments_and_equipment_types', '002_external_fault_reports'];

const SCHEMA_STATE_EMPTY = 'empty';
const SCHEMA_STATE_ASSIGNMENT2 = 'assignment2';
/** Assignment 3 as published: migration 001 applied, 002 not yet. */
const SCHEMA_STATE_MIGRATION_001 = 'migration_001';
const SCHEMA_STATE_CURRENT = 'current';
const SCHEMA_STATE_UNKNOWN = 'unknown';

/**
 * Lists the MedAsset tables that exist in the given schema.
 *
 * to_regclass() is used because information_schema hides tables on which
 * the current account has no privileges.
 *
 * @return list<string>
 */
function find_existing_schema_tables(PDO $pdo, string $schema = 'public', array $expected = SCHEMA_EXPECTED_COLUMNS): array
{
    $quoted = \MedAsset\Data\quote_schema_name($schema);
    $existing = [];
    $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
    foreach (array_keys($expected) as $table) {
        $check->execute(['name' => $quoted . '.' . $table]);
        if ($check->fetchColumn()) {
            $existing[] = $table;
        }
    }

    return $existing;
}

/**
 * Classifies the MedAsset tables of the schema without changing anything:
 * empty, the Assignment 2 structure, the Assignment 3 structure before
 * migration 002, the current structure (with every migration recorded),
 * or unknown (partial or different).
 */
function schema_state(PDO $pdo, string $schema = 'public'): string
{
    $current = find_existing_schema_tables($pdo, $schema);
    if ($current === []) {
        return SCHEMA_STATE_EMPTY;
    }

    if ($current === array_keys(SCHEMA_EXPECTED_COLUMNS)) {
        if (find_schema_differences($pdo, $schema) !== []) {
            return SCHEMA_STATE_UNKNOWN;
        }
        $recorded = $pdo->query(
            'SELECT version FROM ' . \MedAsset\Data\quote_schema_name($schema) . '.schema_migrations ORDER BY version'
        )->fetchAll(PDO::FETCH_COLUMN);

        return $recorded === SCHEMA_MIGRATIONS ? SCHEMA_STATE_CURRENT : SCHEMA_STATE_UNKNOWN;
    }

    if ($current === array_keys(ASSIGNMENT3_EXPECTED_COLUMNS)) {
        if (find_schema_differences($pdo, $schema, ASSIGNMENT3_EXPECTED_COLUMNS) !== []) {
            return SCHEMA_STATE_UNKNOWN;
        }
        $recorded = $pdo->query(
            'SELECT version FROM ' . \MedAsset\Data\quote_schema_name($schema) . '.schema_migrations ORDER BY version'
        )->fetchAll(PDO::FETCH_COLUMN);

        return $recorded === [SCHEMA_MIGRATIONS[0]] ? SCHEMA_STATE_MIGRATION_001 : SCHEMA_STATE_UNKNOWN;
    }

    $isAssignment2 = $current === array_keys(ASSIGNMENT2_EXPECTED_COLUMNS)
        && find_schema_differences($pdo, $schema, ASSIGNMENT2_EXPECTED_COLUMNS) === [];

    return $isAssignment2 ? SCHEMA_STATE_ASSIGNMENT2 : SCHEMA_STATE_UNKNOWN;
}

/**
 * @return string "applied" or "already_present"
 */
function ensure_schema(PDO $pdo, string $schema = 'public'): string
{
    $state = schema_state($pdo, $schema);
    if ($state === SCHEMA_STATE_ASSIGNMENT2 || $state === SCHEMA_STATE_MIGRATION_001) {
        throw new RuntimeException(
            'The database uses an earlier MedAsset structure (' . $state . '). Convert it with database/setup/migrate_database.php. No changes made.'
        );
    }

    $existing = find_existing_schema_tables($pdo, $schema);

    if ($existing === []) {
        $sql = file_get_contents(__DIR__ . '/../schema.sql');
        if ($sql === false) {
            throw new RuntimeException('Could not read database/schema.sql.');
        }
        $pdo->beginTransaction();
        try {
            // schema.sql uses unqualified names: SET LOCAL makes them
            // resolve only in the target schema, for this transaction.
            $pdo->exec('SET LOCAL search_path TO ' . \MedAsset\Data\quote_schema_name($schema));
            $pdo->exec($sql);
            $pdo->commit();
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
        return 'applied';
    }

    if (count($existing) !== count(SCHEMA_EXPECTED_COLUMNS)) {
        throw new RuntimeException(
            'Some schema tables already exist in schema ' . $schema . ' (' . implode(', ', $existing)
            . '). No changes made; review the database manually.'
        );
    }

    $differences = find_schema_differences($pdo, $schema);
    if ($differences !== []) {
        throw new RuntimeException(
            "Existing tables differ from database/schema.sql. No changes made.\n  " . implode("\n  ", $differences)
        );
    }

    return 'already_present';
}

/**
 * Compares the existing columns in the given schema with the expected ones.
 *
 * @return list<string> Human-readable differences (empty when compatible).
 */
function find_schema_differences(PDO $pdo, string $schema = 'public', array $expectedColumns = SCHEMA_EXPECTED_COLUMNS): array
{
    \MedAsset\Data\validate_schema_name($schema);
    $columns = $pdo->prepare(
        'SELECT column_name FROM information_schema.columns
         WHERE table_schema = :schema AND table_name = :table'
    );

    $differences = [];
    foreach ($expectedColumns as $table => $expected) {
        $columns->execute(['schema' => $schema, 'table' => $table]);
        $actual = $columns->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($expected, $actual) as $missing) {
            $differences[] = "{$table}: missing column {$missing}";
        }
        foreach (array_diff($actual, $expected) as $extra) {
            $differences[] = "{$table}: unexpected column {$extra}";
        }
    }

    return $differences;
}

/**
 * Describes the schema without changing anything.
 *
 * @return array{exists: bool, owned_by_current_user: bool, public_has_privileges: bool}
 */
function describe_owned_schema(PDO $pdo, string $schema): array
{
    \MedAsset\Data\validate_schema_name($schema);
    $statement = $pdo->prepare(
        "SELECT pg_get_userbyid(n.nspowner) = current_user AS owned,
                has_schema_privilege('public', n.oid, 'USAGE')
                    OR has_schema_privilege('public', n.oid, 'CREATE') AS public_access
         FROM pg_namespace n WHERE n.nspname = :schema"
    );
    $statement->execute(['schema' => $schema]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);

    return [
        'exists' => $row !== false,
        'owned_by_current_user' => $row !== false && (bool) $row['owned'],
        'public_has_privileges' => $row !== false && (bool) $row['public_access'],
    ];
}

/**
 * Makes sure the schema exists, belongs to the current account and gives
 * no privileges to other roles (through PUBLIC).
 *
 * It never drops anything and never touches a schema owned by another
 * role: in that case it throws without changes.
 *
 * @return string "created" or "already_owned"
 */
function ensure_owned_schema(PDO $pdo, string $schema): string
{
    if ($schema === 'public') {
        throw new RuntimeException('The "public" schema cannot be used as the MedAsset schema.');
    }
    $quoted = \MedAsset\Data\quote_schema_name($schema);

    $state = describe_owned_schema($pdo, $schema);
    if ($state['exists'] && !$state['owned_by_current_user']) {
        throw new RuntimeException(
            'Schema ' . $schema . ' already exists and belongs to another role. No changes made.'
        );
    }

    $pdo->beginTransaction();
    try {
        if (!$state['exists']) {
            $pdo->exec('CREATE SCHEMA ' . $quoted . ' AUTHORIZATION CURRENT_USER');
        }
        $pdo->exec('REVOKE ALL ON SCHEMA ' . $quoted . ' FROM PUBLIC');
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    return $state['exists'] ? 'already_owned' : 'created';
}
