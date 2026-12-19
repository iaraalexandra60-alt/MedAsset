<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpResponse;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\HttpTestCase;

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\start_intervention;

use const MedAsset\Api\TEST_API_KEY_VARIABLE;
use const MedAsset\Api\TEST_LIMITED_API_KEY_VARIABLE;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * POST /api/v1/fault-reports over HTTP (D028, CANDIDATE contract, API.md
 * section 7), with the test database and fictional data: the whole flow
 * from the external report to the return to service, idempotency,
 * simultaneous requests, keys and clients, invalid input.
 */
final class ExternalFaultReportHttpTest extends HttpTestCase
{
    private const KEY = 'fictional-api-test-key-reports-1a2b3c4d5e6f70';
    private const LIMITED_KEY = 'fictional-api-test-key-limited-9e8d7c6b5a40';
    private const PATH = 'api.php/v1/fault-reports';

    public static function setUpBeforeClass(): void
    {
        static::$server = new HttpServer('test', 'public', [
            TEST_API_KEY_VARIABLE => self::KEY,
            TEST_LIMITED_API_KEY_VARIABLE => self::LIMITED_KEY,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->pdo->exec("DELETE FROM users WHERE username = 'external.tests'");
    }

    private function code(int $equipmentId): string
    {
        return (string) $this->pdo->query("SELECT code FROM equipment WHERE id = {$equipmentId}")->fetchColumn();
    }

    private static function body(string $code, string $department = 'ICU', array $changes = []): array
    {
        return array_replace_recursive([
            'equipment_code' => $code,
            'description' => 'Fictional: screen goes black after a few minutes; alarms still sound.',
            'reported_by' => ['username' => 'nurse.icu03', 'role' => 'nurse', 'department' => $department],
            'source' => 'tests',
        ], $changes);
    }

    private function report(array $body, ?string $idempotencyKey, string $key = self::KEY): HttpResponse
    {
        $headers = ['X-API-Key: ' . $key];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        return $this->client()->postRaw(self::PATH, json_encode($body, JSON_THROW_ON_ERROR), 'application/json', $headers);
    }

    private function pumpAvailable(string $code): bool
    {
        $response = $this->client()->get('api.php/v1/equipment?department=ICU&type=infusion_pump', ['X-API-Key: ' . self::KEY]);
        $this->assertSame(200, $response->status, $response->body);
        foreach (json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['equipment'] as $item) {
            if ($item['code'] === $code) {
                return $item['available'];
            }
        }
        $this->fail("Equipment {$code} not in the API answer.");
    }

    private function key(): string
    {
        return 'http-key-' . bin2hex(random_bytes(8));
    }

    private function assertApiError(HttpResponse $response, int $status, string $code, ?array $fields = null): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($code, $body['error']['code']);
        $this->assertIsString($body['error']['message']);
        if ($fields !== null) {
            $this->assertSame($fields, $body['error']['fields']);
        }
        foreach (['SQLSTATE', '.php', 'medasset_test', self::KEY] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $response->body);
        }
    }

    public function testReportCreatesTheWorkOrderShownInMedAssetAndMakesThePumpUnavailable(): void
    {
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $code = $this->code($pump);
        $this->assertTrue($this->pumpAvailable($code), 'Precondition: available.');

        $response = $this->report(self::body($code), $this->key());

        $this->assertSame(201, $response->status, $response->body);
        $created = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['fault_report_id', 'work_order_id', 'work_order_state', 'created_at', 'equipment'], array_keys($created));
        $this->assertSame('open', $created['work_order_state']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $created['created_at']);
        $this->assertSame(['code' => $code, 'name' => 'Fictional Infusion Pump', 'department' => 'ICU'], $created['equipment']);
        $this->assertSame([$created['work_order_id']], array_column($this->data->workOrdersFor($pump), 'id'));

        $this->assertFalse($this->pumpAvailable($code), 'Pending work order: unavailable in GET /api/v1/equipment.');

