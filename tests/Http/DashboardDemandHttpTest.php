<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\FakePharmaFlow;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\HttpTestCase;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\Attributes\DataProvider;

use function MedAsset\approve_work_order;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\Integration\TEST_PHARMAFLOW_KEY_VARIABLE;
use const MedAsset\Integration\TEST_PHARMAFLOW_URL_VARIABLE;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * "Infusion pump demand" on the dashboard over HTTP
 * (SPEC.md section 11.2, D026, D027). The application runs with
 * MEDASSET_ENV=test and asks a SIMULATED PharmaFlow (FakePharmaFlow);
 * no real PharmaFlow data. Requires an empty test database.
 */
final class DashboardDemandHttpTest extends HttpTestCase
{
    private static FakePharmaFlow $pharmaFlow;

    public static function setUpBeforeClass(): void
    {
        self::$pharmaFlow = new FakePharmaFlow();
        static::$server = new HttpServer('test', 'public', [
            TEST_PHARMAFLOW_URL_VARIABLE => self::$pharmaFlow->baseUrl(),
            TEST_PHARMAFLOW_KEY_VARIABLE => FakePharmaFlow::KEY,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::$pharmaFlow->stop();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The dashboard tests require an empty test database.'
        );
        self::$pharmaFlow->clearRequests();
    }

    public function testManagerSeesPumpsOrdersSourceAndWarnings(): void
    {
        $users = $this->users();
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');
        $busy = $this->data->createEquipment('icu-b', 'ICU', 'infusion_pump');
        $this->data->createEquipment('card-a', 'CARD', 'infusion_pump');
        $this->data->createReportWithWorkOrder($busy, $users['nurse'], TestData::workOrderInState('in_progress', $users['tech'], $users['manager']));
        self::$pharmaFlow->respondWithDemand(['RAD' => [2, 1], 'ICU' => [3, 1]]);

        $body = $this->dashboard();

        $this->assertStringContainsString('<h2 id="demand-heading">Infusion pump demand</h2>', $body);
        $this->assertStringContainsString('data-pharmaflow-connection="simulated">PharmaFlow: Connected (simulated data)', $body);
        $this->assertStringContainsString('Read when this page was loaded', $body);
        $this->assertStringContainsString('data-figure="operational_pumps">2 <span class="figure__of">of 3</span>', $body, 'MedAsset pumps of every department.');
        $this->assertStringContainsString('data-figure="reported_open_orders">5</dd>', $body, 'RAD 2 + ICU 3 (+ 0 for CARD, ED, ONC).');
        $this->assertStringContainsString('data-figure="reported_urgent_orders">2</dd>', $body);
        $this->assertStringContainsString('Departments reported: CARD, ED, ICU, ONC, RAD · Source: PharmaFlow', $body, 'Scope of the totals.');
        $this->assertStringContainsString('figure figure--alert', $body, 'Urgent orders highlighted.');
        $this->assertStringContainsString('Pumps from <strong>MedAsset</strong>', $body, 'Local source identified.');
        $this->assertStringContainsString('Orders from <strong>PharmaFlow</strong>', $body, 'External source identified.');
        $this->assertStringContainsString('<th scope="col">Operational pumps <span class="muted">(MedAsset)</span></th>', $body);
        $this->assertStringContainsString('<th scope="col">Open medication orders <span class="muted">(PharmaFlow)</span></th>', $body);
        $this->assertStringContainsString('Simulated PharmaFlow data, for testing only.', $body);
        $this->assertStringContainsString('Submitted, In preparation or Partially sent', $body);
        $this->assertStringContainsString('data-demand-source="local-test-server"', $body, 'Simulated data is marked as not real.');
        $this->assertStringNotContainsString('data-demand-failure', $body);

        $this->assertStringContainsString('<th scope="col">Urgent orders <span class="muted">(PharmaFlow)</span></th>', $body);
        $this->assertRow($body, 'ICU', 'Intensive Care Unit', '1', '2', 'reported', '3', false, '1');
        $this->assertRow($body, 'RAD', 'Radiology', '0', '0', 'reported', '2', true, '1');
        // Shared departments missing from the answer: zero orders.
        $this->assertRow($body, 'CARD', 'Cardiology', '1', '1', 'reported', '0', false, '0');
        $this->assertRow($body, 'ED', 'Emergency Department', '0', '0', 'reported', '0', false, '0');
        $this->assertRow($body, 'ONC', 'Oncology', '0', '0', 'reported', '0', false, '0');

        $this->assertMatchesRegularExpression('#data-demand-warning.*<li>Radiology: 2 open orders \(1 urgent\)</li>#s', $body);
        $this->assertStringNotContainsString('Vancomycin', $body);
        $this->assertStringNotContainsString('Fictional medication', $body, 'The medication list is not shown.');
        $this->assertStringNotContainsString('<li>Emergency Department', $body, 'Zero orders and no pump: no warning.');
        $this->assertStringContainsString('not the number of pumps needed at the same time', $body);
        $this->assertStringNotContainsString('data-not-reported-note', $body, 'Every department reported: no note.');

        $requests = self::$pharmaFlow->requests();
        $this->assertCount(1, $requests);
        $this->assertTrue($requests[0]['key_valid']);
        $this->assertSame(['type' => 'infusion_pump'], $requests[0]['query']);
        $this->assertNoSecrets($body);
    }

    public function testPreviousDashboardSectionsAreUnchanged(): void
    {
        $users = $this->users();
        $this->data->createEquipment('free', 'ICU', 'infusion_pump');
        $pending = $this->data->createReportWithWorkOrder($this->data->createEquipment('busy', 'ED', 'defibrillator'), $users['nurse'],
            TestData::workOrderInState('in_progress', $users['tech'], $users['manager']));
        self::$pharmaFlow->respondWithDemand(['ICU' => 1]);

        $body = $this->dashboard();

        $this->assertFigure($body, 'available_equipment', '1');
        $this->assertFigure($body, 'unavailable_equipment', '1');
        $this->assertFigure($body, 'open_work_orders', '0');
        $this->assertFigure($body, 'ongoing_work_orders', '1');
        $this->assertFigure($body, 'mtta', '1 h 00 min');
        $this->assertFigure($body, 'mean_downtime', '—');
        $this->assertFigure($body, 'record_completeness', '—');
        $this->assertStringContainsString("data-report-id=\"{$pending['fault_report_id']}\"", $body);
    }

    public function testUnknownDepartmentCodesAreShownApartFromTheTable(): void
    {
        $this->users();
        self::$pharmaFlow->respondWithDemand(['NEU' => 5, 'ICU' => 0]);

        $body = $this->dashboard();

        $this->assertMatchesRegularExpression('#data-unmatched-departments>\s*PharmaFlow codes not in MedAsset \(not shown\): NEU\.#', $body);
        $this->assertStringNotContainsString('data-department="NEU"', $body);
        $this->assertRow($body, 'ICU', 'Intensive Care Unit', '0', '0', 'reported', '0', false, '0');
        $this->assertRow($body, 'RAD', 'Radiology', '0', '0', 'not_reported', 'Not reported by PharmaFlow', false, '—');
    }

    public function testRadiologyMissingFromTheAnswerIsUnknownNotZero(): void
    {
        $this->users();
        $this->data->createEquipment('rad-a', 'RAD', 'infusion_pump');
        self::$pharmaFlow->respondWithDemand(['ICU' => [1, 1]]);

        $body = $this->dashboard();

        $this->assertRow($body, 'RAD', 'Radiology', '1', '1', 'not_reported', 'Not reported by PharmaFlow', false, '—');
        $this->assertRow($body, 'CARD', 'Cardiology', '0', '0', 'reported', '0', false, '0');
        $this->assertStringContainsString('no number was received for this department, which is not the same as zero', $body);
        $this->assertMatchesRegularExpression('#<li>Intensive Care Unit: 1 open order \(1 urgent\)</li>#', $body);
    }

    public static function failures(): array
    {
        return [
            'unavailable (503)' => [503, '{"error":{"code":"service_unavailable","message":"Down."}}', 'application/json', 'error_status', 'PharmaFlow answered with an error.'],
            'server error (500)' => [500, '', 'text/html', 'error_status', 'PharmaFlow answered with an error.'],
            'key rejected (401)' => [401, '{"error":{"code":"unauthorized","message":"x"}}', 'application/json', 'unauthorized', 'PharmaFlow did not accept the MedAsset API key.'],
            'invalid JSON' => [200, '{"type": "infusion_pump", ', 'application/json', 'invalid_response', 'PharmaFlow sent a response that MedAsset could not read.'],
            'required field missing' => [200, '{"type": "infusion_pump"}', 'application/json', 'invalid_response', 'PharmaFlow sent a response that MedAsset could not read.'],
            'negative count' => [200, FakePharmaFlow::demandBody(['ICU' => -1]), 'application/json', 'invalid_response', 'PharmaFlow sent a response that MedAsset could not read.'],
            'count as text' => [200, FakePharmaFlow::demandBody(['ICU' => '4']), 'application/json', 'invalid_response', 'PharmaFlow sent a response that MedAsset could not read.'],
            'more urgent than open orders' => [200, FakePharmaFlow::demandBody(['ICU' => [1, 3]]), 'application/json', 'invalid_response', 'PharmaFlow sent a response that MedAsset could not read.'],
            'type missing (400)' => [400, '{"error":{"code":"validation_failed","message":"x"}}', 'application/json', 'error_status', 'PharmaFlow answered with an error.'],
            'unknown department (404)' => [404, '{"error":{"code":"not_found","message":"x"}}', 'application/json', 'error_status', 'PharmaFlow answered with an error.'],
        ];
    }

    #[DataProvider('failures')]
    public function testPharmaFlowFailuresShowAMessageAndKeepTheDashboard(int $status, string $responseBody, string $contentType, string $reason, string $message): void
    {
        $this->users();
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');
        self::$pharmaFlow->respond($status, $responseBody, $contentType);

        $body = $this->dashboard();

        $this->assertDemandUnavailable($body, $reason, $message);
        $this->assertRow($body, 'ICU', 'Intensive Care Unit', '1', '1', 'unavailable', 'Not available', false, '—');
        $this->assertFigure($body, 'available_equipment', '1', 'The rest of the dashboard still works.');
        $this->assertStringContainsString("reason={$reason}", static::$server->log(), 'Logged privately.');
        $this->assertNoSecrets($body);
        $this->assertStringNotContainsString(FakePharmaFlow::KEY, static::$server->log());
    }

    public function testSlowPharmaFlowTimesOutAndTheDashboardStillLoads(): void
    {
        $this->users();
        self::$pharmaFlow->respond(200, FakePharmaFlow::demandBody(['ICU' => 1]), 'application/json', 4.0);

        // Sign in first: only the dashboard request is timed (the sign-in
        // checks a bcrypt password, which takes time of its own).
        $client = $this->signedInClient('manager');
        $start = microtime(true);
        $response = $client->get('index.php?page=dashboard');
        $elapsed = microtime(true) - $start;
        $this->assertSame(200, $response->status);
        $body = $response->body;

        $this->assertDemandUnavailable($body, 'timeout', 'PharmaFlow did not answer within 3 seconds.');
        $this->assertLessThan(4.0, $elapsed, 'The page waits at most about 3 seconds for PharmaFlow.');
        $this->assertFigure($body, 'available_equipment', '0');
        usleep(1_500_000); // let the simulated server finish its slow answer
    }

    public function testCompletedPumpKeepsTheWarningUntilApproval(): void
    {
        $users = $this->users();
        $pump = $this->data->createEquipment('ed-a', 'ED', 'infusion_pump');
        $workOrder = $this->data->createReportWithWorkOrder($pump, $users['nurse'], TestData::workOrderInState('completed', $users['tech'], $users['manager']));
        self::$pharmaFlow->respondWithDemand(['ED' => 1]);

        $before = $this->dashboard();
        $this->assertRow($before, 'ED', 'Emergency Department', '0', '1', 'reported', '1', true, '0');
        $this->assertStringContainsString('<li>Emergency Department: 1 open order</li>', $before);

        $this->assertTrue(approve_work_order($this->pdo, $users['manager'], $workOrder['work_order_id'])->isSuccessful());

        $after = $this->dashboard();
        $this->assertRow($after, 'ED', 'Emergency Department', '1', '1', 'reported', '1', false, '0');
        $this->assertStringNotContainsString('data-demand-warning', $after);
    }

    public static function otherRoles(): array
    {
        return [
            'healthcare professional' => [ROLE_HEALTHCARE_PROFESSIONAL],
            'maintenance technician' => [ROLE_MAINTENANCE_TECHNICIAN],
        ];
    }

    #[DataProvider('otherRoles')]
    public function testOtherRolesAreRefusedAndPharmaFlowIsNotCalled(string $role): void
    {
        $this->data->createUser($role, 'other', self::PASSWORD);
        self::$pharmaFlow->respondWithDemand(['ICU' => 1]);

        $response = $this->signedInClient('other')->get('index.php?page=dashboard');

        $this->assertSame(403, $response->status);
        $this->assertStringNotContainsString('Infusion pump demand', $response->body);
        $this->assertSame([], self::$pharmaFlow->requests());
    }

    public function testSignedOutVisitorIsRedirectedAndPharmaFlowIsNotCalled(): void
    {
        self::$pharmaFlow->respondWithDemand(['ICU' => 1]);

        $response = $this->client()->get('index.php?page=dashboard');

        $this->assertSame(303, $response->status);
        $this->assertSame([], self::$pharmaFlow->requests());
    }

    /** @return array{nurse: int, tech: int, manager: int} */
    private function users(): array
    {
        return [
            'nurse' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse'),
            'tech' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'tech'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD),
        ];
    }

