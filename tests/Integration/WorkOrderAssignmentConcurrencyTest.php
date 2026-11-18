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
 * SPEC.md test T03, concurrent case (section 9.2, decision D006):
 * two managers assign the same open work order to different technicians
 * at the same time, from independent processes and connections.
 * Only one may succeed, and the stored assignment must belong entirely
 * to the winning attempt.
 *
 * 1. A "gate" connection locks the work order row.
 * 2. Two worker processes start their assignments; both block on the row.
 * 3. The test waits (bounded) until PostgreSQL reports both waiting.
 * 4. The gate releases the lock and both assignments continue.
 */
final class WorkOrderAssignmentConcurrencyTest extends TestCase
{
    private PDO $pdo;
    private PDO $gate;
    private TestData $data;
    private ConcurrentWorkers $workers;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->gate = open_test_database();
        $this->data = new TestData($this->pdo);
        $this->workers = new ConcurrentWorkers($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->workers->terminateAll();
        if ($this->gate->inTransaction()) {
            $this->gate->rollBack();
        }
        $this->data->cleanup();
    }

    public function testOnlyOneOfTwoSimultaneousAssignmentsSucceeds(): void
    {
        $hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $managerA = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager_a');
        $managerB = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager_b');
        $technicianA = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician_a');
        $technicianB = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician_b');
        $equipment = $this->data->createEquipment();
        $workOrder = $this->data->createReportWithWorkOrder($equipment, $hp, ['state' => 'open'])['work_order_id'];

        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute(['id' => $workOrder]);

        $this->workers->start('assign_work_order', $managerA, $workOrder, $technicianA);
        $this->workers->start('assign_work_order', $managerB, $workOrder, $technicianB);
        $this->workers->waitUntilAllWaitingOnLock();

        $this->gate->rollBack();
        $results = $this->workers->collectResults();

        $successful = array_values(array_filter($results, fn (array $r) => $r['successful']));
        $rejected = array_values(array_filter($results, fn (array $r) => !$r['successful']));

        $this->assertCount(1, $successful, 'Exactly one assignment must succeed: ' . json_encode($results));
        $this->assertCount(1, $rejected);
        $this->assertSame('invalid_state', $rejected[0]['error']);

        // The stored assignment belongs entirely to the winner.
        $winner = $successful[0];
        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('assigned', $stored['state']);
        $this->assertSame($winner['technician_id'], $stored['assigned_technician_id']);
        $this->assertSame($winner['manager_id'], $stored['assigned_by_manager_id']);
        $this->assertEquals(new DateTimeImmutable($winner['assigned_at']), new DateTimeImmutable($stored['assigned_at']));
        $this->assertContains(
            [$stored['assigned_by_manager_id'], $stored['assigned_technician_id']],
            [[$managerA, $technicianA], [$managerB, $technicianB]],
            'Manager and technician must come from the same attempt.'
        );
    }
}
