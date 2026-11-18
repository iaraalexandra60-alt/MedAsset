<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\ConcurrentWorkers;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;

/**
 * SPEC.md test T02, concurrent case (section 9.2, decision D009):
 * two submissions for the same equipment, in independent processes and
 * connections with overlapping transactions. Only one may create the
 * fault report and work order.
 *
 * 1. A "gate" connection locks the equipment row.
 * 2. Two worker processes start their submissions; both block on the lock
 *    inside their own transactions.
 * 3. The test waits (bounded) until PostgreSQL reports both waiting.
 * 4. The gate releases the lock and both submissions continue.
 */
final class FaultReportConcurrencyTest extends TestCase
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

    public function testOnlyOneOfTwoSimultaneousSubmissionsCreatesReportAndWorkOrder(): void
    {
        $user = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $equipment = $this->data->createEquipment();

        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM equipment WHERE id = :id FOR UPDATE')->execute(['id' => $equipment]);

        $this->workers->start('submit_fault_report', $user, $equipment);
        $this->workers->start('submit_fault_report', $user, $equipment);
        $this->workers->waitUntilAllWaitingOnLock();

        $this->gate->rollBack();
        $results = $this->workers->collectResults();

        $successful = array_values(array_filter($results, fn (array $r) => $r['successful']));
        $rejected = array_values(array_filter($results, fn (array $r) => !$r['successful']));

        $this->assertCount(1, $successful, 'Exactly one submission must succeed: ' . json_encode($results));
        $this->assertCount(1, $rejected);
        $this->assertSame('equipment_unavailable', $rejected[0]['error']);

        $reports = $this->data->reportsFor($equipment);
        $workOrders = $this->data->workOrdersFor($equipment);
        $this->assertSame([$successful[0]['fault_report_id']], array_column($reports, 'id'));
        $this->assertSame([$successful[0]['work_order_id']], array_column($workOrders, 'id'));
        $this->assertSame($reports[0]['id'], $workOrders[0]['fault_report_id']);
    }
}
