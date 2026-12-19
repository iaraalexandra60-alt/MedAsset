<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpTestCase;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\Attributes\DataProvider;

use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Dashboard through HTTP (SPEC.md sections 7.5 and 8.3; part of T06 and
 * T07): managers only, values displayed with their units.
 */
final class DashboardHttpTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The dashboard tests require an empty test database.'
        );
    }

    public function testManagerSeesCountsIndicatorsAndRecentReports(): void
    {
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2');
        $this->data->createEquipment('free');
        $pending = $this->data->createReportWithWorkOrder($this->data->createEquipment('pending'), $hp,
            TestData::workOrderInState('in_progress', $technician, $manager));

        $client = $this->signedInClient('manager');
        $response = $client->get('index.php?page=dashboard');

        $this->assertSame(200, $response->status);
        $this->assertFigure($response->body, 'available_equipment', '1');
        $this->assertFigure($response->body, 'unavailable_equipment', '1');
        $this->assertFigure($response->body, 'open_work_orders', '0');
        $this->assertFigure($response->body, 'ongoing_work_orders', '1');
        $this->assertFigure($response->body, 'mtta', '1 h 00 min');
        $this->assertFigure($response->body, 'mean_downtime', '—');
        $this->assertFigure($response->body, 'record_completeness', '—');
        $this->assertStringContainsString("data-report-id=\"{$pending['fault_report_id']}\"", $response->body);
        $this->assertStringContainsString($this->data->equipmentCode('pending'), $response->body);
        $this->assertStringContainsString('>Dashboard</a>', $response->body, 'Navigation link for managers.');
    }

    public function testEmptyDatabaseShowsZerosAndDashes(): void
    {
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);

        $body = $this->signedInClient('manager')->get('index.php?page=dashboard')->body;

        foreach (['available_equipment', 'unavailable_equipment', 'open_work_orders', 'ongoing_work_orders'] as $count) {
            $this->assertFigure($body, $count, '0');
        }
        foreach (['mtta', 'mean_downtime', 'record_completeness'] as $indicator) {
            $this->assertFigure($body, $indicator, '—');
        }
        $this->assertStringContainsString('No fault reports have been submitted.', $body);
    }

    public function testWithoutPharmaFlowConfigurationTheDemandSectionSaysSo(): void
    {
        // This server has no PharmaFlow settings (D026): no request is made.
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $this->data->createEquipment('pump', 'ICU', 'infusion_pump');

        $body = $this->signedInClient('manager')->get('index.php?page=dashboard')->body;

        $this->assertStringContainsString('<h2 id="demand-heading">Infusion pump demand</h2>', $body);
        $this->assertStringContainsString('data-demand-failure="not_configured"', $body);
        $this->assertStringContainsString('data-pharmaflow-connection="not_configured">PharmaFlow: Not configured', $body);
        $this->assertStringContainsString('data-figure="reported_open_orders"><span class="figure__unknown">Not available</span>', $body);
        $this->assertStringContainsString('The connection to PharmaFlow is not configured.', $body);
        $this->assertStringNotContainsString('data-demand-source="local-test-server"', $body);
        $this->assertMatchesRegularExpression('#<tr data-department="ICU">.*?data-operational-pumps="1"#s', $body);
        $this->assertFigure($body, 'available_equipment', '1');
        $this->assertStringNotContainsString('integration failure', static::$server->log(), 'A missing configuration is not logged.');
    }

    public static function otherRoles(): array
    {
        return [
            'healthcare professional' => [ROLE_HEALTHCARE_PROFESSIONAL],
            'maintenance technician' => [ROLE_MAINTENANCE_TECHNICIAN],
        ];
    }

    #[DataProvider('otherRoles')]
    public function testOtherRolesAreRefused(string $role): void
    {
        $this->data->createUser($role, 'other', self::PASSWORD);
        $client = $this->signedInClient('other');

        $response = $client->get('index.php?page=dashboard');

        $this->assertSame(403, $response->status);
        $this->assertStringNotContainsString('data-figure=', $response->body);
        $this->assertStringNotContainsString('>Dashboard</a>', $client->get('index.php?page=inventory')->body);
    }

    public function testDashboardRequiresAuthentication(): void
    {
        $response = $this->client()->get('index.php?page=dashboard');

        $this->assertSame(303, $response->status);
        $this->assertSame('index.php?page=login', $response->header('Location'));
    }

    private function assertFigure(string $body, string $figure, string $expected): void
    {
        $this->assertMatchesRegularExpression(
            '#data-figure="' . $figure . '">' . preg_quote($expected, '#') . '</dd>#',
            $body,
            "{$figure} should be {$expected}."
        );
    }
}
