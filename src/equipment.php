<?php

/*
 * Equipment availability (SPEC.md sections 5.7, 6.2 and 7.2).
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use function MedAsset\Data\find_equipment_pending_status;
use function MedAsset\Data\list_equipment_with_pending_status;

/**
 * Derived equipment availability. The values are the interface labels.
 */
enum Availability: string
{
    case Available = 'Available';
    case Unavailable = 'Unavailable';
}

/**
 * Unavailable while a pending work order exists (including a completed
 * one awaiting approval); Available otherwise. Null if the equipment
 * does not exist.
 */
function equipment_availability(PDO $pdo, int $equipmentId): ?Availability
{
    $pending = find_equipment_pending_status($pdo, $equipmentId);

    return match ($pending) {
        null => null,
        true => Availability::Unavailable,
        false => Availability::Available,
    };
}

/**
 * The equipment inventory (SPEC.md section 7.2): code, name, department,
 * location and derived availability for every equipment item.
 *
 * @return list<array{id: int, code: string, name: string, department: string, location: string, availability: Availability}>
 */
function list_inventory(PDO $pdo): array
{
    return array_map(
        fn (array $item): array => [
            'id' => $item['id'],
            'code' => $item['code'],
            'name' => $item['name'],
            'department' => $item['department'],
            'location' => $item['location'],
            'availability' => $item['has_pending_work_order'] ? Availability::Unavailable : Availability::Available,
        ],
        list_equipment_with_pending_status($pdo)
    );
}
