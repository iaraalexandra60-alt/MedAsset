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
     * Answers 200 with a valid body for these open orders by department.
     *
     * @param array<string, int> $openOrders
     */
    public function respondWithDemand(array $openOrders, string $type = 'infusion_pump'): void
    {
        $this->respond(200, self::demandBody($openOrders, $type));
    }

    /** @param array<string, mixed> $openOrders */
    public static function demandBody(array $openOrders, string $type = 'infusion_pump'): string
    {
        $departments = [];
        foreach ($openOrders as $code => $count) {
            $departments[] = ['department' => $code, 'open_orders' => $count];
        }

        return json_encode(['type' => $type, 'departments' => $departments], JSON_THROW_ON_ERROR);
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
