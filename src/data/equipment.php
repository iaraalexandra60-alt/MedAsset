<?php

/*
 * Equipment queries.
 *
 * Availability is derived, never stored (SPEC.md sections 5.7 and 6.2):
 * an equipment item is unavailable while one of its work orders is
 * pending, that is, not yet approved (approved_at IS NULL).
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;

/**
 * True when the equipment has a pending work order.
 *
 * Inside the equipment locking procedure (D009), call it as a separate
 * statement after locking the equipment row.
 */
function has_pending_work_order(PDO $pdo, int $equipmentId): bool
{
    $statement = $pdo->prepare(
        'SELECT EXISTS (
             SELECT 1
             FROM work_orders w
             JOIN fault_reports f ON f.id = w.fault_report_id
             WHERE f.equipment_id = :equipment_id
               AND w.approved_at IS NULL
         )'
    );
    $statement->execute(['equipment_id' => $equipmentId]);

    return $statement->fetchColumn() === true;
}

/**
 * Returns whether the equipment has a pending work order, or null when
 * the equipment does not exist.
 */
function find_equipment_pending_status(PDO $pdo, int $equipmentId): ?bool
{
    $statement = $pdo->prepare('SELECT 1 FROM equipment WHERE id = :id');
    $statement->execute(['id' => $equipmentId]);
    if ($statement->fetchColumn() === false) {
        return null;
    }

    return has_pending_work_order($pdo, $equipmentId);
}
