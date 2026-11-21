<?php

/*
 * MedAsset - temporary diagnostic page for the FEUP server (DEPLOYMENT.md, step 4).
 *
 * Upload it as ~/public_html/medasset/diag-7f3a9c2e5b41.php, open it once,
 * record the output, and delete it immediately.
 *
 * It is read-only towards the application: it creates no table, account or
 * folder. It writes only one test line to the private log file and one
 * temporary probe file that it deletes. It shows versions and yes/no
 * answers only: no user names, database names, passwords or full paths.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$yes = static fn (bool $value): string => $value ? 'yes' : 'no';

// Expected location: /home/<user>/public_html/medasset/<this file>.
$home = dirname(__DIR__, 2);
$app = $home . '/medasset_app';
$configFile = $app . '/config/local.production.php';
$logFile = $app . '/logs/php-errors.log';

$lines = [];
$lines[] = 'MedAsset diagnostic (delete this file after use)';
$lines[] = '';
$lines[] = '[PHP used by the web server]';
$lines[] = 'PHP version: ' . PHP_VERSION;
$lines[] = 'Server API: ' . PHP_SAPI;
foreach (['pdo_pgsql', 'mbstring', 'session'] as $extension) {
    $lines[] = "Extension {$extension}: " . $yes(extension_loaded($extension));
}
// get_cfg_var() returns the php.ini value; ini_get() would return the
// value set at the top of this page.
$lines[] = 'display_errors in php.ini: ' . var_export(get_cfg_var('display_errors'), true);
$lines[] = 'open_basedir set: ' . $yes((string) ini_get('open_basedir') !== '');

$processUser = (function_exists('posix_geteuid') && function_exists('posix_getpwuid'))
    ? (posix_getpwuid(posix_geteuid())['name'] ?? null)
    : null;
$fileOwner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner(__FILE__))['name'] ?? null) : null;
$lines[] = 'PHP runs as the owner of this file: '
    . ($processUser === null || $fileOwner === null ? 'unknown (posix functions not available)' : $yes($processUser === $fileOwner));

$lines[] = '';
$lines[] = '[Request]';
$lines[] = 'HTTPS: ' . $yes(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$lines[] = 'Application URL path (cookie path): ' . rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/') . '/';

$lines[] = '';
$lines[] = '[Private folder]';
$lines[] = 'Private folder exists: ' . $yes(is_dir($app));
$lines[] = 'Private folder readable by PHP: ' . $yes(is_dir($app) && is_readable($app));
$lines[] = 'Production configuration readable by PHP: ' . $yes(is_file($configFile) && is_readable($configFile));

$probe = $app . '/logs/diag-probe-' . bin2hex(random_bytes(4));
$canWrite = @file_put_contents($probe, 'probe') !== false;
if ($canWrite) {
    unlink($probe);
}
$lines[] = 'Log folder writable by PHP: ' . $yes($canWrite);

$logged = false;
if ($canWrite) {
    $sizeBefore = is_file($logFile) ? (int) filesize($logFile) : 0;
    ini_set('error_log', $logFile);
    error_log('MedAsset diagnostic: private log test');
    clearstatcache();
    $logged = is_file($logFile) && (int) filesize($logFile) > $sizeBefore;
}
$lines[] = 'error_log can write to the private log file: ' . $yes($logged);

$lines[] = '';
$lines[] = '[Sessions]';
session_name('MEDASSET_DIAG');
session_set_cookie_params(['lifetime' => 0, 'path' => rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/', 'httponly' => true, 'samesite' => 'Lax']);
$sessionOk = @session_start();
if ($sessionOk) {
    $_SESSION['diagnostic'] = true;
    $sessionOk = session_write_close();
    @session_start();
    session_destroy();
}
$lines[] = 'Session can be started and saved: ' . $yes($sessionOk);

$lines[] = '';
$lines[] = '[Database, read-only]';
if (!is_file($configFile) || !is_readable($configFile)) {
    $lines[] = 'Connection: not tested (configuration not readable)';
} else {
    $config = require $configFile;
    $db = is_array($config) ? ($config['db'] ?? null) : null;
    if (!is_array($db) || !isset($db['host'], $db['port'], $db['name'], $db['user'], $db['password'])) {
        $lines[] = 'Connection: not tested (incomplete db section)';
    } else {
        try {
            $pdo = new PDO(
                sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $db['host'], (int) $db['port'], $db['name']),
                $db['user'],
                $db['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec('SET default_transaction_read_only = on');
            $lines[] = 'Connection: OK';
            $lines[] = 'PostgreSQL server: ' . (string) $pdo->query('SHOW server_version')->fetchColumn();
            // Only the configured MedAsset schema (D019). to_regclass() also
            // sees tables without privileges, unlike information_schema.
            $schema = $db['schema'] ?? null;
            if (!is_string($schema) || preg_match('/^(?!pg_)[a-z_][a-z0-9_]{0,62}$/', $schema) !== 1 || $schema === 'public') {
                $lines[] = 'MedAsset schema: not configured or invalid (db.schema)';
            } else {
                $exists = $pdo->prepare('SELECT count(*) FROM pg_namespace WHERE nspname = :schema');
                $exists->execute(['schema' => $schema]);
                $lines[] = 'MedAsset schema exists: ' . $yes((int) $exists->fetchColumn() === 1);
                $present = 0;
                $check = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
                foreach (['users', 'equipment', 'fault_reports', 'work_orders'] as $table) {
                    $check->execute(['name' => '"' . $schema . '".' . $table]);
                    $present += (int) (bool) $check->fetchColumn();
                }
                $lines[] = 'MedAsset tables present in the schema: ' . $present . ' of 4';
            }
        } catch (PDOException $exception) {
            $lines[] = 'Connection: failed (SQLSTATE ' . (string) ($exception->errorInfo[0] ?? $exception->getCode()) . ')';
        }
    }
}

echo implode("\n", $lines), "\n";
