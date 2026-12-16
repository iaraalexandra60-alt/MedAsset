<?php

/*
 * Outgoing HTTP client for the PharmaFlow API (D021, D024, D026).
 *
 * Generic transport only: settings, one GET request with PHP streams and
 * the checks that apply to every PharmaFlow response (status, content
 * type, size, JSON object). What a response means is decided by the
 * contract files (for example src/integration/equipment_demand.php).
 *
 * Security:
 * - the base URL and the key come only from the private configuration
 *   (or, in the test environment, from test variables);
 * - HTTPS with certificate verification; plain HTTP is accepted only for
 *   a local test server (127.0.0.1 or localhost) outside production;
 * - the key is sent only in the X-API-Key header, never in the URL;
 * - redirects are not followed, so the key is never sent elsewhere;
 * - failures are reported as a PharmaFlowFailure value; the URL, the key
 *   and the response body are never shown or logged.
 */

declare(strict_types=1);

namespace MedAsset\Integration;

use SensitiveParameter;

/** Maximum time for one request (agreed with PharmaFlow, API.md section 1). */
const PHARMAFLOW_TIMEOUT_SECONDS = 3.0;

/** Larger responses are rejected as invalid. */
const PHARMAFLOW_MAX_RESPONSE_BYTES = 65536;

const PHARMAFLOW_JSON_MAX_DEPTH = 8;
const PHARMAFLOW_KEY_MIN_LENGTH = 32;
const PHARMAFLOW_KEY_PLACEHOLDER_PREFIX = 'replace-with';

/** Hosts accepted over plain HTTP, outside production only (local test server). */
const PHARMAFLOW_LOCAL_HOSTS = ['127.0.0.1', 'localhost'];

/**
 * Environment variables with a fictional PharmaFlow URL and key for the
 * automated tests. Read only when the environment is "test".
 */
const TEST_PHARMAFLOW_URL_VARIABLE = 'MEDASSET_TEST_PHARMAFLOW_URL';
const TEST_PHARMAFLOW_KEY_VARIABLE = 'MEDASSET_TEST_PHARMAFLOW_KEY';

/**
 * Why PharmaFlow data could not be used. The messages are safe to show
 * to a manager: no URL, key, status line or response content.
 */
enum PharmaFlowFailure: string
{
    case NotConfigured = 'not_configured';
    case Unreachable = 'unreachable';
    case Timeout = 'timeout';
    case Unauthorized = 'unauthorized';
    case ErrorStatus = 'error_status';
    case InvalidResponse = 'invalid_response';

    public function message(): string
    {
        return match ($this) {
            self::NotConfigured => 'The connection to PharmaFlow is not configured.',
            self::Unreachable => 'PharmaFlow could not be reached.',
            self::Timeout => 'PharmaFlow did not answer within 3 seconds.',
            self::Unauthorized => 'PharmaFlow did not accept the MedAsset API key.',
            self::ErrorStatus => 'PharmaFlow answered with an error.',
            self::InvalidResponse => 'PharmaFlow sent a response that MedAsset could not read.',
        };
    }
}

/**
 * Validated PharmaFlow settings. The key is hidden from var_dump() and
 * print_r(), and marked as sensitive so it is left out of stack traces.
 */
final readonly class PharmaFlowSettings
{
    public function __construct(
        public string $baseUrl,
        #[SensitiveParameter] public string $apiKey,
        public bool $isLocalTestServer,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => '(hidden)', 'apiKey' => '(hidden)', 'isLocalTestServer' => $this->isLocalTestServer];
    }
}

/**
 * Reads 'pharmaflow' => ['base_url' => ..., 'api_key' => ...] from the
 * private configuration. In the test environment, the test variables
 * replace it. Returns NotConfigured when the section is missing or
 * invalid: placeholder or short key, URL that is not HTTPS (except a
 * local test server outside production), URL with credentials, query or
 * fragment, or a key with characters not allowed in a header.
 *
 * @param array<string, mixed> $config
 */
function pharmaflow_settings(array $config, string $environment): PharmaFlowSettings|PharmaFlowFailure
{
    $section = is_array($config['pharmaflow'] ?? null) ? $config['pharmaflow'] : [];
    $baseUrl = $section['base_url'] ?? null;
    $apiKey = $section['api_key'] ?? null;

    if ($environment === 'test') {
        $testUrl = getenv(TEST_PHARMAFLOW_URL_VARIABLE);
        $testKey = getenv(TEST_PHARMAFLOW_KEY_VARIABLE);
        if (is_string($testUrl) && is_string($testKey)) {
            [$baseUrl, $apiKey] = [$testUrl, $testKey];
        }
    }

    if (!is_string($apiKey) || !is_valid_pharmaflow_key($apiKey) || !is_string($baseUrl)) {
        return PharmaFlowFailure::NotConfigured;
    }

    $url = parse_url($baseUrl);
    if (!is_array($url) || !isset($url['scheme'], $url['host'])
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        return PharmaFlowFailure::NotConfigured;
    }
    $scheme = strtolower($url['scheme']);
    $isLocal = in_array(strtolower($url['host']), PHARMAFLOW_LOCAL_HOSTS, true);
    $allowed = $scheme === 'https' || ($scheme === 'http' && $isLocal && $environment !== 'production');
    if (!$allowed) {
        return PharmaFlowFailure::NotConfigured;
    }

    return new PharmaFlowSettings(rtrim($baseUrl, '/'), $apiKey, $isLocal);
}

