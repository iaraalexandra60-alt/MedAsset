<?php

/*
 * HTTP response helpers: security headers, escaping, rendering and
 * redirects. Views receive only prepared values; they contain no SQL.
 */

declare(strict_types=1);

namespace MedAsset\Web;

const VIEWS_DIRECTORY = __DIR__ . '/../../views';

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self'; form-action 'self'; "
        . "frame-ancestors 'none'; base-uri 'none'");
    header('Cache-Control: no-store');
}

/**
 * Escapes a value for HTML text and attributes.
 */
function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Renders a view inside the layout.
 *
 * @param array<string, mixed> $data Variables for the view and the layout.
 */
function render(string $view, array $data = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');

    $data += ['title' => 'MedAsset', 'currentUser' => null];
    extract($data, EXTR_SKIP);

    ob_start();
    require VIEWS_DIRECTORY . '/' . $view . '.php';
    $content = ob_get_clean();

    require VIEWS_DIRECTORY . '/layout.php';
}

function redirect(string $location, int $status = 303): void
{
    http_response_code($status);
    header('Location: ' . $location);
}

function page_url(string $page): string
{
    return 'index.php?page=' . rawurlencode($page);
}

/**
 * Formats a stored UTC timestamp in the Europe/Lisbon time zone
 * (ARCHITECTURE.md section 5). Returns an empty string for null.
 */
function local_datetime(string|\DateTimeInterface|null $timestamp): string
{
    if ($timestamp === null) {
        return '';
    }
    $moment = is_string($timestamp) ? new \DateTimeImmutable($timestamp) : \DateTimeImmutable::createFromInterface($timestamp);

    return $moment->setTimezone(new \DateTimeZone('Europe/Lisbon'))->format('Y-m-d H:i');
}
