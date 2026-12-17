<?php

/*
 * Request handling (ARCHITECTURE.md section 4).
 *
 * Routes are an explicit allowlist. For each protected request:
 * authenticated session, permission check on the server, then the
 * operation and the response.
 */

declare(strict_types=1);

namespace MedAsset\Web;

use PDO;

use MedAsset\Availability;
use MedAsset\FaultReportError;
use MedAsset\Integration\PharmaFlowFailure;
use MedAsset\Integration\PharmaFlowSettings;
use MedAsset\WorkOrderActionResult;
use MedAsset\WorkOrderError;

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\assignable_technicians;
use function MedAsset\authenticate_user;
use function MedAsset\can_view_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\Data\find_user_by_id;
use function MedAsset\Integration\fetch_equipment_demand;
use function MedAsset\equipment_details;
use function MedAsset\fault_report_confirmation;
use function MedAsset\list_inventory;
use function MedAsset\manager_dashboard;
use function MedAsset\medication_equipment_demand;
use function MedAsset\offered_work_order_actions;
use function MedAsset\role_can;
use function MedAsset\role_label;
use function MedAsset\start_intervention;
use function MedAsset\submit_fault_report;
use function MedAsset\visible_work_orders;
use function MedAsset\work_order_details;

use const MedAsset\EQUIPMENT_TYPE_INFUSION_PUMP;
use const MedAsset\PERMISSION_REPORT_FAULT;
use const MedAsset\PERMISSION_VIEW_DASHBOARD;
use const MedAsset\PERMISSION_VIEW_EQUIPMENT_DETAILS;
use const MedAsset\PERMISSION_VIEW_INVENTORY;
use const MedAsset\PERMISSION_VIEW_WORK_ORDERS;
use const MedAsset\ROLE_EXTERNAL_SYSTEM;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;
use const MedAsset\WORK_ORDER_ACTION_ASSIGN;

const ROUTES = [
    'login' => ['GET' => 'show_sign_in', 'POST' => 'handle_sign_in'],
    'logout' => ['POST' => 'handle_sign_out'],
    'inventory' => ['GET' => 'show_inventory'],
    'equipment' => ['GET' => 'show_equipment'],
    'report' => ['GET' => 'show_fault_report_form', 'POST' => 'handle_fault_report'],
    'report-confirmation' => ['GET' => 'show_fault_report_confirmation'],
    'work-orders' => ['GET' => 'show_work_orders'],
    'work-order' => ['GET' => 'show_work_order'],
    'work-order-assign' => ['POST' => 'handle_assign_work_order'],
    'work-order-start' => ['POST' => 'handle_start_intervention'],
    'work-order-complete' => ['POST' => 'handle_complete_work_order'],
    'work-order-approve' => ['POST' => 'handle_approve_work_order'],
    'dashboard' => ['GET' => 'show_dashboard'],
];

/** Handlers that also receive the PharmaFlow settings loader (D026). */
const HANDLERS_USING_PHARMAFLOW = ['show_dashboard'];

const MAX_USERNAME_LENGTH = 50;
const MAX_PASSWORD_LENGTH = 200;
const INVALID_CREDENTIALS_MESSAGE = 'Invalid username or password.';
const EXPIRED_FORM_MESSAGE = 'Your session has expired. Please try again.';

/**
 * Dispatches the current request. $openDatabase opens the connection
 * lazily, only for handlers that need it. $loadPharmaFlowSettings reads
 * the PharmaFlow client settings, also lazily; it is passed only to the
 * handlers in HANDLERS_USING_PHARMAFLOW (other handlers have optional
 * parameters of their own).
 *
 * @param callable(): PDO $openDatabase
 * @param callable(): (PharmaFlowSettings|PharmaFlowFailure) $loadPharmaFlowSettings
 */