        $manager = $this->signedInClient('manager');
        $list = $manager->get('index.php?page=work-orders');
        $this->assertStringContainsString("index.php?page=work-order&amp;id={$created['work_order_id']}", $list->body);
        $page = $manager->get("index.php?page=work-order&id={$created['work_order_id']}");
        $this->assertSame(200, $page->status);
        $this->assertMatchesRegularExpression('#by <strong>nurse\.icu03</strong>\s*<span class="muted">\(Automated tests user, ICU\)</span>\s*<span class="status status--external" data-external-report>Via Automated tests</span>#', $page->body, 'External reporter traceable.');
        $this->assertStringContainsString('Fictional: screen goes black', $page->body);
        $history = $manager->get("index.php?page=equipment&id={$pump}");
        $this->assertStringContainsString('data-external-report>Via Automated tests</span>', $history->body, 'Same identification in the equipment history.');
        $this->assertStringContainsString('<strong>nurse.icu03</strong>', $history->body);
    }

    public function testRepeatedRequestReturnsTheOriginalWithoutDuplicate(): void
    {
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $key = $this->key();

        $first = $this->report(self::body($this->code($pump)), $key);
        $again = $this->report(self::body($this->code($pump)), $key);
        $other = $this->report(self::body($this->code($pump), 'ICU', ['description' => 'Another description.']), $key);

        $this->assertSame(201, $first->status);
        $this->assertSame(200, $again->status, $again->body);
        $this->assertSame('true', $again->header('idempotent-replayed'));
        $this->assertSame($first->body, $again->body, 'The original response.');
        $this->assertApiError($other, 409, 'idempotency_key_reused');
        $this->assertCount(1, $this->data->reportsFor($pump));
    }

    public function testSimultaneousRequestsCreateOneReport(): void
    {
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $body = json_encode(self::body($this->code($pump)), JSON_THROW_ON_ERROR);
        $url = static::$server->baseUrl . '/' . self::PATH;

        // Two independent PHP processes send their requests at the same time.
        $code = '$o = ["http" => ["method" => "POST", "ignore_errors" => true, "timeout" => 15, "header" => "Content-Type: application/json\r\nX-API-Key: " . $argv[2] . "\r\nIdempotency-Key: " . $argv[3], "content" => $argv[4]]];'
            . '$s = @fopen($argv[1], "rb", false, stream_context_create($o)); $h = $s ? stream_get_meta_data($s)["wrapper_data"][0] : "none"; echo $h, "|", $s ? stream_get_contents($s) : "";';
        $processes = [];
        foreach ([$this->key(), $this->key()] as $key) {
            $command = [PHP_BINARY, '-r', $code, $url, self::KEY, $key, $body];
            $processes[] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[] = $pipes[1];
        }
        $statuses = [];
        foreach ($outputs as $i => $pipe) {
            $output = stream_get_contents($pipe);
            proc_close($processes[$i]);
            preg_match('#HTTP/\S+ (\d{3})#', $output, $m);
            $statuses[] = (int) ($m[1] ?? 0);
        }
        sort($statuses);

        $this->assertSame([201, 409], $statuses, 'One created, one refused: the pump already has a pending work order.');
        $this->assertCount(1, $this->data->reportsFor($pump));
    }

    public function testKeysAndClients(): void
    {
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $body = json_encode(self::body($this->code($pump)), JSON_THROW_ON_ERROR);

        $this->assertApiError($this->client()->postRaw(self::PATH, $body, 'application/json', ['Idempotency-Key: ' . $this->key()]), 401, 'unauthorized');
        $this->assertApiError($this->report(self::body($this->code($pump)), $this->key(), 'fictional-wrong-key-0000000000000000000000'), 401, 'unauthorized');
        $this->assertApiError($this->report(self::body($this->code($pump)), $this->key(), self::LIMITED_KEY), 403, 'forbidden');
        $this->assertSame([], $this->data->reportsFor($pump));
    }

    public function testInvalidEquipmentDepartmentAndInput(): void
    {
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $oncology = $this->data->createEquipment('http-onc', 'ONC');
        $code = $this->code($pump);

        $this->assertApiError($this->report(self::body('EQ-UNKNOWN-9'), $this->key()), 404, 'unknown_equipment');
        $this->assertApiError($this->report(self::body($this->code($oncology), 'ICU'), $this->key()), 422, 'validation_failed', ['reported_by.department']);
        $this->assertApiError($this->report(self::body($code, 'ICU', ['description' => ' ', 'reported_by' => ['username' => 'X']]), $this->key()), 422, 'validation_failed', ['description', 'reported_by.username']);
        $this->assertApiError($this->report(self::body($code), null), 400, 'invalid_parameter');
        $this->assertApiError($this->client()->postRaw(self::PATH, '{"equipment_code": ', 'application/json', ['X-API-Key: ' . self::KEY, 'Idempotency-Key: ' . $this->key()]), 400, 'invalid_parameter');
        $this->assertApiError($this->client()->postRaw(self::PATH, 'equipment_code=x', 'text/plain', ['X-API-Key: ' . self::KEY, 'Idempotency-Key: ' . $this->key()]), 415, 'unsupported_media_type');
        $this->assertApiError($this->client()->postRaw(self::PATH, json_encode(self::body($code, 'ICU', ['description' => str_repeat('x', 17000)])), 'application/json', ['X-API-Key: ' . self::KEY, 'Idempotency-Key: ' . $this->key()]), 413, 'payload_too_large');
        $get = $this->client()->get(self::PATH, ['X-API-Key: ' . self::KEY]);
        $this->assertApiError($get, 405, 'method_not_allowed');
        $this->assertSame('POST', $get->header('allow'));
        $this->assertSame([], $this->data->reportsFor($pump));
        $this->assertSame([], $this->data->reportsFor($oncology));
    }

    public function testMaintenanceFlowIsUnchangedAndThePumpReturnsToService(): void
    {
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician', self::PASSWORD);
        $pump = $this->data->createEquipment('http-pump', 'ICU');
        $code = $this->code($pump);
        $key = $this->key();
        $created = json_decode($this->report(self::body($code), $key)->body, true, flags: JSON_THROW_ON_ERROR);
        $workOrder = $created['work_order_id'];

        $this->assertTrue(assign_work_order($this->pdo, $manager, $workOrder, $technician)->isSuccessful());
        $this->assertTrue(start_intervention($this->pdo, $technician, $workOrder)->isSuccessful());
        $this->assertTrue(complete_work_order($this->pdo, $technician, $workOrder, 'Fictional: replaced the display cable.')->isSuccessful());
        $this->assertFalse($this->pumpAvailable($code), 'Completed but not approved: still unavailable.');
        $this->assertTrue(approve_work_order($this->pdo, $manager, $workOrder)->isSuccessful());

        $this->assertTrue($this->pumpAvailable($code), 'Back in service after the approval.');
        $replay = $this->report(self::body($code), $key);
        $this->assertSame(200, $replay->status);
        $this->assertSame($created, json_decode($replay->body, true, flags: JSON_THROW_ON_ERROR), 'The original response, even after the workflow.');
        $this->assertCount(1, $this->data->reportsFor($pump));
    }
}
