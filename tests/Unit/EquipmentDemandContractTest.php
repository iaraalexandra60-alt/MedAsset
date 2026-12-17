<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use MedAsset\Integration\PharmaFlowFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Integration\equipment_demand_query;
use function MedAsset\Integration\read_equipment_demand_body;

/**
 * Agreed contract of PharmaFlow's GET /api/v1/equipment-demand
 * (API.md section 5, D026, D027): the request parameters and the checks
 * on the JSON body. No server and no database.
 */
final class EquipmentDemandContractTest extends TestCase
{
    /** The example communicated by PharmaFlow (API.md section 5). */
    private const PHARMAFLOW_EXAMPLE = <<<'JSON'
        {
          "type": "infusion_pump",
          "counted_statuses": ["submitted", "in_preparation", "partially_sent"],
          "departments": [
            {"code": "ICU", "name": "ICU", "open_orders": 2, "urgent_orders": 1,
             "medications": [{"name": "Vancomycin 1 g vial", "quantity_pending": 6},
                             {"name": "Sodium chloride 0.9% 500 ml bag", "quantity_pending": 20}]},
            {"code": "ONC", "name": "Oncology", "open_orders": 1, "urgent_orders": 0,
             "medications": [{"name": "Ceftriaxone 1 g vial", "quantity_pending": 10}]}
          ],
          "total_open_orders": 3,
          "generated_at": "2026-12-16T10:42:00+00:00"
        }
        JSON;

    private const ZERO = ['open_orders' => 0, 'urgent_orders' => 0];

    /** @param array<string, mixed> $extra */
    private static function body(array $departments, ?int $total = null, array $extra = []): array
    {
        $total ??= array_sum(array_map(fn (array $d): int => is_int($d['open_orders'] ?? null) ? $d['open_orders'] : 0, $departments));

        return array_replace(['type' => 'infusion_pump', 'departments' => $departments, 'total_open_orders' => $total], $extra);
    }

    private static function entry(mixed $code, mixed $open, mixed $urgent = 0): array
    {
        return ['code' => $code, 'open_orders' => $open, 'urgent_orders' => $urgent];
    }

    public function testQueryHasOnlyTheTypeSoEveryDepartmentComesInOneAnswer(): void
    {
        $this->assertSame(['type' => 'infusion_pump'], equipment_demand_query('infusion_pump'));
    }

    public function testPharmaFlowExampleIsAccepted(): void
    {
        $body = json_decode(self::PHARMAFLOW_EXAMPLE, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'ICU' => ['open_orders' => 2, 'urgent_orders' => 1],
            'ONC' => ['open_orders' => 1, 'urgent_orders' => 0],
            'CARD' => self::ZERO,
            'ED' => self::ZERO,
        ], read_equipment_demand_body($body, 'infusion_pump'));
    }

    public function testSharedDepartmentsMissingFromTheAnswerHaveZeroOrders(): void
    {
        $this->assertSame(
            ['CARD' => self::ZERO, 'ED' => self::ZERO, 'ICU' => self::ZERO, 'ONC' => self::ZERO],
            read_equipment_demand_body(self::body([]), 'infusion_pump')
        );
    }

    public function testDepartmentNotConfirmedByPharmaFlowIsNotAssumedZero(): void
    {
        $result = read_equipment_demand_body(self::body([self::entry('ICU', 1)]), 'infusion_pump');

        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('RAD', $result, 'RAD is not confirmed in PharmaFlow: unknown, not zero.');
    }

    public function testRadiologyIsKeptWhenPharmaFlowSendsIt(): void
    {
        $result = read_equipment_demand_body(self::body([self::entry('RAD', 2, 2)]), 'infusion_pump');

        $this->assertSame(['open_orders' => 2, 'urgent_orders' => 2], $result['RAD']);
    }

    public function testOrderOfTheListDoesNotMatter(): void
    {
        $a = read_equipment_demand_body(self::body([self::entry('ONC', 1), self::entry('ICU', 3, 2)]), 'infusion_pump');
        $b = read_equipment_demand_body(self::body([self::entry('ICU', 3, 2), self::entry('ONC', 1)]), 'infusion_pump');

        $this->assertIsArray($a);
        $this->assertEquals($a, $b);
    }

    public function testExplicitZeroIsAccepted(): void
    {
        $result = read_equipment_demand_body(self::body([self::entry('CARD', 0)]), 'infusion_pump');

        $this->assertSame(self::ZERO, $result['CARD']);
    }

    public function testWellFormedCodeUnknownToMedAssetIsKept(): void
    {
        // Matching with MedAsset departments happens later (business layer).
        $result = read_equipment_demand_body(self::body([self::entry('NEU', 4, 1)]), 'infusion_pump');

        $this->assertSame(['open_orders' => 4, 'urgent_orders' => 1], $result['NEU']);
    }

    public static function invalidBodies(): array
    {
        $one = fn (mixed $code, mixed $open, mixed $urgent = 0): array => self::body([self::entry($code, $open, $urgent)]);

        return [
            'empty object' => [[]],
            'type missing' => [['departments' => [], 'total_open_orders' => 0]],
            'other type' => [['type' => 'patient_monitor', 'departments' => [], 'total_open_orders' => 0]],
            'departments missing' => [['type' => 'infusion_pump', 'total_open_orders' => 0]],
            'departments not a list' => [self::body(['ICU' => self::entry('ICU', 1)], 1)],
            'departments is a number' => [['type' => 'infusion_pump', 'departments' => 3, 'total_open_orders' => 0]],
            'entry not an object' => [self::body(['ICU'], 0)],
            'code missing' => [self::body([['open_orders' => 1, 'urgent_orders' => 0]], 1)],
            'old field "department" instead of "code"' => [self::body([['department' => 'ICU', 'open_orders' => 1, 'urgent_orders' => 0]], 1)],
            'open_orders missing' => [self::body([['code' => 'ICU', 'urgent_orders' => 0]], 0)],
            'urgent_orders missing' => [self::body([['code' => 'ICU', 'open_orders' => 1]], 1)],
            'negative open count' => [$one('ICU', -1)],
            'decimal open count' => [$one('ICU', 1.5)],
            'open count as text' => [$one('ICU', '3')],
            'open count null' => [$one('ICU', null)],
            'open count boolean' => [$one('ICU', true)],
            'negative urgent count' => [$one('ICU', 2, -1)],
            'decimal urgent count' => [$one('ICU', 2, 0.5)],
            'urgent count as text' => [$one('ICU', 2, '1')],
            'more urgent than open orders' => [$one('ICU', 1, 2)],
            'lowercase code' => [$one('icu', 1)],
            'department name instead of code' => [$one('Intensive Care Unit', 1)],
            'code as number' => [$one(5, 1)],
            'duplicate department' => [self::body([self::entry('ICU', 1), self::entry('ICU', 2)])],
            'total missing' => [['type' => 'infusion_pump', 'departments' => [self::entry('ICU', 1)]]],
            'total different from the sum' => [self::body([self::entry('ICU', 2), self::entry('ONC', 1)], 4)],
            'total as text' => [self::body([self::entry('ICU', 2)], null, ['total_open_orders' => '2'])],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidBodiesAreRejected(array $body): void
    {
        $this->assertSame(PharmaFlowFailure::InvalidResponse, read_equipment_demand_body($body, 'infusion_pump'));
    }
}
