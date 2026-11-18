<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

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
 * Synchronization is explicit and bounded:
 * 1. A "gate" connection locks the equipment row.
 * 2. Two worker processes start their submissions; both block on the lock
 *    inside their own transactions.
 * 3. The test waits until PostgreSQL reports both workers waiting on a
 *    lock (pg_stat_activity), with a time limit.
 * 4. The gate releases the lock and both submissions continue.
 */
final class FaultReportConcurrencyTest extends TestCase
{
    private const WAIT_LIMIT_SECONDS = 15.0;
    private const POLL_INTERVAL_MICROSECONDS = 50_000;

    private PDO $pdo;
    private PDO $gate;
    private TestData $data;

    /** @var list<array{process: resource, pipes: array<int, resource>, name: string}> */
    private array $workers = [];

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->gate = open_test_database();
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if (proc_get_status($worker['process'])['running']) {
                proc_terminate($worker['process']);
            }
            foreach ($worker['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($worker['process']);
        }
        $this->workers = [];

        if ($this->gate->inTransaction()) {
            $this->gate->rollBack();
        }

        $this->data->cleanup();
    }

    public function testOnlyOneOfTwoSimultaneousSubmissionsCreatesReportAndWorkOrder(): void
    {
        $user = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $equipment = $this->data->createEquipment();
        $token = 'medasset_concurrency_' . bin2hex(random_bytes(4));

        // 1. Gate: hold the equipment lock.
        $this->gate->beginTransaction();
        $this->gate->prepare('SELECT id FROM equipment WHERE id = :id FOR UPDATE')->execute(['id' => $equipment]);

        // 2. Two independent submissions.
        $this->startWorker($user, $equipment, "{$token}_a");
        $this->startWorker($user, $equipment, "{$token}_b");

        // 3. Both transactions are open and waiting on the same lock.
        $this->waitUntil(
            fn () => $this->countWorkersWaitingOnLock($token) === 2,
            'both submissions waiting on the equipment lock',
            failIfWorkerExits: true
        );

        // 4. Release the gate; the submissions run one after the other.
        $this->gate->rollBack();

        $results = array_map(fn (array $worker) => $this->collectResult($worker), $this->workers);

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

    private function startWorker(int $user, int $equipment, string $name): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Support/concurrent_submission_worker.php', (string) $user, (string) $equipment, $name],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        $this->assertIsResource($process, "Could not start worker {$name}.");
        fclose($pipes[0]);
        unset($pipes[0]);

        $this->workers[] = ['process' => $process, 'pipes' => $pipes, 'name' => $name];
    }

    private function countWorkersWaitingOnLock(string $token): int
    {
        $statement = $this->pdo->prepare(
            "SELECT count(*) FROM pg_stat_activity
             WHERE application_name LIKE :prefix
               AND state = 'active'
               AND wait_event_type = 'Lock'"
        );
        $statement->execute(['prefix' => $token . '\_%']);

        return (int) $statement->fetchColumn();
    }

    /**
     * Polls a condition until it holds, failing after the time limit.
     * With $failIfWorkerExits, it also fails as soon as a worker exits,
     * which means it did not block where expected.
     */
    private function waitUntil(callable $condition, string $description, bool $failIfWorkerExits = false): void
    {
        $deadline = microtime(true) + self::WAIT_LIMIT_SECONDS;
        while (!$condition()) {
            foreach ($failIfWorkerExits ? $this->workers : [] as $worker) {
                if (!proc_get_status($worker['process'])['running']) {
                    $this->fail("Worker {$worker['name']} exited before {$description}: "
                        . stream_get_contents($worker['pipes'][1]) . stream_get_contents($worker['pipes'][2]));
                }
            }
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$description}.");
            }
            usleep(self::POLL_INTERVAL_MICROSECONDS);
        }
    }

    private function collectResult(array $worker): array
    {
        $this->waitUntil(
            fn () => !proc_get_status($worker['process'])['running'],
            "worker {$worker['name']} to finish"
        );

        $output = stream_get_contents($worker['pipes'][1]);
        $errors = stream_get_contents($worker['pipes'][2]);
        $result = json_decode((string) $output, true);
        $this->assertIsArray($result, "Worker {$worker['name']} returned no result. Output: {$output} {$errors}");

        return $result;
    }
}
