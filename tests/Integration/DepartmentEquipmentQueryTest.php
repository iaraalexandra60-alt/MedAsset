<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MedAsset\Availability;
use MedAsset\EquipmentQueryError;
use MedAsset\Tests\Support\TestData;

use function MedAsset\approve_work_order;
use function MedAsset\department_equipment;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\EQUIPMENT_TYPES;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Department equipment query used by the integration (D021, D022):
 * equipment by department code and type, with the availability derived
 * from work orders (SPEC.md section 5.7) and the counts.
 *
 * Requires an empty test database (the query reads every row of a
 * department); fictional rows are created with TestData and removed.
 */
final class DepartmentEquipmentQueryTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->assertSame(
            ['users' => 0, 'equipment' => 0, 'fault_reports' => 0, 'work_orders' => 0],
            test_database_row_counts($this->pdo),
            'The test database must be empty.'
        );
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    public function testReturnsTheInfusionPumpsOfADepartmentWithEveryField(): void
    {
        $this->data->createEquipment('icu-pump-1', 'ICU', 'infusion_pump');
        $this->data->createEquipment('icu-pump-2', 'ICU', 'infusion_pump');
        $this->data->createEquipment('icu-monitor', 'ICU', 'patient_monitor');
        $this->data->createEquipment('card-pump', 'CARD', 'infusion_pump');

        $result = department_equipment($this->pdo, 'ICU', 'infusion_pump');

        $this->assertTrue($result->isSuccessful());
        $this->assertSame('ICU', $result->departmentCode);
        $this->assertSame('Intensive Care Unit', $result->departmentName);
        $this->assertSame('infusion_pump', $result->equipmentType);
        $this->assertSame(
            [$this->data->equipmentCode('icu-pump-1'), $this->data->equipmentCode('icu-pump-2')],
            array_column($result->items, 'code')
        );
        $this->assertSame([
            'code' => $this->data->equipmentCode('icu-pump-1'),
            'name' => 'Fictional Infusion Pump',
            'location' => 'Test Room 1',
            'department_code' => 'ICU',
            'department_name' => 'Intensive Care Unit',
            'equipment_type' => 'infusion_pump',
            'availability' => Availability::Available,
        ], $result->items[0]);
        $this->assertSame([2, 2, 0], [$result->total(), $result->availableCount(), $result->unavailableCount()]);
    }

    public function testWithoutTypeReturnsEveryItemOfTheDepartment(): void
    {
        $this->data->createEquipment('icu-pump', 'ICU', 'infusion_pump');
        $this->data->createEquipment('icu-monitor', 'ICU', 'patient_monitor');
        $this->data->createEquipment('card-pump', 'CARD', 'infusion_pump');

        $result = department_equipment($this->pdo, 'ICU');

        $this->assertTrue($result->isSuccessful());
        $this->assertNull($result->equipmentType);
        $this->assertSame(2, $result->total());
        // Ordered by code: TEST-icu-monitor-… before TEST-icu-pump-….
        $this->assertSame(['patient_monitor', 'infusion_pump'], array_column($result->items, 'equipment_type'));
    }

    public function testKnownDepartmentWithoutMatchingEquipmentIsAnEmptySuccess(): void
    {
        $this->data->createEquipment('icu-pump', 'ICU', 'infusion_pump');
        $this->data->createEquipment('onc-monitor', 'ONC', 'patient_monitor');

        $result = department_equipment($this->pdo, 'ONC', 'infusion_pump');

        $this->assertTrue($result->isSuccessful(), 'ONC exists: this is not an unknown department.');
        $this->assertSame('Oncology', $result->departmentName);
        $this->assertSame([], $result->items);
        $this->assertSame([0, 0, 0], [$result->total(), $result->availableCount(), $result->unavailableCount()]);

        $empty = department_equipment($this->pdo, 'RAD');
        $this->assertTrue($empty->isSuccessful());
        $this->assertSame(0, $empty->total());
    }

    public static function unknownDepartments(): array
    {
        return [
            'code not in departments' => ['NEU'],
            'lowercase code' => ['icu'],
            'department name' => ['Intensive Care Unit'],
            'empty' => [''],
            'too long' => ['ABCDEFGHIJK'],
            'SQL-like text' => ["ICU' OR '1'='1"],
        ];
    }

    #[DataProvider('unknownDepartments')]
    public function testUnknownDepartmentIsRejected(string $code): void
    {
        $this->data->createEquipment('icu-pump', 'ICU', 'infusion_pump');

        $result = department_equipment($this->pdo, $code, 'infusion_pump');

        $this->assertFalse($result->isSuccessful());
        $this->assertSame(EquipmentQueryError::UnknownDepartment, $result->error);
        $this->assertSame([], $result->items);
    }

    public function testUnknownTypeIsRejectedBeforeTheDepartment(): void
    {
        $this->assertSame(EquipmentQueryError::UnknownEquipmentType, department_equipment($this->pdo, 'ICU', 'Infusion Pump')->error);
        $this->assertSame(EquipmentQueryError::UnknownEquipmentType, department_equipment($this->pdo, 'NEU', 'scanner')->error);
    }

    public function testAvailabilityFollowsTheWorkOrdersBeforeAndAfterApproval(): void
    {
        $nurse = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'tech');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $pump = $this->data->createEquipment('pump-completed', 'ED', 'infusion_pump');
        $openPump = $this->data->createEquipment('pump-open', 'ED', 'infusion_pump');
        $this->data->createEquipment('pump-free', 'ED', 'infusion_pump');
        $workOrder = $this->data->createReportWithWorkOrder($pump, $nurse, TestData::workOrderInState('completed', $technician, $manager));
        $this->data->createReportWithWorkOrder($openPump, $nurse, TestData::workOrderInState('open', $technician, $manager));

        $before = department_equipment($this->pdo, 'ED', 'infusion_pump');
        $this->assertSame([3, 1, 2], [$before->total(), $before->availableCount(), $before->unavailableCount()]);
        $this->assertSame(
            Availability::Unavailable,
            $this->availabilityOf($before, 'pump-completed'),
            'Completed but awaiting approval: still pending.'
        );

        $this->assertTrue(approve_work_order($this->pdo, $manager, $workOrder['work_order_id'])->isSuccessful());

        $after = department_equipment($this->pdo, 'ED', 'infusion_pump');
        $this->assertSame([3, 2, 1], [$after->total(), $after->availableCount(), $after->unavailableCount()]);
        $this->assertSame(Availability::Available, $this->availabilityOf($after, 'pump-completed'));
        $this->assertSame(Availability::Unavailable, $this->availabilityOf($after, 'pump-open'));
    }

    public function testEquipmentTypesInPhpMatchTheDatabaseCheck(): void
    {
        $definition = (string) $this->pdo->query(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'equipment_equipment_type_check'"
        )->fetchColumn();
        preg_match_all("/'([a-z_]+)'/", $definition, $matches);

        $this->assertSame(EQUIPMENT_TYPES, $matches[1]);
    }

    private function availabilityOf(\MedAsset\DepartmentEquipment $result, string $name): Availability
    {
        $items = array_column($result->items, 'availability', 'code');

        return $items[$this->data->equipmentCode($name)];
    }
}
