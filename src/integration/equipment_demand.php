<?php

/*
 * GET /api/v1/equipment-demand of PharmaFlow - AGREED CONTRACT
 * (API.md section 5, D026, D027). Confirmed by PharmaFlow on 2026-12-17.
 *
 * Only this file knows the request parameters and the JSON format:
 * - equipment_demand_query(): the query string sent to PharmaFlow;
 * - read_equipment_demand_body(): checks the JSON body and turns it into
 *   a plain map "department code => open and urgent orders".
 * The rest of MedAsset uses that map and never reads PharmaFlow JSON.
 */

declare(strict_types=1);

namespace MedAsset\Integration;

use const MedAsset\DEPARTMENT_CODE_PATTERN;

const EQUIPMENT_DEMAND_PATH = 'equipment-demand';
const EQUIPMENT_DEMAND_OPERATION = 'equipment-demand';

/**
 * Department codes that PharmaFlow confirmed it uses too. PharmaFlow only
 * lists departments with at least one open order, so one of these codes
 * missing from the answer means zero orders. Any other MedAsset
 * department (for example RAD) missing from the answer is unknown, not
 * zero.
 */
const PHARMAFLOW_DEPARTMENT_CODES = ['CARD', 'ED', 'ICU', 'ONC'];

/**
 * Query string of the request. Only the equipment type: without the
 * optional "department" parameter, PharmaFlow answers for every
 * department in one request.
 *
 * @return array{type: string}
 */
function equipment_demand_query(string $equipmentType): array
{
    return ['type' => $equipmentType];
}

/**
 * Checks the decoded JSON body and returns the open and urgent medication
 * orders by department code.
 *
 * Required: "type" equal to the requested type; "departments", a list of
 * objects with "code" (a department code, at most once), "open_orders"
 * (an integer, zero or more) and "urgent_orders" (an integer from zero to
 * open_orders); "total_open_orders", the sum of open_orders. Other fields
 * ("name", "medications", "counted_statuses", "generated_at") are not
 * used, and the order of the list does not matter.
 *
 * The codes of PHARMAFLOW_DEPARTMENT_CODES missing from the list are
 * added with zero orders. Other missing codes stay missing (unknown).
 *
 * @param array<string, mixed> $body
 * @return array<string, array{open_orders: int, urgent_orders: int}>|PharmaFlowFailure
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

    $orders = [];
    foreach ($departments as $entry) {
        $entry = is_array($entry) ? $entry : [];
        $code = $entry['code'] ?? null;
        $open = $entry['open_orders'] ?? null;
        $urgent = $entry['urgent_orders'] ?? null;
        if (!is_string($code) || preg_match(DEPARTMENT_CODE_PATTERN, $code) !== 1
            || array_key_exists($code, $orders)
            || !is_int($open) || $open < 0
            || !is_int($urgent) || $urgent < 0 || $urgent > $open) {
            return PharmaFlowFailure::InvalidResponse;
        }
        $orders[$code] = ['open_orders' => $open, 'urgent_orders' => $urgent];
    }

    $total = $body['total_open_orders'] ?? null;
    if (!is_int($total) || $total !== array_sum(array_column($orders, 'open_orders'))) {
        return PharmaFlowFailure::InvalidResponse;
    }

    foreach (PHARMAFLOW_DEPARTMENT_CODES as $code) {
        $orders[$code] ??= ['open_orders' => 0, 'urgent_orders' => 0];
    }

    return $orders;
}

/**
 * Asks PharmaFlow for the open medication orders that need equipment of
 * this type, for every department, in one request. Failures are logged
 * privately (except a missing configuration, which is a setup state).
 *
 * @return array<string, array{open_orders: int, urgent_orders: int}>|PharmaFlowFailure
 */
function fetch_equipment_demand(PharmaFlowSettings|PharmaFlowFailure $settings, string $equipmentType): array|PharmaFlowFailure
{
    if ($settings instanceof PharmaFlowFailure) {
        return $settings;
    }

    $body = pharmaflow_get_json($settings, EQUIPMENT_DEMAND_PATH, equipment_demand_query($equipmentType));
    $result = $body instanceof PharmaFlowFailure ? $body : read_equipment_demand_body($body, $equipmentType);
    if ($result instanceof PharmaFlowFailure) {
        log_pharmaflow_failure(EQUIPMENT_DEMAND_OPERATION, $result);
    }

    return $result;
}
