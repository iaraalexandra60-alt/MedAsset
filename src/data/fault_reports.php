<?php

/*
 * Fault report persistence.
 *
 * create_fault_report_with_work_order() (web form) and
 * create_external_fault_report() (API, D028) are the only code paths that
 * create fault reports and work orders. Both follow the equipment locking
 * procedure of ARCHITECTURE.md section 5.1 (decision D009) through the
 * same helpers: lock_equipment_for_report() and
 * insert_report_with_open_work_order().
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;
use RuntimeException;
use Throwable;

const OUTCOME_CREATED = 'created';
const OUTCOME_EQUIPMENT_NOT_FOUND = 'equipment_not_found';
const OUTCOME_PENDING_WORK_ORDER = 'pending_work_order';
/** API only (D028): same idempotency key, same request: original result. */
const OUTCOME_REPLAYED = 'replayed';
/** API only: same idempotency key with a different request. */
const OUTCOME_IDEMPOTENCY_CONFLICT = 'idempotency_conflict';
/** API only: the equipment belongs to another department. */
const OUTCOME_WRONG_DEPARTMENT = 'wrong_department';

/**
 * Reporter columns of a fault report (alias f, reporter = users, x = LEFT
 * JOIN external_fault_reports): reported_by is the MedAsset user (for a
 * report received through the API, the client's technical account, for
 * example "PharmaFlow"); external_reporter and external_department are
 * the user of the external application and its department, or NULL for
 * an internal report (D028). Needs migration 002.
 */
const REPORTED_BY_SQL = "reporter.full_name AS reported_by,
                x.reporter_name AS external_reporter,
                x.department_code AS external_department";
const EXTERNAL_REPORT_JOIN_SQL = 'LEFT JOIN external_fault_reports x ON x.fault_report_id = f.id';

/** Stored instead of a password hash: no password can ever match it. */
const EXTERNAL_ACCOUNT_PASSWORD_HASH = '!external-system-account-without-sign-in';

/**
 * Serialises every request that uses the same idempotency key of the same
 * client, whatever its equipment, until the transaction ends.
 */
const IDEMPOTENCY_LOCK_SQL = "SELECT pg_advisory_xact_lock(hashtextextended(:client || ':' || :idempotency_key, 280))";

/**
 * Locks the equipment row (step 2 of the locking procedure). Null when it
 * does not exist. Must run inside a READ COMMITTED transaction.
 *
 * @return array{code: string, name: string, department_code: string}|null
 */
function lock_equipment_for_report(PDO $pdo, int $equipmentId): ?array
{
    $lock = $pdo->prepare('SELECT code, name, department_code FROM equipment WHERE id = :id FOR UPDATE');
    $lock->execute(['id' => $equipmentId]);
    $equipment = $lock->fetch();

    return $equipment === false ? null : $equipment;
}

/**
 * Creates the fault report and its "open" work order (step 4). Runs
 * inside the caller's transaction, after the lock and the pending check.
 *
 * @return array{fault_report_id: int, work_order_id: int, submitted_at: string}
 */
function insert_report_with_open_work_order(PDO $pdo, int $equipmentId, int $reportedByUserId, string $description): array
{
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

    return [
        'fault_report_id' => (int) $createdReport['id'],
        'work_order_id' => (int) $workOrder->fetchColumn(),
        'submitted_at' => $createdReport['submitted_at'],
    ];
}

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
        $equipment = lock_equipment_for_report($pdo, $equipmentId);
        if ($equipment === null) {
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
        $created = insert_report_with_open_work_order($pdo, $equipmentId, $reportedByUserId, $description);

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
        'fault_report_id' => $created['fault_report_id'],
        'work_order_id' => $created['work_order_id'],
        'submitted_at' => $created['submitted_at'],
        'equipment_code' => $equipment['code'],
        'equipment_name' => $equipment['name'],
    ];
}

/**
 * The technical account of an API client (role external_system, D028),
 * created on first use. It never signs in: its stored value is not a
 * password hash, and sign-in refuses the role. Runs inside the caller's
 * transaction; a concurrent first use is resolved by ON CONFLICT.
 */
function ensure_external_account(PDO $pdo, string $client, string $displayName): int
{
    $username = 'external.' . $client;
    $pdo->prepare(
        "INSERT INTO users (username, full_name, role, password_hash)
         VALUES (:username, :full_name, 'external_system', :password_hash)
         ON CONFLICT (username) DO NOTHING"
    )->execute([
        'username' => $username,
        'full_name' => $displayName,
        'password_hash' => EXTERNAL_ACCOUNT_PASSWORD_HASH,
    ]);

    $account = $pdo->prepare('SELECT id, role FROM users WHERE username = :username');
    $account->execute(['username' => $username]);
    $row = $account->fetch();
    if ($row === false || $row['role'] !== 'external_system') {
        throw new RuntimeException('The technical account name of the API client is used by another user.');
    }

    return (int) $row['id'];
}

