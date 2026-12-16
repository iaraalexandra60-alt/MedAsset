<?php

/*
 * GET /api/v1/equipment-demand of PharmaFlow - PROVISIONAL CONTRACT
 * (API.md section 5, D026). Not agreed with PharmaFlow yet.
 *
 * Only this file knows the request parameters and the JSON format:
 * - equipment_demand_query(): the query string sent to PharmaFlow;
 * - read_equipment_demand_body(): checks the JSON body and turns it into
 *   a plain map "department code => open medication orders".
 * The rest of MedAsset uses that map and never reads PharmaFlow JSON.
 */

declare(strict_types=1);

namespace MedAsset\Integration;

use const MedAsset\DEPARTMENT_CODE_PATTERN;

const EQUIPMENT_DEMAND_PATH = 'equipment-demand';
const EQUIPMENT_DEMAND_OPERATION = 'equipment-demand';

/**
 * Query string of the request: the equipment type and every department
 * code in one request, separated by commas.
 *
 * @param list<string> $departmentCodes
 * @return array{type: string, departments: string}
 */
function equipment_demand_query(string $equipmentType, array $departmentCodes): array
{
    return ['type' => $equipmentType, 'departments' => implode(',', $departmentCodes)];
}

/**
 * Checks the decoded JSON body and returns the open medication orders by
 * department code. Required: "type" equal to the requested type, and
 * "departments", a list of objects with "department" (a department code)
 * and "open_orders" (an integer, zero or more). A department may appear
 * only once. Other fields are ignored, so PharmaFlow can add fields.
 *
 * A department missing from the list is simply missing from the map: it
 * does not mean zero orders.
 *
 * @param array<string, mixed> $body
 * @return array<string, int>|PharmaFlowFailure
 */
function read_equipment_demand_body(array $body, string $equipmentType): array|PharmaFlowFailure
{
    if (($body['type'] ?? null) !== $equipmentType) {
        return PharmaFlowFailure::InvalidResponse;
    }
    $departments = $body['departments'] ?? null;
    if (!is_array($departments) || !array_is_list($departments)) {
        return PharmaFlowFailure::InvalidResponse;
    }

    $openOrders = [];
    foreach ($departments as $entry) {
        $code = is_array($entry) ? ($entry['department'] ?? null) : null;
        $count = is_array($entry) ? ($entry['open_orders'] ?? null) : null;
        if (!is_string($code) || preg_match(DEPARTMENT_CODE_PATTERN, $code) !== 1
            || !is_int($count) || $count < 0
            || array_key_exists($code, $openOrders)) {
            return PharmaFlowFailure::InvalidResponse;
        }
        $openOrders[$code] = $count;
    }

    return $openOrders;
}

/**
 * Asks PharmaFlow for the open medication orders that need equipment of
 * this type, for these departments, in one request. Failures are logged
 * privately (except a missing configuration, which is a setup state).
 *
 * @param list<string> $departmentCodes
 * @return array<string, int>|PharmaFlowFailure
 */
function fetch_equipment_demand(
    PharmaFlowSettings|PharmaFlowFailure $settings,
    string $equipmentType,
    array $departmentCodes
): array|PharmaFlowFailure {
    if ($settings instanceof PharmaFlowFailure) {
        return $settings;
    }

    $body = pharmaflow_get_json($settings, EQUIPMENT_DEMAND_PATH, equipment_demand_query($equipmentType, $departmentCodes));
    $result = $body instanceof PharmaFlowFailure ? $body : read_equipment_demand_body($body, $equipmentType);
    if ($result instanceof PharmaFlowFailure) {
        log_pharmaflow_failure(EQUIPMENT_DEMAND_OPERATION, $result);
    }

    return $result;
}
