<?php

/*
 * POST /api/v1/fault-reports (D028) - CANDIDATE CONTRACT, API.md section 7,
 * following E2 of PharmaFlow's docs/INTEGRATION_SPEC.md; not confirmed
 * with PharmaFlow yet.
 *
 * Only this file knows the HTTP side (headers, body size, JSON, status
 * codes and response fields); the rules are in
 * submit_external_fault_report() (src/external_fault_reports.php).
 * The router has already checked the key and the client's permission.
 */

declare(strict_types=1);

namespace MedAsset\Api;

use MedAsset\ExternalFaultReportError;
use MedAsset\ExternalFaultReportResult;

use function MedAsset\submit_external_fault_report;

const FAULT_REPORT_MAX_BODY_BYTES = 16384;

/**
 * The JSON response of a created or replayed report (201 / 200).
 *
 * @return array<string, mixed>
 */
function fault_report_response_body(ExternalFaultReportResult $result): array
{
    $report = $result->report;

    return [
        'fault_report_id' => $report['fault_report_id'],
        'work_order_id' => $report['work_order_id'],
        'work_order_state' => $report['work_order_state'],
        'created_at' => $report['submitted_at']->format(DATE_ATOM),
        'equipment' => [
            'code' => $report['equipment_code'],
            'name' => $report['equipment_name'],
            'department' => $report['department_code'],
        ],
    ];
}

function fault_report_api_error(ExternalFaultReportError $error): ApiError
{
    return match ($error) {
        ExternalFaultReportError::NotAllowed => ApiError::Forbidden,
        ExternalFaultReportError::InvalidIdempotencyKey => ApiError::InvalidParameter,
        ExternalFaultReportError::InvalidRequest, ExternalFaultReportError::WrongDepartment => ApiError::ValidationFailed,
        ExternalFaultReportError::EquipmentNotFound => ApiError::UnknownEquipment,
        ExternalFaultReportError::EquipmentUnavailable => ApiError::EquipmentUnavailable,
        ExternalFaultReportError::IdempotencyConflict => ApiError::IdempotencyKeyReused,
        ExternalFaultReportError::SaveFailed => ApiError::InternalError,
    };
}

/**
 * Reads the JSON body: application/json, at most 16 KiB, valid JSON.
 * Returns the decoded value or the error to send.
 */
function read_json_body(): mixed
{
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (preg_match('#^application/json\s*(;|$)#i', $contentType) !== 1) {
        return ApiError::UnsupportedMediaType;
    }
    $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (is_numeric($declared) && (int) $declared > FAULT_REPORT_MAX_BODY_BYTES) {
        return ApiError::PayloadTooLarge;
    }
    $raw = file_get_contents('php://input', false, null, 0, FAULT_REPORT_MAX_BODY_BYTES + 1);
    if ($raw === false || strlen($raw) > FAULT_REPORT_MAX_BODY_BYTES) {
        return ApiError::PayloadTooLarge;
    }
    try {
        return json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return ApiError::InvalidParameter;
    }
}

/**
 * POST /api/v1/fault-reports
 *
 * 201: created; 200 with the original body and "Idempotent-Replayed:
 * true": same Idempotency-Key and same request (nothing new created).
 */
function create_fault_report(callable $openDatabase, string $client): void
{
    $body = read_json_body();
    if ($body instanceof ApiError) {
        send_error($body, $body === ApiError::InvalidParameter ? 'The request body is not valid JSON.' : null);
        return;
    }

    $result = submit_external_fault_report($openDatabase(), $client, $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null, $body);
    if (!$result->isSuccessful()) {
        $error = fault_report_api_error($result->error);
        $message = match ($result->error) {
            ExternalFaultReportError::InvalidIdempotencyKey => 'A valid Idempotency-Key header is required (8-100 characters: letters, digits, ".", "_", ":", "-").',
            ExternalFaultReportError::WrongDepartment => 'The equipment does not belong to the department of the reporting user.',
            default => null,
        };
        send_error($error, $message, $result->invalidFields);
        return;
    }

    if ($result->replayed) {
        header('Idempotent-Replayed: true');
    }
    send_json(fault_report_response_body($result), $result->replayed ? 200 : 201);
}
