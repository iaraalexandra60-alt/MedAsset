<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\Tests\Support\TEST_DATABASE_NAME;
use const MedAsset\Tests\Support\TEST_DATABASE_USER;

/**
 * Integration tests for the database constraints in database/schema.sql.
 *
 * These tests check what the database itself guarantees. They do not
 * test MedAsset features (SPEC.md tests T01-T08): permissions, roles,
 * the one-pending-work-order rule and transitions are applied by the
 * application code and will be tested separately.
 *
 * Each test runs inside a transaction that is rolled back, so the
 * temporary fictional data never persists.
 */
final class SchemaConstraintsTest extends TestCase
{
    private const SQLSTATE_NOT_NULL = '23502';
    private const SQLSTATE_FOREIGN_KEY = '23503';
    private const SQLSTATE_UNIQUE = '23505';
    private const SQLSTATE_CHECK = '23514';

    private const MISSING_ID = -1; // Identity values are always positive.

    private const ASSIGNED_AT = '2026-11-18 09:00:00+00';
    private const STARTED_AT = '2026-11-18 10:00:00+00';
    private const COMPLETED_AT = '2026-11-18 11:00:00+00';
    private const APPROVED_AT = '2026-11-18 12:00:00+00';

    private PDO $pdo;

    /** @var array<string, int> Fixture ids by placeholder name. */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->pdo = open_test_database();

        [$database, $user] = $this->pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
        $this->assertSame(TEST_DATABASE_NAME, $database);
        $this->assertSame(TEST_DATABASE_USER, $user);

        if (!$this->pdo->query("SELECT to_regclass('public.work_orders') IS NOT NULL")->fetchColumn()) {
            $this->fail('Schema not applied to the test database. Run: php database/setup/apply_test_schema.php');
        }

        $this->pdo->beginTransaction();
        $this->createFixtures();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ---- Valid work order states -------------------------------------

    public static function validWorkOrders(): array
    {
        $assigned = [
            'state' => 'assigned',
            'assigned_technician_id' => 'TECHNICIAN',
            'assigned_by_manager_id' => 'MANAGER',
            'assigned_at' => self::ASSIGNED_AT,
        ];
        $inProgress = ['state' => 'in_progress', 'started_at' => self::STARTED_AT] + $assigned;
        $completed = [
            'state' => 'completed',
            'corrective_actions' => 'Replaced the alarm speaker and tested all alarms.',
            'completed_at' => self::COMPLETED_AT,
        ] + $inProgress;
        $approved = [
            'approved_by_manager_id' => 'OTHER_MANAGER',
            'approved_at' => self::APPROVED_AT,
        ] + $completed;

        return [
            'open' => [['state' => 'open']],
            'assigned' => [$assigned],
            'in progress' => [$inProgress],
            'completed awaiting approval' => [$completed],
            'completed and approved by another manager' => [$approved],
        ];
    }

    #[DataProvider('validWorkOrders')]
    public function testAcceptsValidWorkOrder(array $columns): void
    {
        $id = $this->insertWorkOrder($columns);

        $state = $this->pdo->query("SELECT state FROM work_orders WHERE id = {$id}")->fetchColumn();
        $this->assertSame($columns['state'], $state);
    }

    public function testNewWorkOrderDefaultsToOpen(): void
    {
        $id = $this->insertWorkOrder([]);

        $state = $this->pdo->query("SELECT state FROM work_orders WHERE id = {$id}")->fetchColumn();
        $this->assertSame('open', $state);
    }

    // ---- Invalid work order states -----------------------------------