    private function dashboard(): string
    {
        $response = $this->signedInClient('manager')->get('index.php?page=dashboard');
        $this->assertSame(200, $response->status, $response->body . static::$server->log());

        return $response->body;
    }

    private function assertRow(string $body, string $code, string $name, string $operational, string $total, string $state, string $orders, bool $warning, string $urgent): void
    {
        $this->assertSame(1, preg_match('#<tr data-department="' . $code . '">(.*?)</tr>#s', $body, $match), "Row {$code} missing.");
        $row = (string) preg_replace('/\s+/', ' ', $match[1]);

        $this->assertStringContainsString('<td data-label="Department">' . $name . '</td>', $row);
        $this->assertStringContainsString('data-operational-pumps="' . $operational . '"> ' . $operational . ' <span class="muted">of ' . $total . '</span>', $row);
        $this->assertStringContainsString('data-open-orders="' . $state . '">', $row);
        $this->assertMatchesRegularExpression('#data-open-orders="' . $state . '">\s*(<span class="muted">)?' . preg_quote($orders, '#') . '\b#', $row);
        $this->assertMatchesRegularExpression('#data-urgent-orders="' . $state . '">\s*(<span class="muted">|<strong class="urgent-count">)?' . preg_quote($urgent, '#') . '(\s|<)#u', $row);
        $this->assertSame($warning, str_contains($row, 'No operational pump'), "Warning state of {$code}.");
    }

