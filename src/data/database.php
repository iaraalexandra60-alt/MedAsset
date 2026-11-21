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
 * Accepted names for the optional "db.schema" key: lowercase letters,
 * digits and underscores, starting with a letter or underscore, at most
 * 63 characters (the PostgreSQL limit), and not a reserved "pg_" name.
 * The name is placed in SQL as a quoted identifier, so it must be safe.
 */
const DATABASE_SCHEMA_PATTERN = '/^(?!pg_)[a-z_][a-z0-9_]{0,62}$/';

/**
 * Loads and validates the "db" section of a private configuration file,
 * such as config/local.php or config/local.test.php.
 *
 * The optional "schema" key names the only PostgreSQL schema where the
 * application looks for its tables (used in production, see D019).
 *
 * @return array{host: string, port: int, name: string, user: string, password: string, schema?: string}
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

    if (array_key_exists('schema', $db)) {
        validate_schema_name($db['schema']);
    }

    return $db;
}

/**
 * Throws when the value is not an accepted schema name.
 */
function validate_schema_name(mixed $schema): string
{
    if (!is_string($schema) || preg_match(DATABASE_SCHEMA_PATTERN, $schema) !== 1) {
        throw new RuntimeException(
            'Database configuration has an invalid "db.schema": use lowercase letters, digits and underscores.'
        );
    }

    return $schema;
}

/**
 * Returns the schema name as a quoted SQL identifier, after validation.
 */
function quote_schema_name(string $schema): string
{
    return '"' . validate_schema_name($schema) . '"';
}

/**
 * Opens a PDO connection to PostgreSQL.
 *
 * Errors throw exceptions. On failure, the original PDO message is not
 * propagated, so connection details never reach the user or the logs.
 * The session time zone is UTC, as required for stored timestamps.
 *
 * When "schema" is set, the search_path contains only that schema, without
 * "public": unqualified table names resolve there, and a missing table
 * raises an error instead of silently using a table of another account.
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
    if (isset($db['schema'])) {
        $pdo->exec('SET search_path TO ' . quote_schema_name($db['schema']));
    }

    return $pdo;
}
