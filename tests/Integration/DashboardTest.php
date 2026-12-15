<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\manager_dashboard;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Dashboard values with data of known results (SPEC.md section 7.5;
 * part of T07). The dashboard uses all stored records, so the test
 * database must start empty; each test runs in a rolled-back transaction.
 */
final class DashboardTest extends TestCase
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
        $this->pdo->beginTransaction();
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testEmptyDatabaseShowsZeroCountsAndNoIndicatorData(): void
    {
        $dashboard = manager_dashboard($this->pdo);

        $this->assertSame([
            'available_equipment' => 0,
            'unavailable_equipment' => 0,
            'open_work_orders' => 0,
            'ongoing_work_orders' => 0,
        ], $dashboard['counts']);
        $this->assertSame(['mtta' => '—', 'mean_downtime' => '—', 'record_completeness' => '—'], $dashboard['indicators']);
        $this->assertSame([], $dashboard['recent_reports']);
    }

    /**
     * Scenario (report submitted at 08:00 UTC unless stated):
     *   E1 no work order                         -> Available
     *   E2 open                                  -> Unavailable, Open
     *   E3 assigned, assigned 08:30              -> Unavailable, MTTA 30 min
     *   E4 in progress, assigned 09:00           -> Unavailable, Ongoing, MTTA 60 min
     *   E5 completed awaiting approval, 09:00    -> Unavailable, MTTA 60 min, completed
     *   E6 approved, submitted 06:00, approved 12:00
     *                                            -> Available, MTTA 180 min, downtime 6 h, completed
     *   E7 approved, submitted the day before 08:00, assigned 09:00, approved 12:00
     *                                            -> Available, MTTA 25 h, downtime 28 h, completed
     *
     * Expected: Available 3, Unavailable 4, Open 1, Ongoing 1;
     * MTTA (30 + 60 + 60 + 180 + 1500) / 5 = 366 min = "6 h 06 min";
     * mean downtime (360 + 1680) / 2 = 1020 min = "17 h 00 min";
     * completeness 3 of 3 completed work orders = "100%".
     */
    public function testKnownScenario(): void
    {
        $reports = $this->createKnownScenario();

        $dashboard = manager_dashboard($this->pdo);

        $this->assertSame([
            'available_equipment' => 3,
            'unavailable_equipment' => 4,
            'open_work_orders' => 1,
            'ongoing_work_orders' => 1,
        ], $dashboard['counts']);
        $this->assertSame('6 h 06 min', $dashboard['indicators']['mtta']);
        $this->assertSame('17 h 00 min', $dashboard['indicators']['mean_downtime']);
        $this->assertSame('100%', $dashboard['indicators']['record_completeness']);

        // Five most recent by submission time; equal times ordered by the
        // higher report id. E7 (the oldest) is not shown.
        $this->assertSame(
            [$reports['E5'], $reports['E4'], $reports['E3'], $reports['E2'], $reports['E6']],
            array_column($dashboard['recent_reports'], 'fault_report_id')
        );
        $first = $dashboard['recent_reports'][0];
        $this->assertSame($this->data->equipmentCode('E5'), $first['equipment_code']);
        $this->assertSame('Fictional Infusion Pump', $first['equipment_name']);
        $this->assertSame('Intensive Care Unit', $first['department'], 'The name comes from departments (D022).');
    }

    public function testAssignedAndCompletedOrdersAreNotCountedAsOngoing(): void
    {
        $users = $this->createUsers();
        foreach (['assigned', 'completed', 'approved'] as $state) {
            $this->data->createReportWithWorkOrder($this->data->createEquipment($state), $users['hp'],
                TestData::workOrderInState($state, $users['technician'], $users['manager']));
        }

        $counts = manager_dashboard($this->pdo)['counts'];

        $this->assertSame(0, $counts['open_work_orders']);
        $this->assertSame(0, $counts['ongoing_work_orders']);
        $this->assertSame(2, $counts['unavailable_equipment'], 'Assigned and completed awaiting approval are pending.');
        $this->assertSame(1, $counts['available_equipment']);
    }

    /** @return array<string, int> Report id by equipment name. */
    private function createKnownScenario(): array
    {
        $users = $this->createUsers();
        $this->data->createEquipment('E1');

        $scenario = [
            'E2' => ['open', [], '2026-11-18 08:00:00+00'],
            'E3' => ['assigned', ['assigned_at' => '2026-11-18 08:30:00+00'], '2026-11-18 08:00:00+00'],
            'E4' => ['in_progress', [], '2026-11-18 08:00:00+00'],
            'E5' => ['completed', [], '2026-11-18 08:00:00+00'],
            'E6' => ['approved', [], '2026-11-18 06:00:00+00'],
            'E7' => ['approved', [], '2026-11-17 08:00:00+00'],
        ];

        $reports = [];
        foreach ($scenario as $name => [$state, $overrides, $submittedAt]) {
            $equipment = $this->data->createEquipment($name);
            $columns = $overrides + TestData::workOrderInState($state, $users['technician'], $users['manager']);
            $reports[$name] = $this->data->createReportWithWorkOrder($equipment, $users['hp'], $columns, $submittedAt)['fault_report_id'];
        }

        return $reports;
    }

    private function createUsers(): array
    {
        return [
            'hp' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
            'technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician'),
        ];
    }
}
