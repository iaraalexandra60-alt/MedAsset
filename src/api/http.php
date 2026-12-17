<?php

/*
 * JSON responses and errors of the REST API (D021, D023).
 *
 * Every response is JSON with no-store caching. Errors use the agreed
 * format {"error": {"code": "...", "message": "..."}} with fixed, safe
 * messages: no SQL, paths, exception messages or credentials.
 */

declare(strict_types=1);

namespace MedAsset\Api;

/**
 * API errors: stable code, HTTP status and fixed message. The codes of
 * the equipment endpoint belong to its provisional contract (API.md).
 */
enum ApiError: string
{
    case Unauthorized = 'unauthorized';
    case Forbidden = 'forbidden';
    case HttpsRequired = 'https_required';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case InvalidParameter = 'invalid_parameter';
    case UnknownDepartment = 'unknown_department';
    case UnknownEquipmentType = 'unknown_equipment_type';
    case ServiceUnavailable = 'service_unavailable';
    case InternalError = 'internal_error';

    public function status(): int
    {
        return match ($this) {
            self::Unauthorized => 401,
            self::HttpsRequired, self::Forbidden => 403,
            self::NotFound, self::UnknownDepartment => 404,
            self::InvalidParameter, self::UnknownEquipmentType => 400,
            self::MethodNotAllowed => 405,
            self::ServiceUnavailable => 503,
            self::InternalError => 500,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::Unauthorized => 'A valid X-API-Key header is required.',
            self::HttpsRequired => 'HTTPS is required.',
            self::Forbidden => 'This client is not allowed to use this resource.',
            self::NotFound => 'The requested resource does not exist.',
            self::MethodNotAllowed => 'This HTTP method is not allowed for this resource.',
            self::InvalidParameter => 'A query parameter is missing, unknown or invalid.',
            self::UnknownDepartment => 'The department does not exist.',
            self::UnknownEquipmentType => 'The equipment type does not exist.',
            self::ServiceUnavailable => 'The API is not available.',
            self::InternalError => 'The request could not be completed.',
        };
    }
}

function send_api_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
}

/**
 * @param array<string, mixed> $body
 */
function send_json(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * @return array{error: array{code: string, message: string}}
 */
function error_body(ApiError $error): array
{
    return ['error' => ['code' => $error->value, 'message' => $error->message()]];
}

function send_error(ApiError $error): void
{
    send_json(error_body($error), $error->status());
}
