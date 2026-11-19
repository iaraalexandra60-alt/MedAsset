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

use function MedAsset\authenticate_user;
use function MedAsset\Data\find_user_by_id;
use function MedAsset\equipment_details;
use function MedAsset\fault_report_confirmation;
use function MedAsset\list_inventory;
use function MedAsset\role_can;
use function MedAsset\role_label;
use function MedAsset\submit_fault_report;

use const MedAsset\PERMISSION_REPORT_FAULT;
use const MedAsset\PERMISSION_VIEW_EQUIPMENT_DETAILS;
use const MedAsset\PERMISSION_VIEW_INVENTORY;

const ROUTES = [
    'login' => ['GET' => 'show_sign_in', 'POST' => 'handle_sign_in'],
    'logout' => ['POST' => 'handle_sign_out'],
    'inventory' => ['GET' => 'show_inventory'],
    'equipment' => ['GET' => 'show_equipment'],
    'report' => ['GET' => 'show_fault_report_form', 'POST' => 'handle_fault_report'],
    'report-confirmation' => ['GET' => 'show_fault_report_confirmation'],
];

const MAX_USERNAME_LENGTH = 50;
const MAX_PASSWORD_LENGTH = 200;
const INVALID_CREDENTIALS_MESSAGE = 'Invalid username or password.';
const EXPIRED_FORM_MESSAGE = 'Your session has expired. Please try again.';

/**
 * Dispatches the current request. $openDatabase opens the connection
 * lazily, only for handlers that need it.
 */
function handle_request(callable $openDatabase): void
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

    (__NAMESPACE__ . '\\' . $handler)($openDatabase);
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
        // Re-read the details so the page shows the current availability.
        FaultReportError::EquipmentUnavailable => render_fault_report_form($user, equipment_details($pdo, $equipmentId), $description, $result->error->message(), 409),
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

function render_fault_report_form(
    array $user,
    array $details,
    string $description = '',
    ?string $error = null,
    int $status = 200
): void {
    render('report_form', [
        'title' => 'Report fault',
        'currentUser' => $user,
        'details' => $details,
        'isAvailable' => $details['availability'] === Availability::Available,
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
