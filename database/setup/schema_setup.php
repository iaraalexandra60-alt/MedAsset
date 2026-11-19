<?php

/*
 * Shared schema setup for the local setup scripts.
 *
 * ensure_schema() never drops or recreates anything:
 * - no MedAsset tables: applies database/schema.sql in one transaction;
 * - all tables with the expected columns: changes nothing;
 * - some tables, or different columns: throws without changes, so the
 *   difference can be reviewed before anything is altered.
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
 * @return string "applied" or "already_present"
 */
function ensure_schema(PDO $pdo): string
{
    $existing = [];
    $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
    foreach (array_keys(SCHEMA_EXPECTED_COLUMNS) as $table) {
        $check->execute(['name' => 'public.' . $table]);
        if ($check->fetchColumn()) {
            $existing[] = $table;
        }
    }

    if ($existing === []) {
        $sql = file_get_contents(__DIR__ . '/../schema.sql');
        if ($sql === false) {
            throw new RuntimeException('Could not read database/schema.sql.');
        }
        $pdo->beginTransaction();
        try {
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
            'Some schema tables already exist (' . implode(', ', $existing) . '). No changes made; review the database manually.'
        );
    }

    $differences = find_schema_differences($pdo);
    if ($differences !== []) {
        throw new RuntimeException(
            "Existing tables differ from database/schema.sql. No changes made.\n  " . implode("\n  ", $differences)
        );
    }

    return 'already_present';
}

/**
 * Compares the existing columns with the expected ones.
 *
 * @return list<string> Human-readable differences (empty when compatible).
 */
function find_schema_differences(PDO $pdo): array
{
    $columns = $pdo->prepare(
        "SELECT column_name FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = :table"
    );

    $differences = [];
    foreach (SCHEMA_EXPECTED_COLUMNS as $table => $expected) {
        $columns->execute(['table' => $table]);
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
