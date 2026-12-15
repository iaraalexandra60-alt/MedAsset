<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

/**
 * Database guarantees for departments and equipment types (D022):
 * reference departments, foreign key from equipment, the list of types
 * and the index used by the integration query.
 *
 * Each test runs inside a transaction that is rolled back.
 */
final class DepartmentAndEquipmentTypeTest extends TestCase
{
    private const SQLSTATE_NOT_NULL = '23502';
    private const SQLSTATE_FOREIGN_KEY = '23503';
    private const SQLSTATE_RESTRICT = '23001'; // ON DELETE RESTRICT
    private const SQLSTATE_TOO_LONG = '22001';
    private const SQLSTATE_UNIQUE = '23505';
    private const SQLSTATE_CHECK = '23514';

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testReferenceDepartmentsHaveTheSharedCodes(): void
    {
        $this->assertSame(
            [
                ['CARD', 'Cardiology'],
                ['ED', 'Emergency Department'],
                ['ICU', 'Intensive Care Unit'],
                ['ONC', 'Oncology'],
                ['RAD', 'Radiology'],
            ],
            $this->pdo->query('SELECT code, name FROM departments ORDER BY code')->fetchAll(PDO::FETCH_NUM)
        );
    }

    public static function acceptedTypes(): array
    {
        return array_map(fn (string $type) => [$type], [
            'infusion_pump', 'patient_monitor', 'defibrillator', 'ventilator', 'ultrasound_scanner', 'ecg_machine',
        ]);
    }

    #[DataProvider('acceptedTypes')]
    public function testAcceptsEachEquipmentType(string $type): void
    {
        $this->insertEquipment(['equipment_type' => $type]);

        $this->addToAssertionCount(1);
    }

    public static function rejectedEquipment(): array
    {
        return [
            'unknown department code' => [['department_code' => 'NEU'], self::SQLSTATE_FOREIGN_KEY, 'equipment_department_code_fkey'],
            'lowercase department code' => [['department_code' => 'icu'], self::SQLSTATE_FOREIGN_KEY, 'equipment_department_code_fkey'],
            'department name instead of code' => [['department_code' => 'Oncology'], self::SQLSTATE_FOREIGN_KEY, 'equipment_department_code_fkey'],
            'unknown type' => [['equipment_type' => 'blood_gas_analyser'], self::SQLSTATE_CHECK, 'equipment_equipment_type_check'],
            'type label instead of identifier' => [['equipment_type' => 'Infusion Pump'], self::SQLSTATE_CHECK, 'equipment_equipment_type_check'],
            'missing department code' => [['department_code' => null], self::SQLSTATE_NOT_NULL, null],
            'missing type' => [['equipment_type' => null], self::SQLSTATE_NOT_NULL, null],
        ];
    }

    #[DataProvider('rejectedEquipment')]
    public function testRejectsInvalidEquipment(array $columns, string $sqlState, ?string $constraint): void
    {
        $this->assertRejected(fn () => $this->insertEquipment($columns), $sqlState, $constraint);
    }

    public function testDepartmentInUseCannotBeDeleted(): void
    {
        $this->insertEquipment(['department_code' => 'ONC']);

        $this->assertRejected(
            fn () => $this->pdo->exec("DELETE FROM departments WHERE code = 'ONC'"),
            self::SQLSTATE_RESTRICT,
            'equipment_department_code_fkey'
        );
    }

    public static function rejectedDepartments(): array
    {
        return [
            'duplicate code' => [['ICU', 'Another Unit'], self::SQLSTATE_UNIQUE, 'departments_pkey'],
            'duplicate name' => [['ICUX', 'Intensive Care Unit'], self::SQLSTATE_UNIQUE, 'departments_name_key'],
            'lowercase code' => [['neu', 'Neurology'], self::SQLSTATE_CHECK, 'departments_code_format'],
            'code with digits' => [['N1', 'Neurology'], self::SQLSTATE_CHECK, 'departments_code_format'],
            'code too long (varchar(10))' => [['NEUROLOGYXX', 'Neurology'], self::SQLSTATE_TOO_LONG, null],
            'blank name' => [['NEU', '   '], self::SQLSTATE_CHECK, 'departments_name_not_blank'],
        ];
    }

    #[DataProvider('rejectedDepartments')]
    public function testRejectsInvalidDepartments(array $values, string $sqlState, ?string $constraint): void
    {
        $this->assertRejected(
            fn () => $this->pdo->prepare('INSERT INTO departments (code, name) VALUES (?, ?)')->execute($values),
            $sqlState,
            $constraint
        );
    }

    public function testIndexOnDepartmentAndTypeExists(): void
    {
        $definition = $this->pdo->query(
            "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'equipment_department_type_idx'"
        )->fetchColumn();

        $this->assertIsString($definition);
        $this->assertStringContainsString('(department_code, equipment_type)', $definition);
    }

    private function insertEquipment(array $columns): void
    {
        $row = $columns + [
            'code' => 'TEST-DEPT-' . bin2hex(random_bytes(3)),
            'name' => 'Fictional Infusion Pump',
            'equipment_type' => 'infusion_pump',
            'department_code' => 'ICU',
            'location' => 'Test Room 1',
        ];
        $this->pdo->prepare(
            'INSERT INTO equipment (code, name, equipment_type, department_code, location)
             VALUES (:code, :name, :equipment_type, :department_code, :location)'
        )->execute($row);
    }

    private function assertRejected(callable $operation, string $sqlState, ?string $constraint): void
    {
        $this->pdo->exec('SAVEPOINT attempt');
        try {
            $operation();
            $this->fail('The database accepted invalid data.');
        } catch (PDOException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0]);
            if ($constraint !== null) {
                $this->assertStringContainsString($constraint, $exception->getMessage());
            }
        } finally {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT attempt');
        }
    }
}