function handle_request(callable $openDatabase, callable $loadPharmaFlowSettings): void
{
    send_security_headers();
    start_secure_session();

    $page = $_GET['page'] ?? (signed_in_user_id() === null ? 'login' : 'inventory');
    if (!is_string($page) || !array_key_exists($page, ROUTES)) {
        render('error', ['title' => 'Page not found', 'message' => 'The requested page does not exist.'], 404);
        return;
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $handler = ROUTES[$page][$method] ?? null;
    if ($handler === null) {
        header('Allow: ' . implode(', ', array_keys(ROUTES[$page])));
        render('error', ['title' => 'Method not allowed', 'message' => 'This action is not allowed.'], 405);
        return;
    }

    $arguments = in_array($handler, HANDLERS_USING_PHARMAFLOW, true)
        ? [$openDatabase, $loadPharmaFlowSettings]
        : [$openDatabase];
    (__NAMESPACE__ . '\\' . $handler)(...$arguments);
}

function show_sign_in(callable $openDatabase, string $username = '', ?string $error = null, int $status = 200): void
{
    if ($error === null && signed_in_user_id() !== null) {
        redirect(page_url('inventory'));
        return;
    }

    render('login', [
        'title' => 'Sign in',
        'csrfToken' => csrf_token(),
        'username' => $username,
        'error' => $error,
    ], $status);
}

function handle_sign_in(callable $openDatabase): void
{
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (!is_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        show_sign_in($openDatabase, $username, EXPIRED_FORM_MESSAGE, 400);
        return;
    }

    $user = null;
    if ($username !== '' && $password !== ''
        && mb_strlen($username) <= MAX_USERNAME_LENGTH && strlen($password) <= MAX_PASSWORD_LENGTH) {
        $user = authenticate_user($openDatabase(), $username, $password);
    }

    if ($user === null) {
        show_sign_in($openDatabase, $username, INVALID_CREDENTIALS_MESSAGE, 401);
        return;
    }

    sign_in($user['id']);
    redirect(page_url('inventory'));
}

function handle_sign_out(callable $openDatabase): void
{
    if (!is_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        render('error', ['title' => 'Session expired', 'message' => EXPIRED_FORM_MESSAGE], 400);
        return;
    }

    sign_out();
    redirect(page_url('login'));
}

function show_inventory(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_VIEW_INVENTORY);
    if ($user === null) {
        return;
    }

    render('inventory', [
        'title' => 'Equipment Inventory',
        'currentUser' => $user,
        'equipment' => list_inventory($pdo),
    ]);
}

function show_equipment(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_VIEW_EQUIPMENT_DETAILS);
    if ($user === null) {
        return;
    }

    $equipmentId = requested_id();
    $details = $equipmentId === null ? null : equipment_details($pdo, $equipmentId);
    if ($details === null) {
        render_not_found($user, 'The requested equipment does not exist.');
        return;
    }

    render('equipment', [
        'title' => $details['equipment']['name'],
        'currentUser' => $user,
        'details' => $details,
        'canReport' => role_can($user['role'], PERMISSION_REPORT_FAULT),
    ]);
}

function show_fault_report_form(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_REPORT_FAULT);
    if ($user === null) {
        return;
    }

    $equipmentId = requested_id();
    $details = $equipmentId === null ? null : equipment_details($pdo, $equipmentId);
    if ($details === null) {
        render_not_found($user, 'The requested equipment does not exist.');
        return;
    }

    render_fault_report_form($user, $details);
}

/**
 * Submits the fault report through submit_fault_report(), which applies
 * the role, description and availability rules (inside the equipment
 * lock). This handler only checks the session and the CSRF token, and
 * maps the result to an HTTP response.
 */
function handle_fault_report(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_signed_in_user($pdo);
    if ($user === null) {
        return;
    }

    $description = is_string($_POST['description'] ?? null) ? $_POST['description'] : '';
    $equipmentId = requested_id();
    $details = $equipmentId === null ? null : equipment_details($pdo, $equipmentId);

    if (!is_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        if ($details === null || !role_can($user['role'], PERMISSION_REPORT_FAULT)) {
            render('error', ['title' => 'Session expired', 'message' => EXPIRED_FORM_MESSAGE, 'currentUser' => $user], 400);
            return;
        }
        render_fault_report_form($user, $details, $description, EXPIRED_FORM_MESSAGE, 400);
        return;
    }

    // The identity comes from the session; the equipment from the URL.
    $result = submit_fault_report($pdo, $user['id'], $equipmentId ?? 0, $description);

    if ($result->isSuccessful()) {
        redirect(page_url('report-confirmation') . '&id=' . $result->faultReportId);
        return;
    }

    // No form can be shown for missing equipment, whatever the error.
    if ($details === null) {
        $result->error === FaultReportError::NotAuthorized
            ? render_forbidden($user)
            : render_not_found($user, 'The requested equipment does not exist.');
        return;
    }

    match ($result->error) {
        FaultReportError::NotAuthorized => render_forbidden($user),
        FaultReportError::EquipmentNotFound => render_not_found($user, 'The requested equipment does not exist.'),
        FaultReportError::InvalidDescription => render_fault_report_form($user, $details, $description, $result->error->message(), 422),
        // Re-read the details so the page shows the current availability;
        // the form stays visible with the entered text (submit disabled).
        FaultReportError::EquipmentUnavailable => render_fault_report_form(
            $user,
            equipment_details($pdo, $equipmentId),
            $description,
            $result->error->message(),
            409,
            submissionBlocked: true
        ),
        FaultReportError::SaveFailed => render_fault_report_form($user, $details, $description, $result->error->message(), 500),
    };
}

