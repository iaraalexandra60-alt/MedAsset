<?php

/*
 * Work order persistence.
 *
 * Each lifecycle transition is a single UPDATE restricted to the
 * expected current state (ARCHITECTURE.md section 5.1). If a concurrent
 * request changed the row first, PostgreSQL re-checks the WHERE clause
 * after the row lock is released, the condition no longer holds, and
 * no row is updated. Recorded outcomes are therefore never overwritten.
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;

const OUTCOME_ASSIGNED = 'assigned';
const OUTCOME_WORK_ORDER_NOT_FOUND = 'work_order_not_found';
const OUTCOME_INVALID_STATE = 'invalid_state';
const OUTCOME_BEFORE_REPORT = 'before_report';

/**
 * Assigns an "open" work order: records the technician, the assigning
 * manager and the assignment time together, and sets the state to
 * "assigned".
 *
 * Only the work order row is locked (implicitly, by the UPDATE). No
 * equipment lock is needed, so the equipment-first lock order is kept.
 *
 * Returns an array with an "outcome" key (one of the OUTCOME_ constants)
 * and, when assigned, "assigned_at".
 */
function assign_work_order_record(PDO $pdo, int $workOrderId, int $technicianId, int $managerId): array
{
    $update = $pdo->prepare(
        "UPDATE work_orders w
         SET state = 'assigned',
             assigned_technician_id = :technician_id,
             assigned_by_manager_id = :manager_id,
             assigned_at = now()
         FROM fault_reports f
         WHERE w.id = :id
           AND f.id = w.fault_report_id
           AND w.state = 'open'
           AND w.assigned_at IS NULL
           AND f.submitted_at <= now()
         RETURNING w.assigned_at"
    );
    $update->execute([
        'id' => $workOrderId,
        'technician_id' => $technicianId,
        'manager_id' => $managerId,
    ]);
    $assignedAt = $update->fetchColumn();

    if ($assignedAt !== false) {
        return ['outcome' => OUTCOME_ASSIGNED, 'assigned_at' => $assignedAt];
    }

    // Nothing was updated: find out why, without changing anything.
    $check = $pdo->prepare(
        'SELECT w.state, f.submitted_at <= now() AS report_not_later
         FROM work_orders w
         JOIN fault_reports f ON f.id = w.fault_report_id
         WHERE w.id = :id'
    );
    $check->execute(['id' => $workOrderId]);
    $current = $check->fetch();

    return match (true) {
        $current === false => ['outcome' => OUTCOME_WORK_ORDER_NOT_FOUND],
        $current['state'] !== 'open' => ['outcome' => OUTCOME_INVALID_STATE],
        default => ['outcome' => OUTCOME_BEFORE_REPORT],
    };
}
