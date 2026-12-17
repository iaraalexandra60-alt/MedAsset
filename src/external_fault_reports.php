<?php

/*
 * Fault reports received from an API client (D028, SPEC.md section 11.5).
 *
 * Who may report: the AUTHENTICATED CLIENT (the API key), checked here
 * again with api_client_can(); never the role declared in the request.
 * The external user (id, name, role) is recorded as declared by the
 * client, for traceability only, and is not a MedAsset user.
 *
 * Idempotency: the client sends a key per report. The same key with the
 * same request returns the original result (even if the equipment or the
 * work order changed since); the same key with another request is
 * refused. See create_external_fault_report().
 *
 * PROVISIONAL: the formats of the external user's id and role, and the
 * maximum description length, are not agreed with PharmaFlow yet
 * (API.md section 7). The endpoint is not routed yet.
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

/** Name of the technical account of each client (users.full_name). */
const EXTERNAL_CLIENT_DISPLAY_NAMES = [
    'pharmaflow' => 'PharmaFlow (external report)',
    'tests' => 'Automated tests (external report)',
];

const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,100}$/';
/** Visible ASCII without spaces, up to the 30 characters of equipment.code. */
const EQUIPMENT_CODE_PATTERN = '/^[!-~]{1,30}$/';

// PROVISIONAL (not agreed with PharmaFlow yet).
const EXTERNAL_DESCRIPTION_MAX_LENGTH = 2000;
const EXTERNAL_REPORTER_ID_PATTERN = '/^[A-Za-z0-9._:@-]{1,100}$/';
const EXTERNAL_REPORTER_NAME_MAX_LENGTH = 100;
const EXTERNAL_REPORTER_ROLE_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

/** Fields of the request body, and of "reported_by". */
const EXTERNAL_REPORT_FIELDS = ['equipment_code', 'department', 'description', 'reported_by'];
const EXTERNAL_REPORTER_FIELDS = ['id', 'name', 'role'];

enum ExternalFaultReportError: string
{
    case NotAllowed = 'forbidden';
    case InvalidIdempotencyKey = 'invalid_idempotency_key';
    case InvalidRequest = 'invalid_request';
    case EquipmentNotFound = 'equipment_not_found';
    case WrongDepartment = 'equipment_not_in_department';
    case EquipmentUnavailable = 'equipment_unavailable';
    case IdempotencyConflict = 'idempotency_key_reused';
    case SaveFailed = 'internal_error';

    public function message(): string
    {
        return match ($this) {
            self::NotAllowed => 'This client is not allowed to report faults.',
            self::InvalidIdempotencyKey => 'A valid Idempotency-Key header is required.',
            self::InvalidRequest => 'The request body is missing a field or has an invalid value.',
            self::EquipmentNotFound => 'The equipment does not exist.',
            self::WrongDepartment => 'The equipment does not belong to the given department.',
            self::EquipmentUnavailable => 'The equipment already has a pending work order.',
            self::IdempotencyConflict => 'This Idempotency-Key was already used for a different request.',
            self::SaveFailed => 'The request could not be completed.',
        };
    }
}

/**
 * Result of an external fault report: created, replayed (the original
 * result of the same key) or rejected (with the invalid field, if any).
 */
final readonly class ExternalFaultReportResult
{
    /** @param array<string, mixed>|null $report */
    private function __construct(
        public ?ExternalFaultReportError $error,
        public bool $replayed = false,
        public ?array $report = null,
        public ?string $invalidField = null,
    ) {
    }

    /** @param array<string, mixed> $report */
    public static function accepted(array $report, bool $replayed): self
    {
        return new self(null, $replayed, $report);
    }

    public static function rejected(ExternalFaultReportError $error, ?string $invalidField = null): self
    {
        return new self($error, false, null, $invalidField);
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}

/**
 * Checks the decoded request body. Returns the normalised request or the
 * name of the first invalid field ("body" when it is not an object or
 * has unknown fields).
 *
 * @return array{equipment_code: string, department_code: string, description: string, reporter_id: string, reporter_name: string, reporter_role: string}|string
 */
function validate_external_fault_report(mixed $body): array|string
{
    if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), EXTERNAL_REPORT_FIELDS) !== []) {
        return 'body';
    }
    $reporter = $body['reported_by'] ?? null;
    if (!is_array($reporter) || array_is_list($reporter) || array_diff(array_keys($reporter), EXTERNAL_REPORTER_FIELDS) !== []) {
        return 'reported_by';
    }
    $string = fn (array $from, string $key): ?string => is_string($from[$key] ?? null) ? $from[$key] : null;

    $code = $string($body, 'equipment_code');
    if ($code === null || preg_match(EQUIPMENT_CODE_PATTERN, $code) !== 1) {
        return 'equipment_code';
    }
    $department = $string($body, 'department');
    if ($department === null || preg_match(DEPARTMENT_CODE_PATTERN, $department) !== 1) {
        return 'department';
    }
    $description = $string($body, 'description');
    if ($description === null || !has_meaningful_text($description) || mb_strlen($description) > EXTERNAL_DESCRIPTION_MAX_LENGTH) {
        return 'description';
    }
    $reporterId = $string($reporter, 'id');
    if ($reporterId === null || preg_match(EXTERNAL_REPORTER_ID_PATTERN, $reporterId) !== 1) {
        return 'reported_by.id';
    }
    $reporterName = $string($reporter, 'name');
    if ($reporterName === null || !has_meaningful_text($reporterName) || mb_strlen($reporterName) > EXTERNAL_REPORTER_NAME_MAX_LENGTH) {
        return 'reported_by.name';
    }
    $reporterRole = $string($reporter, 'role');
    if ($reporterRole === null || preg_match(EXTERNAL_REPORTER_ROLE_PATTERN, $reporterRole) !== 1) {
        return 'reported_by.role';
    }

    return [
        'equipment_code' => $code,
        'department_code' => $department,
        'description' => $description,
        'reporter_id' => $reporterId,
        'reporter_name' => $reporterName,
        'reporter_role' => $reporterRole,
    ];
}

/**
 * SHA-256 of the normalised request, independent of the order and
 * spacing of the JSON sent: the same report gives the same hash.
 *
 * @param array<string, string> $request from validate_external_fault_report()
 */
function external_request_sha256(array $request): string
{
    $canonical = [];
    foreach (['equipment_code', 'department_code', 'description', 'reporter_id', 'reporter_name', 'reporter_role'] as $field) {
        $canonical[$field] = $request[$field];
    }

    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
    $request = validate_external_fault_report($body);
    if (is_string($request)) {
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
        OUTCOME_WRONG_DEPARTMENT => ExternalFaultReportResult::rejected(ExternalFaultReportError::WrongDepartment),
        OUTCOME_PENDING_WORK_ORDER => ExternalFaultReportResult::rejected(ExternalFaultReportError::EquipmentUnavailable),
        OUTCOME_IDEMPOTENCY_CONFLICT => ExternalFaultReportResult::rejected(ExternalFaultReportError::IdempotencyConflict),
    };
}
