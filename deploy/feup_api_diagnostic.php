<?php

/*
 * MedAsset - temporary diagnostic page for the REST API server checks
 * (DEPLOYMENT.md, "API server checks"). Upload it only with the
 * developer's authorization, in its own temporary folder, open it, record
 * the output and delete the folder.
 *
 * It reads no configuration, private file or database, and writes
 * nothing. It shows versions and yes/no answers only: no user names,
 * paths, keys or passwords. The only outgoing request is one HTTPS GET to
 * https://gnomo.fe.up.pt/ (the server's own public page), with a 3-second
 * timeout, to check outgoing HTTPS.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

const OUTGOING_TEST_URL = 'https://gnomo.fe.up.pt/';
const OUTGOING_TIMEOUT_SECONDS = 3;

$yes = static fn (bool $value): string => $value ? 'yes' : 'no';

$lines = [];
$lines[] = 'MedAsset API diagnostic (delete this folder after use)';
$lines[] = '';
$lines[] = '[PHP used by the web server]';
$lines[] = 'PHP version: ' . PHP_VERSION;
$lines[] = 'Server API: ' . PHP_SAPI;
foreach (['openssl', 'curl', 'json'] as $extension) {
    $lines[] = "Extension {$extension}: " . $yes(extension_loaded($extension));
}
$lines[] = 'allow_url_fopen: ' . $yes((bool) ini_get('allow_url_fopen'));
$lines[] = 'https stream wrapper: ' . $yes(in_array('https', stream_get_wrappers(), true));

$lines[] = '';
$lines[] = '[Apache]';
if (function_exists('apache_get_modules')) {
    $modules = apache_get_modules();
    $lines[] = 'mod_rewrite loaded: ' . $yes(in_array('mod_rewrite', $modules, true));
} else {
    $lines[] = 'mod_rewrite loaded: unknown (apache_get_modules not available)';
}

$lines[] = '';
$lines[] = '[Request]';
$lines[] = 'HTTPS: ' . $yes(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$pathInfo = $_SERVER['PATH_INFO'] ?? null;
$lines[] = 'PATH_INFO received: ' . (is_string($pathInfo) && $pathInfo !== ''
    ? preg_replace('/[^A-Za-z0-9\/_-]/', '?', $pathInfo)
    : '(none)');
$lines[] = 'Reached through URL rewriting: ' . $yes(isset($_SERVER['REDIRECT_URL']) || isset($_SERVER['REDIRECT_STATUS']));

$lines[] = '';
$lines[] = '[Outgoing HTTPS to ' . OUTGOING_TEST_URL . ']';
if (ini_get('allow_url_fopen') && extension_loaded('openssl')) {
    $context = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => OUTGOING_TIMEOUT_SECONDS, 'ignore_errors' => true, 'follow_location' => 0],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $start = microtime(true);
    $stream = @fopen(OUTGOING_TEST_URL, 'rb', false, $context);
    $elapsed = (int) round((microtime(true) - $start) * 1000);
    if ($stream === false) {
        $lines[] = "PHP streams: failed after {$elapsed} ms (connection, certificate or timeout)";
    } else {
        $status = stream_get_meta_data($stream)['wrapper_data'][0] ?? '';
        fclose($stream);
        $lines[] = 'PHP streams: ' . (preg_match('/\s(\d{3})\s?/', (string) $status, $m) ? "HTTP {$m[1]}" : 'response') . ", certificate verified, {$elapsed} ms";
    }
} else {
    $lines[] = 'PHP streams: not tested (allow_url_fopen or openssl missing)';
}
if (extension_loaded('curl')) {
    $curl = curl_init(OUTGOING_TEST_URL);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY => true,
        CURLOPT_TIMEOUT => OUTGOING_TIMEOUT_SECONDS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $ok = curl_exec($curl) !== false;
    $lines[] = 'cURL: ' . ($ok ? 'HTTP ' . curl_getinfo($curl, CURLINFO_RESPONSE_CODE) . ', certificate verified' : 'failed (connection, certificate or timeout)');
    curl_close($curl);
} else {
    $lines[] = 'cURL: not available';
}

echo implode("\n", $lines), "\n";
