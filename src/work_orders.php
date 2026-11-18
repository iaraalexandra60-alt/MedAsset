<?php

/*
 * Work order business rules (SPEC.md sections 5.3 to 5.6 and 8.3).
 */

declare(strict_types=1);

namespace MedAsset;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

use function MedAsset\Data\assign_work_order_record;
use function MedAsset\Data\find_user_role;

use const MedAsset\Data\OUTCOME_ASSIGNED;
use const MedAsset\Data\OUTCOME_BEFORE_REPORT;
use const MedAsset\Data\OUTCOME_INVALID_STATE;
use const MedAsset\Data\OUTCOME_WORK_ORDER_NOT_FOUND;

/**
 * Reasons a work order action can be rejected.
 * Messages are safe to show in the interface: no SQL or credentials.
 */
enum WorkOrderError: string
{
    case NotAuthorized = 'not_authorized';
    case InvalidTechnician = 'invalid_technician';
    case WorkOrderNotFound = 'work_order_not_found';
    case InvalidState = 'invalid_state';
    case BeforeFaultReport = 'before_fault_report';
    case SaveFailed = 'save_failed';

    public function message(): string
    {
        return match ($this) {
            self::NotAuthorized => 'You are not allowed to perform this action.',
            self::InvalidTechnician => 'Select a valid maintenance technician.',
            self::WorkOrderNotFound => 'The work order does not exist.',
            self::InvalidState => 'This action is not allowed in the current work order state.',
            self::BeforeFaultReport => 'The action cannot be recorded earlier than the fault report.',
            self::SaveFailed => 'The work order could not be updated. Please try again.',
        };
    }
}

/**
 * Result of a work order action: the recorded timestamp, or the reason
 * for rejection.
 */
final readonly class WorkOrderActionResult
{
    private function __construct(
        public ?WorkOrderError $error,
        public ?DateTimeImmutable $recordedAt = null,
    ) {
    }

    public static function recorded(DateTimeImmutable $recordedAt): self
    {
        return new self(null, $recordedAt);
    }

    public static function rejected(WorkOrderError $error): self
    {
        return new self($error);
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }
}

/**
 * Assigns an "open" work order to a maintenance technician (US2, D006).
 *
 * $managerId identifies the signed-in user. Both roles are read from
 * the database; roles supplied by a form or caller are never trusted.
 * Reassignment is not possible: only "open" work orders are updated.
 */
function assign_work_order(PDO $pdo, int $managerId, int $workOrderId, int $technicianId): WorkOrderActionResult
{
    try {
        if (find_user_role($pdo, $managerId) !== ROLE_CLINICAL_ENGINEERING_MANAGER) {
            return WorkOrderActionResult::rejected(WorkOrderError::NotAuthorized);
        }
        if (find_user_role($pdo, $technicianId) !== ROLE_MAINTENANCE_TECHNICIAN) {
            return WorkOrderActionResult::rejected(WorkOrderError::InvalidTechnician);
        }

        $result = assign_work_order_record($pdo, $workOrderId, $technicianId, $managerId);
    } catch (PDOException) {
        return WorkOrderActionResult::rejected(WorkOrderError::SaveFailed);
    }

    return match ($result['outcome']) {
        OUTCOME_ASSIGNED => WorkOrderActionResult::recorded(
            new DateTimeImmutable($result['assigned_at'], new DateTimeZone('UTC'))
        ),
        OUTCOME_WORK_ORDER_NOT_FOUND => WorkOrderActionResult::rejected(WorkOrderError::WorkOrderNotFound),
        OUTCOME_INVALID_STATE => WorkOrderActionResult::rejected(WorkOrderError::InvalidState),
        OUTCOME_BEFORE_REPORT => WorkOrderActionResult::rejected(WorkOrderError::BeforeFaultReport),
    };
}
