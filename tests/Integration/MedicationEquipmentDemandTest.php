<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\DemandState;
use MedAsset\Integration\PharmaFlowFailure;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\medication_equipment_demand;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Medication-related equipment demand (SPEC.md section 11.2, D026, D027):
 * operational infusion pumps from MedAsset next to open and urgent
 * medication orders from a SIMULATED PharmaFlow answer (a test function,
 * no network). The answers are already read by the contract layer: shared
 * departments without orders are present with zero.
 * Requires an empty test database; each test is rolled back.
 */
final class MedicationEquipmentDemandTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The demand tests require an empty test database.'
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

    /**
     * @param array<string, int|array{0: int, 1: int}>|PharmaFlowFailure $answer
     *        open orders, or [open, urgent], by department code
     */
    private function demand(array|PharmaFlowFailure $answer, ?int &$calls = null): array
    {
        if (is_array($answer)) {
            $answer = array_map(fn (int|array $o): array => ['open_orders' => is_array($o) ? $o[0] : $o, 'urgent_orders' => is_array($o) ? $o[1] : 0], $answer);
        }

        return medication_equipment_demand($this->pdo, function () use ($answer, &$calls) {
            $calls = ($calls ?? 0) + 1;

            return $answer;
        });
    }

    /** @return array<string, array<string, mixed>> rows by department code */
    private static function rowsByCode(array $demand): array
    {
        return array_column($demand['rows'], null, 'department_code');
    }

    public function testPharmaFlowIsAskedOnceAndDepartmentsAreListedByName(): void
    {
        $demand = $this->demand([], $calls);

        $this->assertSame(1, $calls);
        $this->assertSame(
            ['Cardiology', 'Emergency Department', 'Intensive Care Unit', 'Oncology', 'Radiology'],
            array_column($demand['rows'], 'department_name')
        );
    }

    public function testOperationalPumpsComeFromMedAssetAvailability(): void
    {
        $users = $this->users();
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');
        $pending = $this->data->createEquipment('icu-b', 'ICU', 'infusion_pump');
        $awaiting = $this->data->createEquipment('ed-a', 'ED', 'infusion_pump');
        $this->data->createEquipment('icu-monitor', 'ICU', 'patient_monitor');
        $this->data->createReportWithWorkOrder($pending, $users['nurse'], TestData::workOrderInState('in_progress', $users['tech'], $users['manager']));
        $this->data->createReportWithWorkOrder($awaiting, $users['nurse'], TestData::workOrderInState('completed', $users['tech'], $users['manager']));

        $rows = self::rowsByCode($this->demand(['ICU' => 2, 'ED' => 1]));

        $this->assertSame([1, 2], [$rows['ICU']['operational_pumps'], $rows['ICU']['total_pumps']], 'Monitor not counted; in-progress pump not operational.');
        $this->assertSame([0, 1], [$rows['ED']['operational_pumps'], $rows['ED']['total_pumps']], 'Completed but not approved: not operational.');
        $this->assertSame([0, 0], [$rows['RAD']['operational_pumps'], $rows['RAD']['total_pumps']]);
    }

    public function testApprovedPumpIsOperationalAndAwaitingApprovalIsNot(): void
    {
        $users = $this->users();
        $awaiting = $this->data->createEquipment('ed-a', 'ED', 'infusion_pump');
        $approved = $this->data->createEquipment('card-a', 'CARD', 'infusion_pump');
        $this->data->createReportWithWorkOrder($awaiting, $users['nurse'], TestData::workOrderInState('completed', $users['tech'], $users['manager']));
        $this->data->createReportWithWorkOrder($approved, $users['nurse'], TestData::workOrderInState('approved', $users['tech'], $users['manager']));

        $rows = self::rowsByCode($this->demand(['ED' => 2, 'CARD' => 2]));

        $this->assertSame(0, $rows['ED']['operational_pumps']);
        $this->assertTrue($rows['ED']['no_operational_pump'], 'Completed, awaiting approval: still a warning.');
        $this->assertSame(1, $rows['CARD']['operational_pumps']);
        $this->assertFalse($rows['CARD']['no_operational_pump'], 'Return to service approved: no warning.');
    }

    public function testReportedNumbersIncludingZero(): void
    {
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');

        $demand = $this->demand(['ICU' => 3, 'CARD' => 0, 'ED' => 0, 'ONC' => 1, 'RAD' => 0]);
        $rows = self::rowsByCode($demand);

        $this->assertNull($demand['failure']);
        $this->assertSame(DemandState::Reported, $rows['CARD']['demand']);
        $this->assertSame(0, $rows['CARD']['open_orders'], 'Zero is a real number from PharmaFlow.');
        $this->assertSame(3, $rows['ICU']['open_orders']);
        $this->assertFalse($rows['ICU']['no_operational_pump'], 'ICU has an operational pump.');
        $this->assertFalse($rows['CARD']['no_operational_pump'], 'Zero orders: no warning.');
    }

    public function testWarningWhenOrdersExistButNoPumpIsOperational(): void
    {
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');

        $demand = $this->demand(['ICU' => 1, 'RAD' => [2, 1], 'ONC' => 1, 'CARD' => 0]);
        $rows = self::rowsByCode($demand);

        $this->assertTrue($rows['RAD']['no_operational_pump']);
        $this->assertTrue($rows['ONC']['no_operational_pump']);
        $this->assertFalse($rows['CARD']['no_operational_pump']);
        $this->assertSame([
            ['department_name' => 'Oncology', 'open_orders' => 1, 'urgent_orders' => 0],
            ['department_name' => 'Radiology', 'open_orders' => 2, 'urgent_orders' => 1],
        ], $demand['warnings']);
    }

    public function testUrgentOrdersAreShownNextToOpenOrders(): void
    {
        $rows = self::rowsByCode($this->demand(['ICU' => [3, 2], 'CARD' => 0]));

        $this->assertSame([3, 2], [$rows['ICU']['open_orders'], $rows['ICU']['urgent_orders']]);
        $this->assertSame([0, 0], [$rows['CARD']['open_orders'], $rows['CARD']['urgent_orders']]);
        $this->assertSame([null, null], [$rows['RAD']['open_orders'], $rows['RAD']['urgent_orders']]);
    }

    public function testDepartmentMissingFromTheAnswerIsNotReportedNotZero(): void
    {
        $demand = $this->demand(['ICU' => 2]);
        $rows = self::rowsByCode($demand);

        $this->assertSame(DemandState::NotReported, $rows['RAD']['demand']);
        $this->assertNull($rows['RAD']['open_orders']);
        $this->assertFalse($rows['RAD']['no_operational_pump'], 'No warning without a number.');
        $this->assertSame([], $demand['unmatched_departments']);
    }

    public function testCodesUnknownToMedAssetAreListedSeparately(): void
    {
        $demand = $this->demand(['NEU' => 4, 'ICU' => 1, 'GER' => 0]);

        $this->assertSame(['GER', 'NEU'], $demand['unmatched_departments']);
        $this->assertNotContains('NEU', array_column($demand['rows'], 'department_code'));
        $this->assertSame(1, self::rowsByCode($demand)['ICU']['open_orders']);
    }

    public function testPharmaFlowFailureKeepsMedAssetNumbersAndMarksDemandUnavailable(): void
    {
        $this->data->createEquipment('icu-a', 'ICU', 'infusion_pump');

        $demand = $this->demand(PharmaFlowFailure::Timeout);

        $this->assertSame(PharmaFlowFailure::Timeout, $demand['failure']);
        foreach ($demand['rows'] as $row) {
            $this->assertSame(DemandState::Unavailable, $row['demand']);
            $this->assertNull($row['open_orders']);
            $this->assertNull($row['urgent_orders']);
            $this->assertFalse($row['no_operational_pump']);
        }
        $this->assertSame(1, self::rowsByCode($demand)['ICU']['operational_pumps']);
        $this->assertSame([], $demand['warnings']);
        $this->assertSame([], $demand['unmatched_departments']);
    }

    /** @return array{nurse: int, tech: int, manager: int} */
    private function users(): array
    {
        return [
            'nurse' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse'),
            'tech' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'tech'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
        ];
    }
}
