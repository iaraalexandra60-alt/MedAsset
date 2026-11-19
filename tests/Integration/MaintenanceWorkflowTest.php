<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\FaultReportError;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\assign_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\start_intervention;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Runs the real operations in sequence: report -> assign -> start ->
 * complete. It is not the complete T08 workflow: approval and separate
 * user sessions are not implemented yet.
 */
final class MaintenanceWorkflowTest extends TestCase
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
    }

    public function testReportAssignStartCompleteKeepsEquipmentPendingUntilApproval(): void
    {
        $hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $equipment = $this->data->createEquipment();

        $report = submit_fault_report($this->pdo, $hp, $equipment, 'Display flickers and then turns off.');
        $this->assertTrue($report->isSuccessful());
        $workOrder = $report->workOrderId;
        $this->assertSame('open', $this->data->workOrder($workOrder)['state']);

        $assigned = assign_work_order($this->pdo, $manager, $workOrder, $technician);
        $this->assertTrue($assigned->isSuccessful());
        $this->assertSame('assigned', $this->data->workOrder($workOrder)['state']);

        $started = start_intervention($this->pdo, $technician, $workOrder);
        $this->assertTrue($started->isSuccessful());
        $this->assertSame('in_progress', $this->data->workOrder($workOrder)['state']);

        $completed = complete_work_order($this->pdo, $technician, $workOrder, 'Replaced the display cable.');
        $this->assertTrue($completed->isSuccessful());

        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $stored['state']);
        $this->assertSame($report->faultReportId, $stored['fault_report_id'], 'The report link is preserved.');
        $this->assertSame($technician, $stored['assigned_technician_id']);
        $this->assertSame($manager, $stored['assigned_by_manager_id']);
        $this->assertSame('Replaced the display cable.', $stored['corrective_actions']);
        $this->assertNull($stored['approved_at']);

        // Timestamps follow the workflow order.
        $this->assertLessThanOrEqual($assigned->recordedAt, $report->submittedAt);
        $this->assertLessThanOrEqual($started->recordedAt, $assigned->recordedAt);
        $this->assertLessThanOrEqual($completed->recordedAt, $started->recordedAt);

        // Completed but not approved: the work order is still pending.
        $newReport = submit_fault_report($this->pdo, $hp, $equipment, 'Another fault on the same equipment.');
        $this->assertSame(FaultReportError::EquipmentUnavailable, $newReport->error);
        $this->assertCount(1, $this->data->reportsFor($equipment));
        $this->assertCount(1, $this->data->workOrdersFor($equipment));
    }
}
