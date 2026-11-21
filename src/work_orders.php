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

use function MedAsset\Data\approve_work_order_record;
use function MedAsset\Data\assign_work_order_record;
use function MedAsset\Data\complete_work_order_record;
use function MedAsset\Data\find_user_role;
use function MedAsset\Data\find_work_order_details;
use function MedAsset\Data\list_users_with_role;
use function MedAsset\Data\list_work_orders;
use function MedAsset\Data\start_work_order_record;

use const MedAsset\Data\OUTCOME_ALREADY_APPROVED;
use const MedAsset\Data\OUTCOME_APPROVED;
use const MedAsset\Data\OUTCOME_ASSIGNED;
use const MedAsset\Data\OUTCOME_BEFORE_PREVIOUS_STEP;
use const MedAsset\Data\OUTCOME_BEFORE_REPORT;
use const MedAsset\Data\OUTCOME_COMPLETED;
use const MedAsset\Data\OUTCOME_INVALID_STATE;
use const MedAsset\Data\OUTCOME_NOT_ASSIGNED_TECHNICIAN;
use const MedAsset\Data\OUTCOME_STARTED;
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
    case BeforePreviousStep = 'before_previous_step';
    case InvalidCorrectiveActions = 'invalid_corrective_actions';
    case AlreadyApproved = 'already_approved';
    case SaveFailed = 'save_failed';

    public function message(): string
    {
        return match ($this) {
            self::NotAuthorized => 'You are not allowed to perform this action.',
            self::InvalidTechnician => 'Select a valid maintenance technician.',
            self::WorkOrderNotFound => 'The work order does not exist.',
            self::InvalidState => 'This action is not allowed in the current work order state.',
            self::BeforeFaultReport => 'The action cannot be recorded earlier than the fault report.',
            self::BeforePreviousStep => 'The action cannot be recorded earlier than the previous step.',
            self::InvalidCorrectiveActions => 'Enter the corrective actions performed.',
            self::AlreadyApproved => 'Return to service has already been approved.',
            self::SaveFailed => 'The work order could not be updated. Please try again.',
        };
    }
}

/**
 * Result of a work order action: the recorded timestamp, or the reason
 * for rejection.
 *
 * On a rejected completion, $submittedText holds the corrective actions
 * the technician entered, so the form can show them again. They are not
 * stored in the database (there is no draft saving).
 */
