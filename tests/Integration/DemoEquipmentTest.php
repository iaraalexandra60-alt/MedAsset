<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

use MedAsset\Tests\Support\TemporarySchema;

use function MedAsset\Data\list_equipment_with_pending_status;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

require_once __DIR__ . '/../../database/setup/migrations.php';
require_once __DIR__ . '/../../database/setup/demo_data.php';

/**
 * Demonstration equipment for the integration (D022): eleven items, six
 * of them infusion pumps (2 ICU, 1 CARD, 1 ED, 2 ONC), added by an
 * idempotent function that never touches existing data.
 *
 * Temporary schemas in medasset_test; "public" must not change.
 */
final class DemoEquipmentTest extends TestCase
{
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
        $this->assertSame($this->publicCountsBefore, test_database_row_counts(open_test_database()));
    }

    public function testDemoListHasElevenItemsWithSixInfusionPumps(): void
    {
        $this->assertCount(11, DEMO_EQUIPMENT);
        $this->assertSame(range(1, 11), array_map(fn (array $item) => (int) substr($item[0], 3), DEMO_EQUIPMENT));

        $pumps = array_filter(DEMO_EQUIPMENT, fn (array $item) => $item[2] === 'infusion_pump');
        $byDepartment = array_count_values(array_column($pumps, 3));
        ksort($byDepartment);
        $this->assertSame(['CARD' => 1, 'ED' => 1, 'ICU' => 2, 'ONC' => 2], $byDepartment);
    }

    public function testNewDatabaseGetsAllElevenItemsAndASecondRunCreatesNothing(): void
    {
        $pdo = $this->currentDatabase()->connect();

        $this->assertSame(11, create_missing_demo_equipment($pdo));
        $first = $pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame(0, create_missing_demo_equipment($pdo));
        $this->assertSame($first, $pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));

        $pumps = $pdo->query(
            "SELECT department_code, count(*) FROM equipment WHERE equipment_type = 'infusion_pump'
             GROUP BY department_code ORDER BY department_code"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['CARD' => 1, 'ED' => 1, 'ICU' => 2, 'ONC' => 2], array_map('intval', $pumps));
    }

    public function testExistingDataIsKeptAndOnlyTheFiveNewPumpsAreAdded(): void
    {
        $schema = $this->migratedAssignment2Database();
        $pdo = $schema->connect();
        $before = [
            'equipment' => $pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'users' => $pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'fault_reports' => $pdo->query('SELECT * FROM fault_reports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'work_orders' => $pdo->query('SELECT * FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $availabilityBefore = array_column(list_equipment_with_pending_status($pdo), 'has_pending_work_order', 'code');

        $pdo->beginTransaction();
        $this->assertSame(5, create_missing_demo_equipment($pdo));
        $pdo->commit();

        $equipment = $pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame($before['equipment'], array_slice($equipment, 0, 6), 'The six existing items are unchanged.');
        $this->assertSame(
            ['EQ-0007', 'EQ-0008', 'EQ-0009', 'EQ-0010', 'EQ-0011'],
            array_column(array_slice($equipment, 6), 'code')
        );
        foreach (['users', 'fault_reports', 'work_orders'] as $table) {
            $this->assertSame($before[$table], $pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), "{$table} unchanged");
        }

        $availability = array_column(list_equipment_with_pending_status($pdo), 'has_pending_work_order', 'code');
        foreach ($availabilityBefore as $code => $pending) {
            $this->assertSame($pending, $availability[$code], "{$code} keeps its availability");
        }
        foreach (['EQ-0007', 'EQ-0008', 'EQ-0009', 'EQ-0010', 'EQ-0011'] as $code) {
            $this->assertFalse($availability[$code], "{$code} is Available (no work orders)");
        }
        $this->assertSame(11, count($availability));
        $this->assertSame(6, (int) $pdo->query("SELECT count(*) FROM equipment WHERE equipment_type = 'infusion_pump'")->fetchColumn());
    }

    public function testInventoryShowsTheDepartmentNames(): void
    {
        $pdo = $this->currentDatabase()->connect();
        create_missing_demo_equipment($pdo);

        $departments = array_column(list_equipment_with_pending_status($pdo), 'department', 'code');
        $this->assertSame('Intensive Care Unit', $departments['EQ-0007']);
        $this->assertSame('Cardiology', $departments['EQ-0008']);
        $this->assertSame('Emergency Department', $departments['EQ-0009']);
        $this->assertSame('Oncology', $departments['EQ-0010']);
        $this->assertSame('Radiology', $departments['EQ-0005']);
    }

    private function currentDatabase(): TemporarySchema
    {
        $schema = $this->schemas[] = new TemporarySchema('medasset_demo_test_');
        ensure_schema($schema->admin(), $schema->name);

        return $schema;
    }

    /** Assignment 2 structure with the six old items and activity, then migrated. */
    private function migratedAssignment2Database(): TemporarySchema
    {
        $schema = $this->schemas[] = new TemporarySchema('medasset_demo_test_');
        $schema->runSqlFile(__DIR__ . '/../Fixtures/assignment2_schema.sql');
        $pdo = $schema->connect();
        $pdo->exec(
            "INSERT INTO users (username, full_name, role, password_hash) VALUES
                 ('test.nurse', 'Fictional nurse', 'healthcare_professional', 'fictional-hash-for-tests-only')"
        );
        $insert = $pdo->prepare('INSERT INTO equipment (code, name, department, location) VALUES (?, ?, ?, ?)');
        foreach ([
            ['EQ-0001', 'Infusion Pump', 'Intensive Care Unit', 'ICU Room 3'],
            ['EQ-0002', 'Patient Monitor', 'Intensive Care Unit', 'ICU Room 5'],
            ['EQ-0003', 'Defibrillator', 'Emergency Department', 'Resuscitation Bay 1'],
            ['EQ-0004', 'Ventilator', 'Intensive Care Unit', 'ICU Room 1'],
            ['EQ-0005', 'Ultrasound Scanner', 'Radiology', 'Ultrasound Room 2'],
            ['EQ-0006', 'ECG Machine', 'Cardiology', 'Exam Room 4'],
        ] as $row) {
            $insert->execute($row);
        }
        $pdo->exec(
            "INSERT INTO fault_reports (equipment_id, reported_by_user_id, description)
             SELECT e.id, u.id, 'Fictional fault.' FROM equipment e, users u WHERE e.code = 'EQ-0003'"
        );
        $pdo->exec("INSERT INTO work_orders (fault_report_id) SELECT id FROM fault_reports");
        migrate_schema($schema->admin(), $schema->name);

        return $schema;
    }
}
