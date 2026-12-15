<?php

/*
 * MedAsset - temporary diagnostic page for the REST API server checks
 * (DEPLOYMENT.md, "API server checks", part B). Upload it only with the
 * developer's authorization, as index.php in its own temporary folder
 * under ~/public_html, run the checks and delete everything.
 *
 * Access: the page answers only when the request header
 * X-Diagnostic-Token equals the token stored OUTSIDE the public folder,
 * in ~/.medasset-apidiag/token.txt (at least 32 characters, created on
 * the server). Without it, it answers "Not Found". A header is not
 * written to the web server access logs, unlike a URL parameter.
 *
 * It does not read the MedAsset application folder, configuration or
 * database, and writes nothing. It shows versions and yes/no answers
 * only: no user names, paths, URLs of other users, keys or passwords.
 * Outgoing requests (GET, 3-second timeout, certificate verified, no key):
 * - https://gnomo.fe.up.pt/ (the server's own public page);
 * - optionally, the HTTPS address in ~/.medasset-apidiag/target.txt (for
 *   example the PharmaFlow API base URL). Only addresses starting with
 *   https://gnomo.fe.up.pt/~ are accepted; the address is not shown.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

// Expected location: <home>/public_html/<temporary folder>/index.php.
const PRIVATE_FOLDER_NAME = '.medasset-apidiag';
const TOKEN_HEADER = 'HTTP_X_DIAGNOSTIC_TOKEN';
const TOKEN_MIN_LENGTH = 32;
const OWN_HOST_URL = 'https://gnomo.fe.up.pt/';
const ALLOWED_TARGET_PREFIX = 'https://gnomo.fe.up.pt/~';
const OUTGOING_TIMEOUT_SECONDS = 3;

$privateFolder = dirname(__DIR__, 2) . '/' . PRIVATE_FOLDER_NAME;
$tokenFile = $privateFolder . '/token.txt';
$token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
$given = $_SERVER[TOKEN_HEADER] ?? '';
if (strlen($token) < TOKEN_MIN_LENGTH || !is_string($given) || !hash_equals($token, $given)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Not Found\n";
    exit;
}

header('Content-Type: text/plain; charset=UTF-8');
$yes = static fn (bool $value): string => $value ? 'yes' : 'no';

/** One HTTPS GET; returns a short result without the URL. */
function outgoing_check(string $url): array
{
    $result = [];
    if (ini_get('allow_url_fopen') && extension_loaded('openssl')) {
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => OUTGOING_TIMEOUT_SECONDS, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $start = microtime(true);
        $stream = @fopen($url, 'rb', false, $context);
        $elapsed = (int) round((microtime(true) - $start) * 1000);
        if ($stream === false) {
            $result[] = "PHP streams: failed after {$elapsed} ms (connection, certificate or timeout)";
        } else {
            $status = (string) (stream_get_meta_data($stream)['wrapper_data'][0] ?? '');
            fclose($stream);
            $code = preg_match('/\s(\d{3})(\s|$)/', $status, $m) ? "HTTP {$m[1]}" : 'response';
            $result[] = "PHP streams: {$code}, certificate verified, {$elapsed} ms";
        }
    } else {
        $result[] = 'PHP streams: not tested (allow_url_fopen or openssl missing)';
    }
    if (extension_loaded('curl')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_TIMEOUT => OUTGOING_TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $ok = curl_exec($curl) !== false;
        $result[] = 'cURL: ' . ($ok ? 'HTTP ' . curl_getinfo($curl, CURLINFO_RESPONSE_CODE) . ', certificate verified' : 'failed (connection, certificate or timeout)');
        curl_close($curl);
    } else {
        $result[] = 'cURL: not available';
    }

    return $result;
}

$lines = [];
$lines[] = 'MedAsset API diagnostic (delete the temporary folders after use)';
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
$lines[] = function_exists('apache_get_modules')
    ? 'mod_rewrite loaded: ' . $yes(in_array('mod_rewrite', apache_get_modules(), true))
    : 'mod_rewrite loaded: unknown (apache_get_modules not available)';

$lines[] = '';
$lines[] = '[Request]';
$lines[] = 'HTTPS: ' . $yes(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$pathInfo = $_SERVER['PATH_INFO'] ?? null;
$lines[] = 'PATH_INFO received: ' . (is_string($pathInfo) && $pathInfo !== ''
    ? preg_replace('/[^A-Za-z0-9\/_-]/', '?', $pathInfo)
    : '(none)');
$lines[] = 'Reached through URL rewriting: ' . $yes(isset($_SERVER['REDIRECT_URL']) || isset($_SERVER['REDIRECT_STATUS']));
$lines[] = 'Custom request header received: yes';

$lines[] = '';
$lines[] = '[Outgoing HTTPS to ' . OWN_HOST_URL . ']';
array_push($lines, ...outgoing_check(OWN_HOST_URL));

$lines[] = '';
$lines[] = '[Outgoing HTTPS to the address in target.txt]';
$targetFile = $privateFolder . '/target.txt';
$target = is_file($targetFile) ? trim((string) file_get_contents($targetFile)) : '';
if ($target === '') {
    $lines[] = 'not tested (no target.txt)';
} elseif (!str_starts_with($target, ALLOWED_TARGET_PREFIX) || preg_match('/\s/', $target) === 1) {
    $lines[] = 'not tested (the address must start with ' . ALLOWED_TARGET_PREFIX . ')';
} else {
    array_push($lines, ...outgoing_check($target));
}

echo implode("\n", $lines), "\n";
