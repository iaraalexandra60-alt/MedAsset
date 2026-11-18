<?php

/*
 * PHPUnit bootstrap: loads the shared code used by the tests.
 * The project has no Composer autoloader, so files are required here.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/data/database.php';
require_once __DIR__ . '/Support/test_database.php';
