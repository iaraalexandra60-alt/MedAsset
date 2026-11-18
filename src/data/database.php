<?php

/*
 * Shared database connection code.
 *
 * Every part of the application (and the tests) opens PostgreSQL
 * connections through these functions, so connection options are
 * defined in one place.
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;
use PDOException;
use RuntimeException;

const DATABASE_CONFIG_KEYS = ['host', 'port', 'name', 'user', 'password'];

/**
 * Loads and validates the "db" section of a private configuration file,
 * such as config/local.php or config/local.test.php.
 *
 * @return array{host: string, port: int, name: string, user: string, password: string}
 */
function load_database_config(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Database configuration file not found: ' . basename($path));
    }

    $config = require $path;
    $db = is_array($config) ? ($config['db'] ?? null) : null;
    if (!is_array($db)) {
        throw new RuntimeException('Database configuration has no "db" section: ' . basename($path));
    }

    foreach (DATABASE_CONFIG_KEYS as $key) {
        if (!isset($db[$key]) || $db[$key] === '') {
            throw new RuntimeException("Database configuration is missing \"db.{$key}\": " . basename($path));
        }
    }

    return $db;
}

/**
 * Opens a PDO connection to PostgreSQL.
 *
 * Errors throw exceptions. On failure, the original PDO message is not
 * propagated, so connection details never reach the user or the logs.
 * The session time zone is UTC, as required for stored timestamps.
 */
function connect_database(#[\SensitiveParameter] array $db): PDO
{
    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5',
        $db['host'],
        (int) $db['port'],
        $db['name']
    );

    try {
        $pdo = new PDO($dsn, $db['user'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $exception) {
        throw new RuntimeException(
            'Could not connect to the database (SQLSTATE ' . ($exception->getCode() ?: 'unknown') . '). '
            . 'Check the private configuration and that PostgreSQL is running.'
        );
    }

    $pdo->exec("SET TIME ZONE 'UTC'");

    return $pdo;
}
