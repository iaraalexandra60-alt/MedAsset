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

use function MedAsset\authenticate_user;
use function MedAsset\Data\find_user_by_id;
use function MedAsset\list_inventory;
use function MedAsset\role_can;
use function MedAsset\role_label;

use const MedAsset\PERMISSION_VIEW_INVENTORY;

const ROUTES = [
    'login' => ['GET' => 'show_sign_in', 'POST' => 'handle_sign_in'],
    'logout' => ['POST' => 'handle_sign_out'],
    'inventory' => ['GET' => 'show_inventory'],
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
    $user = require_signed_in_user($pdo);
    if ($user === null) {
        return;
    }

    if (!role_can($user['role'], PERMISSION_VIEW_INVENTORY)) {
        render_forbidden($user);
        return;
    }

    render('inventory', [
        'title' => 'Equipment Inventory',
        'currentUser' => $user,
        'equipment' => list_inventory($pdo),
    ]);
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
