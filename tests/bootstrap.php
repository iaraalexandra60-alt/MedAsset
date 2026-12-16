<?php

/*
 * PHPUnit bootstrap: loads the application code and the test helpers.
 * The project has no Composer autoloader, so files are required here.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/Support/test_database.php';
require_once __DIR__ . '/Support/TestData.php';
require_once __DIR__ . '/Support/ConcurrentWorkers.php';
require_once __DIR__ . '/Support/HttpServer.php';
require_once __DIR__ . '/Support/HttpClient.php';
require_once __DIR__ . '/Support/FakePharmaFlow.php';
require_once __DIR__ . '/Support/ErrorLogCapture.php';
require_once __DIR__ . '/Support/TemporarySchema.php';
