<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Availability;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\equipment_availability;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Derived equipment availability (SPEC.md sections 5.7 and 6.2):
 * Unavailable while a pending work order exists, Available otherwise.
 */
final class EquipmentAvailabilityTest extends TestCase
{
    private PDO $pdo;
    private TestData $data;
    private int $hp;
    private int $manager;
    private int $technician;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);
        $this->hp = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp');
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    public function testEquipmentWithoutWorkOrdersIsAvailable(): void
    {
        $this->assertSame(Availability::Available, equipment_availability($this->pdo, $this->data->createEquipment()));
    }

    public static function workOrderStates(): array
    {
        return [
            'open' => ['open', Availability::Unavailable],
            'assigned' => ['assigned', Availability::Unavailable],
            'in progress' => ['in_progress', Availability::Unavailable],
            'completed awaiting approval' => ['completed', Availability::Unavailable],
            'completed and approved' => ['approved', Availability::Available],
        ];
    }

    #[DataProvider('workOrderStates')]
    public function testAvailabilityFollowsTheWorkOrderState(string $state, Availability $expected): void
    {
        $equipment = $this->data->createEquipment();
        $this->data->createReportWithWorkOrder(
            $equipment,
            $this->hp,
            TestData::workOrderInState($state, $this->technician, $this->manager)
        );

        $this->assertSame($expected, equipment_availability($this->pdo, $equipment));
    }

    public function testMissingEquipmentHasNoAvailability(): void
    {
        $this->assertNull(equipment_availability($this->pdo, -1));
    }
}
