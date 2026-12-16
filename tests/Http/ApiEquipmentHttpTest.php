<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpResponse;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\HttpTestCase;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\Attributes\DataProvider;

use function MedAsset\approve_work_order;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\Api\TEST_API_KEY_VARIABLE;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * GET /api/v1/equipment over HTTP (provisional contract, D025), on the
 * PHP built-in server with MEDASSET_ENV=test and a fictional key.
 * Requires an empty test database: the endpoint returns every item of a
 * department; fictional rows are created with TestData and removed.
 */
final class ApiEquipmentHttpTest extends HttpTestCase
{
    private const KEY = 'fictional-api-test-key-9a3e5d71c2b84f06';

    public static function setUpBeforeClass(): void
    {
        static::$server = new HttpServer('test', 'public', [TEST_API_KEY_VARIABLE => self::KEY]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The test database must be empty.'
        );
    }

    public function testReturnsTheInfusionPumpsOfADepartmentWithCountsAndAvailability(): void
    {
        $users = $this->users();
        $this->data->createEquipment('icu-pump-a', 'ICU', 'infusion_pump');
        $pending = $this->data->createEquipment('icu-pump-b', 'ICU', 'infusion_pump');
        $this->data->createEquipment('icu-monitor', 'ICU', 'patient_monitor');
        $this->data->createEquipment('card-pump', 'CARD', 'infusion_pump');
        $this->data->createReportWithWorkOrder($pending, $users['nurse'], TestData::workOrderInState('in_progress', $users['tech'], $users['manager']));

        $body = $this->okJson($this->request('department=ICU&type=infusion_pump'));

        $this->assertSame(['code' => 'ICU', 'name' => 'Intensive Care Unit'], $body['department']);
        $this->assertSame('infusion_pump', $body['type']);
        $this->assertSame(['total' => 2, 'available' => 1, 'unavailable' => 1], $body['counts']);
        $this->assertSame([
            ['code' => $this->data->equipmentCode('icu-pump-a'), 'name' => 'Fictional Infusion Pump', 'type' => 'infusion_pump',
             'department' => 'ICU', 'location' => 'Test Room 1', 'available' => true],
            ['code' => $this->data->equipmentCode('icu-pump-b'), 'name' => 'Fictional Infusion Pump', 'type' => 'infusion_pump',
             'department' => 'ICU', 'location' => 'Test Room 1', 'available' => false],
        ], $body['equipment']);
    }

    public function testWithoutTypeReturnsEveryItemOfTheDepartment(): void
    {
        $this->data->createEquipment('icu-pump', 'ICU', 'infusion_pump');
        $this->data->createEquipment('icu-monitor', 'ICU', 'patient_monitor');
        $this->data->createEquipment('card-pump', 'CARD', 'infusion_pump');

        $body = $this->okJson($this->request('department=ICU'));

        $this->assertNull($body['type']);
        $this->assertSame(['total' => 2, 'available' => 2, 'unavailable' => 0], $body['counts']);
        $this->assertSame(['patient_monitor', 'infusion_pump'], array_column($body['equipment'], 'type'), 'Ordered by code.');
    }

    public function testKnownDepartmentWithoutInfusionPumpsIsAnEmptySuccess(): void
    {
        $this->data->createEquipment('onc-monitor', 'ONC', 'patient_monitor');

        $body = $this->okJson($this->request('department=ONC&type=infusion_pump'));

        $this->assertSame(['code' => 'ONC', 'name' => 'Oncology'], $body['department']);
        $this->assertSame(['total' => 0, 'available' => 0, 'unavailable' => 0], $body['counts']);
        $this->assertSame([], $body['equipment']);
        $this->assertStringContainsString('"equipment":[]', $this->request('department=RAD')->body, 'An empty JSON list, not an object.');
    }

    public function testCompletedWorkOrderAwaitingApprovalKeepsThePumpUnavailableUntilApproval(): void
    {
        $users = $this->users();
        $pump = $this->data->createEquipment('ed-pump', 'ED', 'infusion_pump');
        $workOrder = $this->data->createReportWithWorkOrder($pump, $users['nurse'], TestData::workOrderInState('completed', $users['tech'], $users['manager']));

        $before = $this->okJson($this->request('department=ED&type=infusion_pump'));
        $this->assertFalse($before['equipment'][0]['available'], 'Completed but awaiting approval: not available.');
        $this->assertSame(['total' => 1, 'available' => 0, 'unavailable' => 1], $before['counts']);

        $this->assertTrue(approve_work_order($this->pdo, $users['manager'], $workOrder['work_order_id'])->isSuccessful());

        $after = $this->okJson($this->request('department=ED&type=infusion_pump'));
        $this->assertTrue($after['equipment'][0]['available'], 'Return to service approved: available.');
        $this->assertSame(['total' => 1, 'available' => 1, 'unavailable' => 0], $after['counts']);
    }

