<?php

/*
 * Session and CSRF handling (ARCHITECTURE.md section 6).
 *
 * The session stores only the signed-in user's id and the CSRF token.
 * The user's identity for any operation always comes from the session,
 * never from submitted fields.
 */

declare(strict_types=1);

namespace MedAsset\Web;

const SESSION_NAME = 'MEDASSET_SESSION';

function is_https_request(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/**
 * Starts the session with secure cookie settings: HttpOnly, SameSite=Lax,
 * Secure when the request uses HTTPS, strict mode (unknown session ids
 * are rejected) and cookies only.
 */
function start_secure_session(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function is_valid_csrf_token(mixed $submitted): bool
{
    return is_string($submitted)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submitted);
}

/**
 * Signs the user in: a new session id (prevents session fixation), a new
 * CSRF token, and only the user id stored.
 */
function sign_in(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION = [
        'user_id' => $userId,
        'csrf_token' => bin2hex(random_bytes(32)),
    ];
}

/**
 * Signs the user out: clears the session data, destroys the session on
 * the server and removes the session cookie.
 */
function sign_out(): void
{
    $_SESSION = [];
    $parameters = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $parameters['path'],
        'secure' => $parameters['secure'],
        'httponly' => $parameters['httponly'],
        'samesite' => $parameters['samesite'],
    ]);
    session_destroy();
}

/**
 * Stores a one-time confirmation message, shown on the next page
 * (after a post/redirect/get).
 */
function set_flash(string $message): void
{
    $_SESSION['flash'] = $message;
}

function take_flash(): ?string
{
    $message = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    return is_string($message) ? $message : null;
}

function signed_in_user_id(): ?int
{
    $userId = $_SESSION['user_id'] ?? null;

    return is_int($userId) ? $userId : null;
}
