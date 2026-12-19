<?php

/*
 * Fault reports received from an API client (D028, SPEC.md section 11.5),
 * POST /api/v1/fault-reports.
 *
 * Who may report: the AUTHENTICATED CLIENT (the API key), checked here
 * again with api_client_can(); never the role declared in the request.
 * The external user (username, role, department) is recorded as declared
 * by the client, for traceability only, and is not a MedAsset user.
 *
 * Idempotency: the client sends a key per report. The same key with the
 * same request returns the original result (even if the equipment or the
 * work order changed since); the same key with another request is
 * refused. See create_external_fault_report().
 *
 * CANDIDATE CONTRACT (API.md section 7): the request follows E2 of
 * PharmaFlow's docs/INTEGRATION_SPEC.md; it is not confirmed with
 * PharmaFlow yet. The formats of the external user are therefore kept
 * in the constants below, easy to adapt.
 */

declare(strict_types=1);

namespace MedAsset;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

use function MedAsset\Api\api_client_can;
use function MedAsset\Data\create_external_fault_report;

use const MedAsset\Api\API_PERMISSION_REPORT_FAULTS;
use const MedAsset\Data\OUTCOME_CREATED;
use const MedAsset\Data\OUTCOME_EQUIPMENT_NOT_FOUND;
use const MedAsset\Data\OUTCOME_IDEMPOTENCY_CONFLICT;
use const MedAsset\Data\OUTCOME_PENDING_WORK_ORDER;
use const MedAsset\Data\OUTCOME_REPLAYED;
use const MedAsset\Data\OUTCOME_WRONG_DEPARTMENT;

/**
 * Name of the technical account of each client (users.full_name); the
 * reports show "<username> (<department>) via <name>".
 */
const EXTERNAL_CLIENT_DISPLAY_NAMES = [
    'pharmaflow' => 'PharmaFlow',
    'tests' => 'Automated tests',
];

const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,100}$/';
/** Visible ASCII without spaces, up to the 30 characters of equipment.code. */
const EQUIPMENT_CODE_PATTERN = '/^[!-~]{1,30}$/';

// CANDIDATE (not confirmed with PharmaFlow): PharmaFlow usernames are
// lowercase letters, digits, "." and "_" (3-40 characters, users.username
// of its schema); its roles are nurse, pharmacist and admin. MedAsset only
// checks the format of the role and records it; the role grants nothing.
const EXTERNAL_USERNAME_PATTERN = '/^[a-z0-9._]{3,40}$/';
const EXTERNAL_ROLE_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

/**
 * Checks the decoded request body. Returns the normalised request or the
 * list of invalid fields. Fields not listed here are ignored, so the
 * client can add optional fields (API.md section 1, versioning).
 *
 * Description: the rule of the web form (meaningful text); the body size
 * is limited by the API (16 KiB).
 *
 * @return array{equipment_code: string, department_code: string, description: string, reporter_id: string, reporter_name: string, reporter_role: string}|list<string>
 */
function validate_external_fault_report(mixed $body, string $client): array
{
    if (!is_array($body) || ($body !== [] && array_is_list($body))) {
        return ['body'];
    }
    $string = fn (mixed $from, string $key): ?string => is_array($from) && is_string($from[$key] ?? null) ? $from[$key] : null;
    $reporter = $body['reported_by'] ?? null;
    $invalid = [];

    $code = $string($body, 'equipment_code');
    if ($code === null || preg_match(EQUIPMENT_CODE_PATTERN, $code) !== 1) {
        $invalid[] = 'equipment_code';
    }
    $description = $string($body, 'description');
    if ($description === null || !has_meaningful_text($description)) {
        $invalid[] = 'description';
    }
    if (!is_array($reporter) || ($reporter !== [] && array_is_list($reporter))) {
        $invalid[] = 'reported_by';
    } else {
        $username = $string($reporter, 'username');
        if ($username === null || preg_match(EXTERNAL_USERNAME_PATTERN, $username) !== 1) {
            $invalid[] = 'reported_by.username';
        }
        $role = $string($reporter, 'role');
        if ($role === null || preg_match(EXTERNAL_ROLE_PATTERN, $role) !== 1) {
            $invalid[] = 'reported_by.role';
        }
        $department = $string($reporter, 'department');
        if ($department === null || preg_match(DEPARTMENT_CODE_PATTERN, $department) !== 1) {
            $invalid[] = 'reported_by.department';
        }
    }
    // "source" is optional; when sent it must name the authenticated client.
    if (array_key_exists('source', $body) && $body['source'] !== $client) {
        $invalid[] = 'source';
    }
    if ($invalid !== []) {
        return $invalid;
    }

    return [
        'equipment_code' => $code,
        'department_code' => $department,
        'description' => $description,
        'reporter_id' => $username,
        // PharmaFlow users have no full name: the username is shown.
        'reporter_name' => $username,
        'reporter_role' => $role,
    ];
}

