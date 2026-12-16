<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use MedAsset\Integration\PharmaFlowFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Integration\equipment_demand_query;
use function MedAsset\Integration\read_equipment_demand_body;

/**
 * Provisional contract of PharmaFlow's GET /api/v1/equipment-demand
 * (API.md section 5, D026): the request parameters and the checks on the
 * JSON body. No server and no database.
 */
final class EquipmentDemandContractTest extends TestCase
{
    public function testQueryAsksForEveryDepartmentInOneRequest(): void
    {
        $this->assertSame(
            ['type' => 'infusion_pump', 'departments' => 'CARD,ED,ICU,ONC,RAD'],
            equipment_demand_query('infusion_pump', ['CARD', 'ED', 'ICU', 'ONC', 'RAD'])
        );
    }

    public function testValidBodyWithSeveralDepartments(): void
    {
        $body = ['type' => 'infusion_pump', 'departments' => [
            ['department' => 'ICU', 'open_orders' => 3],
            ['department' => 'CARD', 'open_orders' => 1],
        ]];

        $this->assertSame(['ICU' => 3, 'CARD' => 1], read_equipment_demand_body($body, 'infusion_pump'));
    }

    public function testZeroOrdersIsKeptAsZero(): void
    {
        $body = ['type' => 'infusion_pump', 'departments' => [['department' => 'RAD', 'open_orders' => 0]]];

        $this->assertSame(['RAD' => 0], read_equipment_demand_body($body, 'infusion_pump'));
    }

    public function testEmptyListMeansNoDepartmentReportedNotZero(): void
    {
        $this->assertSame([], read_equipment_demand_body(['type' => 'infusion_pump', 'departments' => []], 'infusion_pump'));
    }

    public function testExtraFieldsAreIgnored(): void
    {
        $body = [
            'type' => 'infusion_pump',
            'generated_at' => '2026-12-16T10:00:00Z',
            'departments' => [['department' => 'ED', 'open_orders' => 2, 'name' => 'Emergency Department']],
        ];

        $this->assertSame(['ED' => 2], read_equipment_demand_body($body, 'infusion_pump'));
    }

    public function testWellFormedCodeUnknownToMedAssetIsKept(): void
    {
        // Matching with MedAsset departments happens later (business layer).
        $body = ['type' => 'infusion_pump', 'departments' => [['department' => 'NEU', 'open_orders' => 4]]];

        $this->assertSame(['NEU' => 4], read_equipment_demand_body($body, 'infusion_pump'));
    }

    public static function invalidBodies(): array
    {
        $entry = fn (mixed $department, mixed $orders): array => ['type' => 'infusion_pump', 'departments' => [['department' => $department, 'open_orders' => $orders]]];

        return [
            'empty object' => [[]],
            'type missing' => [['departments' => []]],
            'other type' => [['type' => 'patient_monitor', 'departments' => []]],
            'departments missing' => [['type' => 'infusion_pump']],
            'departments not a list' => [['type' => 'infusion_pump', 'departments' => ['ICU' => 3]]],
            'departments is a number' => [['type' => 'infusion_pump', 'departments' => 3]],
            'entry not an object' => [['type' => 'infusion_pump', 'departments' => ['ICU']]],
            'department missing' => [['type' => 'infusion_pump', 'departments' => [['open_orders' => 1]]]],
            'open_orders missing' => [['type' => 'infusion_pump', 'departments' => [['department' => 'ICU']]]],
            'negative count' => [$entry('ICU', -1)],
            'decimal count' => [$entry('ICU', 1.5)],
            'count as text' => [$entry('ICU', '3')],
            'count null' => [$entry('ICU', null)],
            'count boolean' => [$entry('ICU', true)],
            'lowercase code' => [$entry('icu', 1)],
            'department name instead of code' => [$entry('Intensive Care Unit', 1)],
            'code as number' => [$entry(5, 1)],
            'duplicate department' => [['type' => 'infusion_pump', 'departments' => [
                ['department' => 'ICU', 'open_orders' => 1],
                ['department' => 'ICU', 'open_orders' => 2],
            ]]],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidBodiesAreRejected(array $body): void
    {
        $this->assertSame(PharmaFlowFailure::InvalidResponse, read_equipment_demand_body($body, 'infusion_pump'));
    }
}
