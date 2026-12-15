<?php

/*
 * Dashboard queries (SPEC.md section 7.5). All figures use all stored
 * records, computed with aggregate queries (no query per equipment item
 * or work order).
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;

/**
 * Counts and indicator inputs in one query.
 *
 * - available_equipment / unavailable_equipment: equipment without / with
 *   a pending work order (approved_at IS NULL), using the shared definition.
 * - open_work_orders: state "open". ongoing_work_orders: state "in_progress".
 * - mtta_seconds: average of assigned_at - submitted_at over assigned work
 *   orders; null when none.
 * - downtime_seconds: average of approved_at - submitted_at over approved
 *   work orders; null when none.
 * - completed_work_orders: work orders in state "completed" (approved or not).
 * - complete_records: those with a linked fault report, an assigned
 *   technician, non-empty corrective actions and a completion timestamp.
 *
 * @return array<string, int|float|null>
 */
function fetch_dashboard_figures(PDO $pdo): array
{
    $row = $pdo->query(
        'SELECT
             (SELECT count(*) FROM equipment e WHERE NOT ' . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ') AS available_equipment,
             (SELECT count(*) FROM equipment e WHERE ' . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ') AS unavailable_equipment,
             (SELECT count(*) FROM work_orders WHERE state = \'open\') AS open_work_orders,
             (SELECT count(*) FROM work_orders WHERE state = \'in_progress\') AS ongoing_work_orders,
             (SELECT extract(epoch FROM avg(w.assigned_at - f.submitted_at))
                FROM work_orders w JOIN fault_reports f ON f.id = w.fault_report_id
               WHERE w.assigned_at IS NOT NULL) AS mtta_seconds,
             (SELECT extract(epoch FROM avg(w.approved_at - f.submitted_at))
                FROM work_orders w JOIN fault_reports f ON f.id = w.fault_report_id
               WHERE w.approved_at IS NOT NULL) AS downtime_seconds,
             (SELECT count(*) FROM work_orders WHERE state = \'completed\') AS completed_work_orders,
             (SELECT count(*)
                FROM work_orders w JOIN fault_reports f ON f.id = w.fault_report_id
               WHERE w.state = \'completed\'
                 AND w.assigned_technician_id IS NOT NULL
                 AND w.corrective_actions ~ \'[^[:space:]]\'
                 AND w.completed_at IS NOT NULL) AS complete_records'
    )->fetch();

    return [
        'available_equipment' => (int) $row['available_equipment'],
        'unavailable_equipment' => (int) $row['unavailable_equipment'],
        'open_work_orders' => (int) $row['open_work_orders'],
        'ongoing_work_orders' => (int) $row['ongoing_work_orders'],
        'mtta_seconds' => $row['mtta_seconds'] === null ? null : (float) $row['mtta_seconds'],
        'downtime_seconds' => $row['downtime_seconds'] === null ? null : (float) $row['downtime_seconds'],
        'completed_work_orders' => (int) $row['completed_work_orders'],
        'complete_records' => (int) $row['complete_records'],
    ];
}

/**
 * The most recent fault reports by submission timestamp; ties are broken
 * by the higher report id, so the order is deterministic.
 *
 * @return list<array{fault_report_id: int, equipment_id: int, equipment_code: string, equipment_name: string, department: string}>
 */
function list_recent_fault_reports(PDO $pdo, int $limit): array
{
    $statement = $pdo->prepare(
        'SELECT f.id AS fault_report_id, e.id AS equipment_id, e.code AS equipment_code,
                e.name AS equipment_name, d.name AS department
         FROM fault_reports f
         JOIN equipment e ON e.id = f.equipment_id
         JOIN departments d ON d.code = e.department_code
         ORDER BY f.submitted_at DESC, f.id DESC
         LIMIT :limit'
    );
    $statement->bindValue('limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}
