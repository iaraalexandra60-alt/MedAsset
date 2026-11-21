<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\FaultReportError;
use MedAsset\Tests\Support\ErrorLogCapture;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Fault report submission: SPEC.md tests T01 and T02 (sequential cases),
 * and the permission cases of this operation (part of T06).
 *
 * The concurrent case of T02 is in FaultReportConcurrencyTest.
 */
final class FaultReportSubmissionTest extends TestCase
{
    private const DESCRIPTION = 'Alarm does not sound when the line is occluded.';

    private PDO $pdo;
    private TestData $data;
    private int $healthcareProfessional;
    private int $manager;
    private int $technician;
    private int $equipment;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);

        $this->healthcareProfessional = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $this->equipment = $this->data->createEquipment();
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    // ---- T01: valid submission ----------------------------------------

    public function testValidSubmissionCreatesOneLinkedReportAndOpenWorkOrder(): void
    {
        $before = new \DateTimeImmutable('-1 minute');

        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);

        $this->assertTrue($result->isSuccessful());
        $this->assertNull($result->error);
        $this->assertGreaterThan(0, $result->faultReportId);
        $this->assertGreaterThan(0, $result->workOrderId);
        $this->assertGreaterThan($before, $result->submittedAt);
        $this->assertStringStartsWith('TEST-eq-', $result->equipmentCode);

        $reports = $this->data->reportsFor($this->equipment);
        $this->assertCount(1, $reports);
        $this->assertSame($result->faultReportId, $reports[0]['id']);
        $this->assertSame($this->healthcareProfessional, $reports[0]['reported_by_user_id']);
        $this->assertSame(self::DESCRIPTION, $reports[0]['description']);

        $workOrders = $this->data->workOrdersFor($this->equipment);
        $this->assertCount(1, $workOrders);
        $this->assertSame($result->workOrderId, $workOrders[0]['id']);
        $this->assertSame($result->faultReportId, $workOrders[0]['fault_report_id']);
        $this->assertSame('open', $workOrders[0]['state']);
        foreach (['assigned_technician_id', 'assigned_at', 'started_at', 'corrective_actions',
                  'completed_at', 'approved_by_manager_id', 'approved_at'] as $column) {
            $this->assertNull($workOrders[0][$column], $column);
        }
    }

    public function testAcceptsDescriptionWithNonAsciiText(): void
    {
        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, 'Écran não liga — código E4');

        $this->assertTrue($result->isSuccessful());
        $this->assertSame('Écran não liga — código E4', $this->data->reportsFor($this->equipment)[0]['description']);
    }

    // ---- Permissions (SPEC.md section 8.3) -----------------------------

    public function testRejectsUnknownUser(): void
    {
        $result = submit_fault_report($this->pdo, -1, $this->equipment, self::DESCRIPTION);

        $this->assertSame(FaultReportError::NotAuthorized, $result->error);
        $this->assertNothingCreated();
    }

    public static function rolesNotAllowedToReport(): array
    {
        return [
            'clinical engineering manager' => ['manager'],
            'maintenance technician' => ['technician'],
        ];
    }

    #[DataProvider('rolesNotAllowedToReport')]
    public function testRejectsUserWithoutHealthcareProfessionalRole(string $user): void
    {
        $result = submit_fault_report($this->pdo, $this->{$user}, $this->equipment, self::DESCRIPTION);

        $this->assertSame(FaultReportError::NotAuthorized, $result->error);
        $this->assertNothingCreated();
    }

    // ---- Validation (SPEC.md section 9.1) ------------------------------

    public function testRejectsMissingEquipment(): void
    {
        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, -1, self::DESCRIPTION);

        $this->assertSame(FaultReportError::EquipmentNotFound, $result->error);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public static function invalidDescriptions(): array
    {
        return [
            'empty' => [''],
            'ASCII spaces' => ['   '],
            'tabs and new lines' => ["\t\r\n"],
            'no-break space U+00A0' => ["\u{00A0}"],
            'em space U+2003' => ["\u{2003}\u{2003}"],
            'ideographic space U+3000' => ["\u{3000}"],
            'line separator U+2028' => ["\u{2028}"],
            'zero-width space U+200B' => ["\u{200B}"],
            'byte order mark U+FEFF' => ["\u{FEFF}"],
            'mixed Unicode whitespace' => [" \u{00A0}\t\u{2003}\n\u{3000}\u{200B} "],
            'invalid UTF-8' => ["\xC3\x28"],
        ];
    }

    #[DataProvider('invalidDescriptions')]
    public function testRejectsInvalidDescription(string $description): void
    {
        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, $description);

        $this->assertSame(FaultReportError::InvalidDescription, $result->error);
        $this->assertNothingCreated();
    }

    // ---- T02: one pending work order per equipment ---------------------

    public static function pendingStates(): array
    {
        return [
            'open' => ['open'],
            'assigned' => ['assigned'],
            'in progress' => ['in_progress'],
            'completed awaiting approval' => ['completed'],
        ];
    }

    #[DataProvider('pendingStates')]
    public function testPendingWorkOrderBlocksNewReport(string $state): void
    {
        $existing = $this->data->createReportWithWorkOrder(
            $this->equipment,
            $this->healthcareProfessional,
            TestData::workOrderInState($state, $this->technician, $this->manager)
        );

        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);

        $this->assertSame(FaultReportError::EquipmentUnavailable, $result->error);
        $this->assertSame('Equipment already reported — maintenance pending.', $result->error->message());
        $this->assertSame([$existing['fault_report_id']], array_column($this->data->reportsFor($this->equipment), 'id'));
        $this->assertSame([$existing['work_order_id']], array_column($this->data->workOrdersFor($this->equipment), 'id'));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testApprovedWorkOrderAllowsNewReportAndPreservesHistory(): void
    {
        $existing = $this->data->createReportWithWorkOrder(
            $this->equipment,
            $this->healthcareProfessional,
            TestData::workOrderInState('approved', $this->technician, $this->manager)
        );
        $historyBefore = $this->data->workOrdersFor($this->equipment);

        $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);

        $this->assertTrue($result->isSuccessful());
        $reports = $this->data->reportsFor($this->equipment);
        $workOrders = $this->data->workOrdersFor($this->equipment);
        $this->assertSame([$existing['fault_report_id'], $result->faultReportId], array_column($reports, 'id'));
        $this->assertSame([$existing['work_order_id'], $result->workOrderId], array_column($workOrders, 'id'));
        $this->assertSame($historyBefore[0], $workOrders[0], 'The approved work order must be unchanged.');
        $this->assertSame('open', $workOrders[1]['state']);
    }

    public function testRepeatedSubmissionCreatesOnlyOneReportAndWorkOrder(): void
    {
        $first = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);
        $second = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);

        $this->assertTrue($first->isSuccessful());
        $this->assertSame(FaultReportError::EquipmentUnavailable, $second->error);
        $this->assertCount(1, $this->data->reportsFor($this->equipment));
        $this->assertCount(1, $this->data->workOrdersFor($this->equipment));
    }

    // ---- Atomicity (SPEC.md section 9.2) -------------------------------

    /**
     * A temporary trigger makes the work order insert fail for this test's
     * equipment only. The report inserted just before must be rolled back.
     */
    public function testWorkOrderFailureLeavesNoOrphanReport(): void
    {
        $trigger = 'test_fail_work_order_' . bin2hex(random_bytes(4));
        $this->pdo->exec(sprintf(
            "CREATE FUNCTION %1\$s() RETURNS trigger LANGUAGE plpgsql AS \$fn\$
             BEGIN
                 IF (SELECT equipment_id FROM fault_reports WHERE id = NEW.fault_report_id) = %2\$d THEN
                     RAISE EXCEPTION 'Simulated work order failure';
                 END IF;
                 RETURN NEW;
             END
             \$fn\$;
             CREATE TRIGGER %1\$s BEFORE INSERT ON work_orders
                 FOR EACH ROW EXECUTE FUNCTION %1\$s();",
            $trigger,
            $this->equipment
        ));

        $log = new ErrorLogCapture();
        try {
            $result = submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, self::DESCRIPTION);
        } finally {
            $logged = $log->stop();
            $this->pdo->exec("DROP TRIGGER {$trigger} ON work_orders; DROP FUNCTION {$trigger}();");
        }

        $this->assertSame(FaultReportError::SaveFailed, $result->error);
        $this->assertSame('The fault report could not be saved. Please try again.', $result->error->message());
        $this->assertNull($result->faultReportId);
        $this->assertSame([], $this->data->reportsFor($this->equipment), 'No orphan fault report may remain.');
        $this->assertSame([], $this->data->workOrdersFor($this->equipment));
        $this->assertFalse($this->pdo->inTransaction());

        // The technical failure is logged privately, without its message or the form text.
        $this->assertMatchesRegularExpression(
            '#MedAsset technical failure: operation=submit_fault_report exception=PDOException sqlstate=P0001 at src/data/fault_reports\.php:\d+#',
            $logged
        );
        $this->assertStringNotContainsString('Simulated work order failure', $logged);
        $this->assertStringNotContainsString(self::DESCRIPTION, $logged);
    }

    /**
     * Validation errors, access refusals and the pending work order rule are
     * normal outcomes: they are shown to the user and not logged.
     */
    public function testNormalRejectionsAreNotLogged(): void
    {
        $pendingEquipment = $this->data->createEquipment('pending');
        $this->data->createReportWithWorkOrder($pendingEquipment, $this->healthcareProfessional, ['state' => 'open']);

        $log = new ErrorLogCapture();
        $results = [
            submit_fault_report($this->pdo, $this->healthcareProfessional, $this->equipment, '   '),
            submit_fault_report($this->pdo, $this->manager, $this->equipment, self::DESCRIPTION),
            submit_fault_report($this->pdo, $this->healthcareProfessional, -1, self::DESCRIPTION),
            submit_fault_report($this->pdo, $this->healthcareProfessional, $pendingEquipment, self::DESCRIPTION),
        ];
        $logged = $log->stop();

        $this->assertSame(
            [FaultReportError::InvalidDescription, FaultReportError::NotAuthorized,
             FaultReportError::EquipmentNotFound, FaultReportError::EquipmentUnavailable],
            array_map(fn ($result) => $result->error, $results)
        );
        $this->assertSame('', $logged);
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame([], $this->data->reportsFor($this->equipment));
        $this->assertSame([], $this->data->workOrdersFor($this->equipment));
    }
}
