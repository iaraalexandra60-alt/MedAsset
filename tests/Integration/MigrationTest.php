<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use MedAsset\Tests\Support\TemporarySchema;

use function MedAsset\Data\list_equipment_with_pending_status;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\Data\PENDING_WORK_ORDER_EXISTS_SQL;

require_once __DIR__ . '/../../database/setup/migrations.php';

/**
 * Migration 001 (D022): Assignment 2 structure -> current structure.
 *
 * Each test builds the Assignment 2 structure (tests/Fixtures/
 * assignment2_schema.sql) in a temporary schema of medasset_test, with
 * fictional data covering every work order state, and migrates it. The
 * tables of "public" must not change; tearDown checks their row counts.
 */
final class MigrationTest extends TestCase
{
    private const ASSIGNMENT2_SCHEMA = __DIR__ . '/../Fixtures/assignment2_schema.sql';

    /** Assignment 2 demonstration equipment (code, name, department, location). */
    private const EQUIPMENT = [
        ['EQ-0001', 'Infusion Pump', 'Intensive Care Unit', 'ICU Room 3'],
        ['EQ-0002', 'Patient Monitor', 'Intensive Care Unit', 'ICU Room 5'],
        ['EQ-0003', 'Defibrillator', 'Emergency Department', 'Resuscitation Bay 1'],
        ['EQ-0004', 'Ventilator', 'Intensive Care Unit', 'ICU Room 1'],
        ['EQ-0005', 'Ultrasound Scanner', 'Radiology', 'Ultrasound Room 2'],
        ['EQ-0006', 'ECG Machine', 'Cardiology', 'Exam Room 4'],
    ];

    /** @var list<TemporarySchema> */
    private array $schemas = [];
    /** @var array<string, int> */
    private array $publicCountsBefore;

    protected function setUp(): void
    {
        $this->publicCountsBefore = test_database_row_counts(open_test_database());
    }

    protected function tearDown(): void
    {
        foreach ($this->schemas as $schema) {
            $schema->drop();
        }
        $this->assertSame($this->publicCountsBefore, test_database_row_counts(open_test_database()), 'The tables of "public" are never changed.');
    }

    public function testFixtureIsRecognisedAsTheAssignment2Structure(): void
    {
        $schema = $this->assignment2Database();

        $this->assertSame(SCHEMA_STATE_ASSIGNMENT2, schema_state($schema->admin(), $schema->name));
    }

    public function testMigrationPreservesEveryRowIdAndRelation(): void
    {
        $schema = $this->assignment2Database();
        $before = $this->snapshot($schema);

        $this->assertSame('applied', migrate_schema($schema->admin(), $schema->name));

        $after = $this->snapshot($schema);
        $this->assertSame($before['users'], $after['users']);
        $this->assertSame($before['fault_reports'], $after['fault_reports']);
        $this->assertSame($before['work_orders'], $after['work_orders']);
        $this->assertSame($before['equipment_core'], $after['equipment_core'], 'Equipment ids, codes, names and locations are unchanged.');
        $this->assertSame(
            $before['equipment_department_names'],
            $after['equipment_department_names'],
            'Each item keeps its department name, now read through departments.'
        );
        $this->assertSame(SCHEMA_STATE_CURRENT, schema_state($schema->admin(), $schema->name));
    }

    public function testDepartmentCodesAndTypesAreMappedFromTheOldValues(): void
    {
        $schema = $this->assignment2Database();
        migrate_schema($schema->admin(), $schema->name);

        $rows = $schema->connect()->query('SELECT code, department_code, equipment_type FROM equipment ORDER BY code')->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([
            ['EQ-0001', 'ICU', 'infusion_pump'],
            ['EQ-0002', 'ICU', 'patient_monitor'],
            ['EQ-0003', 'ED', 'defibrillator'],
            ['EQ-0004', 'ICU', 'ventilator'],
            ['EQ-0005', 'RAD', 'ultrasound_scanner'],
            ['EQ-0006', 'CARD', 'ecg_machine'],
        ], $rows);
        $this->assertSame(
            [['CARD', 'Cardiology'], ['ED', 'Emergency Department'], ['ICU', 'Intensive Care Unit'], ['ONC', 'Oncology'], ['RAD', 'Radiology']],
            $schema->connect()->query('SELECT code, name FROM departments ORDER BY code')->fetchAll(PDO::FETCH_NUM)
        );
    }

