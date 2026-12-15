<?php

/*
 * Fault report persistence.
 *
 * create_fault_report_with_work_order() is the only code path that
 * creates fault reports and work orders. It implements the equipment
 * locking procedure of ARCHITECTURE.md section 5.1 (decision D009).
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;
use Throwable;

const OUTCOME_CREATED = 'created';
const OUTCOME_EQUIPMENT_NOT_FOUND = 'equipment_not_found';
const OUTCOME_PENDING_WORK_ORDER = 'pending_work_order';

/**
 * Creates a fault report and its "open" work order in one transaction,
 * unless the equipment does not exist or already has a pending work order.
 *
 * Returns an array with an "outcome" key (one of the OUTCOME_ constants).
 * When created, it also contains fault_report_id, work_order_id,
 * submitted_at, equipment_code and equipment_name.
 *
 * Database errors are rethrown after the transaction is rolled back,
 * so no partial data is ever committed.
 */
function create_fault_report_with_work_order(
    PDO $pdo,
    int $equipmentId,
    int $reportedByUserId,
    string $description
): array {
    $pdo->beginTransaction();

    try {
        // 1. READ COMMITTED: each statement sees data committed before
        //    that statement starts. Must be the first statement.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

        // 2. Lock the equipment row. A concurrent submission for the same
        //    equipment waits here until this transaction ends.
        $lock = $pdo->prepare('SELECT code, name FROM equipment WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $equipmentId]);
        $equipment = $lock->fetch();
        if ($equipment === false) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_EQUIPMENT_NOT_FOUND];
        }

        // 3. A later, separate statement: it sees any work order committed
        //    (or approval recorded) by a transaction that held the lock
        //    before us. Pending means not yet approved (SPEC.md 5.7).
        if (has_pending_work_order($pdo, $equipmentId)) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_PENDING_WORK_ORDER];
        }

        // 4. Create the report and its work order.
        $report = $pdo->prepare(
            'INSERT INTO fault_reports (equipment_id, reported_by_user_id, description)
             VALUES (:equipment_id, :user_id, :description)
             RETURNING id, submitted_at'
        );
        $report->execute([
            'equipment_id' => $equipmentId,
            'user_id' => $reportedByUserId,
            'description' => $description,
        ]);
        $createdReport = $report->fetch();

        $workOrder = $pdo->prepare(
            "INSERT INTO work_orders (fault_report_id, state)
             VALUES (:fault_report_id, 'open')
             RETURNING id"
        );
        $workOrder->execute(['fault_report_id' => $createdReport['id']]);
        $workOrderId = $workOrder->fetchColumn();

        // 5. Commit only when both records exist.
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'outcome' => OUTCOME_CREATED,
        'fault_report_id' => (int) $createdReport['id'],
        'work_order_id' => (int) $workOrderId,
        'submitted_at' => $createdReport['submitted_at'],
        'equipment_code' => $equipment['code'],
        'equipment_name' => $equipment['name'],
    ];
}

/**
 * The data shown on a fault report confirmation, or null.
 *
 * @return array{fault_report_id: int, submitted_at: string, reported_by_user_id: int, work_order_id: int, equipment_id: int, code: string, name: string, department: string, location: string}|null
 */
function find_fault_report_confirmation(PDO $pdo, int $faultReportId): ?array
{
    $statement = $pdo->prepare(
        'SELECT f.id AS fault_report_id, f.submitted_at, f.reported_by_user_id,
                w.id AS work_order_id,
                e.id AS equipment_id, e.code, e.name, d.name AS department, e.location
         FROM fault_reports f
         JOIN work_orders w ON w.fault_report_id = f.id
         JOIN equipment e ON e.id = f.equipment_id
         JOIN departments d ON d.code = e.department_code
         WHERE f.id = :id'
    );
    $statement->execute(['id' => $faultReportId]);
    $confirmation = $statement->fetch();

    return $confirmation === false ? null : $confirmation;
}
