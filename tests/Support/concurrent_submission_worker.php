<?php

/*
 * Worker process for FaultReportConcurrencyTest.
 *
 * Usage: php concurrent_submission_worker.php <user id> <equipment id> <application name>
 *
 * Opens its own connection to the test database (after the usual
 * configuration check), identifies itself with the given application
 * name so the test can observe it, submits one fault report and prints
 * the result as JSON. Timeouts guarantee it never waits forever.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;

[, $userId, $equipmentId, $applicationName] = $argv;

$pdo = open_test_database();
$pdo->exec("SET lock_timeout = '10s'");
$pdo->exec("SET statement_timeout = '20s'");
$pdo->prepare("SELECT set_config('application_name', :name, false)")->execute(['name' => $applicationName]);

$result = submit_fault_report($pdo, (int) $userId, (int) $equipmentId, 'Fictional concurrent fault report.');

echo json_encode([
    'successful' => $result->isSuccessful(),
    'error' => $result->error?->value,
    'fault_report_id' => $result->faultReportId,
    'work_order_id' => $result->workOrderId,
]);