    public function testAvailabilityIsTheSameBeforeAndAfterTheMigration(): void
    {
        $schema = $this->assignment2Database();
        $before = $schema->connect()->query(
            'SELECT e.code, e.department, ' . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ' AS pending
             FROM equipment e ORDER BY e.code'
        )->fetchAll(PDO::FETCH_NUM);
        $this->assertContains(true, array_column($before, 2), 'Precondition: some items are Unavailable.');
        $this->assertContains(false, array_column($before, 2), 'Precondition: some items are Available.');

        migrate_schema($schema->admin(), $schema->name);

        $after = array_map(
            fn (array $item): array => [$item['code'], $item['department'], $item['has_pending_work_order']],
            list_equipment_with_pending_status($schema->connect())
        );
        $this->assertSame($before, $after, 'Same pending status (availability) and department name for every item.');
    }

    public function testIdentitiesContinueAfterTheMigration(): void
    {
        $schema = $this->assignment2Database();
        $maxId = (int) $schema->connect()->query('SELECT max(id) FROM equipment')->fetchColumn();
        migrate_schema($schema->admin(), $schema->name);

        $newId = (int) $schema->connect()->query(
            "INSERT INTO equipment (code, name, equipment_type, department_code, location)
             VALUES ('EQ-NEW', 'Infusion Pump', 'infusion_pump', 'ONC', 'Day Treatment Unit Bay 9') RETURNING id"
        )->fetchColumn();
        $this->assertGreaterThan($maxId, $newId);
    }

    public function testSecondRunChangesNothing(): void
    {
        $schema = $this->assignment2Database();
        migrate_schema($schema->admin(), $schema->name);
        $afterFirst = $this->snapshot($schema) + ['catalog' => $this->describe($schema->admin(), $schema->name)];

        $this->assertSame('already_current', migrate_schema($schema->admin(), $schema->name));

        $afterSecond = $this->snapshot($schema) + ['catalog' => $this->describe($schema->admin(), $schema->name)];
        $this->assertSame($afterFirst, $afterSecond, 'No duplicate department, migration row or data change.');
        $this->assertSame(2, (int) $schema->connect()->query('SELECT count(*) FROM schema_migrations')->fetchColumn(), 'Migrations 001 and 002.');
        $this->assertSame(5, (int) $schema->connect()->query('SELECT count(*) FROM departments')->fetchColumn());
    }

    public function testMigratedStructureIsIdenticalToSchemaSql(): void
    {
        $migrated = $this->assignment2Database();
        migrate_schema($migrated->admin(), $migrated->name);

        $fresh = $this->schemas[] = new TemporarySchema('medasset_fresh_test_');
        $this->assertSame('applied', ensure_schema($fresh->admin(), $fresh->name));

        $this->assertSame(
            $this->describe($fresh->admin(), $fresh->name),
            $this->describe($migrated->admin(), $migrated->name),
            'Columns (in order), constraints, indexes, departments and recorded migrations are the same.'
        );
    }

    public function testUnknownDepartmentStopsTheMigrationWithoutChanges(): void
    {
        $schema = $this->assignment2Database();
        $schema->connect()->exec("UPDATE equipment SET department = 'Neurology' WHERE code = 'EQ-0004'");
        $before = $this->snapshot($schema);

        $this->assertMigrationRejected($schema, 'unknown department');

        $this->assertSame($before, $this->snapshot($schema));
        $this->assertSame(SCHEMA_STATE_ASSIGNMENT2, schema_state($schema->admin(), $schema->name), 'Still the Assignment 2 structure.');
    }

