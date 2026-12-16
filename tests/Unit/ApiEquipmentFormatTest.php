<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MedAsset\Api\ApiError;
use MedAsset\Availability;
use MedAsset\DepartmentEquipment;
use MedAsset\EquipmentQueryError;

use function MedAsset\Api\equipment_query_error;
use function MedAsset\Api\equipment_response_body;
use function MedAsset\Api\read_equipment_query;

/**
 * Provisional contract of GET /api/v1/equipment (D025): accepted query
 * parameters and the JSON body, kept apart from the business query.
 * No server and no database.
 */
final class ApiEquipmentFormatTest extends TestCase
{
    public static function acceptedQueries(): array
    {
        return [
            'department only' => [['department' => 'ICU'], ['department' => 'ICU', 'type' => null]],
            'department and type' => [['department' => 'ONC', 'type' => 'infusion_pump'], ['department' => 'ONC', 'type' => 'infusion_pump']],
            'well-formed unknown values' => [['department' => 'NEU', 'type' => 'scanner'], ['department' => 'NEU', 'type' => 'scanner']],
        ];
    }

    #[DataProvider('acceptedQueries')]
    public function testAcceptsWellFormedQueries(array $query, array $expected): void
    {
        $this->assertSame($expected, read_equipment_query($query));
    }

    public static function invalidQueries(): array
    {
        return [
            'no parameters' => [[]],
            'type without department' => [['type' => 'infusion_pump']],
            'empty department' => [['department' => '']],
            'lowercase department' => [['department' => 'icu']],
            'department name' => [['department' => 'Intensive Care Unit']],
            'department too long' => [['department' => 'ABCDEFGHIJK']],
            'department as array' => [['department' => ['ICU']]],
            'empty type' => [['department' => 'ICU', 'type' => '']],
            'type label' => [['department' => 'ICU', 'type' => 'Infusion Pump']],
            'type as array' => [['department' => 'ICU', 'type' => ['infusion_pump']]],
            'unknown parameter' => [['department' => 'ICU', 'limit' => '1']],
            'misspelled parameter' => [['dept' => 'ICU']],
        ];
    }

    #[DataProvider('invalidQueries')]
    public function testRejectsMissingUnknownOrMalformedParameters(array $query): void
    {
        $this->assertSame(ApiError::InvalidParameter, read_equipment_query($query));
    }

    public function testResponseBodyHasTheProvisionalShape(): void
    {
        $result = DepartmentEquipment::found('ICU', 'Intensive Care Unit', 'infusion_pump', [
            $this->item('EQ-0001', Availability::Available),
            $this->item('EQ-0007', Availability::Unavailable),
        ]);

        $this->assertSame([
            'department' => ['code' => 'ICU', 'name' => 'Intensive Care Unit'],
            'type' => 'infusion_pump',
            'counts' => ['total' => 2, 'available' => 1, 'unavailable' => 1],
            'equipment' => [
                ['code' => 'EQ-0001', 'name' => 'Infusion Pump', 'type' => 'infusion_pump', 'department' => 'ICU', 'location' => 'Room EQ-0001', 'available' => true],
                ['code' => 'EQ-0007', 'name' => 'Infusion Pump', 'type' => 'infusion_pump', 'department' => 'ICU', 'location' => 'Room EQ-0007', 'available' => false],
            ],
        ], equipment_response_body($result));
    }

    public function testEmptyResultStillHasAllFields(): void
    {
        $body = equipment_response_body(DepartmentEquipment::found('ONC', 'Oncology', null, []));

        $this->assertSame(['department', 'type', 'counts', 'equipment'], array_keys($body));
        $this->assertNull($body['type']);
        $this->assertSame(['total' => 0, 'available' => 0, 'unavailable' => 0], $body['counts']);
        $this->assertSame([], $body['equipment']);
    }

    public function testQueryErrorsMapToApiErrors(): void
    {
        $this->assertSame(ApiError::UnknownDepartment, equipment_query_error(EquipmentQueryError::UnknownDepartment));
        $this->assertSame(404, ApiError::UnknownDepartment->status());
        $this->assertSame(ApiError::UnknownEquipmentType, equipment_query_error(EquipmentQueryError::UnknownEquipmentType));
        $this->assertSame(400, ApiError::UnknownEquipmentType->status());
        $this->assertSame(400, ApiError::InvalidParameter->status());
    }

    private function item(string $code, Availability $availability): array
    {
        return [
            'code' => $code,
            'name' => 'Infusion Pump',
            'location' => "Room {$code}",
            'department_code' => 'ICU',
            'department_name' => 'Intensive Care Unit',
            'equipment_type' => 'infusion_pump',
            'availability' => $availability,
        ];
    }
}
