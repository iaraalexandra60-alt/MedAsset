<?php

/*
 * Shared schema setup for the setup scripts.
 *
 * ensure_schema() never drops or recreates anything:
 * - no MedAsset tables: applies database/schema.sql in one transaction;
 * - all tables with the expected columns: changes nothing;
 * - some tables, or different columns: throws without changes, so the
 *   difference can be reviewed before anything is altered.
 *
 * Every check names the PostgreSQL schema explicitly ("public" locally,
 * "medasset" in production, see D019), so a table with the same name in
 * another schema is never taken as a MedAsset table.
 */

declare(strict_types=1);

const SCHEMA_EXPECTED_COLUMNS = [
    'users' => ['id', 'username', 'full_name', 'role', 'password_hash'],
    'equipment' => ['id', 'code', 'name', 'department', 'location'],
    'fault_reports' => ['id', 'equipment_id', 'reported_by_user_id', 'description', 'submitted_at'],
    'work_orders' => [
        'id', 'fault_report_id', 'state', 'assigned_technician_id', 'assigned_by_manager_id', 'assigned_at',
        'started_at', 'corrective_actions', 'completed_at', 'approved_by_manager_id', 'approved_at',
    ],
];

/**
 * Lists the MedAsset tables that exist in the given schema.
 *
 * to_regclass() is used because information_schema hides tables on which
 * the current account has no privileges.
 *
 * @return list<string>
 */
function find_existing_schema_tables(PDO $pdo, string $schema = 'public'): array
{
    $quoted = \MedAsset\Data\quote_schema_name($schema);
    $existing = [];
    $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
    foreach (array_keys(SCHEMA_EXPECTED_COLUMNS) as $table) {
        $check->execute(['name' => $quoted . '.' . $table]);
        if ($check->fetchColumn()) {
            $existing[] = $table;
        }
    }

    return $existing;
}

/**
 * @return string "applied" or "already_present"
 */
function ensure_schema(PDO $pdo, string $schema = 'public'): string
{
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
function find_schema_differences(PDO $pdo, string $schema = 'public'): array
{
    \MedAsset\Data\validate_schema_name($schema);
    $columns = $pdo->prepare(
        'SELECT column_name FROM information_schema.columns
         WHERE table_schema = :schema AND table_name = :table'
    );

    $differences = [];
    foreach (SCHEMA_EXPECTED_COLUMNS as $table => $expected) {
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
