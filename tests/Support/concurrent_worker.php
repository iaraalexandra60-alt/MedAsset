<?php

/*
 * Worker process for the concurrency tests (see ConcurrentWorkers).
 *
 * Usage: php concurrent_worker.php <operation> <application name> <arguments...>
 *
 *   submit_fault_report <user id> <equipment id>
 *   assign_work_order   <manager id> <work order id> <technician id>
 *
 * Opens its own connection to the test database (after the usual
 * configuration check), identifies itself with the application name so
 * the test can observe it, runs one operation and prints the result as
 * JSON. Lock and statement timeouts guarantee it never waits forever.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

use function MedAsset\assign_work_order;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

[, $operation, $applicationName] = $argv;
$arguments = array_map('intval', array_slice($argv, 3));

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
};

echo json_encode($output);
