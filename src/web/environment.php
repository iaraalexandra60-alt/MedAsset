<?php

/*
 * Selection of the web application's environment (decision D013, D018).
 *
 * The environment is chosen by the server, never by HTTP parameters,
 * headers or cookies:
 * 1. the MEDASSET_ENV environment variable of the server process, if set;
 * 2. otherwise, the private file config/local.environment.php, if present
 *    (used on the FEUP server, where no environment variable is set);
 * 3. otherwise, "development".
 */

declare(strict_types=1);

namespace MedAsset\Web;

use PDO;
use RuntimeException;

use MedAsset\Integration\PharmaFlowFailure;
use MedAsset\Integration\PharmaFlowSettings;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Integration\pharmaflow_settings;

/**
 * Allowed environments. "database" is the required database name; null
 * means the name comes from the private configuration, which must then
 * declare the environment explicitly and must not use a local database.
 */
const ENVIRONMENTS = [
    'development' => ['config' => 'config/local.php', 'database' => 'medasset_dev'],
    'test' => ['config' => 'config/local.test.php', 'database' => 'medasset_test'],
    'production' => ['config' => 'config/local.production.php', 'database' => null],
];

const LOCAL_DATABASE_NAMES = ['medasset_dev', 'medasset_test'];
const ENVIRONMENT_FILE = 'config/local.environment.php';

/**
 * Returns the configured environment name. Any value outside the
 * allowlist stops the application.
 */
function current_environment(?string $projectRoot = null): string
{
    $value = getenv('MEDASSET_ENV');
    if ($value === false || $value === '') {
        $file = $projectRoot === null ? null : $projectRoot . '/' . ENVIRONMENT_FILE;
        $value = ($file !== null && is_file($file)) ? require $file : 'development';
    }

    if (!is_string($value) || !array_key_exists($value, ENVIRONMENTS)) {
        throw new RuntimeException('Unsupported environment value.');
    }

    return $value;
}

/**
 * Reads the whole private configuration file of the environment.
 *
 * @return array<string, mixed>
 */
function load_environment_config(string $projectRoot, string $environment): array
{
    $path = $projectRoot . '/' . ENVIRONMENTS[$environment]['config'];
    if (!is_file($path)) {
        throw new RuntimeException('The configuration file of the selected environment was not found.');
    }
    $config = require $path;
    if (!is_array($config)) {
        throw new RuntimeException('The configuration file of the selected environment is invalid.');
    }

    return $config;
}

/**
 * Throws unless the configuration may be used for the environment:
 * development and test must use their own database; production must
 * declare 'environment' => 'production', must not use a local database
 * and must name its own schema in "db.schema" (not "public", see D019).
 */
function assert_environment_config(string $environment, array $config, array $db): void
{
    $expected = ENVIRONMENTS[$environment]['database'];
    if ($expected !== null) {
        if ($db['name'] !== $expected) {
            throw new RuntimeException('The configuration does not match the selected environment.');
        }
        return;
    }

    if (($config['environment'] ?? null) !== $environment) {
        throw new RuntimeException('The configuration does not declare the selected environment.');
    }
    if (in_array($db['name'], LOCAL_DATABASE_NAMES, true)) {
        throw new RuntimeException('The production configuration points to a local database.');
    }
    if (!isset($db['schema']) || $db['schema'] === 'public') {
        throw new RuntimeException('The production configuration must name its own schema in "db.schema" (not "public").');
    }
}

/**
 * Opens the database connection of the current environment, after
 * checking that its configuration targets the right database.
 */
function open_environment_database(string $projectRoot): PDO
{
    $environment = current_environment($projectRoot);
    $config = load_environment_config($projectRoot, $environment);
    $db = load_database_config($projectRoot . '/' . ENVIRONMENTS[$environment]['config']);
    assert_environment_config($environment, $config, $db);

    return connect_database($db);
}

/**
 * PharmaFlow client settings of the current environment (D026), from the
 * 'pharmaflow' section of its private configuration. NotConfigured when
 * the section is missing or invalid.
 */
function load_pharmaflow_settings(string $projectRoot): PharmaFlowSettings|PharmaFlowFailure
{
    $environment = current_environment($projectRoot);

    return pharmaflow_settings(load_environment_config($projectRoot, $environment), $environment);
}

/**
 * Applies optional runtime settings of the environment configuration:
 * 'app' => ['error_log' => <file in the private folder>]. The log file
 * is used only if its folder exists and is writable; otherwise PHP's own
 * error log setting is kept. Returns the log file in use, or null.
 */
function apply_runtime_settings(string $projectRoot): ?string
{
    $environment = current_environment($projectRoot);
    $path = $projectRoot . '/' . ENVIRONMENTS[$environment]['config'];
    if (!is_file($path)) {
        return null;
    }
    $config = require $path;
    $logFile = is_array($config) ? ($config['app']['error_log'] ?? null) : null;
    if (!is_string($logFile) || $logFile === '' || !is_dir(dirname($logFile)) || !is_writable(dirname($logFile))) {
        return null;
    }

    ini_set('log_errors', '1');
    ini_set('error_log', $logFile);

    return $logFile;
}
