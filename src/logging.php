<?php

/*
 * Private logging of unexpected technical failures (ARCHITECTURE.md
 * section 8: no public error display, private error logging).
 *
 * Only technical failures are logged (for example, a database error).
 * Validation errors, access refusals and state conflicts are normal
 * outcomes shown to the user and are not logged.
 */

declare(strict_types=1);

namespace MedAsset;

use PDOException;
use Throwable;

/**
 * Writes one line to PHP's error log (configured by the server, outside
 * the public folder) describing an unexpected technical failure.
 *
 * The line contains only the operation name (a fixed string chosen by
 * the code), the exception class, the SQLSTATE of database errors, and
 * the file and line relative to the project. It never contains the
 * exception message, stack trace or arguments: database messages can
 * include row values (for example, "Failing row contains ..."), such as
 * form text or password hashes.
 */
function log_technical_failure(string $operation, Throwable $exception): void
{
    $sqlState = $exception instanceof PDOException ? ($exception->errorInfo[0] ?? null) : null;
    $sqlStatePart = is_string($sqlState) && preg_match('/^[0-9A-Z]{5}$/', $sqlState) === 1
        ? " sqlstate={$sqlState}"
        : '';

    // File path relative to the project root, with "/" separators.
    $projectRoot = str_replace('\\', '/', dirname(__DIR__)) . '/';
    $file = str_replace('\\', '/', $exception->getFile());
    if (str_starts_with($file, $projectRoot)) {
        $file = substr($file, strlen($projectRoot));
    }

    error_log(sprintf(
        'MedAsset technical failure: operation=%s exception=%s%s at %s:%d',
        preg_replace('/[^a-z0-9_ -]/i', '', $operation),
        $exception::class,
        $sqlStatePart,
        $file,
        $exception->getLine()
    ));
}
