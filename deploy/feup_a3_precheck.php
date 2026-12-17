<?php

/*
 * READ-ONLY pre-check of the production database before the Assignment 3
 * publication (DEPLOYMENT.md, "Phase S - Server checks").
 *
 * Run on the server, in the SSH session, from the home folder:
 *   php feup_a3_precheck.php ~/medasset_app
 *
 * It reads <folder>/config/local.production.php, connects with that
 * configuration inside a READ ONLY transaction (rolled back at the end)
 * and prints: PHP and PostgreSQL versions, the schema owner and rights,
 * the database structure, row counts, the schema size and whether
 * migration 001 can convert every equipment item. It changes nothing and
 * never prints the host, database name, user or password.
 *
 * Standalone on purpose: it does not load the deployed application code.
 * The department names and equipment names must stay equal to those of
 * database/migrations/001_departments_and_equipment_types.sql (checked
 * by tests/Integration/ProductionPrecheckTest.php).
 */

declare(strict_types=1);

/** Department names converted by migration 001 (exact, spaces trimmed). */
const PRECHECK_DEPARTMENT_NAMES = ['Intensive Care Unit', 'Cardiology', 'Emergency Department', 'Radiology', 'Oncology'];

/** Equipment names converted by migration 001 (case and spaces ignored). */
const PRECHECK_EQUIPMENT_NAMES = ['infusion pump', 'patient monitor', 'defibrillator', 'ventilator', 'ultrasound scanner', 'ecg machine'];

const PRECHECK_TABLES = ['users', 'equipment', 'fault_reports', 'work_orders'];

/**
 * Facts about the schema, read in a READ ONLY transaction.
 *
 * @return array{
 *     server_version: string, owner_is_current_user: bool, can_create: bool,
 *     structure: string, counts: array<string, ?int>, unknown_departments: list<string>,
 *     unknown_equipment_names: list<string>, schema_bytes: ?int, migration_compatible: bool
 * }
 */
function production_precheck(PDO $pdo, string $schema): array
{
    if (preg_match('/^[a-z_][a-z0-9_]*$/', $schema) !== 1 || $schema === 'public') {
        throw new InvalidArgumentException('The configured schema name is not valid for MedAsset.');
    }
    $q = '"' . $schema . '"';

    $pdo->beginTransaction();
    try {
        $pdo->exec('SET TRANSACTION READ ONLY');
        $value = function (string $sql, array $params = []) use ($pdo): mixed {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);

            return $statement->fetchColumn();
        };
        $exists = fn (string $table): bool => $value('SELECT to_regclass(?) IS NOT NULL', [$q . '.' . $table]) === true;

        $schemaExists = $value('SELECT count(*) FROM pg_namespace WHERE nspname = ?', [$schema]) === 1;
        $owner = $schemaExists && $value('SELECT pg_get_userbyid(nspowner) = current_user FROM pg_namespace WHERE nspname = ?', [$schema]) === true;
        $canCreate = $schemaExists && $value("SELECT has_schema_privilege(current_user, ?, 'CREATE')", [$schema]) === true;

        $counts = [];
        foreach (PRECHECK_TABLES as $table) {
            $counts[$table] = $exists($table) ? (int) $value("SELECT count(*) FROM {$q}.{$table}") : null;
        }

        $columns = [];
        if ($exists('equipment')) {
            $statement = $pdo->prepare('SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(?) AND attnum > 0 AND NOT attisdropped');
            $statement->execute([$q . '.equipment']);
            $columns = $statement->fetchAll(PDO::FETCH_COLUMN);
        }
        $allTables = !in_array(null, $counts, true);
        $structure = match (true) {
            !$schemaExists => 'schema missing',
            $allTables && in_array('department', $columns, true) && !$exists('departments') => 'assignment2',
            $allTables && in_array('department_code', $columns, true) && $exists('departments') && $exists('schema_migrations') => 'assignment3 (already migrated)',
            default => 'unknown or partial',
        };

        $unknownDepartments = [];
        $unknownNames = [];
        if ($structure === 'assignment2') {
            $statement = $pdo->prepare("SELECT DISTINCT btrim(department) FROM {$q}.equipment WHERE NOT (btrim(department) = ANY (?::text[])) ORDER BY 1");
            $statement->execute([pg_text_array(PRECHECK_DEPARTMENT_NAMES)]);
            $unknownDepartments = $statement->fetchAll(PDO::FETCH_COLUMN);
            $statement = $pdo->prepare("SELECT DISTINCT btrim(name) FROM {$q}.equipment WHERE NOT (lower(btrim(name)) = ANY (?::text[])) ORDER BY 1");
            $statement->execute([pg_text_array(PRECHECK_EQUIPMENT_NAMES)]);
            $unknownNames = $statement->fetchAll(PDO::FETCH_COLUMN);
        }

        $bytes = $schemaExists ? $value(
            "SELECT coalesce(sum(pg_total_relation_size(c.oid)), 0) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relkind IN ('r', 'p')",
            [$schema]
        ) : null;

        return [
            'server_version' => (string) $value('SHOW server_version'),
            'owner_is_current_user' => $owner,
            'can_create' => $canCreate,
            'structure' => $structure,
            'counts' => $counts,
            'unknown_departments' => $unknownDepartments,
            'unknown_equipment_names' => $unknownNames,
            'schema_bytes' => $bytes === null ? null : (int) $bytes,
            'migration_compatible' => $structure === 'assignment2' && $owner && $canCreate
                && $unknownDepartments === [] && $unknownNames === [],
        ];
    } finally {
        $pdo->rollBack();
    }
}