    public function testUnknownEquipmentNameStopsTheMigrationWithoutChanges(): void
    {
        $schema = $this->assignment2Database();
        $schema->connect()->exec("UPDATE equipment SET name = 'Blood Gas Analyser' WHERE code = 'EQ-0002'");
        $before = $this->snapshot($schema);

        $this->assertMigrationRejected($schema, 'unknown type');

        $this->assertSame($before, $this->snapshot($schema));
        $this->assertSame(SCHEMA_STATE_ASSIGNMENT2, schema_state($schema->admin(), $schema->name));
    }

    public function testDryRunChecksTheMigrationAndKeepsNothing(): void
    {
        $schema = $this->assignment2Database();
        $before = $this->snapshot($schema);

        $this->assertSame('would_apply', migrate_schema($schema->admin(), $schema->name, commit: false));

        $this->assertSame($before, $this->snapshot($schema));
        $this->assertSame(SCHEMA_STATE_ASSIGNMENT2, schema_state($schema->admin(), $schema->name));
    }

    public function testRefusesAnEmptyOrUnknownStructure(): void
    {
        $empty = $this->schemas[] = new TemporarySchema('medasset_migration_test_');
        $this->assertMigrationRejected($empty, 'state: empty');
        $this->assertSame(SCHEMA_STATE_EMPTY, schema_state($empty->admin(), $empty->name));

        $partial = $this->schemas[] = new TemporarySchema('medasset_migration_test_');
        $partial->admin()->exec('CREATE TABLE "' . $partial->name . '".equipment (id integer)');
        $this->assertMigrationRejected($partial, 'state: unknown');
    }

