<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\TemporarySchema;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

require_once __DIR__ . '/../../deploy/feup_a3_precheck.php';
require_once __DIR__ . '/../../database/setup/migrations.php';

/**
 * Read-only production pre-check (deploy/feup_a3_precheck.php) against
 * temporary schemas of medasset_test with fictional data: Assignment 2
 * structure, values migration 001 cannot convert, the migrated
 * structure, and no changes made.
 */
final class ProductionPrecheckTest extends TestCase
{
    private const ASSIGNMENT2_SCHEMA = __DIR__ . '/../Fixtures/assignment2_schema.sql';
    private const MIGRATION_SQL = __DIR__ . '/../../database/migrations/001_departments_and_equipment_types.sql';

    /** @var list<TemporarySchema> */
    private array $schemas = [];

    protected function tearDown(): void
    {
        foreach ($this->schemas as $schema) {
            $schema->drop();
        }
    }

    private function assignment2(): TemporarySchema
    {
        $schema = $this->schemas[] = new TemporarySchema('medasset_precheck_test_');
        $schema->runSqlFile(self::ASSIGNMENT2_SCHEMA);
        $pdo = $schema->connect();
        $pdo->exec("INSERT INTO users (username, full_name, role, password_hash) VALUES ('test.nurse', 'Fictional nurse', 'healthcare_professional', 'fictional-hash')");
        $insert = $pdo->prepare('INSERT INTO equipment (code, name, department, location) VALUES (?, ?, ?, ?)');
        $insert->execute(['EQ-0001', 'Infusion Pump', 'Intensive Care Unit', 'ICU Room 3']);
        $insert->execute(['EQ-0006', ' ECG machine ', ' Cardiology ', 'Exam Room 4']);

        return $schema;
    }

    public function testAssignment2DatabaseIsCompatible(): void
    {
        $schema = $this->assignment2();

        $report = production_precheck($schema->admin(), $schema->name);

        $this->assertSame('assignment2', $report['structure']);
        $this->assertTrue($report['owner_is_current_user']);
        $this->assertTrue($report['can_create']);
        $this->assertSame(['users' => 1, 'equipment' => 2, 'fault_reports' => 0, 'work_orders' => 0], $report['counts']);
        $this->assertSame([], $report['unknown_departments']);
        $this->assertSame([], $report['unknown_equipment_names']);
        $this->assertGreaterThan(0, $report['schema_bytes']);
        $this->assertTrue($report['migration_compatible']);
        $this->assertMatchesRegularExpression('/^\d+/', $report['server_version']);
    }

    public function testValuesTheMigrationCannotConvertAreListed(): void
    {
        $schema = $this->assignment2();
        $schema->connect()->exec("INSERT INTO equipment (code, name, department, location) VALUES ('EQ-0099', 'Blood Gas Analyser', 'Neurology', 'Room 1')");

        $report = production_precheck($schema->admin(), $schema->name);

        $this->assertSame(['Neurology'], $report['unknown_departments']);
        $this->assertSame(['Blood Gas Analyser'], $report['unknown_equipment_names']);
        $this->assertFalse($report['migration_compatible']);
    }

    public function testPrecheckAgreesWithTheMigration(): void
    {
        // Compatible according to the pre-check => the migration succeeds.
        $schema = $this->assignment2();
        $this->assertTrue(production_precheck($schema->admin(), $schema->name)['migration_compatible']);

        \migrate_schema($schema->admin(), $schema->name);

        $report = production_precheck($schema->admin(), $schema->name);
        $this->assertSame('assignment3 (already migrated)', $report['structure']);
        $this->assertFalse($report['migration_compatible'], 'Nothing to migrate any more.');
    }

    public function testMissingOrPartialSchemaIsNotCompatible(): void
    {
        $missing = production_precheck(open_test_database(), 'medasset_precheck_absent_x');
        $this->assertSame('schema missing', $missing['structure']);
        $this->assertFalse($missing['migration_compatible']);

        $partial = $this->schemas[] = new TemporarySchema('medasset_precheck_test_');
        $partial->connect()->exec('CREATE TABLE users (id integer)');
        $this->assertSame('unknown or partial', production_precheck($partial->admin(), $partial->name)['structure']);
    }

    public function testPrecheckChangesNothing(): void
    {
        $schema = $this->assignment2();
        $publicBefore = test_database_row_counts(open_test_database());
        $snapshot = fn (): array => $schema->connect()->query('SELECT code, name, department FROM equipment ORDER BY code')->fetchAll(\PDO::FETCH_NUM);
        $before = $snapshot();

        production_precheck($schema->admin(), $schema->name);

        $this->assertSame($before, $snapshot());
        $this->assertSame($publicBefore, test_database_row_counts(open_test_database()));
        $this->assertFalse($schema->admin()->inTransaction(), 'The read-only transaction was closed.');
    }

    public function testRefusesPublicAndInvalidSchemaNames(): void
    {
        foreach (['public', 'Bad-Name', ''] as $name) {
            try {
                production_precheck(open_test_database(), $name);
                $this->fail("Schema name accepted: {$name}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testNameListsAreTheSameAsInMigration001(): void
    {
        $sql = (string) file_get_contents(self::MIGRATION_SQL);
        preg_match_all("/\\('([A-Z]{2,10})', '([^']+)'\\)/", $sql, $departments);
        preg_match_all("/WHEN '([a-z ]+)' THEN/", $sql, $names);

        $this->assertEqualsCanonicalizing($departments[2], PRECHECK_DEPARTMENT_NAMES);
        $this->assertEqualsCanonicalizing($names[1], PRECHECK_EQUIPMENT_NAMES);
    }

    public function testPrintedReportHasTheVerdictAndNoConnectionDetails(): void
    {
        $schema = $this->assignment2();

        ob_start();
        print_precheck(production_precheck($schema->admin(), $schema->name));
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('Structure: assignment2', $output);
        $this->assertStringContainsString('Rows in equipment: 2', $output);
        $this->assertStringContainsString('Equipment departments unknown to migration 001: none', $output);
        $this->assertStringContainsString('Migration 001 compatible: yes', $output);
        $this->assertStringContainsString('No changes made.', $output);
        $this->assertStringNotContainsString('medasset_test', $output, 'No database name.');
        $this->assertStringNotContainsString($schema->name, $output, 'No schema name.');
    }

    public function testCommandLineRefusesAMissingFolderWithoutDetails(): void
    {
        // Relative path from the project root: on Windows, PHP 8.3 does not
        // pass non-ASCII absolute paths (such as "Área") to a new process.
        $previous = getcwd();
        chdir(dirname(__DIR__, 2));
        try {
            exec(escapeshellarg(PHP_BINARY) . ' deploy/feup_a3_precheck.php 2>&1', $output, $code);
        } finally {
            chdir($previous);
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php feup_a3_precheck.php', implode("\n", $output));
    }
}
