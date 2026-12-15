<?php

/*
 * Export, private backup and reset of the demonstration activity
 * (fault reports and work orders) in one MedAsset schema.
 *
 * Accounts (with their password hashes) and equipment are never changed.
 * Equipment availability and the dashboard are derived from the two
 * activity tables, so after a reset every item is Available and the
 * dashboard has no history. Nothing outside the given schema is touched.
 */

declare(strict_types=1);

const DEMO_ACTIVITY_COLUMNS = [
    'fault_reports' => ['id', 'equipment_id', 'reported_by_user_id', 'description', 'submitted_at'],
    'work_orders' => [
        'id', 'fault_report_id', 'state', 'assigned_technician_id', 'assigned_by_manager_id', 'assigned_at',
        'started_at', 'corrective_actions', 'completed_at', 'approved_by_manager_id', 'approved_at',
    ],
];

/**
 * Foreign keys of any other table (in any schema) that point to the
 * activity tables. Any such reference would be data that a reset could
 * break, so the reset refuses to run while one exists.
 *
 * @return list<string> "schema.table (constraint)"
 */
function find_external_activity_references(PDO $pdo, string $schema): array
{
    \MedAsset\Data\validate_schema_name($schema);
    $statement = $pdo->prepare(
        "SELECT src_ns.nspname || '.' || src.relname || ' (' || c.conname || ')'
         FROM pg_constraint c
         JOIN pg_class target ON target.oid = c.confrelid
         JOIN pg_namespace target_ns ON target_ns.oid = target.relnamespace
         JOIN pg_class src ON src.oid = c.conrelid
         JOIN pg_namespace src_ns ON src_ns.oid = src.relnamespace
         WHERE c.contype = 'f'
           AND target_ns.nspname = :schema
           AND target.relname IN ('fault_reports', 'work_orders')
           AND NOT (src_ns.nspname = :schema AND src.relname IN ('fault_reports', 'work_orders'))
         ORDER BY 1"
    );
    $statement->execute(['schema' => $schema]);

    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Current activity rows of the schema. No account data is included.
 *
 * @return array{fault_reports: list<array<string, mixed>>, work_orders: list<array<string, mixed>>}
 */
function export_demo_activity(PDO $pdo, string $schema): array
{
    $quoted = \MedAsset\Data\quote_schema_name($schema);
    $export = [];
    foreach (DEMO_ACTIVITY_COLUMNS as $table => $columns) {
        $export[$table] = $pdo->query(
            'SELECT ' . implode(', ', $columns) . " FROM {$quoted}.{$table} ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    return $export;
}

/**
 * Writes the export as JSON lines ({"table": ..., column: value, ...}) to a
 * new private file (mode 600). An existing file is never overwritten.
 */
function write_demo_activity_backup(array $export, string $path): void
{
    $lines = '';
    foreach ($export as $table => $rows) {
        foreach ($rows as $row) {
            $lines .= json_encode(['table' => $table] + $row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        }
    }

    $handle = @fopen($path, 'xb');
    if ($handle === false) {
        throw new RuntimeException('The backup file already exists or cannot be created. No changes made.');
    }
    chmod($path, 0600);
    $written = fwrite($handle, $lines);
    fclose($handle);
    if ($written !== strlen($lines)) {
        throw new RuntimeException('The backup file could not be written completely. No changes made.');
    }
}

/**
 * Deletes every fault report and work order of the schema and restarts
 * their identifiers at 1, in one transaction. Before committing it checks
 * that accounts, password hashes and equipment are unchanged and that no
 * activity row remains (so every item is Available); otherwise it rolls
 * back.
 *
 * @return array{deleted_fault_reports: int, deleted_work_orders: int, users: int, equipment: int}
 */
function reset_demo_activity(PDO $pdo, string $schema): array
{
    if ($schema === 'public') {
        throw new RuntimeException('The reset never runs on the "public" schema. No changes made.');
    }
    $quoted = \MedAsset\Data\quote_schema_name($schema);

    $state = describe_owned_schema($pdo, $schema);
    if (!$state['owned_by_current_user']) {
        throw new RuntimeException("Schema {$schema} is missing or owned by another role. No changes made.");
    }
    if (find_existing_schema_tables($pdo, $schema) !== array_keys(SCHEMA_EXPECTED_COLUMNS)) {
        throw new RuntimeException("Schema {$schema} does not have the four MedAsset tables. No changes made.");
    }
    $references = find_external_activity_references($pdo, $schema);
    if ($references !== []) {
        throw new RuntimeException('Other tables reference the activity tables: ' . implode(', ', $references) . '. No changes made.');
    }

    $fingerprint = static fn (): array => [
        'users' => $pdo->query("SELECT count(*), md5(coalesce(string_agg(id || ':' || username || ':' || role || ':' || password_hash, ',' ORDER BY id), '')) FROM {$quoted}.users")->fetch(PDO::FETCH_NUM),
        'equipment' => $pdo->query("SELECT count(*), md5(coalesce(string_agg(id || ':' || code || ':' || name || ':' || equipment_type || ':' || department_code || ':' || location, ',' ORDER BY id), '')) FROM {$quoted}.equipment")->fetch(PDO::FETCH_NUM),
    ];

    $pdo->beginTransaction();
    try {
        $before = $fingerprint();
        $counts = [
            'fault_reports' => (int) $pdo->query("SELECT count(*) FROM {$quoted}.fault_reports")->fetchColumn(),
            'work_orders' => (int) $pdo->query("SELECT count(*) FROM {$quoted}.work_orders")->fetchColumn(),
        ];

        // No CASCADE: if any other table referenced these tables, PostgreSQL
        // would refuse instead of emptying that table too.
        $pdo->exec("TRUNCATE TABLE {$quoted}.work_orders, {$quoted}.fault_reports RESTART IDENTITY");

        $after = $fingerprint();
        $remaining = (int) $pdo->query(
            "SELECT (SELECT count(*) FROM {$quoted}.fault_reports) + (SELECT count(*) FROM {$quoted}.work_orders)"
        )->fetchColumn();
        if ($before !== $after || $remaining !== 0) {
            throw new RuntimeException('Post-reset verification failed. Rolled back; no changes made.');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'deleted_fault_reports' => $counts['fault_reports'],
        'deleted_work_orders' => $counts['work_orders'],
        'users' => (int) $after['users'][0],
        'equipment' => (int) $after['equipment'][0],
    ];
}
