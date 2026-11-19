<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Availability;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\equipment_availability;
use function MedAsset\start_intervention;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Integration test of the maintenance workflow with the real operations:
 * report -> assign -> start -> complete -> approve -> new report.
 *
 * This is not SPEC.md test T08: T08 requires separate user sessions
 * through the interface, which do not exist yet.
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

    public function testFullWorkflowUpdatesAvailabilityAndKeepsHistory(): void
    {
        $hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $assigningManager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $approvingManager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $equipment = $this->data->createEquipment();

        $this->assertAvailability(Availability::Available, $equipment, 'before the first report');

        // Report.
        $report = submit_fault_report($this->pdo, $hp, $equipment, 'Display flickers and then turns off.');
        $this->assertTrue($report->isSuccessful());
        $workOrder = $report->workOrderId;
        $this->assertState('open', $workOrder);
        $this->assertAvailability(Availability::Unavailable, $equipment, 'after the report');

        // Assign.
        $assigned = assign_work_order($this->pdo, $assigningManager, $workOrder, $technician);
        $this->assertTrue($assigned->isSuccessful());
        $this->assertState('assigned', $workOrder);
        $this->assertAvailability(Availability::Unavailable, $equipment, 'after assignment');

        // Start.
        $started = start_intervention($this->pdo, $technician, $workOrder);
        $this->assertTrue($started->isSuccessful());
        $this->assertState('in_progress', $workOrder);
        $this->assertAvailability(Availability::Unavailable, $equipment, 'during the intervention');

        // Complete.
        $completed = complete_work_order($this->pdo, $technician, $workOrder, 'Replaced the display cable.');
        $this->assertTrue($completed->isSuccessful());
        $this->assertState('completed', $workOrder);
        $this->assertAvailability(Availability::Unavailable, $equipment, 'after completion, awaiting approval');

        $blocked = submit_fault_report($this->pdo, $hp, $equipment, 'Reported while awaiting approval.');
        $this->assertFalse($blocked->isSuccessful(), 'A completed work order awaiting approval is still pending.');

        // Approve (a manager other than the one who assigned).
        $approved = approve_work_order($this->pdo, $approvingManager, $workOrder);
        $this->assertTrue($approved->isSuccessful());
        $this->assertState('completed', $workOrder);
        $this->assertAvailability(Availability::Available, $equipment, 'after approval');

        $firstWorkOrder = $this->data->workOrder($workOrder);
        $this->assertSame($report->faultReportId, $firstWorkOrder['fault_report_id']);
        $this->assertSame($assigningManager, $firstWorkOrder['assigned_by_manager_id']);
        $this->assertSame($technician, $firstWorkOrder['assigned_technician_id']);
        $this->assertSame('Replaced the display cable.', $firstWorkOrder['corrective_actions']);
        $this->assertSame($approvingManager, $firstWorkOrder['approved_by_manager_id']);

        // Timestamps follow the workflow order.
        $this->assertLessThanOrEqual($assigned->recordedAt, $report->submittedAt);
        $this->assertLessThanOrEqual($started->recordedAt, $assigned->recordedAt);
        $this->assertLessThanOrEqual($completed->recordedAt, $started->recordedAt);
        $this->assertLessThanOrEqual($approved->recordedAt, $completed->recordedAt);

        // A new report is accepted and the history is preserved.
        $newReport = submit_fault_report($this->pdo, $hp, $equipment, 'Battery does not charge.');
        $this->assertTrue($newReport->isSuccessful());
        $this->assertAvailability(Availability::Unavailable, $equipment, 'after the new report');

        $this->assertSame(
            [$report->faultReportId, $newReport->faultReportId],
            array_column($this->data->reportsFor($equipment), 'id')
        );
        $workOrders = $this->data->workOrdersFor($equipment);
        $this->assertSame([$workOrder, $newReport->workOrderId], array_column($workOrders, 'id'));
        $this->assertSame($firstWorkOrder, $workOrders[0], 'The approved work order is unchanged.');
        $this->assertSame('open', $workOrders[1]['state']);
    }

    private function assertState(string $expected, int $workOrder): void
    {
        $this->assertSame($expected, $this->data->workOrder($workOrder)['state']);
    }

    private function assertAvailability(Availability $expected, int $equipment, string $moment): void
    {
        $this->assertSame($expected, equipment_availability($this->pdo, $equipment), "Availability {$moment}.");
    }
}
