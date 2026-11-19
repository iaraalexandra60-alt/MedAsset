<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use PDO;
use RuntimeException;

/**
 * Runs operations in separate PHP processes, each with its own database
 * connection, so their transactions really overlap.
 *
 * Synchronization is explicit and bounded: the test holds a lock from a
 * separate "gate" connection, starts the workers, and calls
 * waitUntilAllWaitingOnLock(), which polls pg_stat_activity until
 * PostgreSQL reports every worker waiting on a lock. All waits have a
 * time limit, and terminateAll() stops any remaining process.
 */
final class ConcurrentWorkers
{
    // Relative to the project root, which is the workers' working directory.
    // A relative path avoids passing non-ASCII characters of the absolute
    // project path on the command line (PHP 8.3 on Windows cannot).
    private const WORKER_SCRIPT = 'tests/Support/concurrent_worker.php';
    private const PROJECT_ROOT = __DIR__ . '/../..';
    private const POLL_INTERVAL_MICROSECONDS = 50_000;

    private readonly string $token;

    /** @var list<array{process: resource, pipes: array<int, resource>, name: string}> */
    private array $workers = [];

    /**
     * @param PDO $observer A connection outside any transaction, used to read
     *                      pg_stat_activity (its data is fixed per transaction).
     */
    public function __construct(
        private readonly PDO $observer,
        private readonly float $waitLimitSeconds = 15.0
    ) {
        $this->token = 'medasset_concurrency_' . bin2hex(random_bytes(4));
    }

    public function start(string $operation, int|string ...$arguments): void
    {
        $name = $this->token . '_' . count($this->workers);
        $command = array_merge(
            [PHP_BINARY, self::WORKER_SCRIPT, $operation, $name],
            array_map('strval', $arguments)
        );

        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::PROJECT_ROOT,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start worker {$name}.");
        }
        fclose($pipes[0]);
        unset($pipes[0]);

        $this->workers[] = ['process' => $process, 'pipes' => $pipes, 'name' => $name];
    }

    /**
     * Waits until every started worker is waiting on a database lock.
     * Fails as soon as a worker exits, because it did not block as expected.
     */
    public function waitUntilAllWaitingOnLock(): void
    {
        $statement = $this->observer->prepare(
            "SELECT count(*) FROM pg_stat_activity
             WHERE application_name LIKE :prefix
               AND state = 'active'
               AND wait_event_type = 'Lock'"
        );

        $this->waitUntil(function () use ($statement): bool {
            foreach ($this->workers as $worker) {
                if (!$this->isRunning($worker)) {
                    throw new RuntimeException("Worker {$worker['name']} exited before waiting on the lock: "
                        . stream_get_contents($worker['pipes'][1]) . stream_get_contents($worker['pipes'][2]));
                }
            }
            $statement->execute(['prefix' => $this->token . '\_%']);

            return (int) $statement->fetchColumn() === count($this->workers);
        }, 'all workers waiting on the lock');
    }

    /**
     * Waits for every worker to finish and returns their decoded results.
     *
     * @return list<array<string, mixed>>
     */
    public function collectResults(): array
    {
        $results = [];
        foreach ($this->workers as $worker) {
            $this->waitUntil(fn (): bool => !$this->isRunning($worker), "worker {$worker['name']} to finish");

            $output = (string) stream_get_contents($worker['pipes'][1]);
            $errors = (string) stream_get_contents($worker['pipes'][2]);
            $result = json_decode($output, true);
            if (!is_array($result)) {
                throw new RuntimeException("Worker {$worker['name']} returned no result: {$output} {$errors}");
            }
            $results[] = $result;
        }

        return $results;
    }

    /** Stops any running worker and releases its resources. Safe to call twice. */
    public function terminateAll(): void
    {
        foreach ($this->workers as $worker) {
            if ($this->isRunning($worker)) {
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
    }

    private function isRunning(array $worker): bool
    {
        return proc_get_status($worker['process'])['running'];
    }

    private function waitUntil(callable $condition, string $description): void
    {
        $deadline = microtime(true) + $this->waitLimitSeconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Timed out waiting for {$description}.");
            }
            usleep(self::POLL_INTERVAL_MICROSECONDS);
        }
    }
}
