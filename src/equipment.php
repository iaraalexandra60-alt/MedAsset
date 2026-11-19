<?php

/*
 * Equipment availability (SPEC.md sections 5.7, 6.2 and 7.2).
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use function MedAsset\Data\find_equipment_pending_status;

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