    public static function invalidWorkOrders(): array
    {
        $valid = self::validWorkOrders();
        $assigned = $valid['assigned'][0];
        $inProgress = $valid['in progress'][0];
        $completed = $valid['completed awaiting approval'][0];

        return [
            'unknown state' => [
                ['state' => 'cancelled'],
                'work_orders_state_check',
            ],
            'assignment without manager' => [
                self::without($assigned, 'assigned_by_manager_id'),
                'work_orders_assignment_complete',
            ],
            'assignment without technician' => [
                self::without($assigned, 'assigned_technician_id'),
                'work_orders_assignment_complete',
            ],
            'assignment without timestamp on open order' => [
                ['state' => 'open'] + self::without($assigned, 'assigned_at'),
                'work_orders_assignment_complete',
            ],
            'assigned state without assignment' => [
                ['state' => 'assigned'],
                'work_orders_state_fields',
            ],
            'open state with assignment' => [
                ['state' => 'open'] + $assigned,
                'work_orders_state_fields',
            ],
            'assigned state with start timestamp' => [
                ['started_at' => self::STARTED_AT] + $assigned,
                'work_orders_state_fields',
            ],
            'in progress without start timestamp' => [
                ['state' => 'in_progress'] + $assigned,
                'work_orders_state_fields',
            ],
            'corrective actions before completion' => [
                ['corrective_actions' => 'Replaced the alarm speaker.'] + $inProgress,
                'work_orders_state_fields',
            ],
            'completion timestamp before completion' => [
                ['completed_at' => self::COMPLETED_AT] + $inProgress,
                'work_orders_state_fields',
            ],
            'completed without corrective actions' => [
                self::without($completed, 'corrective_actions'),
                'work_orders_state_fields',
            ],
            'completed without completion timestamp' => [
                self::without($completed, 'completed_at'),
                'work_orders_state_fields',
            ],
            // A missing start or assignment also breaks the chronology
            // check, which PostgreSQL may report first.
            'completed without start timestamp' => [
                self::without($completed, 'started_at'),
                ['work_orders_state_fields', 'work_orders_chronology'],
            ],
            'completed without assignment' => [
                self::without($completed, 'assigned_technician_id', 'assigned_by_manager_id', 'assigned_at'),
                ['work_orders_state_fields', 'work_orders_chronology'],
            ],
            'empty corrective actions' => [
                ['corrective_actions' => ''] + $completed,
                'work_orders_corrective_actions_not_blank',
            ],
            'whitespace-only corrective actions' => [
                ['corrective_actions' => " \t\n "] + $completed,
                'work_orders_corrective_actions_not_blank',
            ],
            'approval without timestamp' => [
                ['approved_by_manager_id' => 'MANAGER'] + $completed,
                'work_orders_approval_complete',
            ],
            'approval timestamp without manager' => [
                ['approved_at' => self::APPROVED_AT] + $completed,
                'work_orders_approval_complete',
            ],
            'approval before completion' => [
                ['approved_by_manager_id' => 'MANAGER', 'approved_at' => self::APPROVED_AT] + $inProgress,
                'work_orders_approval_complete',
            ],
            'start before assignment' => [
                ['started_at' => '2026-11-18 08:00:00+00'] + $inProgress,
                'work_orders_chronology',
            ],
            'completion before start' => [
                ['completed_at' => '2026-11-18 09:30:00+00'] + $completed,
                'work_orders_chronology',
            ],
            'approval before completion timestamp' => [
                ['approved_by_manager_id' => 'MANAGER', 'approved_at' => '2026-11-18 10:30:00+00'] + $completed,
                'work_orders_chronology',
            ],
        ];
    }

    #[DataProvider('invalidWorkOrders')]
    public function testRejectsInvalidWorkOrder(array $columns, string|array $constraint): void
    {
        $this->assertRejected(
            fn () => $this->insertWorkOrder($columns),
            self::SQLSTATE_CHECK,
            $constraint
        );
    }

    // ---- Foreign keys and uniqueness ---------------------------------

    public function testRejectsFaultReportForMissingEquipment(): void
    {
        $this->assertRejected(
            fn () => $this->insertFaultReport(['equipment_id' => self::MISSING_ID]),
            self::SQLSTATE_FOREIGN_KEY,
            'fault_reports_equipment_id_fkey'
        );
    }

    public function testRejectsFaultReportByMissingUser(): void
    {
        $this->assertRejected(
            fn () => $this->insertFaultReport(['reported_by_user_id' => self::MISSING_ID]),
            self::SQLSTATE_FOREIGN_KEY,
            'fault_reports_reported_by_user_id_fkey'
        );
    }

