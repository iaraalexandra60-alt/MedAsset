<?php

/*
 * Fault reporting business rules (SPEC.md US1, sections 5.2, 5.7 and 8.3).
 */

declare(strict_types=1);

namespace MedAsset;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

use function MedAsset\Data\create_fault_report_with_work_order;
use function MedAsset\Data\find_fault_report_confirmation;
use function MedAsset\Data\find_user_role;

use const MedAsset\Data\OUTCOME_CREATED;
use const MedAsset\Data\OUTCOME_EQUIPMENT_NOT_FOUND;
use const MedAsset\Data\OUTCOME_PENDING_WORK_ORDER;

/**
 * Reasons a fault report submission can be rejected.
 * Messages are safe to show in the interface: no SQL or credentials.
 */
enum FaultReportError: string
{
    case NotAuthorized = 'not_authorized';
    case InvalidDescription = 'invalid_description';
    case EquipmentNotFound = 'equipment_not_found';
    case EquipmentUnavailable = 'equipment_unavailable';
    case SaveFailed = 'save_failed';

    public function message(): string
    {
        return match ($this) {
            self::NotAuthorized => 'You are not allowed to report faults.',
            self::InvalidDescription => 'Enter a description of the fault.',
            self::EquipmentNotFound => 'The selected equipment does not exist.',
            self::EquipmentUnavailable => 'Equipment already reported — maintenance pending.',
            self::SaveFailed => 'The fault report could not be saved. Please try again.',
        };
    }
}

/**
 * Result of a fault report submission: either the created identifiers
 * or the reason for rejection.
 */
final readonly class FaultReportSubmission
{
    private function __construct(
        public ?FaultReportError $error,
        public ?int $faultReportId = null,
        public ?int $workOrderId = null,
        public ?DateTimeImmutable $submittedAt = null,
        public ?string $equipmentCode = null,
        public ?string $equipmentName = null,
    ) {
    }

    public static function created(
        int $faultReportId,
        int $workOrderId,
        DateTimeImmutable $submittedAt,
        string $equipmentCode,
        string $equipmentName
    ): self {
        return new self(null, $faultReportId, $workOrderId, $submittedAt, $equipmentCode, $equipmentName);
    }

    public static function rejected(FaultReportError $error): self
    {
        return new self($error);
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}

/**
 * Submits a fault report for an equipment item.
 *
 * $userId identifies the signed-in user. The role is read from the
 * database; a role supplied by a form or caller is never trusted.
 */
function submit_fault_report(PDO $pdo, int $userId, int $equipmentId, string $description): FaultReportSubmission
{
    // Permission (SPEC.md section 8.3, D005): only Healthcare Professionals.
    if (find_user_role($pdo, $userId) !== ROLE_HEALTHCARE_PROFESSIONAL) {
        return FaultReportSubmission::rejected(FaultReportError::NotAuthorized);
    }

    // Validation (SPEC.md section 9.1): meaningful text.
    if (!has_meaningful_text($description)) {
        return FaultReportSubmission::rejected(FaultReportError::InvalidDescription);
    }

    // Equipment existence, availability and creation: one locked transaction.
    try {
        $result = create_fault_report_with_work_order($pdo, $equipmentId, $userId, $description);
    } catch (PDOException $exception) {
        log_technical_failure('submit_fault_report', $exception);
        return FaultReportSubmission::rejected(FaultReportError::SaveFailed);
    }

    return match ($result['outcome']) {
        OUTCOME_EQUIPMENT_NOT_FOUND => FaultReportSubmission::rejected(FaultReportError::EquipmentNotFound),
        OUTCOME_PENDING_WORK_ORDER => FaultReportSubmission::rejected(FaultReportError::EquipmentUnavailable),
        OUTCOME_CREATED => FaultReportSubmission::created(
            $result['fault_report_id'],
            $result['work_order_id'],
            new DateTimeImmutable($result['submitted_at'], new DateTimeZone('UTC')),
            $result['equipment_code'],
            $result['equipment_name']
        ),
    };
}

/**
 * The confirmation of a fault report (SPEC.md section 7.3), shown only to
 * the user who submitted it. Null when the report does not exist or
 * belongs to another user.
 *
 * @return array<string, mixed>|null
 */
function fault_report_confirmation(PDO $pdo, int $faultReportId, int $userId): ?array
{
    $confirmation = find_fault_report_confirmation($pdo, $faultReportId);
    if ($confirmation === null || $confirmation['reported_by_user_id'] !== $userId) {
        return null;
    }

    return $confirmation;
}
