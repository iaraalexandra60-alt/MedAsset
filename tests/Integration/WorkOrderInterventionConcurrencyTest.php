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
 * SPEC.md test T04, concurrent cases (section 9.2): the same transition
 * requested twice at the same time, from independent processes and
 * connections (for example, a double submission). Only one may succeed,
 * and the stored result must belong to the winning request.
 *
 * A "gate" connection locks the work order row until PostgreSQL reports
 * both requests waiting on it; then it releases the lock.
 */
final class WorkOrderInterventionConcurrencyTest extends TestCase
{
    private PDO $pdo;
    private PDO $gate;
    private TestData $data;
    private ConcurrentWorkers $workers;
    private int $technician;
    private int $manager;
    private int $hp;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->gate = open_test_database();
        $this->data = new TestData($this->pdo);
        $this->workers = new ConcurrentWorkers($this->pdo);

        $this->hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
    }

    protected function tearDown(): void
    {
        $this->workers->terminateAll();
        if ($this->gate->inTransaction()) {
            $this->gate->rollBack();
        }
        $this->data->cleanup();
    }

    public function testOnlyOneOfTwoSimultaneousStartsSucceeds(): void
    {
        $workOrder = $this->createWorkOrder('assigned');

        $results = $this->runTwiceConcurrently(
            $workOrder,
            ['start_intervention', $this->technician, $workOrder],
            ['start_intervention', $this->technician, $workOrder]
        );

        [$winner, $loser] = $this->splitWinnerAndLoser($results);
        $this->assertSame('invalid_state', $loser['error']);

        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('in_progress', $stored['state']);
        $this->assertEquals(new DateTimeImmutable($winner['started_at']), new DateTimeImmutable($stored['started_at']));
    }

    public function testOnlyOneOfTwoSimultaneousCompletionsSucceeds(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');

        $results = $this->runTwiceConcurrently(
            $workOrder,
            ['complete_work_order', $this->technician, $workOrder, 'Fictional corrective actions A.'],
            ['complete_work_order', $this->technician, $workOrder, 'Fictional corrective actions B.']
        );

        [$winner, $loser] = $this->splitWinnerAndLoser($results);
        $this->assertSame('invalid_state', $loser['error']);

        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $stored['state']);
        $this->assertSame($winner['corrective_actions'], $stored['corrective_actions']);
        $this->assertEquals(new DateTimeImmutable($winner['completed_at']), new DateTimeImmutable($stored['completed_at']));
        $this->assertNull($stored['approved_at']);
    }

    private function createWorkOrder(string $state): int
    {
        $equipment = $this->data->createEquipment();

        return $this->data->createReportWithWorkOrder(
            $equipment,
            $this->hp,
            TestData::workOrderInState($state, $this->technician, $this->manager)
        )['work_order_id'];
    }

    private function runTwiceConcurrently(int $workOrder, array $first, array $second): array
    {
        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute(['id' => $workOrder]);

        $this->workers->start(...$first);
        $this->workers->start(...$second);
        $this->workers->waitUntilAllWaitingOnLock();

        $this->gate->rollBack();

        return $this->workers->collectResults();
    }

    private function splitWinnerAndLoser(array $results): array
    {
        $successful = array_values(array_filter($results, fn (array $r) => $r['successful']));
        $rejected = array_values(array_filter($results, fn (array $r) => !$r['successful']));
        $this->assertCount(1, $successful, 'Exactly one request must succeed: ' . json_encode($results));
        $this->assertCount(1, $rejected);

        return [$successful[0], $rejected[0]];
    }
}