/**
 * The original result of an external report, by client and idempotency
 * key, or null. Built from the records created at that time (the work
 * order is reported as created, "open"), so a later change of the
 * equipment or of the work order does not change the replayed result.
 *
 * @return array{request_sha256: string, fault_report_id: int, work_order_id: int, submitted_at: string, equipment_code: string, equipment_name: string, department_code: string}|null
 */
function find_external_fault_report(PDO $pdo, string $client, string $idempotencyKey): ?array
{
    $statement = $pdo->prepare(
        'SELECT x.request_sha256, f.id AS fault_report_id, w.id AS work_order_id, f.submitted_at,
                e.code AS equipment_code, e.name AS equipment_name, x.department_code
         FROM external_fault_reports x
         JOIN fault_reports f ON f.id = x.fault_report_id
         JOIN work_orders w ON w.fault_report_id = f.id
         JOIN equipment e ON e.id = f.equipment_id
         WHERE x.client = :client AND x.idempotency_key = :idempotency_key'
    );
    $statement->execute(['client' => $client, 'idempotency_key' => $idempotencyKey]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }
    $row['fault_report_id'] = (int) $row['fault_report_id'];
    $row['work_order_id'] = (int) $row['work_order_id'];

    return $row;
}

/**
 * Fault report received through the API (D028), in one transaction:
 *  1. READ COMMITTED;
 *  2. advisory lock on (client, idempotency key): requests with the same
 *     key wait for each other, even for different equipment;
 *  3. key already used: the original result (same request) or a
 *     conflict (different request), without creating anything;
 *  4. equipment by code, locked (ARCHITECTURE.md section 5.1);
 *  5. department of the equipment equal to the declared one;
 *  6. no pending work order;
 *  7. technical account of the client, report, "open" work order and the
 *     external record (key, request hash, declared reporter);
 *  8. commit only when all of them exist.
 *
 * $request: client, idempotency_key, request_sha256, client_display_name,
 * equipment_code, department_code, description, reporter_id,
 * reporter_name, reporter_role (already validated by the caller).
 *
 * @param array<string, string> $request
 * @return array<string, mixed> "outcome" (OUTCOME_ constant) and, when
 *         created or replayed, the fields of find_external_fault_report()
 */
function create_external_fault_report(PDO $pdo, array $request): array
{
    $pdo->beginTransaction();

    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $pdo->prepare(IDEMPOTENCY_LOCK_SQL)->execute([
            'client' => $request['client'],
            'idempotency_key' => $request['idempotency_key'],
        ]);

        $existing = find_external_fault_report($pdo, $request['client'], $request['idempotency_key']);
        if ($existing !== null) {
            $pdo->rollBack();
            return hash_equals($existing['request_sha256'], $request['request_sha256'])
                ? ['outcome' => OUTCOME_REPLAYED] + $existing
                : ['outcome' => OUTCOME_IDEMPOTENCY_CONFLICT];
        }

        $find = $pdo->prepare('SELECT id FROM equipment WHERE code = :code');
        $find->execute(['code' => $request['equipment_code']]);
        $equipmentId = $find->fetchColumn();
        $equipment = $equipmentId === false ? null : lock_equipment_for_report($pdo, (int) $equipmentId);
        if ($equipment === null) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_EQUIPMENT_NOT_FOUND];
        }
        if ($equipment['department_code'] !== $request['department_code']) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_WRONG_DEPARTMENT];
        }
        if (has_pending_work_order($pdo, (int) $equipmentId)) {
            $pdo->rollBack();
            return ['outcome' => OUTCOME_PENDING_WORK_ORDER];
        }

        $accountId = ensure_external_account($pdo, $request['client'], $request['client_display_name']);
        $created = insert_report_with_open_work_order($pdo, (int) $equipmentId, $accountId, $request['description']);
        $pdo->prepare(
            'INSERT INTO external_fault_reports (fault_report_id, client, idempotency_key, request_sha256,
                 reporter_id, reporter_name, reporter_role, department_code)
             VALUES (:fault_report_id, :client, :idempotency_key, :request_sha256,
                 :reporter_id, :reporter_name, :reporter_role, :department_code)'
        )->execute([
            'fault_report_id' => $created['fault_report_id'],
            'client' => $request['client'],
            'idempotency_key' => $request['idempotency_key'],
            'request_sha256' => $request['request_sha256'],
            'reporter_id' => $request['reporter_id'],
            'reporter_name' => $request['reporter_name'],
            'reporter_role' => $request['reporter_role'],
            'department_code' => $request['department_code'],
        ]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'outcome' => OUTCOME_CREATED,
        'request_sha256' => $request['request_sha256'],
        'fault_report_id' => $created['fault_report_id'],
        'work_order_id' => $created['work_order_id'],
        'submitted_at' => $created['submitted_at'],
        'equipment_code' => $equipment['code'],
        'equipment_name' => $equipment['name'],
        'department_code' => $equipment['department_code'],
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
