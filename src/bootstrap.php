<?php

/*
 * Loads the application code. The project has no Composer autoloader,
 * so files are required explicitly, data layer first.
 */

declare(strict_types=1);

require_once __DIR__ . '/data/database.php';
require_once __DIR__ . '/data/users.php';
require_once __DIR__ . '/data/equipment.php';
require_once __DIR__ . '/data/fault_reports.php';
require_once __DIR__ . '/data/work_orders.php';

require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/equipment.php';
require_once __DIR__ . '/fault_reports.php';
require_once __DIR__ . '/work_orders.php';
