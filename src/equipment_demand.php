<?php

/*
 * Medication-related equipment demand on the manager dashboard
 * (SPEC.md section 11.2, D026).
 *
 * Combines two sources, per department:
 * - operational infusion pumps, from MedAsset (available = no pending
 *   work order, SPEC.md section 5.7);
 * - open medication orders that need an infusion pump, from PharmaFlow
 *   (orders "Submitted", "In preparation" or "Partially sent").
 *
 * It only displays the two figures side by side and warns when orders
 * exist but no pump is operational. It does not set priorities, reserve
 * pumps or estimate how many pumps are needed at the same time.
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
    /** PharmaFlow sent a number for the department (which may be 0). */
    case Reported = 'reported';
    /** PharmaFlow answered, but without this department: the number is unknown. */
    case NotReported = 'not_reported';
    /** PharmaFlow data could not be obtained. */
    case Unavailable = 'unavailable';
}

/**
 * Rows for every MedAsset department, ordered by name.
 *
 * $fetchDemand receives the list of department codes and returns the open
 * orders by department code, or a PharmaFlowFailure. It is called once.
 *
 * @param callable(list<string>): (array<string, int>|PharmaFlowFailure) $fetchDemand
 * @return array{
 *     failure: ?PharmaFlowFailure,
 *     rows: list<array{department_code: string, department_name: string, operational_pumps: int, total_pumps: int, demand: DemandState, open_orders: ?int, no_operational_pump: bool}>,
 *     warnings: list<array{department_name: string, open_orders: int}>,
 *     unmatched_departments: list<string>
 * }
 */
function medication_equipment_demand(PDO $pdo, callable $fetchDemand): array
{
    $departments = count_department_equipment_by_type($pdo, EQUIPMENT_TYPE_INFUSION_PUMP);
    $codes = array_column($departments, 'code');

    $demand = $fetchDemand($codes);
    $failure = $demand instanceof PharmaFlowFailure ? $demand : null;
    $openOrders = $failure === null ? $demand : [];

    $rows = [];
    $warnings = [];
    foreach ($departments as $department) {
        $orders = $openOrders[$department['code']] ?? null;
        $state = match (true) {
            $failure !== null => DemandState::Unavailable,
            $orders === null => DemandState::NotReported,
            default => DemandState::Reported,
        };
        $noOperationalPump = $orders !== null && $orders > 0 && $department['available'] === 0;

        $rows[] = [
            'department_code' => $department['code'],
            'department_name' => $department['name'],
            'operational_pumps' => $department['available'],
            'total_pumps' => $department['total'],
            'demand' => $state,
            'open_orders' => $orders,
            'no_operational_pump' => $noOperationalPump,
        ];
        if ($noOperationalPump) {
            $warnings[] = ['department_name' => $department['name'], 'open_orders' => $orders];
        }
    }

    $unmatched = array_values(array_diff(array_keys($openOrders), $codes));
    sort($unmatched);

    return [
        'failure' => $failure,
        'rows' => $rows,
        'warnings' => $warnings,
        'unmatched_departments' => $unmatched,
    ];
}
