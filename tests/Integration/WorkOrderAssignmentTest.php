<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use DateTimeImmutable;
use MedAsset\Tests\Support\TestData;
use MedAsset\WorkOrderError;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\assign_work_order;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Work order assignment: SPEC.md test T03 (sequential cases), and the
 * permission cases of this operation (part of T06).
 *
 * The concurrent case is in WorkOrderAssignmentConcurrencyTest.
 */
final class WorkOrderAssignmentTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;

    /** @var array<string, int> Users by name. */
    private array $users = [];
    private int $equipment;
    private int $workOrder;
    private int $faultReport;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);

        $this->users = [
            'hp' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
            'other_manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2'),
            'technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician'),
            'other_technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician2'),
        ];
        $this->equipment = $this->data->createEquipment();

        $created = $this->data->createReportWithWorkOrder($this->equipment, $this->users['hp'], ['state' => 'open']);
        $this->workOrder = $created['work_order_id'];
        $this->faultReport = $created['fault_report_id'];
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    // ---- Valid assignment ----------------------------------------------

    public function testValidAssignmentRecordsTechnicianManagerTimestampAndState(): void
    {
        $before = $this->data->workOrder($this->workOrder);

        $result = assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, $this->users['technician']);

        $this->assertTrue($result->isSuccessful());
        $this->assertNull($result->error);

        $after = $this->data->workOrder($this->workOrder);
        $this->assertSame('assigned', $after['state']);
        $this->assertSame($this->users['technician'], $after['assigned_technician_id']);
        $this->assertSame($this->users['manager'], $after['assigned_by_manager_id']);
        $this->assertEquals($result->recordedAt, new DateTimeImmutable($after['assigned_at']));
        $this->assertGreaterThanOrEqual(
            new DateTimeImmutable($this->data->reportSubmittedAt($this->faultReport)),
            new DateTimeImmutable($after['assigned_at'])
        );

        // Nothing else changed.
        foreach (['id', 'fault_report_id', 'started_at', 'corrective_actions', 'completed_at',
                  'approved_by_manager_id', 'approved_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
    }

    public function testAssignedWorkOrderAppearsInTechnicianTaskListData(): void
    {
        assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, $this->users['technician']);

        $statement = $this->pdo->prepare('SELECT id FROM work_orders WHERE assigned_technician_id = :id');
        $statement->execute(['id' => $this->users['technician']]);

        $this->assertSame([$this->workOrder], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    // ---- Permissions: the assigning user --------------------------------

    public function testRejectsUnknownAssigningUser(): void
    {
        $this->assertRejectedWithoutChanges(
            fn () => assign_work_order($this->pdo, -1, $this->workOrder, $this->users['technician']),
            WorkOrderError::NotAuthorized
        );
    }

    public static function usersWhoAreNotManagers(): array
    {
        return [
            'healthcare professional' => ['hp'],
            'maintenance technician' => ['technician'],
        ];
    }

    #[DataProvider('usersWhoAreNotManagers')]
    public function testRejectsAssigningUserWithoutManagerRole(string $user): void
    {
        $this->assertRejectedWithoutChanges(
            fn () => assign_work_order($this->pdo, $this->users[$user], $this->workOrder, $this->users['technician']),
            WorkOrderError::NotAuthorized
        );
    }

    // ---- The assigned technician ----------------------------------------

    public function testRejectsUnknownTechnician(): void
    {
        $this->assertRejectedWithoutChanges(
            fn () => assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, -1),
            WorkOrderError::InvalidTechnician
        );
    }

    public static function usersWhoAreNotTechnicians(): array
    {
        return [
            'healthcare professional' => ['hp'],
            'clinical engineering manager' => ['other_manager'],
        ];
    }

    #[DataProvider('usersWhoAreNotTechnicians')]
    public function testRejectsAssigneeWithoutTechnicianRole(string $user): void
    {
        $this->assertRejectedWithoutChanges(
            fn () => assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, $this->users[$user]),
            WorkOrderError::InvalidTechnician
        );
    }

    // ---- Work order existence and state ---------------------------------

    public function testRejectsMissingWorkOrder(): void
    {
        $result = assign_work_order($this->pdo, $this->users['manager'], -1, $this->users['technician']);

        $this->assertSame(WorkOrderError::WorkOrderNotFound, $result->error);
        $this->assertNull($result->recordedAt);
    }

    public static function statesThatCannotBeAssigned(): array
    {
        return [
            'assigned' => ['assigned'],
            'in progress' => ['in_progress'],
            'completed awaiting approval' => ['completed'],
            'completed and approved' => ['approved'],
        ];
    }

    #[DataProvider('statesThatCannotBeAssigned')]
    public function testRejectsWorkOrderThatIsNotOpen(string $state): void
    {
        // A separate equipment item: its earlier work order is in $state.
        $equipment = $this->data->createEquipment('other');
        $created = $this->data->createReportWithWorkOrder(
            $equipment,
            $this->users['hp'],
            TestData::workOrderInState($state, $this->users['technician'], $this->users['manager'])
        );
        $before = $this->data->workOrder($created['work_order_id']);

        $result = assign_work_order(
            $this->pdo,
            $this->users['other_manager'],
            $created['work_order_id'],
            $this->users['other_technician']
        );

        $this->assertSame(WorkOrderError::InvalidState, $result->error);
        $this->assertSame($before, $this->data->workOrder($created['work_order_id']));
    }

    public function testRepeatedOrDifferentRequestKeepsOriginalAssignment(): void
    {
        $first = assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, $this->users['technician']);
        $this->assertTrue($first->isSuccessful());
        $original = $this->data->workOrder($this->workOrder);

        $repeated = assign_work_order($this->pdo, $this->users['manager'], $this->workOrder, $this->users['technician']);
        $reassignment = assign_work_order(
            $this->pdo,
            $this->users['other_manager'],
            $this->workOrder,
            $this->users['other_technician']
        );

        $this->assertSame(WorkOrderError::InvalidState, $repeated->error);
        $this->assertSame(WorkOrderError::InvalidState, $reassignment->error);
        $this->assertSame($original, $this->data->workOrder($this->workOrder));
    }

    public function testRejectsAssignmentEarlierThanFaultReport(): void
    {
        // A report timestamp in the future makes now() earlier than the report.
        $equipment = $this->data->createEquipment('future');
        $created = $this->data->createReportWithWorkOrder(
            $equipment,
            $this->users['hp'],
            ['state' => 'open'],
            '2999-01-01 00:00:00+00'
        );
        $before = $this->data->workOrder($created['work_order_id']);

        $result = assign_work_order($this->pdo, $this->users['manager'], $created['work_order_id'], $this->users['technician']);

        $this->assertSame(WorkOrderError::BeforeFaultReport, $result->error);
        $this->assertSame($before, $this->data->workOrder($created['work_order_id']));
    }

    private function assertRejectedWithoutChanges(callable $assign, WorkOrderError $expected): void
    {
        $before = $this->data->workOrder($this->workOrder);

        $result = $assign();

        $this->assertSame($expected, $result->error);
        $this->assertNull($result->recordedAt);
        $this->assertSame($before, $this->data->workOrder($this->workOrder));
        $this->assertSame('open', $before['state']);
    }
}