function show_fault_report_confirmation(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_REPORT_FAULT);
    if ($user === null) {
        return;
    }

    $reportId = requested_id();
    $confirmation = $reportId === null ? null : fault_report_confirmation($pdo, $reportId, $user['id']);
    if ($confirmation === null) {
        render_not_found($user, 'The requested fault report does not exist.');
        return;
    }

    render('report_confirmation', [
        'title' => 'Fault report submitted',
        'currentUser' => $user,
        'confirmation' => $confirmation,
    ]);
}

/**
 * $submissionBlocked: the submission was rejected because the equipment
 * is unavailable; the form stays visible with the text, submit disabled.
 */
function render_fault_report_form(
    array $user,
    array $details,
    string $description = '',
    ?string $error = null,
    int $status = 200,
    bool $submissionBlocked = false
): void {
    render('report_form', [
        'title' => 'Report fault',
        'currentUser' => $user,
        'details' => $details,
        'isAvailable' => $details['availability'] === Availability::Available,
        'submissionBlocked' => $submissionBlocked,
        'description' => $description,
        'error' => $error,
    ], $status);
}

/**
 * The positive integer "id" query parameter, or null if missing or invalid.
 */
function requested_id(): ?int
{
    $id = $_GET['id'] ?? null;
    if (!is_string($id) || preg_match('/^[1-9][0-9]{0,17}$/', $id) !== 1) {
        return null;
    }

    return (int) $id;
}

/**
 * Returns the signed-in user when their role has the permission.
 * Otherwise sends the redirect (no session) or 403 response and returns null.
 */
function require_user_with_permission(PDO $pdo, string $permission): ?array
{
    $user = require_signed_in_user($pdo);
    if ($user === null) {
        return null;
    }
    if (!role_can($user['role'], $permission)) {
        render_forbidden($user);
        return null;
    }

    return $user;
}

/**
 * Returns the signed-in user, loaded from the database using the id in
 * the session. Redirects to the sign-in page when there is none.
 *
 * @return array{id: int, username: string, full_name: string, role: string, role_label: string, csrf_token: string}|null
 */
function require_signed_in_user(PDO $pdo): ?array
{
    $userId = signed_in_user_id();
    $user = $userId === null ? null : find_user_by_id($pdo, $userId);
    // A technical account of an API client never has a web session (D028).
    if ($user !== null && $user['role'] === ROLE_EXTERNAL_SYSTEM) {
        $user = null;
    }

    if ($user === null) {
        if ($userId !== null) {
            sign_out();
        }
        redirect(page_url('login'));
        return null;
    }

    return $user + ['role_label' => role_label($user['role']), 'csrf_token' => csrf_token()];
}

function render_forbidden(array $user): void
{
    render('error', [
        'title' => 'Access denied',
        'message' => 'You do not have permission to view this page.',
        'currentUser' => $user,
    ], 403);
}

function render_not_found(array $user, string $message): void
{
    render('error', ['title' => 'Not found', 'message' => $message, 'currentUser' => $user], 404);
}

// ---- Work orders (SPEC.md section 7.4) ------------------------------------

function show_work_orders(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_VIEW_WORK_ORDERS);
    if ($user === null) {
        return;
    }

    render('work_orders', [
        'title' => $user['role'] === ROLE_MAINTENANCE_TECHNICIAN ? 'My Work Orders' : 'Work Orders',
        'currentUser' => $user,
        'workOrders' => visible_work_orders($pdo, $user),
    ]);
}

function show_work_order(callable $openDatabase): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_VIEW_WORK_ORDERS);
    if ($user === null) {
        return;
    }

    render_work_order_page($pdo, $user, requested_id(), flash: take_flash());
}

function handle_assign_work_order(callable $openDatabase): void
{
    $technicianId = is_string($_POST['technician_id'] ?? null) && ctype_digit($_POST['technician_id'])
        ? (int) $_POST['technician_id']
        : 0;

    run_work_order_action(
        $openDatabase,
        fn (\PDO $pdo, array $user, int $id): WorkOrderActionResult => assign_work_order($pdo, $user['id'], $id, $technicianId),
        'The work order was assigned.'
    );
}

function handle_start_intervention(callable $openDatabase): void
{
    run_work_order_action(
        $openDatabase,
        fn (\PDO $pdo, array $user, int $id): WorkOrderActionResult => start_intervention($pdo, $user['id'], $id),
        'The intervention was started.'
    );
}

function handle_complete_work_order(callable $openDatabase): void
{
    $correctiveActions = is_string($_POST['corrective_actions'] ?? null) ? $_POST['corrective_actions'] : '';

    run_work_order_action(
        $openDatabase,
        fn (\PDO $pdo, array $user, int $id): WorkOrderActionResult => complete_work_order($pdo, $user['id'], $id, $correctiveActions),
        'The work order was completed. The equipment remains unavailable until return to service is approved.',
        $correctiveActions
    );
}