    public function testSchemaSetupRefusesTheAssignment2StructureAndPointsToTheMigration(): void
    {
        $schema = $this->assignment2Database();
        $before = $this->snapshot($schema);

        try {
            ensure_schema($schema->admin(), $schema->name);
            $this->fail('ensure_schema must not accept the Assignment 2 structure.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('migrate_database.php', $exception->getMessage());
            $this->assertStringContainsString('No changes made', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot($schema));
    }

    // ---- Helpers ----------------------------------------------------------

    private function assertMigrationRejected(TemporarySchema $schema, string $expected): void
    {
        try {
            migrate_schema($schema->admin(), $schema->name);
            $this->fail('The migration must be rejected.');
        } catch (RuntimeException | PDOException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
            $this->assertStringContainsString('No changes made', $exception->getMessage());
        }
        $this->assertFalse($schema->admin()->inTransaction(), 'The transaction was rolled back.');
    }

    /** Assignment 2 structure with fictional data in every work order state. */
    private function assignment2Database(): TemporarySchema
    {
        $schema = $this->schemas[] = new TemporarySchema('medasset_migration_test_');
        $schema->runSqlFile(self::ASSIGNMENT2_SCHEMA);
        $pdo = $schema->connect();

        $user = $pdo->prepare('INSERT INTO users (username, full_name, role, password_hash) VALUES (?, ?, ?, ?) RETURNING id');
        $ids = [];
        foreach ([
            ['nurse', 'healthcare_professional'], ['manager1', 'clinical_engineering_manager'],
            ['manager2', 'clinical_engineering_manager'], ['tech', 'maintenance_technician'],
        ] as [$name, $role]) {
            $user->execute(["test.{$name}", "Fictional {$name}", $role, 'fictional-hash-for-tests-only']);
            $ids[$name] = (int) $user->fetchColumn();
        }

        $equipment = $pdo->prepare('INSERT INTO equipment (code, name, department, location) VALUES (?, ?, ?, ?) RETURNING id');
        $equipmentIds = [];
        foreach (self::EQUIPMENT as $row) {
            $equipment->execute($row);
            $equipmentIds[$row[0]] = (int) $equipment->fetchColumn();
        }

        $report = $pdo->prepare(
            "INSERT INTO fault_reports (equipment_id, reported_by_user_id, description, submitted_at)
             VALUES (?, ?, ?, '2026-11-18 08:00:00+00') RETURNING id"
        );
        $workOrder = $pdo->prepare(
            'INSERT INTO work_orders (fault_report_id, state, assigned_technician_id, assigned_by_manager_id, assigned_at,
                 started_at, corrective_actions, completed_at, approved_by_manager_id, approved_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $a = '2026-11-18 09:00:00+00';
        $s = '2026-11-18 10:00:00+00';
        $c = '2026-11-18 11:00:00+00';
        $ap = '2026-11-18 12:00:00+00';
        $t = $ids['tech'];
        $m1 = $ids['manager1'];
        $m2 = $ids['manager2'];
        foreach ([
            // equipment, state, technician, assigner, assigned, started, actions, completed, approver, approved
            ['EQ-0001', 'completed', $t, $m1, $a, $s, 'Fictional: replaced the cable.', $c, $m2, $ap],
            ['EQ-0002', 'open', null, null, null, null, null, null, null, null],
            ['EQ-0003', 'assigned', $t, $m1, $a, null, null, null, null, null],
            ['EQ-0004', 'in_progress', $t, $m1, $a, $s, null, null, null, null],
            ['EQ-0005', 'completed', $t, $m2, $a, $s, 'Fictional: replaced the probe.', $c, null, null],
            ['EQ-0001', 'completed', $t, $m2, $a, $s, 'Fictional: second repair.', $c, $m1, $ap],
        ] as [$code, $state, $tech, $assigner, $assigned, $started, $actions, $completed, $approver, $approved]) {
            $report->execute([$equipmentIds[$code], $ids['nurse'], "Fictional fault on {$code}."]);
            $workOrder->execute([(int) $report->fetchColumn(), $state, $tech, $assigner, $assigned, $started, $actions, $completed, $approver, $approved]);
        }

        return $schema;
    }

    /** All rows, by id, as seen through the schema's own connection. */
    private function snapshot(TemporarySchema $schema): array
    {
        $pdo = $schema->connect();
        $rows = fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $hasDepartments = (bool) $pdo->query("SELECT to_regclass('departments') IS NOT NULL")->fetchColumn();

        return [
            'users' => $rows('SELECT * FROM users ORDER BY id'),
            'fault_reports' => $rows('SELECT * FROM fault_reports ORDER BY id'),
            'work_orders' => $rows('SELECT * FROM work_orders ORDER BY id'),
            'equipment_core' => $rows('SELECT id, code, name, location FROM equipment ORDER BY id'),
            'equipment_department_names' => $hasDepartments
                ? $rows('SELECT e.id, d.name AS department FROM equipment e JOIN departments d ON d.code = e.department_code ORDER BY e.id')
                : $rows('SELECT id, department FROM equipment ORDER BY id'),
        ];
    }

    /**
     * Columns in order, constraints, indexes and reference rows of the
     * schema, with the schema name removed so two schemas can be compared.
     */
    private function describe(PDO $pdo, string $schema): array
    {
        $query = function (string $sql) use ($pdo, $schema): array {
            $statement = $pdo->prepare($sql);
            $statement->execute(['schema' => $schema]);
            return array_map(
                fn (array $row): array => array_map(fn ($v) => is_string($v) ? str_replace('"' . $schema . '".', '', str_replace($schema . '.', '', $v)) : $v, $row),
                $statement->fetchAll(PDO::FETCH_ASSOC)
            );
        };
        $quoted = '"' . $schema . '"';

        return [
            'columns' => $query(
                'SELECT table_name, column_name, data_type, character_maximum_length, is_nullable, column_default, is_identity
                 FROM information_schema.columns WHERE table_schema = :schema ORDER BY table_name, ordinal_position'
            ),
            'constraints' => $query(
                "SELECT t.relname AS table_name, c.conname, c.contype, pg_get_constraintdef(c.oid) AS definition
                 FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace
                 WHERE n.nspname = :schema ORDER BY t.relname, c.conname"
            ),
            'indexes' => $query('SELECT tablename, indexname, indexdef FROM pg_indexes WHERE schemaname = :schema ORDER BY tablename, indexname'),
            'departments' => $pdo->query("SELECT code, name FROM {$quoted}.departments ORDER BY code")->fetchAll(PDO::FETCH_ASSOC),
            'migrations' => $pdo->query("SELECT version FROM {$quoted}.schema_migrations ORDER BY version")->fetchAll(PDO::FETCH_COLUMN),
        ];
    }
}
