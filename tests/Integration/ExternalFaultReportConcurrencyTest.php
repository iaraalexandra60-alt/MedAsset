<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\ConcurrentWorkers;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\Data\IDEMPOTENCY_LOCK_SQL;

/**
 * Simultaneous external fault reports (D028), each in its own process
 * with its own database connection (tests/Support/concurrent_worker.php).
 *
 * A "gate" connection holds the lock the requests need (the advisory
 * lock of the idempotency key, or the equipment row), the test waits
 * until PostgreSQL reports both workers waiting on it, then releases it.
 */
final class ExternalFaultReportConcurrencyTest extends TestCase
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
        $this->pdo->exec("DELETE FROM users WHERE username = 'external.tests'");
    }

    private function code(int $equipmentId): string
    {
        return (string) $this->pdo->query("SELECT code FROM equipment WHERE id = {$equipmentId}")->fetchColumn();
    }

    private function holdKeyLock(string $key): void
    {
        $this->gate->beginTransaction();
        $this->gate->prepare(IDEMPOTENCY_LOCK_SQL)->execute(['client' => 'tests', 'idempotency_key' => $key]);
    }

    private function reportsWithKey(string $key): int
    {
        $statement = $this->pdo->prepare("SELECT count(*) FROM external_fault_reports WHERE client = 'tests' AND idempotency_key = :key");
        $statement->execute(['key' => $key]);

        return (int) $statement->fetchColumn();
    }

    public function testSameKeyForDifferentEquipmentCreatesOneReportAndOneConflict(): void
    {
        $a = $this->data->createEquipment('conc-a', 'ICU');
        $b = $this->data->createEquipment('conc-b', 'ICU');
        $key = 'conc-key-' . bin2hex(random_bytes(6));
        $this->holdKeyLock($key);

        $this->workers->start('submit_external_fault_report', 'tests', $key, $this->code($a), 'ICU');
        $this->workers->start('submit_external_fault_report', 'tests', $key, $this->code($b), 'ICU');
        $this->workers->waitUntilAllWaitingOnLock();
        $this->gate->rollBack();
        $results = $this->workers->collectResults();

        $created = array_values(array_filter($results, fn (array $r) => $r['successful'] && !$r['replayed']));
        $conflicts = array_values(array_filter($results, fn (array $r) => $r['error'] === 'idempotency_key_reused'));
        $this->assertCount(1, $created, json_encode($results));
        $this->assertCount(1, $conflicts, json_encode($results));
        $this->assertSame(1, $this->reportsWithKey($key));
        $this->assertSame(1, count($this->data->reportsFor($a)) + count($this->data->reportsFor($b)), 'One fault report in total.');
    }

    public function testSameKeyAndSameRequestCreatesOnceAndReplaysTheSameResult(): void
    {
        $equipment = $this->data->createEquipment('conc-pump', 'ICU');
        $key = 'conc-key-' . bin2hex(random_bytes(6));
        $this->holdKeyLock($key);

        $this->workers->start('submit_external_fault_report', 'tests', $key, $this->code($equipment), 'ICU');
        $this->workers->start('submit_external_fault_report', 'tests', $key, $this->code($equipment), 'ICU');
        $this->workers->waitUntilAllWaitingOnLock();
        $this->gate->rollBack();
        $results = $this->workers->collectResults();

        $this->assertSame([true, true], array_column($results, 'successful'), json_encode($results));
        $this->assertEqualsCanonicalizing([false, true], array_column($results, 'replayed'), 'One created, one replayed.');
        $this->assertSame($results[0]['fault_report_id'], $results[1]['fault_report_id']);
        $this->assertSame($results[0]['work_order_id'], $results[1]['work_order_id']);
        $this->assertCount(1, $this->data->reportsFor($equipment));
    }

    public function testDifferentKeysForTheSameEquipmentCreateOneReport(): void
    {
        $equipment = $this->data->createEquipment('conc-pump', 'ICU');
        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM equipment WHERE id = :id FOR UPDATE')->execute(['id' => $equipment]);

        $this->workers->start('submit_external_fault_report', 'tests', 'conc-key-' . bin2hex(random_bytes(6)), $this->code($equipment), 'ICU');
        $this->workers->start('submit_external_fault_report', 'tests', 'conc-key-' . bin2hex(random_bytes(6)), $this->code($equipment), 'ICU');
        $this->workers->waitUntilAllWaitingOnLock();
        $this->gate->rollBack();
        $results = $this->workers->collectResults();

        $this->assertCount(1, array_filter($results, fn (array $r) => $r['successful']), json_encode($results));
        $this->assertSame(['equipment_unavailable'], array_values(array_filter(array_column($results, 'error'))));
        $this->assertCount(1, $this->data->reportsFor($equipment));
        $this->assertCount(1, $this->data->workOrdersFor($equipment));
    }
}