/**
 * SHA-256 of the normalised request, independent of the order and
 * spacing of the JSON and of ignored fields: the same report gives the
 * same hash.
 *
 * @param array<string, string> $request from validate_external_fault_report()
 */
function external_request_sha256(array $request): string
{
    $canonical = [];
    foreach (['equipment_code', 'department_code', 'description', 'reporter_id', 'reporter_role'] as $field) {
        $canonical[$field] = $request[$field];
    }

    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

enum ExternalFaultReportError: string
{
    case NotAllowed = 'forbidden';
    case InvalidIdempotencyKey = 'invalid_idempotency_key';
    case InvalidRequest = 'validation_failed';
    case EquipmentNotFound = 'unknown_equipment';
    case WrongDepartment = 'equipment_not_in_department';
    case EquipmentUnavailable = 'equipment_unavailable';
    case IdempotencyConflict = 'idempotency_key_reused';
    case SaveFailed = 'internal_error';
}

/**
 * Result of an external fault report: created, replayed (the original
 * result of the same key) or rejected (with the invalid fields, if any).
 */
final readonly class ExternalFaultReportResult
{
    /**
     * @param array<string, mixed>|null $report
     * @param list<string> $invalidFields
     */
    private function __construct(
        public ?ExternalFaultReportError $error,
        public bool $replayed = false,
        public ?array $report = null,
        public array $invalidFields = [],
    ) {
    }

    /** @param array<string, mixed> $report */
    public static function accepted(array $report, bool $replayed): self
    {
        return new self(null, $replayed, $report);
    }

    /** @param list<string> $invalidFields */
    public static function rejected(ExternalFaultReportError $error, array $invalidFields = []): self
    {
        return new self($error, false, null, $invalidFields);
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}

/**
 * Submits a fault report on behalf of the authenticated API client.
 * $client comes from the API key (authenticated_api_client()), never
 * from the request.
 */
function submit_external_fault_report(PDO $pdo, string $client, mixed $idempotencyKey, mixed $body): ExternalFaultReportResult
{
    if (!api_client_can($client, API_PERMISSION_REPORT_FAULTS) || !isset(EXTERNAL_CLIENT_DISPLAY_NAMES[$client])) {
        return ExternalFaultReportResult::rejected(ExternalFaultReportError::NotAllowed);
    }
    if (!is_string($idempotencyKey) || preg_match(IDEMPOTENCY_KEY_PATTERN, $idempotencyKey) !== 1) {
        return ExternalFaultReportResult::rejected(ExternalFaultReportError::InvalidIdempotencyKey);
    }
    $request = validate_external_fault_report($body, $client);
    if (array_is_list($request)) {
        return ExternalFaultReportResult::rejected(ExternalFaultReportError::InvalidRequest, $request);
    }

    try {
        $result = create_external_fault_report($pdo, $request + [
            'client' => $client,
            'client_display_name' => EXTERNAL_CLIENT_DISPLAY_NAMES[$client],
            'idempotency_key' => $idempotencyKey,
            'request_sha256' => external_request_sha256($request),
        ]);
    } catch (Throwable $exception) {
        log_technical_failure('submit_external_fault_report', $exception);
        return ExternalFaultReportResult::rejected(ExternalFaultReportError::SaveFailed);
    }

    return match ($result['outcome']) {
        OUTCOME_CREATED, OUTCOME_REPLAYED => ExternalFaultReportResult::accepted([
            'fault_report_id' => $result['fault_report_id'],
            'work_order_id' => $result['work_order_id'],
            'work_order_state' => 'open',
            'submitted_at' => new DateTimeImmutable($result['submitted_at'], new DateTimeZone('UTC')),
            'equipment_code' => $result['equipment_code'],
            'equipment_name' => $result['equipment_name'],
            'department_code' => $result['department_code'],
        ], $result['outcome'] === OUTCOME_REPLAYED),
        OUTCOME_EQUIPMENT_NOT_FOUND => ExternalFaultReportResult::rejected(ExternalFaultReportError::EquipmentNotFound),
        OUTCOME_WRONG_DEPARTMENT => ExternalFaultReportResult::rejected(ExternalFaultReportError::WrongDepartment, ['reported_by.department']),
        OUTCOME_PENDING_WORK_ORDER => ExternalFaultReportResult::rejected(ExternalFaultReportError::EquipmentUnavailable),
        OUTCOME_IDEMPOTENCY_CONFLICT => ExternalFaultReportResult::rejected(ExternalFaultReportError::IdempotencyConflict),
    };
}
