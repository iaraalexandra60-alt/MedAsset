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
use Throwable;

const OUTCOME_ASSIGNED = 'assigned';
const OUTCOME_STARTED = 'started';
const OUTCOME_COMPLETED = 'completed';
const OUTCOME_WORK_ORDER_NOT_FOUND = 'work_order_not_found';
const OUTCOME_INVALID_STATE = 'invalid_state';
const OUTCOME_BEFORE_REPORT = 'before_report';
const OUTCOME_NOT_ASSIGNED_TECHNICIAN = 'not_assigned_technician';
const OUTCOME_BEFORE_PREVIOUS_STEP = 'before_previous_step';
const OUTCOME_APPROVED = 'approved';
const OUTCOME_ALREADY_APPROVED = 'already_approved';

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

/**
 * Starts the intervention: "assigned" -> "in_progress", recording
 * started_at in the same statement. Only the assigned technician's
 * request updates the row, and only once.
 *
 * Returns an array with an "outcome" key and, when started, "started_at".
 */
function start_work_order_record(PDO $pdo, int $workOrderId, int $technicianId): array
{
    $update = $pdo->prepare(
        "UPDATE work_orders
         SET state = 'in_progress',
             started_at = now()
         WHERE id = :id
           AND state = 'assigned'
           AND started_at IS NULL
           AND assigned_technician_id = :technician_id
           AND assigned_at <= now()
         RETURNING started_at"
    );
    $update->execute(['id' => $workOrderId, 'technician_id' => $technicianId]);
    $startedAt = $update->fetchColumn();

    if ($startedAt !== false) {
        return ['outcome' => OUTCOME_STARTED, 'started_at' => $startedAt];
    }

    return ['outcome' => find_technician_transition_rejection($pdo, $workOrderId, $technicianId, 'assigned')];
}

/**
 * Completes the intervention: "in_progress" -> "completed", recording the
 * corrective actions and completed_at in the same statement. Approval
 * columns are not touched, so the work order stays pending.
 * Only the assigned technician's request updates the row, and only once.
 *
 * Returns an array with an "outcome" key and, when completed, "completed_at".
 */
function complete_work_order_record(PDO $pdo, int $workOrderId, int $technicianId, string $correctiveActions): array
{
    $update = $pdo->prepare(
        "UPDATE work_orders
         SET state = 'completed',
             corrective_actions = :corrective_actions,
             completed_at = now()
         WHERE id = :id
           AND state = 'in_progress'
           AND corrective_actions IS NULL
           AND completed_at IS NULL
           AND assigned_technician_id = :technician_id
           AND started_at <= now()
         RETURNING completed_at"
    );
    $update->execute([
        'id' => $workOrderId,
        'technician_id' => $technicianId,
        'corrective_actions' => $correctiveActions,
    ]);
    $completedAt = $update->fetchColumn();

    if ($completedAt !== false) {
        return ['outcome' => OUTCOME_COMPLETED, 'completed_at' => $completedAt];
    }

    return ['outcome' => find_technician_transition_rejection($pdo, $workOrderId, $technicianId, 'in_progress')];
}

/**
 * Explains why a technician transition updated no row, without changing
 * anything. Checked in this order: the work order exists; the user is its
 * assigned technician; it is in the expected state; otherwise the
 * previous step's timestamp is later than now.
 */
function find_technician_transition_rejection(
    PDO $pdo,
    int $workOrderId,
    int $technicianId,
    string $expectedState
): string {
    $check = $pdo->prepare('SELECT state, assigned_technician_id FROM work_orders WHERE id = :id');
    $check->execute(['id' => $workOrderId]);
    $current = $check->fetch();

    return match (true) {
        $current === false => OUTCOME_WORK_ORDER_NOT_FOUND,
        $current['assigned_technician_id'] !== $technicianId => OUTCOME_NOT_ASSIGNED_TECHNICIAN,
        $current['state'] !== $expectedState => OUTCOME_INVALID_STATE,
        default => OUTCOME_BEFORE_PREVIOUS_STEP,
    };
}

/**
 * Approves return to service for a completed work order, following the
 * equipment locking procedure (ARCHITECTURE.md section 5.1, D009):
 *
 * 1. READ COMMITTED transaction.
 * 2. Find the work order's equipment (this link never changes).
 * 3. Lock the equipment row first, the same lock used by fault report
 *    submission, so approval and a new report never interleave.
 * 4. In a later statement, record the manager and timestamp, only when
 *    state = 'completed' AND approved_at IS NULL (D012) and the
 *    completion is not later than now. The state stays "completed".
 * 5. Commit only if the approval was recorded; otherwise roll back.
 *
 * Returns an array with an "outcome" key and, when approved, "approved_at".
 */
