<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\approve_work_order;
use function MedAsset\assign_work_order;
use function MedAsset\complete_work_order;
use function MedAsset\manager_dashboard;
use function MedAsset\start_intervention;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Dashboard values stay coherent through one real maintenance cycle
 * (the operations commit their own transactions, so the data is removed
 * by TestData afterwards). Requires an empty test database.
 */
final class DashboardWorkflowTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The dashboard tests require an empty test database.'
        );
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    public function testValuesBeforeDuringAndAfterAMaintenanceCycle(): void
    {
        $hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $equipment = $this->data->createEquipment();

        $this->assertDashboard(available: 1, unavailable: 0, open: 0, ongoing: 0, mtta: false, downtime: false, completeness: '—', recent: 0);

        $report = submit_fault_report($this->pdo, $hp, $equipment, 'Fault for the dashboard cycle.');
        $workOrder = $report->workOrderId;
        $this->assertDashboard(available: 0, unavailable: 1, open: 1, ongoing: 0, mtta: false, downtime: false, completeness: '—', recent: 1);

        $this->assertTrue(assign_work_order($this->pdo, $manager, $workOrder, $technician)->isSuccessful());
        $this->assertDashboard(available: 0, unavailable: 1, open: 0, ongoing: 0, mtta: true, downtime: false, completeness: '—', recent: 1);

        $this->assertTrue(start_intervention($this->pdo, $technician, $workOrder)->isSuccessful());
        $this->assertDashboard(available: 0, unavailable: 1, open: 0, ongoing: 1, mtta: true, downtime: false, completeness: '—', recent: 1);

        $this->assertTrue(complete_work_order($this->pdo, $technician, $workOrder, 'Replaced the fuse.')->isSuccessful());
        $this->assertDashboard(available: 0, unavailable: 1, open: 0, ongoing: 0, mtta: true, downtime: false, completeness: '100%', recent: 1);

        $this->assertTrue(approve_work_order($this->pdo, $manager, $workOrder)->isSuccessful());
        $this->assertDashboard(available: 1, unavailable: 0, open: 0, ongoing: 0, mtta: true, downtime: true, completeness: '100%', recent: 1);

        $this->assertSame([$report->faultReportId], array_column(manager_dashboard($this->pdo)['recent_reports'], 'fault_report_id'));
    }

    private function assertDashboard(
        int $available,
        int $unavailable,
        int $open,
        int $ongoing,
        bool $mtta,
        bool $downtime,
        string $completeness,
        int $recent
    ): void {
        $dashboard = manager_dashboard($this->pdo);
        $this->assertSame([
            'available_equipment' => $available,
            'unavailable_equipment' => $unavailable,
            'open_work_orders' => $open,
            'ongoing_work_orders' => $ongoing,
        ], $dashboard['counts']);

        $duration = '/^\d+ h \d{2} min$/';
        $mtta ? $this->assertMatchesRegularExpression($duration, $dashboard['indicators']['mtta'])
              : $this->assertSame('—', $dashboard['indicators']['mtta']);
        $downtime ? $this->assertMatchesRegularExpression($duration, $dashboard['indicators']['mean_downtime'])
                  : $this->assertSame('—', $dashboard['indicators']['mean_downtime']);
        $this->assertSame($completeness, $dashboard['indicators']['record_completeness']);
        $this->assertCount($recent, $dashboard['recent_reports']);
    }
}
