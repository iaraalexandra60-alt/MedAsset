<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\authenticate_user;
use function MedAsset\complete_work_order;
use function MedAsset\start_intervention;
use function MedAsset\submit_external_fault_report;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Fault reports received from an API client (D028) with the test
 * database and fictional data: report and "open" work order in one
 * transaction, the technical account, the declared external user,
 * idempotency (original result, conflicts), department and client
 * permission. The formats of the external user are PROVISIONAL.
 */
final class ExternalFaultReportTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
        $this->pdo->exec("DELETE FROM users WHERE username IN ('external.tests', 'external.tests_limited', 'external.pharmaflow')");
    }

    private function code(int $equipmentId): string
    {
        return (string) $this->pdo->query("SELECT code FROM equipment WHERE id = {$equipmentId}")->fetchColumn();
    }

    private static function body(string $code, string $department = 'ICU', array $changes = []): array
    {
        return array_replace_recursive([
            'equipment_code' => $code,
            'department' => $department,
            'description' => 'Fictional external fault: occlusion alarm does not stop.',
            'reported_by' => ['id' => 'PF-fictional-7', 'name' => 'Fictional Nurse', 'role' => 'nurse'],
        ], $changes);
    }

    private function key(): string
    {
        return 'test-key-' . bin2hex(random_bytes(8));
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT count(*) FROM {$table}")->fetchColumn();
    }

    public function testCreatesReportOpenWorkOrderAndExternalRecordInOneGo(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');
        $key = $this->key();

        $result = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($equipment)));

        $this->assertTrue($result->isSuccessful(), (string) $result->error?->value);
        $this->assertFalse($result->replayed);
        $this->assertSame('open', $result->report['work_order_state']);
        $this->assertSame('ICU', $result->report['department_code']);
        $workOrders = $this->data->workOrdersFor($equipment);
        $this->assertSame([$result->report['work_order_id']], array_column($workOrders, 'id'));
        $this->assertSame('open', $workOrders[0]['state']);

        $record = $this->pdo->query(
            "SELECT x.client, x.idempotency_key, x.reporter_id, x.reporter_name, x.reporter_role, x.department_code,
                    u.username, u.role, u.full_name
             FROM external_fault_reports x JOIN fault_reports f ON f.id = x.fault_report_id
             JOIN users u ON u.id = f.reported_by_user_id WHERE x.fault_report_id = {$result->report['fault_report_id']}"
        )->fetch();
        $this->assertSame(['tests', $key, 'PF-fictional-7', 'Fictional Nurse', 'nurse', 'ICU', 'external.tests', 'external_system', 'Automated tests (external report)'], array_values($record));
    }

    public function testTechnicalAccountCannotSignInAndIsCreatedOnce(): void
    {
        $a = $this->data->createEquipment('ext-a', 'ICU');
        $b = $this->data->createEquipment('ext-b', 'ICU');
        submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($a)));
        submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($b)));

        $accounts = $this->pdo->query("SELECT id, password_hash FROM users WHERE username = 'external.tests'")->fetchAll();
        $this->assertCount(1, $accounts, 'One technical account per client.');
        $this->assertNull(authenticate_user($this->pdo, 'external.tests', ''));
        $this->assertNull(authenticate_user($this->pdo, 'external.tests', $accounts[0]['password_hash']));

        // Even if the stored value became a real password hash, sign-in is refused by role.
        $this->pdo->exec("UPDATE users SET password_hash = '" . password_hash('fictional-pass', PASSWORD_DEFAULT) . "' WHERE username = 'external.tests'");
        $this->assertNull(authenticate_user($this->pdo, 'external.tests', 'fictional-pass'));
    }

    public function testExistingUsersAreNotAffected(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'ext-nurse', 'fictional-pass');
        $before = $this->pdo->query('SELECT id, username, role, password_hash FROM users WHERE id <> 0 ORDER BY id')->fetchAll();
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');

        submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($equipment), 'ICU', ['reported_by' => ['role' => 'clinical_engineering_manager']]));

        $after = $this->pdo->query("SELECT id, username, role, password_hash FROM users WHERE username <> 'external.tests' ORDER BY id")->fetchAll();
        $this->assertSame($before, $after, 'No MedAsset user is created or changed, whatever role is declared.');
        $this->assertNotNull(authenticate_user($this->pdo, $this->data->username('ext-nurse'), 'fictional-pass'));
    }

    public function testSameKeyAndSameRequestReturnsTheOriginalResult(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');
        $key = $this->key();
        $first = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($equipment)));
        $reports = $this->rows('fault_reports');

        $again = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($equipment)));

        $this->assertTrue($again->isSuccessful());
        $this->assertTrue($again->replayed);
        $this->assertEquals($first->report, $again->report);
        $this->assertSame($reports, $this->rows('fault_reports'), 'Nothing new was created.');
    }

    public function testReplayGivesTheOriginalResultAfterTheWorkOrderAndEquipmentChanged(): void
    {
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'ext-manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'ext-tech');
        $nurse = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'ext-nurse');
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');
        $key = $this->key();
        $first = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($equipment)));
        $workOrder = $first->report['work_order_id'];

        // The work order goes through the whole workflow, then a nurse
        // reports a new fault: the equipment is pending again.
        $this->assertTrue(assign_work_order($this->pdo, $manager, $workOrder, $technician)->isSuccessful());
        $this->assertTrue(start_intervention($this->pdo, $technician, $workOrder)->isSuccessful());
        $this->assertTrue(complete_work_order($this->pdo, $technician, $workOrder, 'Fictional: replaced the sensor.')->isSuccessful());
        $this->assertTrue(approve_work_order($this->pdo, $manager, $workOrder)->isSuccessful());
        $this->assertTrue(submit_fault_report($this->pdo, $nurse, $equipment, 'Fictional new fault.')->isSuccessful());

        $again = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($equipment)));

        $this->assertTrue($again->replayed, (string) $again->error?->value);
        $this->assertEquals($first->report, $again->report, 'Same ids, time and "open" state as when it was created.');
    }

    public function testSameKeyWithAnotherRequestIsAConflictAndCreatesNothing(): void
    {
        $a = $this->data->createEquipment('ext-a', 'ICU');
        $b = $this->data->createEquipment('ext-b', 'ICU');
        $key = $this->key();
        submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($a)));
        $reports = $this->rows('fault_reports');

        foreach ([
            self::body($this->code($b)),
            self::body($this->code($a), 'ICU', ['description' => 'Another description.']),
            self::body($this->code($a), 'ICU', ['reported_by' => ['id' => 'PF-other']]),
        ] as $other) {
            $result = submit_external_fault_report($this->pdo, 'tests', $key, $other);
            $this->assertSame('idempotency_key_reused', $result->error?->value);
        }
        $this->assertSame($reports, $this->rows('fault_reports'));
        $this->assertSame([], $this->data->reportsFor($b));
    }

    public function testTheSameKeyOfAnotherClientIsIndependent(): void
    {
        $a = $this->data->createEquipment('ext-a', 'ICU');
        $b = $this->data->createEquipment('ext-b', 'ICU');
        $key = $this->key();

        $tests = submit_external_fault_report($this->pdo, 'tests', $key, self::body($this->code($a)));
        $pharmaflow = submit_external_fault_report($this->pdo, 'pharmaflow', $key, self::body($this->code($b)));

        $this->assertFalse($tests->replayed);
        $this->assertTrue($pharmaflow->isSuccessful(), (string) $pharmaflow->error?->value);
        $this->assertFalse($pharmaflow->replayed, 'Keys are scoped by client.');
        $this->assertNotSame($tests->report['fault_report_id'], $pharmaflow->report['fault_report_id']);
    }

    public function testNewKeyForPendingEquipmentIsRefused(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');
        submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($equipment)));

        $second = submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($equipment)));

        $this->assertSame('equipment_unavailable', $second->error?->value);
        $this->assertCount(1, $this->data->reportsFor($equipment));
    }

    public function testEquipmentOfAnotherDepartmentOrUnknownIsRefused(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ONC');
        $reports = $this->rows('fault_reports');

        $wrong = submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($equipment), 'ICU'));
        $unknown = submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body('EQ-NOPE-1', 'ICU'));

        $this->assertSame('equipment_not_in_department', $wrong->error?->value);
        $this->assertSame('equipment_not_found', $unknown->error?->value);
        $this->assertSame($reports, $this->rows('fault_reports'));
    }

    public function testOnlyAClientWithThePermissionMayReport(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');

        foreach (['tests_limited', 'unknown_client'] as $client) {
            $result = submit_external_fault_report($this->pdo, $client, $this->key(), self::body($this->code($equipment)));
            $this->assertSame('forbidden', $result->error?->value, $client);
        }
        $this->assertSame([], $this->data->reportsFor($equipment));
        $this->assertSame(0, (int) $this->pdo->query("SELECT count(*) FROM users WHERE username = 'external.tests_limited'")->fetchColumn());
    }

    public function testInvalidKeyOrBodyIsRefusedBeforeTheDatabase(): void
    {
        $equipment = $this->data->createEquipment('ext-pump', 'ICU');

        $this->assertSame('invalid_idempotency_key', submit_external_fault_report($this->pdo, 'tests', 'short', self::body($this->code($equipment)))->error?->value);
        $this->assertSame('invalid_idempotency_key', submit_external_fault_report($this->pdo, 'tests', null, self::body($this->code($equipment)))->error?->value);
        $invalid = submit_external_fault_report($this->pdo, 'tests', $this->key(), self::body($this->code($equipment), 'ICU', ['description' => ' ']));
        $this->assertSame('invalid_request', $invalid->error?->value);
        $this->assertSame('description', $invalid->invalidField);
        $this->assertSame([], $this->data->reportsFor($equipment));
    }
}