    public function testApprovedWorkOrderAndOpenWorkOrderAreReportedSeparately(): void
    {
        $users = $this->users();
        $approved = $this->data->createEquipment('card-approved', 'CARD', 'infusion_pump');
        $open = $this->data->createEquipment('card-open', 'CARD', 'infusion_pump');
        $this->data->createReportWithWorkOrder($approved, $users['nurse'], TestData::workOrderInState('approved', $users['tech'], $users['manager']));
        $this->data->createReportWithWorkOrder($open, $users['nurse'], TestData::workOrderInState('open', $users['tech'], $users['manager']));

        $body = $this->okJson($this->request('department=CARD&type=infusion_pump'));

        $this->assertSame([true, false], array_column($body['equipment'], 'available'));
        $this->assertSame(['total' => 2, 'available' => 1, 'unavailable' => 1], $body['counts']);
    }

    public function testUnknownDepartmentIsNotFound(): void
    {
        $this->assertApiError($this->request('department=NEU&type=infusion_pump'), 404, 'unknown_department');
    }

    public function testUnknownTypeIsABadRequest(): void
    {
        $this->assertApiError($this->request('department=ICU&type=scanner'), 400, 'unknown_equipment_type');
    }

    public static function invalidQueries(): array
    {
        return [
            'no parameters' => [''],
            'type only' => ['type=infusion_pump'],
            'empty department' => ['department='],
            'lowercase department' => ['department=icu'],
            'department name' => ['department=Intensive%20Care%20Unit'],
            'department as array' => ['department%5B%5D=ICU'],
            'empty type' => ['department=ICU&type='],
            'type label' => ['department=ICU&type=Infusion%20Pump'],
            'unknown parameter' => ['department=ICU&limit=10'],
            'SQL-like department' => ['department=ICU%27%20OR%20%271%27%3D%271'],
        ];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidOrMissingParametersAreRejected(string $query): void
    {
        $this->assertApiError($this->request($query), 400, 'invalid_parameter');
    }

    public function testRequestsWithoutAValidKeyAreUnauthorized(): void
    {
        $this->data->createEquipment('icu-pump', 'ICU', 'infusion_pump');

        $this->assertApiError($this->client()->get('api.php/v1/equipment?department=ICU'), 401, 'unauthorized');
        $this->assertApiError(
            $this->client()->get('api.php/v1/equipment?department=ICU', ['X-API-Key: not-the-fictional-test-key-000000000']),
            401,
            'unauthorized'
        );
    }

    public function testOnlyGetIsAllowed(): void
    {
        $response = $this->client()->send('POST', 'api.php/v1/equipment?department=ICU', ['X-API-Key: ' . self::KEY]);

        $this->assertApiError($response, 405, 'method_not_allowed');
        $this->assertSame('GET', $response->header('allow'));
    }

    private function request(string $query): HttpResponse
    {
        return $this->client()->get('api.php/v1/equipment' . ($query === '' ? '' : '?' . $query), ['X-API-Key: ' . self::KEY]);
    }

    /** Checks a 200 JSON response with the provisional top-level shape and returns it decoded. */
    private function okJson(HttpResponse $response): array
    {
        $this->assertSame(200, $response->status, $response->body . static::$server->log());
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $this->assertSame([], $response->headers('set-cookie'));
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['department', 'type', 'counts', 'equipment'], array_keys($body));
        $this->assertSame(['code', 'name'], array_keys($body['department']));
        $this->assertSame(['total', 'available', 'unavailable'], array_keys($body['counts']));
        foreach ($body['counts'] as $count) {
            $this->assertIsInt($count);
        }
        $this->assertTrue(array_is_list($body['equipment']));
        foreach ($body['equipment'] as $item) {
            $this->assertSame(['code', 'name', 'type', 'department', 'location', 'available'], array_keys($item));
            $this->assertIsBool($item['available']);
        }

        return $body;
    }

    private function assertApiError(HttpResponse $response, int $status, string $code): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['error' => ['code', 'message']], ['error' => array_keys($body['error'])]);
        $this->assertSame(['error'], array_keys($body));
        $this->assertSame($code, $body['error']['code']);
        foreach (['SQLSTATE', 'Exception', '.php', 'medasset_test', self::KEY] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $response->body);
        }
    }

    /** @return array{nurse: int, tech: int, manager: int} */
    private function users(): array
    {
        return [
            'nurse' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse'),
            'tech' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'tech'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
        ];
    }
}
