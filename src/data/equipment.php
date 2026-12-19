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
 * The single definition of "the equipment has a pending work order".
 * %s is replaced by the SQL expression that identifies the equipment.
 */
const PENDING_WORK_ORDER_EXISTS_SQL = 'EXISTS (
    SELECT 1
    FROM work_orders w
    JOIN fault_reports f ON f.id = w.fault_report_id
    WHERE f.equipment_id = %s
      AND w.approved_at IS NULL
)';

/**
 * True when the equipment has a pending work order.
 *
 * Inside the equipment locking procedure (D009), call it as a separate
 * statement after locking the equipment row.
 */
function has_pending_work_order(PDO $pdo, int $equipmentId): bool
{
    $statement = $pdo->prepare('SELECT ' . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, ':equipment_id'));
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

/**
 * Lists all equipment with its pending status, in one query (no extra
 * query per equipment item), ordered by code.
 *
 * @return list<array{id: int, code: string, name: string, department: string, location: string, has_pending_work_order: bool}>
 */
function list_equipment_with_pending_status(PDO $pdo): array
{
    return $pdo->query(
        'SELECT e.id, e.code, e.name, d.name AS department, e.location, '
        . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ' AS has_pending_work_order
         FROM equipment e
         JOIN departments d ON d.code = e.department_code
         ORDER BY e.code'
    )->fetchAll();
}

/**
 * Returns one equipment item with its pending status, or null.
 *
 * @return array{id: int, code: string, name: string, department: string, location: string, has_pending_work_order: bool}|null
 */
function find_equipment_with_pending_status(PDO $pdo, int $equipmentId): ?array
{
    $statement = $pdo->prepare(
        'SELECT e.id, e.code, e.name, d.name AS department, e.location, '
        . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ' AS has_pending_work_order
         FROM equipment e
         JOIN departments d ON d.code = e.department_code
         WHERE e.id = :id'
    );
    $statement->execute(['id' => $equipmentId]);
    $equipment = $statement->fetch();

    return $equipment === false ? null : $equipment;
}

/**
 * Returns the department with this code (exact match), or null.
 *
 * @return array{code: string, name: string}|null
 */
function find_department(PDO $pdo, string $code): ?array
{
    $statement = $pdo->prepare('SELECT code, name FROM departments WHERE code = :code');
    $statement->execute(['code' => $code]);
    $department = $statement->fetch();

    return $department === false ? null : $department;
}

/**
 * Lists the equipment of one department, optionally of one type, with
 * its pending status, in one query ordered by code. The pending status
 * uses the same rule as the inventory (PENDING_WORK_ORDER_EXISTS_SQL).
 *
 * @return list<array{code: string, name: string, location: string, department_code: string, department_name: string, equipment_type: string, has_pending_work_order: bool}>
 */
function list_department_equipment_with_pending_status(PDO $pdo, string $departmentCode, ?string $equipmentType): array
{
    $parameters = ['department_code' => $departmentCode];
    $typeCondition = '';
    if ($equipmentType !== null) {
        $typeCondition = ' AND e.equipment_type = :equipment_type';
        $parameters['equipment_type'] = $equipmentType;
    }

    $statement = $pdo->prepare(
        'SELECT e.code, e.name, e.location, e.department_code, d.name AS department_name, e.equipment_type, '
        . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ' AS has_pending_work_order
         FROM equipment e
         JOIN departments d ON d.code = e.department_code
         WHERE e.department_code = :department_code' . $typeCondition . '
         ORDER BY e.code'
    );
    $statement->execute($parameters);

    return $statement->fetchAll();
}

/**
 * Every department with its number of equipment items of one type and
 * how many of them are available (no pending work order, same rule as
 * the inventory), in one query ordered by department name. Departments
 * without items of the type are included with zero counts.
 *
 * @return list<array{code: string, name: string, total: int, available: int}>
 */
function count_department_equipment_by_type(PDO $pdo, string $equipmentType): array
{
    $statement = $pdo->prepare(
        'SELECT d.code, d.name, count(e.id) AS total,
                count(e.id) FILTER (WHERE NOT ' . sprintf(PENDING_WORK_ORDER_EXISTS_SQL, 'e.id') . ') AS available
         FROM departments d
         LEFT JOIN equipment e ON e.department_code = d.code AND e.equipment_type = :equipment_type
         GROUP BY d.code, d.name
         ORDER BY d.name'
    );
    $statement->execute(['equipment_type' => $equipmentType]);

    return array_map(
        fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'total' => (int) $row['total'],
            'available' => (int) $row['available'],
        ],
        $statement->fetchAll()
    );
}

/**
 * The maintenance history of an equipment item (SPEC.md section 7.2):
 * each fault report with its work order and the users responsible for
 * each step, newest first, in one query.
 *
 * @return list<array<string, mixed>>
 */
function list_equipment_history(PDO $pdo, int $equipmentId): array
{
    $statement = $pdo->prepare(
        'SELECT f.id AS fault_report_id,
                f.description,
                f.submitted_at,
                ' . REPORTED_BY_SQL . ' AS reported_by,
                w.id AS work_order_id,
                w.state,
                w.assigned_technician_id,
                w.assigned_at,
                technician.full_name AS technician,
                assigner.full_name AS assigned_by,
                w.started_at,
                w.corrective_actions,
                w.completed_at,
                approver.full_name AS approved_by,
                w.approved_at
         FROM fault_reports f
         JOIN users reporter ON reporter.id = f.reported_by_user_id
         ' . EXTERNAL_REPORT_JOIN_SQL . '
         LEFT JOIN work_orders w ON w.fault_report_id = f.id
         LEFT JOIN users technician ON technician.id = w.assigned_technician_id
         LEFT JOIN users assigner ON assigner.id = w.assigned_by_manager_id
         LEFT JOIN users approver ON approver.id = w.approved_by_manager_id
         WHERE f.equipment_id = :equipment_id
         ORDER BY f.submitted_at DESC, f.id DESC'
    );
    $statement->execute(['equipment_id' => $equipmentId]);

    return $statement->fetchAll();
}