function handle_approve_work_order(callable $openDatabase): void
{
    run_work_order_action(
        $openDatabase,
        fn (\PDO $pdo, array $user, int $id): WorkOrderActionResult => approve_work_order($pdo, $user['id'], $id),
        'Return to service was approved. The equipment is available.'
    );
}

/**
 * Common flow of every work order action: signed-in user from the
 * session, CSRF check, the business operation (which checks role,
 * ownership and current state), then post/redirect/get on success or the
 * current work order with the reason on failure.
 *
 * @param callable(\PDO, array, int): WorkOrderActionResult $operation
 */
function run_work_order_action(
    callable $openDatabase,
    callable $operation,
    string $successMessage,
    string $submittedText = ''
): void {
    $pdo = $openDatabase();
    $user = require_signed_in_user($pdo);
    if ($user === null) {
        return;
    }
    $workOrderId = requested_id();

    if (!is_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        render_work_order_page($pdo, $user, $workOrderId, EXPIRED_FORM_MESSAGE, 400, $submittedText);
        return;
    }
    if ($workOrderId === null) {
        render_not_found($user, 'The requested work order does not exist.');
        return;
    }

    $result = $operation($pdo, $user, $workOrderId);
    if ($result->isSuccessful()) {
        set_flash($successMessage);
        redirect(page_url('work-order') . '&id=' . $workOrderId);
        return;
    }

    match ($result->error) {
        WorkOrderError::NotAuthorized => render_forbidden($user),
        WorkOrderError::WorkOrderNotFound => render_not_found($user, 'The requested work order does not exist.'),
        default => render_work_order_page(
            $pdo,
            $user,
            $workOrderId,
            $result->error->message(),
            work_order_error_status($result->error),
            $result->submittedText ?? $submittedText
        ),
    };
}

function work_order_error_status(WorkOrderError $error): int
{
    return match ($error) {
        WorkOrderError::NotAuthorized => 403,
        WorkOrderError::WorkOrderNotFound => 404,
        WorkOrderError::InvalidTechnician, WorkOrderError::InvalidCorrectiveActions => 422,
        WorkOrderError::InvalidState, WorkOrderError::AlreadyApproved,
        WorkOrderError::BeforeFaultReport, WorkOrderError::BeforePreviousStep => 409,
        WorkOrderError::SaveFailed => 500,
    };
}

/**
 * Renders the work order with its current data, or 404/403 when it does
 * not exist or the user may not view it.
 */
function render_work_order_page(
    \PDO $pdo,
    array $user,
    ?int $workOrderId,
    ?string $error = null,
    int $status = 200,
    string $correctiveActions = '',
    ?string $flash = null
): void {
    $workOrder = $workOrderId === null ? null : work_order_details($pdo, $workOrderId);
    if ($workOrder === null) {
        render_not_found($user, 'The requested work order does not exist.');
        return;
    }
    if (!can_view_work_order($user, $workOrder)) {
        render_forbidden($user);
        return;
    }

    $actions = offered_work_order_actions($user, $workOrder);
    render('work_order', [
        'title' => 'Work order #' . $workOrder['id'],
        'currentUser' => $user,
        'workOrder' => $workOrder,
        'actions' => $actions,
        'technicians' => in_array(WORK_ORDER_ACTION_ASSIGN, $actions, true) ? assignable_technicians($pdo) : [],
        'flash' => $flash,
        'error' => $error,
        'correctiveActions' => $correctiveActions,
    ], $status);
}

// ---- Dashboard (SPEC.md section 7.5) ---------------------------------------

/**
 * Manager dashboard. PharmaFlow is called only after the permission
 * check, and a PharmaFlow failure only affects the demand section.
 */
function show_dashboard(callable $openDatabase, callable $loadPharmaFlowSettings): void
{
    $pdo = $openDatabase();
    $user = require_user_with_permission($pdo, PERMISSION_VIEW_DASHBOARD);
    if ($user === null) {
        return;
    }

    $dashboard = manager_dashboard($pdo);
    $settings = $loadPharmaFlowSettings();
    $demand = medication_equipment_demand(
        $pdo,
        fn (): array|PharmaFlowFailure => fetch_equipment_demand($settings, EQUIPMENT_TYPE_INFUSION_PUMP)
    );

    render('dashboard', [
        'title' => 'Dashboard',
        'currentUser' => $user,
        'dashboard' => $dashboard,
        'demand' => $demand,
        'demandFromLocalTestServer' => $settings instanceof PharmaFlowSettings && $settings->isLocalTestServer,
    ]);
}
