<?php

/*
 * MedAsset local database connection check.
 *
 * Usage (from the project root):
 *   php database/setup/check_connection.php
 *
 * For each environment it:
 *   1. Connects with PDO using the private configuration file.
 *   2. Confirms the database and user actually used.
 *   3. Confirms that the role has no administrative privileges.
 *   4. Confirms that the role can create tables in its own database.
 *   5. Tries to connect to the other environment's database with the
 *      same credentials and expects the connection to be refused.
 *
 * Passwords are never printed. Exit code 0 means every check passed.
 */

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 2);

$environments = [
    'development' => ['config' => 'config/local.php', 'other' => 'test'],
    'test' => ['config' => 'config/local.test.php', 'other' => 'development'],
];

$failures = 0;

function report(bool $passed, string $message): void
{
    global $failures;
    if (!$passed) {
        $failures++;
    }
    echo ($passed ? '  PASS  ' : '  FAIL  ') . $message . PHP_EOL;
}

function loadDatabaseConfig(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException("Configuration file not found: {$path}");
    }
    $config = require $path;
    $required = ['host', 'port', 'name', 'user', 'password'];
    foreach ($required as $key) {
        if (!isset($config['db'][$key]) || $config['db'][$key] === '') {
            throw new RuntimeException("Missing db.{$key} in {$path}");
        }
    }
    return $config['db'];
}

function connect(array $db, string $databaseName): PDO
{
    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5',
        $db['host'],
        (int) $db['port'],
        $databaseName
    );
    return new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$configs = [];
foreach ($environments as $label => $environment) {
    try {
        $configs[$label] = loadDatabaseConfig($projectRoot . '/' . $environment['config']);
    } catch (RuntimeException $exception) {
        echo "[{$label}] " . $exception->getMessage() . PHP_EOL;
        $failures++;
    }
}

foreach ($environments as $label => $environment) {
    if (!isset($configs[$label])) {
        continue;
    }
    $db = $configs[$label];
    echo PHP_EOL . "[{$label}] {$environment['config']}" . PHP_EOL;

    try {
        $pdo = connect($db, $db['name']);
    } catch (PDOException $exception) {
        report(false, "PDO connection to {$db['name']} as {$db['user']}: " . $exception->getMessage());
        continue;
    }
    report(true, "PDO connection to {$db['name']}");

    $session = $pdo->query(
        'SELECT current_database() AS database, current_user AS username,
                current_setting(\'server_version\') AS server_version,
                current_setting(\'server_encoding\') AS encoding'
    )->fetch();
    echo "        database={$session['database']} user={$session['username']}"
        . " server={$session['server_version']} encoding={$session['encoding']}" . PHP_EOL;
    report($session['database'] === $db['name'], "Database actually used is {$db['name']}");
    report($session['username'] === $db['user'], "User actually used is {$db['user']}");

    $role = $pdo->query(
        'SELECT rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls
         FROM pg_roles WHERE rolname = current_user'
    )->fetch();
    $privileged = array_keys(array_filter($role));
    report($privileged === [], 'No superuser or administrative role attributes'
        . ($privileged === [] ? '' : ' (found: ' . implode(', ', $privileged) . ')'));

    $canCreate = $pdo->query("SELECT has_schema_privilege('public', 'CREATE') AS allowed")->fetch();
    report($canCreate['allowed'] === true, 'Can create tables in its own database (schema public)');

    $other = $configs[$environment['other']] ?? null;
    if ($other === null) {
        report(false, 'Other environment configuration unavailable; separation not checked');
        continue;
    }

    try {
        connect($db, $other['name']);
        report(false, "Connection to {$other['name']} as {$db['user']} was accepted (expected refusal)");
    } catch (PDOException $exception) {
        $refusedByPrivilege = str_contains($exception->getMessage(), 'permission denied for database');
        report(
            $refusedByPrivilege,
            "Connection to {$other['name']} as {$db['user']} refused"
            . ($refusedByPrivilege ? ' (no CONNECT privilege)' : ': ' . $exception->getMessage())
        );
    }
}

echo PHP_EOL . ($failures === 0 ? 'All checks passed.' : "{$failures} check(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
