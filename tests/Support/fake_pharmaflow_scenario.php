<?php

/*
 * Chooses the answer of the SIMULATED PharmaFlow for a manual check in
 * the browser (README.md, D027). Not part of the application and not
 * real PharmaFlow data.
 *
 * Usage, from the project root:
 *   php tests/Support/fake_pharmaflow_scenario.php <folder> <scenario>
 *
 * <folder> is the FAKE_PHARMAFLOW_STATE_DIR of the simulated server.
 */

declare(strict_types=1);

require __DIR__ . '/FakePharmaFlow.php';

use MedAsset\Tests\Support\FakePharmaFlow;

$json = 'application/json; charset=utf-8';

// The example communicated by PharmaFlow (API.md section 5).
$example = FakePharmaFlow::demandBody(['ICU' => [2, 1], 'ONC' => [1, 0]]);

$scenarios = [
    'example' => ['PharmaFlow example: ICU 2 (1 urgent), ONC 1', 200, $example, 0],
    'warning' => ['Radiology 2 (1 urgent) and ICU 3: Radiology has no pump', 200, FakePharmaFlow::demandBody(['RAD' => [2, 1], 'ICU' => [3, 0]]), 0],
    'none' => ['No open orders at all', 200, FakePharmaFlow::demandBody([]), 0],
    'unknown' => ['A code MedAsset does not know (NEU)', 200, FakePharmaFlow::demandBody(['NEU' => [4, 1], 'ICU' => [1, 0]]), 0],
    'invalid' => ['More urgent than open orders (rejected)', 200, FakePharmaFlow::demandBody(['ICU' => [1, 3]]), 0],
    'unavailable' => ['HTTP 503', 503, '{"error":{"code":"service_unavailable","message":"Unavailable."}}', 0],
    'slow' => ['Answer after 5 seconds', 200, $example, 5],
];

[$folder, $name] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($folder === '' || !isset($scenarios[$name])) {
    fwrite(STDERR, "Usage: php tests/Support/fake_pharmaflow_scenario.php <folder> <scenario>\nScenarios:\n");
    foreach ($scenarios as $key => $scenario) {
        fwrite(STDERR, sprintf("  %-12s %s\n", $key, $scenario[0]));
    }
    exit(1);
}

if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
    fwrite(STDERR, "Cannot create {$folder}\n");
    exit(1);
}

[$description, $status, $body, $delay] = $scenarios[$name];
file_put_contents($folder . '/scenario.json', json_encode([
    'status' => $status,
    'content_type' => $json,
    'body' => $body,
    'delay_seconds' => $delay,
    'location' => null,
], JSON_THROW_ON_ERROR));
echo "Simulated PharmaFlow scenario: {$description}\n";
