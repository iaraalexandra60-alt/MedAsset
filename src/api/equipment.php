<?php

/*
 * GET /api/v1/equipment (D021, D025) - PROVISIONAL CONTRACT.
 *
 * The JSON format is not agreed with PharmaFlow yet (API.md). It is kept
 * in two small functions so it can change without touching the business
 * rules:
 * - read_equipment_query(): which query parameters are accepted;
 * - equipment_response_body(): the JSON body of a successful response.
 * The rules (department, type, availability, counts) stay in
 * department_equipment() in src/equipment.php.
 */

declare(strict_types=1);

namespace MedAsset\Api;

use MedAsset\Availability;
use MedAsset\DepartmentEquipment;
use MedAsset\EquipmentQueryError;

use function MedAsset\department_equipment;

use const MedAsset\DEPARTMENT_CODE_PATTERN;

/** Accepted query parameters; any other parameter is rejected. */
const EQUIPMENT_QUERY_PARAMETERS = ['department', 'type'];

/** Shape of a type identifier; the list of known types is checked later. */
const EQUIPMENT_TYPE_FORMAT = '/^[a-z_]{1,40}$/';

/**
 * Validates the query string: "department" (required, a department code)
 * and "type" (optional, an equipment type identifier). Unknown, repeated
 * (array) or malformed parameters give invalid_parameter. Whether the
 * department and type exist is checked by the business query.
 *
 * @param array<string, mixed> $query
 * @return array{department: string, type: ?string}|ApiError
 */
function read_equipment_query(array $query): array|ApiError
{
    if (array_diff(array_keys($query), EQUIPMENT_QUERY_PARAMETERS) !== []) {
        return ApiError::InvalidParameter;
    }

    $department = $query['department'] ?? null;
    if (!is_string($department) || preg_match(DEPARTMENT_CODE_PATTERN, $department) !== 1) {
        return ApiError::InvalidParameter;
    }

    $type = $query['type'] ?? null;
    if ($type !== null && (!is_string($type) || preg_match(EQUIPMENT_TYPE_FORMAT, $type) !== 1)) {
        return ApiError::InvalidParameter;
    }

    return ['department' => $department, 'type' => $type];
}

/**
 * JSON body of a successful response (provisional contract).
 *
 * @return array<string, mixed>
 */
function equipment_response_body(DepartmentEquipment $result): array
{
    return [
        'department' => ['code' => $result->departmentCode, 'name' => $result->departmentName],
        'type' => $result->equipmentType,
        'counts' => [
            'total' => $result->total(),
            'available' => $result->availableCount(),
            'unavailable' => $result->unavailableCount(),
        ],
        'equipment' => array_map(
            fn (array $item): array => [
                'code' => $item['code'],
                'name' => $item['name'],
                'type' => $item['equipment_type'],
                'department' => $item['department_code'],
                'location' => $item['location'],
                'available' => $item['availability'] === Availability::Available,
            ],
            $result->items
        ),
    ];
}

function equipment_query_error(EquipmentQueryError $error): ApiError
{
    return match ($error) {
        EquipmentQueryError::UnknownDepartment => ApiError::UnknownDepartment,
        EquipmentQueryError::UnknownEquipmentType => ApiError::UnknownEquipmentType,
    };
}

/**
 * GET /api/v1/equipment?department=<code>[&type=<type>]
 */
function show_equipment(callable $openDatabase, string $client): void
{
    $query = read_equipment_query($_GET);
    if ($query instanceof ApiError) {
        send_error($query);
        return;
    }

    $result = department_equipment($openDatabase(), $query['department'], $query['type']);
    if (!$result->isSuccessful()) {
        send_error(equipment_query_error($result->error));
        return;
    }

    send_json(equipment_response_body($result));
}
