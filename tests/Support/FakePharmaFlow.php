<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

/**
 * A SIMULATED PharmaFlow API for the automated tests (D026): a PHP
 * built-in server running tests/Support/fake_pharmaflow.php. Each test
 * chooses the answer (status, content type, body, delay, redirect) and
 * can read the requests it received. Not real PharmaFlow data.
 */
final class FakePharmaFlow
{
    /** Fictional key accepted by the simulated PharmaFlow. */
    public const KEY = 'fictional-pharmaflow-test-key-4c1d8e27b9a05f63';

    /** Base path of the simulated API, like the planned PharmaFlow URL. */
    public const BASE_PATH = '/pharmaflow/public/api/v1';

    private readonly HttpServer $server;
    private readonly string $stateDir;

    public function __construct()
    {
        $this->stateDir = sys_get_temp_dir() . '/medasset-fake-pharmaflow-' . bin2hex(random_bytes(6));
        mkdir($this->stateDir, 0700);
        // Paths relative to the project root (the server's working folder):
        // on Windows, PHP 8.3 does not pass non-ASCII absolute paths (such
        // as "Área de Trabalho") correctly to the server process.
        $this->server = new HttpServer(
            'test',
            'tests/Support',
            ['FAKE_PHARMAFLOW_STATE_DIR' => $this->stateDir, 'FAKE_PHARMAFLOW_KEY' => self::KEY],
            'tests/Support/fake_pharmaflow.php'
        );
    }

    public function baseUrl(): string
    {
        return $this->server->baseUrl . self::BASE_PATH;
    }

    /** Sets the next answers (until changed) and clears the request record. */
    public function respond(int $status, string $body, ?string $contentType = 'application/json; charset=utf-8', float $delaySeconds = 0, ?string $location = null): void
    {
        file_put_contents($this->stateDir . '/scenario.json', json_encode([
            'status' => $status,
            'content_type' => $contentType,
            'body' => $body,
            'delay_seconds' => $delaySeconds,
            'location' => $location,
        ]));
        $this->clearRequests();
    }

    /**
     * Answers 200 with a valid body for these orders by department code:
     * an integer (open orders, none urgent) or [open, urgent].
     *
     * @param array<string, int|array{0: int, 1: int}> $orders
     */
    public function respondWithDemand(array $orders, string $type = 'infusion_pump'): void
    {
        $this->respond(200, self::demandBody($orders, $type));
    }

    /**
     * Body in the agreed format (API.md section 5), with the fields that
     * MedAsset does not use too ("name", "medications", ...). The values
     * are not checked, so tests can also build invalid bodies.
     * "total_open_orders" is the sum of the integer open_orders values.
     *
     * @param array<string, mixed> $orders
     */
    public static function demandBody(array $orders, string $type = 'infusion_pump'): string
    {
        $departments = [];
        $total = 0;
        foreach ($orders as $code => $count) {
            [$open, $urgent] = is_array($count) ? $count : [$count, 0];
            $total += is_int($open) ? $open : 0;
            $departments[] = [
                'code' => $code,
                'name' => "Fictional {$code}",
                'open_orders' => $open,
                'urgent_orders' => $urgent,
                'medications' => [['name' => 'Fictional medication', 'quantity_pending' => 1]],
            ];
        }

        return json_encode([
            'type' => $type,
            'counted_statuses' => ['submitted', 'in_preparation', 'partially_sent'],
            'departments' => $departments,
            'total_open_orders' => $total,
            'generated_at' => '2026-12-17T10:00:00+00:00',
        ], JSON_THROW_ON_ERROR);
    }

    /** @return list<array{method: string, path: string, query: array<string, mixed>, key_present: bool, key_valid: bool}> */
    public function requests(): array
    {
        $file = $this->stateDir . '/requests.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($file)));

        return array_values(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    }

    public function clearRequests(): void
    {
        @unlink($this->stateDir . '/requests.jsonl');
    }

    public function log(): string
    {
        return $this->server->log();
    }

    public function stop(): void
    {
        $this->server->stop();
        foreach (glob($this->stateDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->stateDir);
    }
}
