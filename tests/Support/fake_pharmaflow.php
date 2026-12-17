<?php

/*
 * SIMULATED PharmaFlow API - for automated tests only (D026).
 *
 * Router script for PHP's built-in server, started by FakePharmaFlow.
 * It is never part of the application and its answers are not real
 * PharmaFlow data.
 *
 * Variables of the server process:
 * - FAKE_PHARMAFLOW_STATE_DIR: folder with scenario.json (the answer to
 *   give) and requests.jsonl (one line per request received);
 * - FAKE_PHARMAFLOW_KEY: the fictional key it accepts.
 *
 * scenario.json: {"status": 200, "content_type": "application/json",
 * "body": "...", "delay_seconds": 0, "location": null}. Without a
 * scenario it answers 404.
 *
 * Every request is recorded with its method, path, query and whether the
 * X-API-Key header was present and correct (never the header value).
 * Like the real API, a request without the correct key gets 401 and a
 * request without the "type" parameter gets 400.
 */

declare(strict_types=1);

$stateDir = (string) getenv('FAKE_PHARMAFLOW_STATE_DIR');
$expectedKey = (string) getenv('FAKE_PHARMAFLOW_KEY');
$givenKey = $_SERVER['HTTP_X_API_KEY'] ?? null;
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

file_put_contents($stateDir . '/requests.jsonl', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $path,
    'query' => $_GET,
    'key_present' => is_string($givenKey),
    'key_valid' => is_string($givenKey) && $expectedKey !== '' && hash_equals($expectedKey, $givenKey),
]) . "\n", FILE_APPEND | LOCK_EX);

$scenarioFile = $stateDir . '/scenario.json';
$scenario = is_file($scenarioFile) ? json_decode((string) file_get_contents($scenarioFile), true) : null;
if (!is_array($scenario)) {
    $scenario = ['status' => 404, 'content_type' => 'application/json', 'body' => '{"error":{"code":"not_found","message":"Not found."}}'];
}

if (!is_string($givenKey) || $expectedKey === '' || !hash_equals($expectedKey, $givenKey)) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":{"code":"unauthorized","message":"A valid X-API-Key header is required."}}';
    return true;
}

// Like the real API: the "type" parameter is required.
if (!isset($_GET['type'])) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":{"code":"validation_failed","message":"The type parameter is required."}}';
    return true;
}

$delay = (float) ($scenario['delay_seconds'] ?? 0);
if ($delay > 0) {
    usleep((int) ($delay * 1_000_000));
}

http_response_code((int) ($scenario['status'] ?? 200));
if (isset($scenario['location'])) {
    header('Location: ' . $scenario['location']);
}
if (isset($scenario['content_type'])) {
    header('Content-Type: ' . $scenario['content_type']);
}
echo (string) ($scenario['body'] ?? '');

return true;
