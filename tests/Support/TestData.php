<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use PDO;

/**
 * Creates temporary fictional data in the test database and removes
 * exactly that data afterwards.
 *
 * Use it for tests that call operations managing their own transactions,
 * which therefore cannot be wrapped in a rolled-back transaction.
 * Usernames and equipment codes get a random suffix, and cleanup()
 * deletes only rows linked to the equipment and users created here.
 */
final class TestData
{
    public const ASSIGNED_AT = '2026-11-18 09:00:00+00';
    public const STARTED_AT = '2026-11-18 10:00:00+00';
    public const COMPLETED_AT = '2026-11-18 11:00:00+00';
    public const APPROVED_AT = '2026-11-18 12:00:00+00';

    private readonly string $suffix;

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $equipmentIds = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->suffix = bin2hex(random_bytes(4));
    }

    /**
     * Creates a user. With $password, a real password_hash is stored so
     * the user can sign in (test database only); otherwise a placeholder.
     */
    public function createUser(string $role, string $name = 'user', ?string $password = null): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (username, full_name, role, password_hash)
             VALUES (:username, :full_name, :role, :password_hash)
             RETURNING id'
        );
        $statement->execute([
            'username' => $this->username($name),
            'full_name' => "Fictional {$name}",
            'role' => $role,
            'password_hash' => $password === null ? 'fictional-hash-for-tests-only' : password_hash($password, PASSWORD_DEFAULT),
        ]);

        return $this->userIds[] = (int) $statement->fetchColumn();
    }

    /** The username createUser() gives to a user with this name. */
    public function username(string $name): string
    {
        return "test_{$name}_{$this->suffix}";
    }

    /** The equipment code createEquipment() gives to equipment with this name. */
    public function equipmentCode(string $name = 'eq'): string
    {
        return "TEST-{$name}-{$this->suffix}";
    }

    /**
     * Creates an equipment item. The department must be one of the
     * reference codes created by database/schema.sql (D022).
     */
    public function createEquipment(string $name = 'eq', string $departmentCode = 'ICU', string $equipmentType = 'infusion_pump'): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO equipment (code, name, equipment_type, department_code, location)
             VALUES (:code, :name, :equipment_type, :department_code, :location)
             RETURNING id'
        );
        $statement->execute([
            'code' => $this->equipmentCode($name),
            'name' => 'Fictional Infusion Pump',
            'equipment_type' => $equipmentType,
            'department_code' => $departmentCode,
            'location' => 'Test Room 1',
        ]);

        return $this->equipmentIds[] = (int) $statement->fetchColumn();
    }

    /**
     * Inserts an existing report and work order directly, to set up a
     * work order in a given state. Not used to test the submission itself.
     */
    public function createReportWithWorkOrder(
        int $equipmentId,
        int $reporterId,
        array $workOrderColumns,
        string $submittedAt = '2026-11-18 08:00:00+00'
    ): array {
        $report = $this->pdo->prepare(
            "INSERT INTO fault_reports (equipment_id, reported_by_user_id, description, submitted_at)
             VALUES (:equipment_id, :user_id, 'Fictional earlier fault.', :submitted_at)
             RETURNING id"
        );
        $report->execute(['equipment_id' => $equipmentId, 'user_id' => $reporterId, 'submitted_at' => $submittedAt]);
        $reportId = (int) $report->fetchColumn();

        $columns = ['fault_report_id' => $reportId] + $workOrderColumns;
        $names = array_keys($columns);
        $workOrder = $this->pdo->prepare(sprintf(
            'INSERT INTO work_orders (%s) VALUES (%s) RETURNING id',
            implode(', ', $names),
            implode(', ', array_map(fn (string $name) => ':' . $name, $names))
        ));
        $workOrder->execute($columns);

        return ['fault_report_id' => $reportId, 'work_order_id' => (int) $workOrder->fetchColumn()];
    }

    /**
     * Work order columns for each lifecycle state, using the given users.
     */
    public static function workOrderInState(string $state, int $technicianId, int $managerId): array
    {
        $assigned = [
            'state' => 'assigned',
            'assigned_technician_id' => $technicianId,
            'assigned_by_manager_id' => $managerId,
            'assigned_at' => self::ASSIGNED_AT,
        ];
        $inProgress = ['state' => 'in_progress', 'started_at' => self::STARTED_AT] + $assigned;
        $completed = [
            'state' => 'completed',
            'corrective_actions' => 'Fictional corrective actions.',
            'completed_at' => self::COMPLETED_AT,
        ] + $inProgress;

        return match ($state) {
            'open' => ['state' => 'open'],
            'assigned' => $assigned,
            'in_progress' => $inProgress,
            'completed' => $completed,
            'approved' => ['approved_by_manager_id' => $managerId, 'approved_at' => self::APPROVED_AT] + $completed,
        };
    }

    /** @return array<string, mixed> The full work order row. */
    public function workOrder(int $workOrderId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $statement->execute(['id' => $workOrderId]);

        return $statement->fetch();
    }

    /** @return string The report's submitted_at as stored. */
    public function reportSubmittedAt(int $faultReportId): string
    {
        $statement = $this->pdo->prepare('SELECT submitted_at FROM fault_reports WHERE id = :id');
        $statement->execute(['id' => $faultReportId]);

        return $statement->fetchColumn();
    }

    /** @return list<array<string, mixed>> Reports of the equipment, oldest first. */
    public function reportsFor(int $equipmentId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM fault_reports WHERE equipment_id = :id ORDER BY id'
        );
        $statement->execute(['id' => $equipmentId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> Work orders of the equipment, oldest first. */
    public function workOrdersFor(int $equipmentId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT w.* FROM work_orders w
             JOIN fault_reports f ON f.id = w.fault_report_id
             WHERE f.equipment_id = :id ORDER BY w.id'
        );
        $statement->execute(['id' => $equipmentId]);

        return $statement->fetchAll();
    }

    /**
     * Deletes only the rows created for this test: external report records,
     * work orders and reports of its equipment, then its equipment and users.
     */
    public function cleanup(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        $equipment = '{' . implode(',', $this->equipmentIds) . '}';
        $users = '{' . implode(',', $this->userIds) . '}';

        $this->pdo->beginTransaction();
        $this->pdo->prepare(
            'DELETE FROM external_fault_reports WHERE fault_report_id IN
                 (SELECT id FROM fault_reports WHERE equipment_id = ANY (CAST(:ids AS bigint[])))'
        )->execute(['ids' => $equipment]);
        $this->pdo->prepare(
            'DELETE FROM work_orders WHERE fault_report_id IN
                 (SELECT id FROM fault_reports WHERE equipment_id = ANY (CAST(:ids AS bigint[])))'
        )->execute(['ids' => $equipment]);
        $this->pdo->prepare('DELETE FROM fault_reports WHERE equipment_id = ANY (CAST(:ids AS bigint[]))')
            ->execute(['ids' => $equipment]);
        $this->pdo->prepare('DELETE FROM equipment WHERE id = ANY (CAST(:ids AS bigint[]))')
            ->execute(['ids' => $equipment]);
        $this->pdo->prepare('DELETE FROM users WHERE id = ANY (CAST(:ids AS bigint[]))')
            ->execute(['ids' => $users]);
        $this->pdo->commit();

        $this->equipmentIds = [];
        $this->userIds = [];
    }
}
