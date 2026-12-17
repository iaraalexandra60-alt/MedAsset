<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\TemporarySchema;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Data\fetch_dashboard_figures;
use function MedAsset\Data\count_department_equipment_by_type;
use function MedAsset\department_equipment;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;

require_once __DIR__ . '/../../database/setup/migrations.php';

/**
 * Migration 002 (D028) from the Assignment 3 structure as published on
 * 2026-12-17 (tests/Fixtures/assignment3_schema.sql), in temporary
 * schemas of medasset_test with fictional data in every work order
 * state: data and features preserved, structure equal to schema.sql,
 * dry run, second run, and refusals. "public" is never changed.
 */
final class Migration002Test extends TestCase
{
    private const ASSIGNMENT3_SCHEMA = __DIR__ . '/../Fixtures/assignment3_schema.sql';
    private const OLD_TABLES = ['departments', 'users', 'equipment', 'fault_reports', 'work_orders'];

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

    /** The published Assignment 3 structure with fictional data. */
    private function assignment3Database(): TemporarySchema
    {
        $schema = $this->schemas[] = new TemporarySchema('medasset_m002_test_');
        $schema->runSqlFile(self::ASSIGNMENT3_SCHEMA);
        $pdo = $schema->connect();
        $pdo->exec(<<<'SQL'
            INSERT INTO users (username, full_name, role, password_hash) VALUES
              ('demo.nurse', 'Fictional Nurse', 'healthcare_professional', 'fictional-hash-1'),
              ('demo.manager1', 'Fictional Manager', 'clinical_engineering_manager', 'fictional-hash-2'),
              ('demo.technician1', 'Fictional Technician', 'maintenance_technician', 'fictional-hash-3');
            INSERT INTO equipment (code, name, location, department_code, equipment_type) VALUES
              ('EQ-0001', 'Infusion Pump', 'ICU Room 3', 'ICU', 'infusion_pump'),
              ('EQ-0003', 'Defibrillator', 'Resuscitation Bay 1', 'ED', 'defibrillator'),
              ('EQ-0007', 'Infusion Pump', 'ICU Room 2', 'ICU', 'infusion_pump'),
              ('EQ-0010', 'Infusion Pump', 'Day Treatment Unit Bay 1', 'ONC', 'infusion_pump'),
              ('EQ-0011', 'Infusion Pump', 'Day Treatment Unit Bay 2', 'ONC', 'infusion_pump');
            INSERT INTO fault_reports (equipment_id, reported_by_user_id, description, submitted_at) VALUES
              (1, 1, 'Fictional: alarm.', '2026-12-01 08:00:00+00'),
              (2, 1, 'Fictional: does not charge.', '2026-12-02 08:00:00+00'),
              (4, 1, 'Fictional: occlusion.', '2026-12-03 08:00:00+00');
            INSERT INTO work_orders (fault_report_id, state, assigned_technician_id, assigned_by_manager_id, assigned_at,
                started_at, corrective_actions, completed_at, approved_by_manager_id, approved_at) VALUES
              (1, 'completed', 3, 2, '2026-12-01 09:00:00+00', '2026-12-01 10:00:00+00', 'Fictional: replaced the cable.',
                  '2026-12-01 11:00:00+00', 2, '2026-12-01 12:00:00+00'),
              (2, 'open', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
              (3, 'completed', 3, 2, '2026-12-03 09:00:00+00', '2026-12-03 10:00:00+00', 'Fictional: cleaned the sensor.',
                  '2026-12-03 11:00:00+00', NULL, NULL);
            SQL);

        return $schema;
    }

    /** @return array<string, list<array<string, mixed>>> every row of the old tables */
    private function snapshot(TemporarySchema $schema): array
    {
        $pdo = $schema->connect();
        $rows = [];
        foreach (self::OLD_TABLES as $table) {
            $order = $table === 'departments' ? 'code' : 'id';
            $rows[$table] = $pdo->query("SELECT * FROM {$table} ORDER BY {$order}")->fetchAll(PDO::FETCH_ASSOC);
        }
        $rows['migration_001'] = $pdo->query("SELECT version, applied_at FROM schema_migrations WHERE version LIKE '001%'")->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return array<string, mixed> what the published features show */
    private function features(TemporarySchema $schema): array
    {
        $pdo = $schema->connect();
        $icu = department_equipment($pdo, 'ICU', 'infusion_pump');

        return [
            'icu_pumps' => array_map(fn (array $item) => [$item['code'], $item['availability']->value], $icu->items),
            'pumps_by_department' => count_department_equipment_by_type($pdo, 'infusion_pump'),
            'dashboard' => fetch_dashboard_figures($pdo),
        ];
    }

    public function testFixtureIsTheMigration001State(): void
    {
        $schema = $this->assignment3Database();

        $this->assertSame(SCHEMA_STATE_MIGRATION_001, schema_state($schema->admin(), $schema->name));
    }

    public function testMigrationKeepsEveryRowAndTheFeatures(): void
    {
        $schema = $this->assignment3Database();
        $rows = $this->snapshot($schema);
        $features = $this->features($schema);

        $this->assertSame('applied', migrate_schema($schema->admin(), $schema->name));

        $this->assertSame(SCHEMA_STATE_CURRENT, schema_state($schema->admin(), $schema->name));
        $this->assertSame($rows, $this->snapshot($schema), 'No row of the published tables changed; migration 001 kept its date.');
        $this->assertEquals($features, $this->features($schema), 'Equipment API data, pumps per department and dashboard unchanged.');
        $pdo = $schema->connect();
        $this->assertSame(0, (int) $pdo->query('SELECT count(*) FROM external_fault_reports')->fetchColumn());
        $this->assertSame(
            ['001_departments_and_equipment_types', '002_external_fault_reports'],
            $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function testFaultReportingStillWorksAfterTheMigration(): void
    {
        $schema = $this->assignment3Database();
        migrate_schema($schema->admin(), $schema->name);
        $pdo = $schema->connect();

        $result = submit_fault_report($pdo, 1, 5, 'Fictional fault after migration 002.');

        $this->assertTrue($result->isSuccessful(), (string) $result->error?->value);
        $this->assertSame('equipment_unavailable', submit_fault_report($pdo, 1, 2, 'Fictional.')->error?->value, 'EQ-0003 still pending.');
    }

    public function testRolesAfterTheMigration(): void
    {
        $schema = $this->assignment3Database();
        migrate_schema($schema->admin(), $schema->name);
        $pdo = $schema->connect();

        $pdo->exec("INSERT INTO users (username, full_name, role, password_hash) VALUES ('external.tests', 'Automated tests', 'external_system', '!no-sign-in')");
        $this->expectException(PDOException::class);
        $pdo->exec("INSERT INTO users (username, full_name, role, password_hash) VALUES ('x.admin', 'X', 'administrator', 'x')");
    }

    public function testMigratedStructureIsIdenticalToSchemaSql(): void
    {
        $migrated = $this->assignment3Database();
        migrate_schema($migrated->admin(), $migrated->name);
        $fresh = $this->schemas[] = new TemporarySchema('medasset_m002_fresh_');
        $fresh->runSqlFile(__DIR__ . '/../../database/schema.sql');

        $this->assertSame($this->describe($fresh->admin(), $fresh->name), $this->describe($migrated->admin(), $migrated->name));
    }

    public function testDryRunKeepsNothingAndSecondRunChangesNothing(): void
    {
        $schema = $this->assignment3Database();
        $rows = $this->snapshot($schema);

        $this->assertSame('would_apply', migrate_schema($schema->admin(), $schema->name, false));
        $this->assertSame(SCHEMA_STATE_MIGRATION_001, schema_state($schema->admin(), $schema->name));
        $this->assertSame($rows, $this->snapshot($schema));
        $this->assertFalse((bool) $schema->admin()->query("SELECT to_regclass('\"{$schema->name}\".external_fault_reports') IS NOT NULL")->fetchColumn());

        migrate_schema($schema->admin(), $schema->name);
        $after = $this->describe($schema->admin(), $schema->name);
        $this->assertSame('already_current', migrate_schema($schema->admin(), $schema->name));
        $this->assertSame($after, $this->describe($schema->admin(), $schema->name));
    }

    public function testSchemaSetupRefusesTheMigration001StateAndPointsToTheMigration(): void
    {
        $schema = $this->assignment3Database();

        try {
            ensure_schema($schema->admin(), $schema->name);
            $this->fail('ensure_schema() must not touch a database that needs migration 002.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('migrate_database.php', $exception->getMessage());
        }
        $this->assertSame(SCHEMA_STATE_MIGRATION_001, schema_state($schema->admin(), $schema->name));
    }

    /** Columns, constraints, indexes and recorded migrations of a schema. */
    private function describe(PDO $pdo, string $schema): array
    {
        $query = function (string $sql) use ($pdo, $schema): array {
            $statement = $pdo->prepare($sql);
            $statement->execute(['schema' => $schema]);
            return array_map(
                fn (array $row): array => array_map(fn ($v) => is_string($v) ? str_replace(['"' . $schema . '".', $schema . '.'], '', $v) : $v, $row),
                $statement->fetchAll(PDO::FETCH_ASSOC)
            );
        };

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
            'migrations' => $pdo->query('SELECT version FROM "' . $schema . '".schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN),
        ];
    }
}