    public function testRejectsWorkOrderForMissingFaultReport(): void
    {
        $this->assertRejected(
            fn () => $this->insertWorkOrder(['fault_report_id' => self::MISSING_ID]),
            self::SQLSTATE_FOREIGN_KEY,
            'work_orders_fault_report_id_fkey'
        );
    }

    public function testRejectsAssignmentToMissingTechnician(): void
    {
        $columns = ['assigned_technician_id' => self::MISSING_ID] + self::validWorkOrders()['assigned'][0];

        $this->assertRejected(
            fn () => $this->insertWorkOrder($columns),
            self::SQLSTATE_FOREIGN_KEY,
            'work_orders_assigned_technician_id_fkey'
        );
    }

    public function testRejectsAssignmentByMissingManager(): void
    {
        $columns = ['assigned_by_manager_id' => self::MISSING_ID] + self::validWorkOrders()['assigned'][0];

        $this->assertRejected(
            fn () => $this->insertWorkOrder($columns),
            self::SQLSTATE_FOREIGN_KEY,
            'work_orders_assigned_by_manager_id_fkey'
        );
    }

    public function testRejectsApprovalByMissingManager(): void
    {
        $columns = ['approved_by_manager_id' => self::MISSING_ID]
            + self::validWorkOrders()['completed and approved by another manager'][0];

        $this->assertRejected(
            fn () => $this->insertWorkOrder($columns),
            self::SQLSTATE_FOREIGN_KEY,
            'work_orders_approved_by_manager_id_fkey'
        );
    }

    public function testRejectsSecondWorkOrderForSameFaultReport(): void
    {
        $this->insertWorkOrder([]);

        $this->assertRejected(
            fn () => $this->insertWorkOrder([]),
            self::SQLSTATE_UNIQUE,
            'work_orders_fault_report_id_key'
        );
    }

    public function testRejectsDuplicateUsername(): void
    {
        $this->assertRejected(
            fn () => $this->insertUser('test_hp', 'healthcare_professional'),
            self::SQLSTATE_UNIQUE,
            'users_username_key'
        );
    }

    public function testRejectsDuplicateEquipmentCode(): void
    {
        $this->assertRejected(
            fn () => $this->insertEquipment(['code' => 'TEST-EQ-001']),
            self::SQLSTATE_UNIQUE,
            'equipment_code_key'
        );
    }

    // ---- Required fields and text values ------------------------------

    public static function missingRequiredFields(): array
    {
        return [
            'user without username' => ['users', 'username'],
            'user without role' => ['users', 'role'],
            'user without password hash' => ['users', 'password_hash'],
            'equipment without code' => ['equipment', 'code'],
            'equipment without department code' => ['equipment', 'department_code'],
            'equipment without type' => ['equipment', 'equipment_type'],
            'equipment without location' => ['equipment', 'location'],
            'fault report without equipment' => ['fault_reports', 'equipment_id'],
            'fault report without reporter' => ['fault_reports', 'reported_by_user_id'],
            'fault report without description' => ['fault_reports', 'description'],
            'work order without fault report' => ['work_orders', 'fault_report_id'],
            'work order without state' => ['work_orders', 'state'],
        ];
    }

    #[DataProvider('missingRequiredFields')]
    public function testRejectsMissingRequiredField(string $table, string $column): void
    {
        $this->assertRejected(
            fn () => $this->insertInto($table, [$column => null]),
            self::SQLSTATE_NOT_NULL,
            "column \"{$column}\""
        );
    }

    public static function blankTextValues(): array
    {
        return [
            'empty fault description' => ['fault_reports', 'description', '', 'fault_reports_description_not_blank'],
            'whitespace-only fault description' => ['fault_reports', 'description', " \t\n ", 'fault_reports_description_not_blank'],
            'whitespace-only full name' => ['users', 'full_name', '   ', 'users_full_name_not_blank'],
            'whitespace-only equipment code' => ['equipment', 'code', '  ', 'equipment_code_not_blank'],
            'whitespace-only location' => ['equipment', 'location', ' ', 'equipment_location_not_blank'],
        ];
    }