function approve_work_order_record(PDO $pdo, int $workOrderId, int $managerId): array
{
    $pdo->beginTransaction();

    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $equipment = $pdo->prepare(
            'SELECT f.equipment_id
             FROM work_orders w
             JOIN fault_reports f ON f.id = w.fault_report_id
             WHERE w.id = :id'
        );
        $equipment->execute(['id' => $workOrderId]);
        $equipmentId = $equipment->fetchColumn();
        if ($equipmentId === false) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_WORK_ORDER_NOT_FOUND];
        }

        $pdo->prepare('SELECT id FROM equipment WHERE id = :id FOR UPDATE')
            ->execute(['id' => $equipmentId]);

        $update = $pdo->prepare(
            "UPDATE work_orders
             SET approved_by_manager_id = :manager_id,
                 approved_at = now()
             WHERE id = :id
               AND state = 'completed'
               AND approved_at IS NULL
               AND completed_at <= now()
             RETURNING approved_at"
        );
        $update->execute(['id' => $workOrderId, 'manager_id' => $managerId]);
        $approvedAt = $update->fetchColumn();

        if ($approvedAt === false) {
            $outcome = find_approval_rejection($pdo, $workOrderId);
            $pdo->rollBack();
            return ['outcome' => $outcome];
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return ['outcome' => OUTCOME_APPROVED, 'approved_at' => $approvedAt];
}

/**
 * Explains why an approval updated no row, without changing anything.
 */
function find_approval_rejection(PDO $pdo, int $workOrderId): string
{
    $check = $pdo->prepare('SELECT state, approved_at IS NOT NULL AS approved FROM work_orders WHERE id = :id');
    $check->execute(['id' => $workOrderId]);
    $current = $check->fetch();

    return match (true) {
        $current === false => OUTCOME_WORK_ORDER_NOT_FOUND,
        $current['state'] !== 'completed' => OUTCOME_INVALID_STATE,
        $current['approved'] === true => OUTCOME_ALREADY_APPROVED,
        default => OUTCOME_BEFORE_PREVIOUS_STEP,
    };
}

/**
 * Lists work orders for the work order screens (SPEC.md section 7.4),
 * newest report first, in one query. With $technicianId, only the work
 * orders assigned to that technician.
 *
 * @return list<array<string, mixed>>
 */
function list_work_orders(PDO $pdo, ?int $technicianId = null): array
{
    $sql = 'SELECT w.id, w.state, w.approved_at, w.assigned_technician_id,
                   e.id AS equipment_id, e.code AS equipment_code, e.name AS equipment_name,
                   technician.full_name AS technician,
                   f.submitted_at
            FROM work_orders w
            JOIN fault_reports f ON f.id = w.fault_report_id
            JOIN equipment e ON e.id = f.equipment_id
            LEFT JOIN users technician ON technician.id = w.assigned_technician_id';
    $parameters = [];
    if ($technicianId !== null) {
        $sql .= ' WHERE w.assigned_technician_id = :technician_id';
        $parameters['technician_id'] = $technicianId;
    }
    $sql .= ' ORDER BY f.submitted_at DESC, w.id DESC';

    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);

    return $statement->fetchAll();
}

/**
 * One work order with its equipment (including the derived pending
 * status), fault report and responsible users, or null.
 *
 * @return array<string, mixed>|null
 */
function find_work_order_details(PDO $pdo, int $workOrderId): ?array
{
    $statement = $pdo->prepare(
        'SELECT w.id, w.state, w.assigned_technician_id, w.assigned_at, w.started_at,
                w.corrective_actions, w.completed_at, w.approved_at,
                technician.full_name AS technician,
                assigner.full_name AS assigned_by,
                approver.full_name AS approved_by,
                f.id AS fault_report_id, f.description, f.submitted_at,
                ' . REPORTED_BY_SQL . ' AS reported_by,
                e.id AS equipment_id, e.code AS equipment_code, e.name AS equipment_name,
                d.name AS department, e.location, '
        . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ' AS equipment_has_pending_work_order
         FROM work_orders w
         JOIN fault_reports f ON f.id = w.fault_report_id
         JOIN users reporter ON reporter.id = f.reported_by_user_id
         ' . EXTERNAL_REPORT_JOIN_SQL . '
         JOIN equipment e ON e.id = f.equipment_id
         JOIN departments d ON d.code = e.department_code
         LEFT JOIN users technician ON technician.id = w.assigned_technician_id
         LEFT JOIN users assigner ON assigner.id = w.assigned_by_manager_id
         LEFT JOIN users approver ON approver.id = w.approved_by_manager_id
         WHERE w.id = :id'
    );
    $statement->execute(['id' => $workOrderId]);
    $details = $statement->fetch();

    return $details === false ? null : $details;
}