/** @param list<string> $values */
function pg_text_array(array $values): string
{
    return '{' . implode(',', array_map(fn (string $v): string => '"' . addcslashes($v, '"\\') . '"', $values)) . '}';
}

/** @param array<string, mixed> $report */
function print_precheck(array $report): void
{
    $yesNo = fn (bool $b): string => $b ? 'yes' : 'NO';
    echo 'PHP (command line): ', PHP_VERSION, PHP_EOL;
    echo 'PostgreSQL server: ', $report['server_version'], PHP_EOL;
    echo 'Schema owned by the configured user: ', $yesNo($report['owner_is_current_user']), PHP_EOL;
    echo 'Configured user can create in the schema: ', $yesNo($report['can_create']), PHP_EOL;
    echo 'Structure: ', $report['structure'], PHP_EOL;
    foreach ($report['counts'] as $table => $count) {
        echo "Rows in {$table}: ", $count ?? 'table missing', PHP_EOL;
    }
    echo 'Schema size (tables and indexes): ', $report['schema_bytes'] === null ? '-' : round($report['schema_bytes'] / 1024) . ' KiB', PHP_EOL;
    echo 'Equipment departments unknown to migration 001: ', $report['unknown_departments'] === [] ? 'none' : implode(', ', $report['unknown_departments']), PHP_EOL;
    echo 'Equipment names unknown to migration 001: ', $report['unknown_equipment_names'] === [] ? 'none' : implode(', ', $report['unknown_equipment_names']), PHP_EOL;
    echo 'Migration 001 compatible: ', $yesNo($report['migration_compatible']), PHP_EOL;
    echo 'Read-only check finished. No changes made.', PHP_EOL;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $folder = rtrim($argv[1] ?? '', '/');
    $configFile = $folder . '/config/local.production.php';
    if ($folder === '' || !is_file($configFile)) {
        fwrite(STDERR, "Usage: php feup_a3_precheck.php <private application folder>\nNo changes made.\n");
        exit(1);
    }
    if (!extension_loaded('pdo_pgsql')) {
        fwrite(STDERR, "The command-line PHP has no pdo_pgsql extension. No changes made.\n");
        exit(1);
    }
    $config = require $configFile;
    $db = is_array($config['db'] ?? null) ? $config['db'] : [];
    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $db['host'] ?? '', (int) ($db['port'] ?? 5432), $db['name'] ?? ''),
            (string) ($db['user'] ?? ''),
            (string) ($db['password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        print_precheck(production_precheck($pdo, (string) ($db['schema'] ?? '')));
    } catch (Throwable $exception) {
        // The message of a connection error can contain the host or user.
        fwrite(STDERR, 'Check failed (' . get_class($exception) . "). No changes made.\n");
        exit(1);
    }
}