    #[DataProvider('blankTextValues')]
    public function testRejectsBlankText(string $table, string $column, string $value, string $constraint): void
    {
        $this->assertRejected(
            fn () => $this->insertInto($table, [$column => $value]),
            self::SQLSTATE_CHECK,
            $constraint
        );
    }

    public function testRejectsUnknownRole(): void
    {
        $this->assertRejected(
            fn () => $this->insertUser('test_admin', 'administrator'),
            self::SQLSTATE_CHECK,
            'users_role_check'
        );
    }

    // ---- Helpers ------------------------------------------------------

    /**
     * Runs an insert that must fail, inside a savepoint so the test
     * transaction remains usable, and checks why it failed.
     */
    private function assertRejected(callable $insert, string $sqlState, string|array $expectedNames): void
    {
        $this->pdo->exec('SAVEPOINT expected_failure');
        try {
            $insert();
        } catch (PDOException $exception) {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT expected_failure');

            $this->assertSame($sqlState, $exception->errorInfo[0] ?? null, $exception->getMessage());
            $matched = array_filter(
                (array) $expectedNames,
                fn (string $name) => str_contains($exception->getMessage(), $name)
            );
            $this->assertNotEmpty(
                $matched,
                'Rejected for an unexpected reason: ' . $exception->getMessage()
            );
            return;
        }

        $this->pdo->exec('RELEASE SAVEPOINT expected_failure');
        $this->fail('The insert was accepted, but the database should have rejected it.');
    }

    private function createFixtures(): void
    {
        $this->ids['HEALTHCARE_PROFESSIONAL'] = $this->insertUser('test_hp', 'healthcare_professional');
        $this->ids['MANAGER'] = $this->insertUser('test_manager', 'clinical_engineering_manager');
        $this->ids['OTHER_MANAGER'] = $this->insertUser('test_manager_2', 'clinical_engineering_manager');
        $this->ids['TECHNICIAN'] = $this->insertUser('test_technician', 'maintenance_technician');
        $this->ids['EQUIPMENT'] = $this->insertEquipment([]);
        $this->ids['FAULT_REPORT'] = $this->insertFaultReport([]);
    }

    private function insertUser(string $username, string $role): int
    {
        return $this->insertInto('users', ['username' => $username, 'role' => $role]);
    }

    private function insertEquipment(array $columns): int
    {
        return $this->insertInto('equipment', $columns);
    }

    private function insertFaultReport(array $columns): int
    {
        return $this->insertInto('fault_reports', $columns);
    }

    private function insertWorkOrder(array $columns): int
    {
        return $this->insertInto('work_orders', $columns);
    }

    /**
     * Inserts one row with valid default values for the table, overridden
     * by $columns. Placeholder strings such as 'TECHNICIAN' are replaced
     * by fixture ids.
     */
    private function insertInto(string $table, array $columns): int
    {
        $defaults = [
            'users' => [
                'username' => 'test_user',
                'full_name' => 'Fictional Test User',
                'role' => 'healthcare_professional',
                'password_hash' => 'fictional-hash-for-tests-only',
            ],
            'equipment' => [
                'code' => 'TEST-EQ-001',
                'name' => 'Fictional Infusion Pump',
                'equipment_type' => 'infusion_pump',
                'department_code' => 'ICU',
                'location' => 'Test Room 1',
            ],
            'fault_reports' => [
                'equipment_id' => 'EQUIPMENT',
                'reported_by_user_id' => 'HEALTHCARE_PROFESSIONAL',
                'description' => 'Fictional fault: alarm does not sound.',
            ],
            'work_orders' => [
                'fault_report_id' => 'FAULT_REPORT',
            ],
        ];

        $row = $columns + $defaults[$table];
        foreach ($row as $column => $value) {
            if (is_string($value) && isset($this->ids[$value])) {
                $row[$column] = $this->ids[$value];
            }
        }

        $names = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s) RETURNING id',
            $table,
            implode(', ', $names),
            implode(', ', array_map(fn (string $name) => ':' . $name, $names))
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute($row);

        return (int) $statement->fetchColumn();
    }

    private static function without(array $columns, string ...$keys): array
    {
        return array_diff_key($columns, array_flip($keys));
    }
}
