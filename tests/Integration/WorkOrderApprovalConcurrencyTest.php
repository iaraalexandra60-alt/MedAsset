<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use DateTimeImmutable;
use MedAsset\Tests\Support\ConcurrentWorkers;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * SPEC.md test T05, concurrent cases (section 9.2, decision D009).
 *
 * Approval and fault report submission both lock the equipment row first.
 * A "gate" connection holds that lock while workers queue on it.
 *
 * For approval versus a new report, the execution order is controlled
 * explicitly: the first worker is started and observed waiting on the lock
 * before the second one starts. PostgreSQL grants waiting row-lock
 * requests in arrival order, so the first worker runs first when the gate
 * releases the lock.
 */
final class WorkOrderApprovalConcurrencyTest extends TestCase
{
    private PDO $pdo;
    private PDO $gate;
    private TestData $data;
    private ConcurrentWorkers $workers;
    private int $hp;
    private int $managerA;
    private int $managerB;
    private int $technician;
    private int $equipment;
    private int $workOrder;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->gate = open_test_database();
        $this->data = new TestData($this->pdo);
        $this->workers = new ConcurrentWorkers($this->pdo);

        $this->hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $this->managerA = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager_a');
        $this->managerB = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager_b');
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $this->equipment = $this->data->createEquipment();
        $this->workOrder = $this->data->createReportWithWorkOrder(
            $this->equipment,
            $this->hp,
            TestData::workOrderInState('completed', $this->technician, $this->managerA)
        )['work_order_id'];
    }

    protected function tearDown(): void
    {
        $this->workers->terminateAll();
        if ($this->gate->inTransaction()) {
            $this->gate->rollBack();
        }
        $this->data->cleanup();
    }

    public function testOnlyOneOfTwoSimultaneousApprovalsSucceeds(): void
    {
        $this->lockEquipmentWithGate();
        $this->workers->start('approve_work_order', $this->managerA, $this->workOrder);
        $this->workers->start('approve_work_order', $this->managerB, $this->workOrder);
        $this->workers->waitUntilAllWaitingOnLock();
        $this->gate->rollBack();

        $results = $this->workers->collectResults();
        $successful = array_values(array_filter($results, fn (array $r) => $r['successful']));
        $rejected = array_values(array_filter($results, fn (array $r) => !$r['successful']));

        $this->assertCount(1, $successful, 'Exactly one approval must succeed: ' . json_encode($results));
        $this->assertSame('already_approved', $rejected[0]['error']);

        $stored = $this->data->workOrder($this->workOrder);
        $this->assertSame($successful[0]['manager_id'], $stored['approved_by_manager_id']);
        $this->assertEquals(new DateTimeImmutable($successful[0]['approved_at']), new DateTimeImmutable($stored['approved_at']));
        $this->assertSame('completed', $stored['state']);
    }

    public function testReportThatGetsTheLockFirstIsRejectedAndApprovalThenSucceeds(): void
    {
        [$report, $approval] = $this->runInOrder(
            ['submit_fault_report', $this->hp, $this->equipment],
            ['approve_work_order', $this->managerA, $this->workOrder]
        );

        $this->assertFalse($report['successful']);
        $this->assertSame('equipment_unavailable', $report['error'], 'The earlier work order was still pending.');
        $this->assertTrue($approval['successful'], json_encode($approval));

        $this->assertCount(1, $this->data->reportsFor($this->equipment));
        $this->assertSame(0, $this->countPendingWorkOrders());
    }

    public function testApprovalThatCommitsFirstAllowsTheFollowingReport(): void
    {
        [$approval, $report] = $this->runInOrder(
            ['approve_work_order', $this->managerA, $this->workOrder],
            ['submit_fault_report', $this->hp, $this->equipment]
        );

        $this->assertTrue($approval['successful'], json_encode($approval));
        $this->assertTrue($report['successful'], json_encode($report));

        $workOrders = $this->data->workOrdersFor($this->equipment);
        $this->assertSame([$this->workOrder, $report['work_order_id']], array_column($workOrders, 'id'));
        $this->assertNotNull($workOrders[0]['approved_at'], 'The earlier work order stays approved in the history.');
        $this->assertSame('open', $workOrders[1]['state']);
        $this->assertSame(1, $this->countPendingWorkOrders());
    }

    private function lockEquipmentWithGate(): void
    {
        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM equipment WHERE id = :id FOR UPDATE')->execute(['id' => $this->equipment]);
    }

    /**
     * Queues the first operation on the equipment lock, then the second,
     * and releases the gate. Returns the results in start order.
     */
    private function runInOrder(array $first, array $second): array
    {
        $this->lockEquipmentWithGate();

        $this->workers->start(...$first);
        $this->workers->waitUntilAllWaitingOnLock();
        $this->workers->start(...$second);
        $this->workers->waitUntilAllWaitingOnLock();

        $this->gate->rollBack();

        $results = $this->workers->collectResults();
        $this->assertLessThanOrEqual(1, $this->countPendingWorkOrders(), 'Never two pending work orders.');

        return $results;
    }

    private function countPendingWorkOrders(): int
    {
        return count(array_filter(
            $this->data->workOrdersFor($this->equipment),
            fn (array $workOrder) => $workOrder['approved_at'] === null
        ));
    }
}
