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
require_once __DIR__ . '/data/dashboard.php';

require_once __DIR__ . '/integration/pharmaflow.php';
require_once __DIR__ . '/integration/equipment_demand.php';

require_once __DIR__ . '/logging.php';
require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/equipment.php';
require_once __DIR__ . '/fault_reports.php';
require_once __DIR__ . '/work_orders.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/equipment_demand.php';
require_once __DIR__ . '/external_fault_reports.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';

require_once __DIR__ . '/web/environment.php';
require_once __DIR__ . '/web/session.php';
require_once __DIR__ . '/web/http.php';
require_once __DIR__ . '/web/handlers.php';

require_once __DIR__ . '/api/http.php';
require_once __DIR__ . '/api/auth.php';
require_once __DIR__ . '/api/router.php';
require_once __DIR__ . '/api/equipment.php';
require_once __DIR__ . '/api/fault_reports.php';
