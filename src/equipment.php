<?php

/*
 * Equipment availability, inventory and details (SPEC.md sections 5.7,
 * 6.2 and 7.2).
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use function MedAsset\Data\find_department;
use function MedAsset\Data\find_equipment_pending_status;
use function MedAsset\Data\find_equipment_with_pending_status;
use function MedAsset\Data\list_equipment_history;
use function MedAsset\Data\list_department_equipment_with_pending_status;
use function MedAsset\Data\list_equipment_with_pending_status;

/**
 * Equipment types (D022). Must match the CHECK constraint
 * equipment_equipment_type_check in database/schema.sql (tested).
 */
const EQUIPMENT_TYPES = [
    'infusion_pump',
    'patient_monitor',
    'defibrillator',
    'ventilator',
    'ultrasound_scanner',
    'ecg_machine',
];

/** Format of a department code (D022): two to ten capital letters. */
const DEPARTMENT_CODE_PATTERN = '/^[A-Z]{2,10}$/';

/**
 * Derived equipment availability. The values are the interface labels.
 */
enum Availability: string
{
    case Available = 'Available';
    case Unavailable = 'Unavailable';
}

/**
 * Unavailable while a pending work order exists (including a completed
 * one awaiting approval); Available otherwise. Null if the equipment
 * does not exist.
 */
function equipment_availability(PDO $pdo, int $equipmentId): ?Availability
{
    $pending = find_equipment_pending_status($pdo, $equipmentId);

    return match ($pending) {
        null => null,
        true => Availability::Unavailable,
        false => Availability::Available,
    };
}

/**
 * The equipment inventory (SPEC.md section 7.2): code, name, department,
 * location and derived availability for every equipment item.
 *
 * @return list<array{id: int, code: string, name: string, department: string, location: string, availability: Availability}>
 */
function list_inventory(PDO $pdo): array
{
    return array_map(
        fn (array $item): array => [
            'id' => $item['id'],
            'code' => $item['code'],
            'name' => $item['name'],
            'department' => $item['department'],
            'location' => $item['location'],
            'availability' => $item['has_pending_work_order'] ? Availability::Unavailable : Availability::Available,
        ],
        list_equipment_with_pending_status($pdo)
    );
}

/**
 * Equipment details and maintenance history (SPEC.md sections 7.2 and
 * 8.2), or null when the equipment does not exist.
 *
 * Each history entry gets a state label and, for completed work orders,
 * an approval label ("Awaiting approval" or "Return to service
 * approved"). Approval is not a work order state.
 *
 * @return array{equipment: array<string, mixed>, availability: Availability, history: list<array<string, mixed>>}|null
 */
function equipment_details(PDO $pdo, int $equipmentId): ?array
{
    $equipment = find_equipment_with_pending_status($pdo, $equipmentId);
    if ($equipment === null) {
        return null;
    }

    $history = array_map(
        fn (array $entry): array => $entry + [
            'state_label' => $entry['state'] === null ? null : work_order_state_label($entry['state']),
            'approval_label' => approval_label($entry['state'], $entry['approved_at']),
        ],
        list_equipment_history($pdo, $equipmentId)
    );

    return [
        'equipment' => $equipment,
        'availability' => $equipment['has_pending_work_order'] ? Availability::Unavailable : Availability::Available,
        'history' => $history,
    ];
}

/**
 * Reasons a department equipment query cannot be answered.
 */
enum EquipmentQueryError: string
{
    case UnknownDepartment = 'unknown_department';
    case UnknownEquipmentType = 'unknown_equipment_type';
}

/**
 * Result of a department equipment query (D021): the department, the
 * requested type (or null for all types), the items with their derived
 * availability and the counts; or the reason for rejection.
 *
 * It does not define any JSON format: the API turns it into the agreed
 * response, which is still a draft (API.md).
 */
final readonly class DepartmentEquipment
{
    /**
     * @param list<array{code: string, name: string, location: string, department_code: string, department_name: string, equipment_type: string, availability: Availability}> $items
     */
    private function __construct(
        public ?EquipmentQueryError $error,
        public ?string $departmentCode = null,
        public ?string $departmentName = null,
        public ?string $equipmentType = null,
        public array $items = [],
    ) {
    }

    public static function found(string $departmentCode, string $departmentName, ?string $equipmentType, array $items): self
    {
        return new self(null, $departmentCode, $departmentName, $equipmentType, $items);
    }

    public static function rejected(EquipmentQueryError $error): self
    {
        return new self($error);
    }

    public function isSuccessful(): bool
    {
        return $this->error === null;
    }

    public function total(): int
    {
        return count($this->items);
    }

    public function availableCount(): int
    {
        return count(array_filter($this->items, fn (array $item): bool => $item['availability'] === Availability::Available));
    }

    public function unavailableCount(): int
    {
        return $this->total() - $this->availableCount();
    }
}

/**
 * The equipment of a department, optionally of one type, with derived
 * availability (same rule as the inventory). A department code that does
 * not exist and an unknown type are rejected; a known department without
 * matching equipment gives an empty, successful result.
 *
 * Codes are matched exactly (the shared codes are capital letters).
 */
function department_equipment(PDO $pdo, string $departmentCode, ?string $equipmentType = null): DepartmentEquipment
{
    if ($equipmentType !== null && !in_array($equipmentType, EQUIPMENT_TYPES, true)) {
        return DepartmentEquipment::rejected(EquipmentQueryError::UnknownEquipmentType);
    }
    $department = preg_match(DEPARTMENT_CODE_PATTERN, $departmentCode) === 1
        ? find_department($pdo, $departmentCode)
        : null;
    if ($department === null) {
        return DepartmentEquipment::rejected(EquipmentQueryError::UnknownDepartment);
    }

    $items = array_map(
        fn (array $item): array => [
            'code' => $item['code'],
            'name' => $item['name'],
            'location' => $item['location'],
            'department_code' => $item['department_code'],
            'department_name' => $item['department_name'],
            'equipment_type' => $item['equipment_type'],
            'availability' => $item['has_pending_work_order'] ? Availability::Unavailable : Availability::Available,
        ],
        list_department_equipment_with_pending_status($pdo, $department['code'], $equipmentType)
    );

    return DepartmentEquipment::found($department['code'], $department['name'], $equipmentType, $items);
}

