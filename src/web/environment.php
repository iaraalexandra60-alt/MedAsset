<?php

/*
 * Selection of the web application's environment.
 *
 * The environment is chosen by the server, through the MEDASSET_ENV
 * environment variable set when the web server starts. It is never
 * read from HTTP parameters, headers or cookies.
 */

declare(strict_types=1);

namespace MedAsset\Web;

use PDO;
use RuntimeException;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;

const ENVIRONMENTS = [
    'development' => ['config' => 'config/local.php', 'database' => 'medasset_dev'],
    'test' => ['config' => 'config/local.test.php', 'database' => 'medasset_test'],
];

/**
 * Returns the configured environment name. Defaults to "development";
 * any value outside the allowlist stops the application.
 */
function current_environment(): string
{
    $value = getenv('MEDASSET_ENV');
    if ($value === false || $value === '') {
        return 'development';
    }
    if (!array_key_exists($value, ENVIRONMENTS)) {
        throw new RuntimeException('Unsupported MEDASSET_ENV value.');
    }

    return $value;
}

/**
 * Opens the database connection of the current environment, after
 * checking that its configuration targets the expected database.
 */
function open_environment_database(string $projectRoot): PDO
{
    $environment = ENVIRONMENTS[current_environment()];
    $db = load_database_config($projectRoot . '/' . $environment['config']);
    if ($db['name'] !== $environment['database']) {
        throw new RuntimeException('The configuration does not match the selected environment.');
    }

    return connect_database($db);
}