    private function assertDemandUnavailable(string $body, string $reason, string $message): void
    {
        $this->assertStringContainsString('data-demand-failure="' . $reason . '"', $body);
        $this->assertStringContainsString('Open medication orders are not available. ' . $message, $body);
        $this->assertStringContainsString('data-pharmaflow-connection="unavailable">PharmaFlow: Not available', $body);
        $this->assertStringContainsString('data-figure="reported_open_orders"><span class="figure__unknown">Not available</span>', $body, 'Never zero when unknown.');
        $this->assertStringContainsString('data-figure="reported_urgent_orders"><span class="figure__unknown">Not available</span>', $body);
        $this->assertStringNotContainsString('data-demand-warning', $body);
        $this->assertStringNotContainsString('data-open-orders="reported"', $body);
    }

    private function assertFigure(string $body, string $figure, string $expected, string $message = ''): void
    {
        $this->assertMatchesRegularExpression('#data-figure="' . $figure . '">' . preg_quote($expected, '#') . '</dd>#', $body, $message);
    }

    private function assertNoSecrets(string $body): void
    {
        $this->assertStringNotContainsString(FakePharmaFlow::KEY, $body);
        $this->assertStringNotContainsString(self::$pharmaFlow->baseUrl(), $body);
        $this->assertStringNotContainsString(FakePharmaFlow::BASE_PATH, $body);
    }
}
