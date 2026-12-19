<?php

/*
 * Medication-related equipment demand on the manager dashboard
 * (SPEC.md section 11.2, D026, D027).
 *
 * Combines two sources, per department:
 * - operational infusion pumps, from MedAsset (available = no pending
 *   work order, SPEC.md section 5.7);
 * - open and urgent medication orders that need an infusion pump, from
 *   PharmaFlow (orders "Submitted", "In preparation" or "Partially sent").
 *
 * It only displays the figures side by side and warns when orders exist
 * but no pump is operational. It does not set priorities, reserve pumps
 * or estimate how many pumps are needed at the same time.
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use MedAsset\Integration\PharmaFlowFailure;

use function MedAsset\Data\count_department_equipment_by_type;

const EQUIPMENT_TYPE_INFUSION_PUMP = 'infusion_pump';

/** Demand state of one department row. */
enum DemandState: string
{
    /** PharmaFlow gave the numbers for the department (which may be 0). */
    case Reported = 'reported';
    /** PharmaFlow answered, but the department is unknown to it: no number. */
    case NotReported = 'not_reported';
    /** PharmaFlow data could not be obtained. */
    case Unavailable = 'unavailable';
}

/**
 * Rows for every MedAsset department, ordered by name.
 *
 * $fetchDemand returns the open and urgent orders by department code, or
 * a PharmaFlowFailure. It is called once.
 *
 * @param callable(): (array<string, array{open_orders: int, urgent_orders: int}>|PharmaFlowFailure) $fetchDemand
 * @return array{
 *     failure: ?PharmaFlowFailure,
 *     rows: list<array{department_code: string, department_name: string, operational_pumps: int, total_pumps: int, demand: DemandState, open_orders: ?int, urgent_orders: ?int, no_operational_pump: bool}>,
 *     warnings: list<array{department_name: string, open_orders: int, urgent_orders: int}>,
 *     unmatched_departments: list<string>
 * }
 */
function medication_equipment_demand(PDO $pdo, callable $fetchDemand): array
{
    $departments = count_department_equipment_by_type($pdo, EQUIPMENT_TYPE_INFUSION_PUMP);
    $codes = array_column($departments, 'code');

    $demand = $fetchDemand();
    $failure = $demand instanceof PharmaFlowFailure ? $demand : null;
    $orders = $failure === null ? $demand : [];

    $rows = [];
    $warnings = [];
    foreach ($departments as $department) {
        $reported = $orders[$department['code']] ?? null;
        $state = match (true) {
            $failure !== null => DemandState::Unavailable,
            $reported === null => DemandState::NotReported,
            default => DemandState::Reported,
        };
        $open = $reported['open_orders'] ?? null;
        $urgent = $reported['urgent_orders'] ?? null;
        $noOperationalPump = $open !== null && $open > 0 && $department['available'] === 0;

        $rows[] = [
            'department_code' => $department['code'],
            'department_name' => $department['name'],
            'operational_pumps' => $department['available'],
            'total_pumps' => $department['total'],
            'demand' => $state,
            'open_orders' => $open,
            'urgent_orders' => $urgent,
            'no_operational_pump' => $noOperationalPump,
        ];
        if ($noOperationalPump) {
            $warnings[] = ['department_name' => $department['name'], 'open_orders' => $open, 'urgent_orders' => $urgent];
        }
    }

    $unmatched = array_values(array_diff(array_keys($orders), $codes));
    sort($unmatched);

    return [
        'failure' => $failure,
        'rows' => $rows,
        'warnings' => $warnings,
        'unmatched_departments' => $unmatched,
    ];
}

/**
 * Totals shown above the demand table (display only, no new rule), with
 * their scope:
 * - operational pumps: every MedAsset department (MedAsset data);
 * - open and urgent orders: only the departments PharmaFlow reported
 *   (null when PharmaFlow data is unavailable or no department was
 *   reported: never shown as zero).
 *
 * @param array{failure: ?PharmaFlowFailure, rows: list<array<string, mixed>>} $demand from medication_equipment_demand()
 * @return array{operational_pumps: int, total_pumps: int, open_orders: ?int, urgent_orders: ?int, reported_departments: list<string>}
 */
function demand_summary(array $demand): array
{
    $reported = array_values(array_filter($demand['rows'], fn (array $row): bool => $row['demand'] === DemandState::Reported));
    $known = $demand['failure'] === null && $reported !== [];

    return [
        'operational_pumps' => array_sum(array_column($demand['rows'], 'operational_pumps')),
        'total_pumps' => array_sum(array_column($demand['rows'], 'total_pumps')),
        'open_orders' => $known ? array_sum(array_column($reported, 'open_orders')) : null,
        'urgent_orders' => $known ? array_sum(array_column($reported, 'urgent_orders')) : null,
        'reported_departments' => array_column($reported, 'department_code'),
    ];
}