/**
 * At least 32 visible ASCII characters (no spaces or line breaks, so the
 * header cannot be split), and not the example placeholder.
 */
function is_valid_pharmaflow_key(#[SensitiveParameter] string $key): bool
{
    return strlen($key) >= PHARMAFLOW_KEY_MIN_LENGTH
        && !str_starts_with($key, PHARMAFLOW_KEY_PLACEHOLDER_PREFIX)
        && preg_match('/^[\x21-\x7E]+$/', $key) === 1;
}

/**
 * Stream context options of every PharmaFlow request: GET, the key in a
 * header, the timeout, no redirects, and certificate verification.
 *
 * @return array<string, array<string, mixed>>
 */
function pharmaflow_stream_options(#[SensitiveParameter] string $apiKey, float $timeoutSeconds): array
{
    return [
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nX-API-Key: {$apiKey}\r\nUser-Agent: MedAsset",
            'timeout' => $timeoutSeconds,
            'follow_location' => 0,
            'max_redirects' => 1,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ],
    ];
}

/**
 * GET {base URL}/{path}?{query} and returns the decoded JSON object.
 *
 * Accepted only: status 200, a JSON content type, at most
 * PHARMAFLOW_MAX_RESPONSE_BYTES, and a JSON object as the body. The whole
 * request must finish within the timeout.
 *
 * @param array<string, string> $query
 * @return array<string, mixed>|PharmaFlowFailure
 */
function pharmaflow_get_json(
    PharmaFlowSettings $settings,
    string $path,
    array $query,
    float $timeoutSeconds = PHARMAFLOW_TIMEOUT_SECONDS
): array|PharmaFlowFailure {
    $url = $settings->baseUrl . '/' . ltrim($path, '/')
        . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    $context = stream_context_create(pharmaflow_stream_options($settings->apiKey, $timeoutSeconds));
    $deadline = microtime(true) + $timeoutSeconds;

    // fopen() waits for the status line and headers (up to the timeout);
    // the @ keeps PHP warnings, which could contain the URL, out of logs.
    $stream = @fopen($url, 'rb', false, $context);
    if ($stream === false) {
        return microtime(true) >= $deadline - 0.05 ? PharmaFlowFailure::Timeout : PharmaFlowFailure::Unreachable;
    }

    try {
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $status = response_status_code(is_array($headers) ? $headers : []);
        if ($status === 401 || $status === 403) {
            return PharmaFlowFailure::Unauthorized;
        }
        if ($status !== 200) {
            // Redirects (3xx) are not followed and count as errors too.
            return $status === null ? PharmaFlowFailure::InvalidResponse : PharmaFlowFailure::ErrorStatus;
        }
        if (!is_json_content_type(response_header($headers, 'content-type'))) {
            return PharmaFlowFailure::InvalidResponse;
        }

        $body = read_limited_body($stream, $deadline);
        if ($body instanceof PharmaFlowFailure) {
            return $body;
        }
    } finally {
        fclose($stream);
    }

    try {
        $decoded = json_decode($body, true, PHARMAFLOW_JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return PharmaFlowFailure::InvalidResponse;
    }

    return is_array($decoded) && ($decoded === [] || !array_is_list($decoded))
        ? $decoded
        : PharmaFlowFailure::InvalidResponse;
}

/**
 * Reads the body until the end, the size limit or the deadline.
 *
 * @param resource $stream
 */
function read_limited_body($stream, float $deadline): string|PharmaFlowFailure
{
    $body = '';
    while (!feof($stream)) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return PharmaFlowFailure::Timeout;
        }
        stream_set_timeout($stream, (int) floor($remaining), (int) (fmod($remaining, 1.0) * 1_000_000));
        $chunk = fread($stream, 8192);
        if ($chunk === false) {
            return PharmaFlowFailure::Unreachable;
        }
        // Only an empty read is a timeout: on Windows the "timed_out" flag
        // can also be set on a read that did return data.
        if ($chunk === '' && stream_get_meta_data($stream)['timed_out']) {
            return PharmaFlowFailure::Timeout;
        }
        $body .= $chunk;
        if (strlen($body) > PHARMAFLOW_MAX_RESPONSE_BYTES) {
            return PharmaFlowFailure::InvalidResponse;
        }
    }

    return $body;
}

/**
 * Status code of the response (the first line, as redirects are not
 * followed), or null if it cannot be read.
 *
 * @param list<mixed> $headers
 */
function response_status_code(array $headers): ?int
{
    $statusLine = $headers[0] ?? null;

    return is_string($statusLine) && preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})(?:\s|$)#', $statusLine, $match) === 1
        ? (int) $match[1]
        : null;
}

/**
 * Value of a response header (case-insensitive name), or null.
 *
 * @param list<mixed> $headers
 */
function response_header(array $headers, string $name): ?string
{
    foreach ($headers as $line) {
        if (is_string($line) && stripos($line, $name . ':') === 0) {
            return trim(substr($line, strlen($name) + 1));
        }
    }

    return null;
}

function is_json_content_type(?string $contentType): bool
{
    return $contentType !== null && preg_match('#^application/json\s*(;|$)#i', $contentType) === 1;
}

/**
 * One line in the private log (D017) with fixed words, the operation and
 * the reason only. Never the URL, the key or the response.
 */
function log_pharmaflow_failure(string $operation, PharmaFlowFailure $failure): void
{
    error_log(sprintf(
        'MedAsset integration failure: service=pharmaflow operation=%s reason=%s',
        preg_replace('/[^a-z0-9_-]/i', '', $operation),
        $failure->value
    ));
}
