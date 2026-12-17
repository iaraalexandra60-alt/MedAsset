<?php

/*
 * Worker process for the concurrency tests (see ConcurrentWorkers).
 *
 * Usage: php concurrent_worker.php <operation> <application name> <arguments...>
 *
 *   submit_fault_report <user id> <equipment id>
 *   assign_work_order   <manager id> <work order id> <technician id>
 *   start_intervention  <technician id> <work order id>
 *   complete_work_order <technician id> <work order id> <corrective actions>
 *   approve_work_order  <manager id> <work order id>
 *
 * Opens its own connection to the test database (after the usual
 * configuration check), identifies itself with the application name so
 * the test can observe it, runs one operation and prints the result as
 * JSON. Lock and statement timeouts guarantee it never waits forever.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\start_intervention;
use function MedAsset\submit_external_fault_report;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

[, $operation, $applicationName] = $argv;
$rawArguments = array_slice($argv, 3);
$arguments = array_map('intval', $rawArguments);

$pdo = open_test_database();
$pdo->exec("SET lock_timeout = '10s'");
$pdo->exec("SET statement_timeout = '20s'");
$pdo->prepare("SELECT set_config('application_name', :name, false)")->execute(['name' => $applicationName]);

$output = match ($operation) {
    'submit_fault_report' => (function () use ($pdo, $arguments): array {
        [$userId, $equipmentId] = $arguments;
        $result = submit_fault_report($pdo, $userId, $equipmentId, 'Fictional concurrent fault report.');
        return [
            'successful' => $result->isSuccessful(),
            'error' => $result->error?->value,
            'fault_report_id' => $result->faultReportId,
            'work_order_id' => $result->workOrderId,
        ];
    })(),
    'assign_work_order' => (function () use ($pdo, $arguments): array {
        [$managerId, $workOrderId, $technicianId] = $arguments;
        $result = assign_work_order($pdo, $managerId, $workOrderId, $technicianId);
        return [
            'successful' => $result->isSuccessful(),
            'error' => $result->error?->value,
            'manager_id' => $managerId,
            'technician_id' => $technicianId,
            'assigned_at' => $result->recordedAt?->format('Y-m-d H:i:s.uP'),
        ];
    })(),
    'start_intervention' => (function () use ($pdo, $arguments): array {
        [$technicianId, $workOrderId] = $arguments;
        $result = start_intervention($pdo, $technicianId, $workOrderId);
        return [
            'successful' => $result->isSuccessful(),
            'error' => $result->error?->value,
            'started_at' => $result->recordedAt?->format('Y-m-d H:i:s.uP'),
        ];
    })(),
    'complete_work_order' => (function () use ($pdo, $arguments, $rawArguments): array {
        [$technicianId, $workOrderId] = $arguments;
        $correctiveActions = $rawArguments[2];
        $result = complete_work_order($pdo, $technicianId, $workOrderId, $correctiveActions);
        return [
            'successful' => $result->isSuccessful(),
            'error' => $result->error?->value,
            'corrective_actions' => $correctiveActions,
            'completed_at' => $result->recordedAt?->format('Y-m-d H:i:s.uP'),
        ];
    })(),
    'approve_work_order' => (function () use ($pdo, $arguments): array {
        [$managerId, $workOrderId] = $arguments;
        $result = approve_work_order($pdo, $managerId, $workOrderId);
        return [
            'successful' => $result->isSuccessful(),
            'error' => $result->error?->value,
            'manager_id' => $managerId,
            'approved_at' => $result->recordedAt?->format('Y-m-d H:i:s.uP'),
        ];
    })(),
    'submit_external_fault_report' => (function () use ($pdo, $rawArguments): array {
        [$client, $idempotencyKey, $equipmentCode, $department] = $rawArguments;
        $result = submit_external_fault_report($pdo, $client, $idempotencyKey, [
            'equipment_code' => $equipmentCode,
            'department' => $department,
            'description' => 'Fictional concurrent external fault report.',
            'reported_by' => ['id' => 'PF-fictional-1', 'name' => 'Fictional Nurse', 'role' => 'nurse'],
        ]);
        return [
            'successful' => $result->isSuccessful(),
            'replayed' => $result->replayed,
            'error' => $result->error?->value,
            'fault_report_id' => $result->report['fault_report_id'] ?? null,
            'work_order_id' => $result->report['work_order_id'] ?? null,
        ];
    })(),
};

echo json_encode($output);
