<?php

/*
 * READ-ONLY snapshot of what the published features show, used before
 * and after a migration (D028): the structure state and, for the two Must
 * have features, GET /api/v1/equipment data per department (infusion
 * pumps and their availability), the infusion pumps per department of
 * the dashboard demand section, and the dashboard figures.
 *
 * Usage: php deploy/feature_snapshot.php <test|development>
 * Prints one JSON object. No credentials, no personal data.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../database/setup/schema_setup.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\count_department_equipment_by_type;
use function MedAsset\Data\fetch_dashboard_figures;
use function MedAsset\Data\load_database_config;
use function MedAsset\department_equipment;
use function MedAsset\Web\assert_environment_config;
use function MedAsset\Web\load_environment_config;

use const MedAsset\Web\ENVIRONMENTS;

$environment = $argv[1] ?? '';
if (!in_array($environment, ['test', 'development'], true)) {
    fwrite(STDERR, "Usage: php deploy/feature_snapshot.php <test|development>\n");
    exit(1);
}
$projectRoot = dirname(__DIR__);

try {
    $db = load_database_config($projectRoot . '/' . ENVIRONMENTS[$environment]['config']);
    assert_environment_config($environment, load_environment_config($projectRoot, $environment), $db);
    $pdo = connect_database($db);
    $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');

    $equipment = [];
    foreach (['CARD', 'ED', 'ICU', 'ONC', 'RAD'] as $code) {
        $result = department_equipment($pdo, $code, 'infusion_pump');
        $equipment[$code] = array_map(fn (array $item) => $item['code'] . ' ' . $item['availability']->value, $result->items);
    }

    echo json_encode([
        'schema_state' => schema_state($pdo, $db['schema'] ?? 'public'),
        'api_equipment_infusion_pumps' => $equipment,
        'demand_section_pumps_by_department' => count_department_equipment_by_type($pdo, 'infusion_pump'),
        'dashboard_figures' => fetch_dashboard_figures($pdo),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Snapshot failed (' . get_class($exception) . '). No changes made.' . PHP_EOL);
    exit(1);
}
