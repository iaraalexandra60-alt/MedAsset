<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use DateTimeImmutable;
use MedAsset\Availability;
use MedAsset\Tests\Support\TestData;
use MedAsset\WorkOrderError;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\approve_work_order;
use function MedAsset\equipment_availability;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Return-to-service approval: SPEC.md test T05 (sequential cases) and the
 * permission cases of this operation (part of T06).
 *
 * Concurrent cases are in WorkOrderApprovalConcurrencyTest.
 */
final class WorkOrderApprovalTest extends TestCase
{
    private const FUTURE = '2999-01-01 00:00:00+00';

    private PDO $pdo;
    private TestData $data;

    /** @var array<string, int> Users by name. */
    private array $users = [];

    /** @var array<int, int> Equipment id by work order id. */
    private array $equipmentOf = [];

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);

        $this->users = [
            'hp' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
            'other_manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2'),
            'technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician'),
        ];
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    // ---- Valid approval -------------------------------------------------

    public static function approvingManagers(): array
    {
        return [
            'manager who assigned the work order' => ['manager'],
            'a different manager' => ['other_manager'],
        ];
    }

    #[DataProvider('approvingManagers')]
    public function testApprovalRecordsManagerAndTimestampAndMakesEquipmentAvailable(string $manager): void
    {
        $workOrder = $this->createWorkOrder('completed');
        $before = $this->data->workOrder($workOrder);
        $this->assertSame(Availability::Unavailable, $this->availabilityOf($workOrder));

        $result = approve_work_order($this->pdo, $this->users[$manager], $workOrder);

        $this->assertTrue($result->isSuccessful());
        $after = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $after['state'], 'Approval does not change the state.');
        $this->assertSame($this->users[$manager], $after['approved_by_manager_id']);
        $this->assertEquals($result->recordedAt, new DateTimeImmutable($after['approved_at']));
        $this->assertGreaterThanOrEqual(new DateTimeImmutable($after['completed_at']), new DateTimeImmutable($after['approved_at']));
        foreach (array_keys($before) as $column) {
            if (!in_array($column, ['approved_by_manager_id', 'approved_at'], true)) {
                $this->assertSame($before[$column], $after[$column], "Column {$column} must not change.");
            }
        }
        $this->assertSame(Availability::Available, $this->availabilityOf($workOrder));
        $this->assertFalse($this->pdo->inTransaction());
    }

    // ---- Permissions ----------------------------------------------------

    public function testRejectsApprovalByUnknownUser(): void
    {
        $workOrder = $this->createWorkOrder('completed');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => approve_work_order($this->pdo, -1, $workOrder));
    }

    public static function usersWhoAreNotManagers(): array
    {
        return ['healthcare professional' => ['hp'], 'maintenance technician' => ['technician']];
    }

    #[DataProvider('usersWhoAreNotManagers')]
    public function testRejectsApprovalByUserWithoutManagerRole(string $user): void
    {
        $workOrder = $this->createWorkOrder('completed');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => approve_work_order($this->pdo, $this->users[$user], $workOrder));
    }

    // ---- Work order existence and state ---------------------------------

    public function testRejectsApprovalOfMissingWorkOrder(): void
    {
        $result = approve_work_order($this->pdo, $this->users['manager'], -1);

        $this->assertSame(WorkOrderError::WorkOrderNotFound, $result->error);
        $this->assertNull($result->recordedAt);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public static function statesNotYetCompleted(): array
    {
        return ['open' => ['open'], 'assigned' => ['assigned'], 'in progress' => ['in_progress']];
    }

    #[DataProvider('statesNotYetCompleted')]
    public function testRejectsApprovalOfWorkOrderNotCompleted(string $state): void
    {
        $workOrder = $this->createWorkOrder($state);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidState,
            fn () => approve_work_order($this->pdo, $this->users['manager'], $workOrder));
        $this->assertSame(Availability::Unavailable, $this->availabilityOf($workOrder));
    }

    public function testRepeatedApprovalKeepsOriginalManagerAndTimestamp(): void
    {
        $workOrder = $this->createWorkOrder('completed');
        $this->assertTrue(approve_work_order($this->pdo, $this->users['manager'], $workOrder)->isSuccessful());
        $original = $this->data->workOrder($workOrder);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::AlreadyApproved,
            fn () => approve_work_order($this->pdo, $this->users['other_manager'], $workOrder));
        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::AlreadyApproved,
            fn () => approve_work_order($this->pdo, $this->users['manager'], $workOrder));

        $after = $this->data->workOrder($workOrder);
        $this->assertSame($original['approved_by_manager_id'], $after['approved_by_manager_id']);
        $this->assertSame($original['approved_at'], $after['approved_at']);
    }

    public function testRejectsApprovalEarlierThanCompletion(): void
    {
        $workOrder = $this->createWorkOrder('completed', ['completed_at' => self::FUTURE]);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::BeforePreviousStep,
            fn () => approve_work_order($this->pdo, $this->users['manager'], $workOrder));
    }

    // ---- Helpers --------------------------------------------------------

    private function createWorkOrder(string $state, array $overrides = []): int
    {
        $equipment = $this->data->createEquipment('eq' . count($this->equipmentOf));
        $columns = $overrides + TestData::workOrderInState($state, $this->users['technician'], $this->users['manager']);
        $workOrder = $this->data->createReportWithWorkOrder($equipment, $this->users['hp'], $columns)['work_order_id'];
        $this->equipmentOf[$workOrder] = $equipment;

        return $workOrder;
    }

    private function availabilityOf(int $workOrder): ?Availability
    {
        return equipment_availability($this->pdo, $this->equipmentOf[$workOrder]);
    }

    private function assertRejectedWithoutChanges(int $workOrder, WorkOrderError $expected, callable $action): void
    {
        $before = $this->data->workOrder($workOrder);

        $result = $action();

        $this->assertSame($expected, $result->error);
        $this->assertNull($result->recordedAt);
        $this->assertSame($before, $this->data->workOrder($workOrder), 'A rejected request must not change the work order.');
        $this->assertFalse($this->pdo->inTransaction(), 'The transaction must be rolled back.');
    }
}