final readonly class WorkOrderActionResult
{
    private function __construct(
        public ?WorkOrderError $error,
        public ?DateTimeImmutable $recordedAt = null,
        public ?string $submittedText = null,
    ) {
    }

    public static function recorded(DateTimeImmutable $recordedAt): self
    {
        return new self(null, $recordedAt);
    }

    public static function rejected(WorkOrderError $error, ?string $submittedText = null): self
    {
        return new self($error, null, $submittedText);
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
    } catch (PDOException $exception) {
        log_technical_failure('assign_work_order', $exception);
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

/**
 * Starts the intervention on an "assigned" work order (SPEC.md section 5.4).
 *
 * $technicianId identifies the signed-in user. The role is read from the
 * database, and only the technician assigned to the work order can start it.
 */
function start_intervention(PDO $pdo, int $technicianId, int $workOrderId): WorkOrderActionResult
{
    try {
        if (find_user_role($pdo, $technicianId) !== ROLE_MAINTENANCE_TECHNICIAN) {
            return WorkOrderActionResult::rejected(WorkOrderError::NotAuthorized);
        }

        $result = start_work_order_record($pdo, $workOrderId, $technicianId);
    } catch (PDOException $exception) {
        log_technical_failure('start_intervention', $exception);
        return WorkOrderActionResult::rejected(WorkOrderError::SaveFailed);
    }

    return technician_transition_result($result, 'started_at');
}

/**
 * Completes an "in progress" work order with the corrective actions
 * (SPEC.md section 5.5, decision D007).
 *
 * The corrective actions and the completion are saved together; there is
 * no draft saving. A rejected completion changes nothing and returns the
 * submitted text so the form can show it again. Approval fields are not
 * set: the completed work order stays pending until a manager approves it.
 */
function complete_work_order(
    PDO $pdo,
    int $technicianId,
    int $workOrderId,
    string $correctiveActions
): WorkOrderActionResult {
    try {
        if (find_user_role($pdo, $technicianId) !== ROLE_MAINTENANCE_TECHNICIAN) {
            return WorkOrderActionResult::rejected(WorkOrderError::NotAuthorized, $correctiveActions);
        }
        if (!has_meaningful_text($correctiveActions)) {
            return WorkOrderActionResult::rejected(WorkOrderError::InvalidCorrectiveActions, $correctiveActions);
        }

        $result = complete_work_order_record($pdo, $workOrderId, $technicianId, $correctiveActions);
    } catch (PDOException $exception) {
        log_technical_failure('complete_work_order', $exception);
        return WorkOrderActionResult::rejected(WorkOrderError::SaveFailed, $correctiveActions);
    }

    return technician_transition_result($result, 'completed_at', $correctiveActions);
}

/**
 * Maps the data layer outcome of a technician transition to a result.
 */
function technician_transition_result(
    array $result,
    string $timestampKey,
    ?string $submittedText = null
): WorkOrderActionResult {
    $error = match ($result['outcome']) {
        OUTCOME_STARTED, OUTCOME_COMPLETED => null,
        OUTCOME_WORK_ORDER_NOT_FOUND => WorkOrderError::WorkOrderNotFound,
        OUTCOME_NOT_ASSIGNED_TECHNICIAN => WorkOrderError::NotAuthorized,
        OUTCOME_INVALID_STATE => WorkOrderError::InvalidState,
        OUTCOME_BEFORE_PREVIOUS_STEP => WorkOrderError::BeforePreviousStep,
    };

    if ($error !== null) {
        return WorkOrderActionResult::rejected($error, $submittedText);
    }

    return WorkOrderActionResult::recorded(
        new DateTimeImmutable($result[$timestampKey], new DateTimeZone('UTC'))
    );
}

/**
 * Approves return to service for a completed work order (US4, SPEC.md
 * section 5.6, decision D008).
 *
 * $managerId identifies the signed-in user; the role is read from the
 * database. Any manager can approve, including one who did not assign
 * the work order. The state stays "completed"; the approval is recorded
 * once and never overwritten. After approval, the equipment becomes
 * available because no pending work order remains.
 */
function approve_work_order(PDO $pdo, int $managerId, int $workOrderId): WorkOrderActionResult
{
    try {
        if (find_user_role($pdo, $managerId) !== ROLE_CLINICAL_ENGINEERING_MANAGER) {
            return WorkOrderActionResult::rejected(WorkOrderError::NotAuthorized);
        }

        $result = approve_work_order_record($pdo, $workOrderId, $managerId);
    } catch (PDOException $exception) {
        log_technical_failure('approve_work_order', $exception);
        return WorkOrderActionResult::rejected(WorkOrderError::SaveFailed);
    }

    return match ($result['outcome']) {
        OUTCOME_APPROVED => WorkOrderActionResult::recorded(
            new DateTimeImmutable($result['approved_at'], new DateTimeZone('UTC'))
        ),
        OUTCOME_WORK_ORDER_NOT_FOUND => WorkOrderActionResult::rejected(WorkOrderError::WorkOrderNotFound),
        OUTCOME_INVALID_STATE => WorkOrderActionResult::rejected(WorkOrderError::InvalidState),
        OUTCOME_ALREADY_APPROVED => WorkOrderActionResult::rejected(WorkOrderError::AlreadyApproved),
        OUTCOME_BEFORE_PREVIOUS_STEP => WorkOrderActionResult::rejected(WorkOrderError::BeforePreviousStep),
    };
}

/**
 * Interface label of a work order state (SPEC.md section 5.1).
 */
function work_order_state_label(string $state): string
{
    return match ($state) {
        'open' => 'Open',
        'assigned' => 'Assigned',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
        default => 'Unknown',
    };
}

/**
 * Approval label of a completed work order (SPEC.md section 5.6), or
 * null for work orders that are not completed.
 */
function approval_label(?string $state, ?string $approvedAt): ?string
{
    if ($state !== 'completed') {
        return null;
    }

    return $approvedAt === null ? 'Awaiting approval' : 'Return to service approved';
}

const WORK_ORDER_ACTION_ASSIGN = 'assign';
const WORK_ORDER_ACTION_START = 'start';
const WORK_ORDER_ACTION_COMPLETE = 'complete';
const WORK_ORDER_ACTION_APPROVE = 'approve';

/**
 * Work orders visible to the user (SPEC.md section 7.4): all of them for
 * managers, only their assigned ones for technicians, none otherwise.
 * Each entry gets its state and approval labels.
 *
 * @param array{id: int, role: string} $user
 * @return list<array<string, mixed>>
 */
function visible_work_orders(PDO $pdo, array $user): array
{
    $rows = match ($user['role']) {
        ROLE_CLINICAL_ENGINEERING_MANAGER => list_work_orders($pdo),
        ROLE_MAINTENANCE_TECHNICIAN => list_work_orders($pdo, $user['id']),
        default => [],
    };

    return array_map(fn (array $row): array => with_work_order_labels($row), $rows);
}

/**
 * True when the user may view the work order: any manager, or the
 * technician assigned to it (SPEC.md section 8.3).
 *
 * @param array{id: int, role: string} $user
 */
function can_view_work_order(array $user, array $workOrder): bool
{
    return $user['role'] === ROLE_CLINICAL_ENGINEERING_MANAGER
        || ($user['role'] === ROLE_MAINTENANCE_TECHNICIAN && $workOrder['assigned_technician_id'] === $user['id']);
}

/**
 * The work order with labels, or null when it does not exist.
 * Visibility is checked separately with can_view_work_order().
 */
function work_order_details(PDO $pdo, int $workOrderId): ?array
{
    $details = find_work_order_details($pdo, $workOrderId);

    return $details === null ? null : with_work_order_labels($details) + [
        'equipment_availability' => $details['equipment_has_pending_work_order']
            ? Availability::Unavailable
            : Availability::Available,
    ];
}

/**
 * The actions the interface offers to this user for the work order's
 * current state. These are display hints only: every action is checked
 * again by its operation on the server.
 *
 * @param array{id: int, role: string} $user
 * @return list<string>
 */
function offered_work_order_actions(array $user, array $workOrder): array
{
    $isManager = $user['role'] === ROLE_CLINICAL_ENGINEERING_MANAGER;
    $isAssignedTechnician = $user['role'] === ROLE_MAINTENANCE_TECHNICIAN
        && $workOrder['assigned_technician_id'] === $user['id'];

    return match (true) {
        $isManager && $workOrder['state'] === 'open' => [WORK_ORDER_ACTION_ASSIGN],
        $isManager && $workOrder['state'] === 'completed' && $workOrder['approved_at'] === null => [WORK_ORDER_ACTION_APPROVE],
        $isAssignedTechnician && $workOrder['state'] === 'assigned' => [WORK_ORDER_ACTION_START],
        $isAssignedTechnician && $workOrder['state'] === 'in_progress' => [WORK_ORDER_ACTION_COMPLETE],
        default => [],
    };
}

/**
 * Users who can be selected as assigned technicians (SPEC.md section 8.2).
 *
 * @return list<array{id: int, full_name: string}>
 */
function assignable_technicians(PDO $pdo): array
{
    return list_users_with_role($pdo, ROLE_MAINTENANCE_TECHNICIAN);
}

function with_work_order_labels(array $row): array
{
    return $row + [
        'state_label' => work_order_state_label($row['state']),
        'approval_label' => approval_label($row['state'], $row['approved_at']),
    ];
}
