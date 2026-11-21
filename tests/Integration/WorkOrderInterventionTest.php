<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use DateTimeImmutable;
use MedAsset\Tests\Support\ErrorLogCapture;
use MedAsset\Tests\Support\TestData;
use MedAsset\WorkOrderError;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\complete_work_order;
use function MedAsset\start_intervention;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Starting and completing the intervention: SPEC.md test T04 (sequential
 * cases) and the permission cases of these operations (part of T06).
 *
 * Concurrent cases are in WorkOrderInterventionConcurrencyTest; the
 * complete report-to-completion path is in MaintenanceWorkflowTest.
 */
final class WorkOrderInterventionTest extends TestCase
{
    private const ACTIONS = "Replaced the alarm speaker.\nAlso found a loose battery connector; reseated and tested it.";
    private const FUTURE = '2999-01-01 00:00:00+00';

    private PDO $pdo;
    private TestData $data;

    /** @var array<string, int> Users by name. */
    private array $users = [];
    private int $equipmentCount = 0;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);

        $this->users = [
            'hp' => $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'hp'),
            'manager' => $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager'),
            'technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician'),
            'other_technician' => $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician2'),
        ];
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    // ==== Start intervention =============================================

    public function testStartRecordsStateAndTimestamp(): void
    {
        $workOrder = $this->createWorkOrder('assigned');
        $before = $this->data->workOrder($workOrder);

        $result = start_intervention($this->pdo, $this->users['technician'], $workOrder);

        $this->assertTrue($result->isSuccessful());
        $after = $this->data->workOrder($workOrder);
        $this->assertSame('in_progress', $after['state']);
        $this->assertEquals($result->recordedAt, new DateTimeImmutable($after['started_at']));
        $this->assertGreaterThanOrEqual(new DateTimeImmutable($after['assigned_at']), new DateTimeImmutable($after['started_at']));
        $this->assertOnlyColumnsChanged($before, $after, ['state', 'started_at']);
    }

    public function testRejectsStartByUnknownUser(): void
    {
        $workOrder = $this->createWorkOrder('assigned');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => start_intervention($this->pdo, -1, $workOrder));
    }

    public static function usersWhoAreNotTechnicians(): array
    {
        return ['healthcare professional' => ['hp'], 'clinical engineering manager' => ['manager']];
    }

    #[DataProvider('usersWhoAreNotTechnicians')]
    public function testRejectsStartByUserWithoutTechnicianRole(string $user): void
    {
        $workOrder = $this->createWorkOrder('assigned');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => start_intervention($this->pdo, $this->users[$user], $workOrder));
    }

    public function testRejectsStartByAnotherTechnician(): void
    {
        $workOrder = $this->createWorkOrder('assigned');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => start_intervention($this->pdo, $this->users['other_technician'], $workOrder));
    }

    public function testRejectsStartOfMissingWorkOrder(): void
    {
        $result = start_intervention($this->pdo, $this->users['technician'], -1);

        $this->assertSame(WorkOrderError::WorkOrderNotFound, $result->error);
        $this->assertNull($result->recordedAt);
    }

    public function testRejectsStartOfOpenWorkOrderBecauseNoTechnicianIsAssigned(): void
    {
        $workOrder = $this->createWorkOrder('open');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => start_intervention($this->pdo, $this->users['technician'], $workOrder));
    }

    public static function statesThatCannotBeStarted(): array
    {
        return [
            'in progress' => ['in_progress'],
            'completed awaiting approval' => ['completed'],
            'completed and approved' => ['approved'],
        ];
    }

    #[DataProvider('statesThatCannotBeStarted')]
    public function testRejectsStartFromInvalidState(string $state): void
    {
        $workOrder = $this->createWorkOrder($state);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidState,
            fn () => start_intervention($this->pdo, $this->users['technician'], $workOrder));
    }

    public function testRepeatedStartKeepsOriginalTimestamp(): void
    {
        $workOrder = $this->createWorkOrder('assigned');
        $this->assertTrue(start_intervention($this->pdo, $this->users['technician'], $workOrder)->isSuccessful());
        $original = $this->data->workOrder($workOrder);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidState,
            fn () => start_intervention($this->pdo, $this->users['technician'], $workOrder));
        $this->assertSame($original['started_at'], $this->data->workOrder($workOrder)['started_at']);
    }

    public function testRejectsStartEarlierThanAssignment(): void
    {
        $workOrder = $this->createWorkOrder('assigned', ['assigned_at' => self::FUTURE]);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::BeforePreviousStep,
            fn () => start_intervention($this->pdo, $this->users['technician'], $workOrder));
    }

    // ==== Complete work order ============================================

    public function testCompletionRecordsActionsTimestampAndStateWithoutApproval(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');
        $before = $this->data->workOrder($workOrder);

        $result = complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS);

        $this->assertTrue($result->isSuccessful());
        $this->assertNull($result->submittedText);
        $after = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $after['state']);
        $this->assertSame(self::ACTIONS, $after['corrective_actions'], 'Additional problems are kept in the corrective actions.');
        $this->assertEquals($result->recordedAt, new DateTimeImmutable($after['completed_at']));
        $this->assertGreaterThanOrEqual(new DateTimeImmutable($after['started_at']), new DateTimeImmutable($after['completed_at']));
        $this->assertNull($after['approved_by_manager_id'], 'Completion must not approve the work order.');
        $this->assertNull($after['approved_at']);
        $this->assertOnlyColumnsChanged($before, $after, ['state', 'corrective_actions', 'completed_at']);
    }

    public function testRejectsCompletionByUnknownUser(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');

        $result = $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => complete_work_order($this->pdo, -1, $workOrder, self::ACTIONS));
        $this->assertSame(self::ACTIONS, $result->submittedText);
    }

    #[DataProvider('usersWhoAreNotTechnicians')]
    public function testRejectsCompletionByUserWithoutTechnicianRole(string $user): void
    {
        $workOrder = $this->createWorkOrder('in_progress');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => complete_work_order($this->pdo, $this->users[$user], $workOrder, self::ACTIONS));
    }

    public function testRejectsCompletionByAnotherTechnician(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');

        $result = $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => complete_work_order($this->pdo, $this->users['other_technician'], $workOrder, self::ACTIONS));
        $this->assertSame(self::ACTIONS, $result->submittedText);
    }

    public function testRejectsCompletionOfMissingWorkOrder(): void
    {
        $result = complete_work_order($this->pdo, $this->users['technician'], -1, self::ACTIONS);

        $this->assertSame(WorkOrderError::WorkOrderNotFound, $result->error);
        $this->assertSame(self::ACTIONS, $result->submittedText);
    }

    public function testRejectsCompletionOfOpenWorkOrderBecauseNoTechnicianIsAssigned(): void
    {
        $workOrder = $this->createWorkOrder('open');

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::NotAuthorized,
            fn () => complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS));
    }

    public static function statesThatCannotBeCompleted(): array
    {
        return [
            'assigned (not started)' => ['assigned'],
            'completed awaiting approval' => ['completed'],
            'completed and approved' => ['approved'],
        ];
    }

    #[DataProvider('statesThatCannotBeCompleted')]
    public function testRejectsCompletionFromInvalidState(string $state): void
    {
        $workOrder = $this->createWorkOrder($state);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidState,
            fn () => complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS));
    }

    public static function invalidCorrectiveActions(): array
    {
        return [
            'empty' => [''],
            'ASCII spaces' => ['   '],
            'tabs and new lines' => ["\t\r\n"],
            'no-break space U+00A0' => ["\u{00A0}"],
            'ideographic space U+3000' => ["\u{3000}"],
            'zero-width space U+200B' => ["\u{200B}"],
            'mixed Unicode whitespace' => [" \u{2003}\n\u{00A0}\u{FEFF} "],
            'invalid UTF-8' => ["\xC3\x28"],
        ];
    }

    #[DataProvider('invalidCorrectiveActions')]
    public function testRejectsInvalidCorrectiveActionsAndReturnsSubmittedText(string $actions): void
    {
        $workOrder = $this->createWorkOrder('in_progress');

        $result = $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidCorrectiveActions,
            fn () => complete_work_order($this->pdo, $this->users['technician'], $workOrder, $actions));

        $this->assertSame($actions, $result->submittedText, 'The form must be able to show the text again.');
        $this->assertSame('in_progress', $this->data->workOrder($workOrder)['state']);
    }

    public function testRepeatedCompletionKeepsOriginalActionsAndTimestamp(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');
        $this->assertTrue(complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS)->isSuccessful());
        $original = $this->data->workOrder($workOrder);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::InvalidState,
            fn () => complete_work_order($this->pdo, $this->users['technician'], $workOrder, 'Different text.'));
        $after = $this->data->workOrder($workOrder);
        $this->assertSame($original['corrective_actions'], $after['corrective_actions']);
        $this->assertSame($original['completed_at'], $after['completed_at']);
    }

    public function testRejectsCompletionEarlierThanStart(): void
    {
        $workOrder = $this->createWorkOrder('in_progress', ['started_at' => self::FUTURE]);

        $this->assertRejectedWithoutChanges($workOrder, WorkOrderError::BeforePreviousStep,
            fn () => complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS));
    }

    // ==== Technical failures =============================================

    /**
     * A temporary trigger makes the completion UPDATE fail for this work
     * order only. The user gets the generic message and the typed text back;
     * the private log gets one safe line, without the corrective actions.
     */
    public function testTechnicalFailureOnCompletionIsLoggedWithoutUserText(): void
    {
        $workOrder = $this->createWorkOrder('in_progress');
        $before = $this->data->workOrder($workOrder);
        $trigger = 'test_fail_completion_' . bin2hex(random_bytes(4));
        $this->pdo->exec(sprintf(
            "CREATE FUNCTION %1\$s() RETURNS trigger LANGUAGE plpgsql AS \$fn\$
             BEGIN
                 IF NEW.id = %2\$d THEN
                     RAISE EXCEPTION 'Simulated completion failure';
                 END IF;
                 RETURN NEW;
             END
             \$fn\$;
             CREATE TRIGGER %1\$s BEFORE UPDATE ON work_orders
                 FOR EACH ROW EXECUTE FUNCTION %1\$s();",
            $trigger,
            $workOrder
        ));

        $log = new ErrorLogCapture();
        try {
            $result = complete_work_order($this->pdo, $this->users['technician'], $workOrder, self::ACTIONS);
        } finally {
            $logged = $log->stop();
            $this->pdo->exec("DROP TRIGGER {$trigger} ON work_orders; DROP FUNCTION {$trigger}();");
        }

        $this->assertSame(WorkOrderError::SaveFailed, $result->error);
        $this->assertSame('The work order could not be updated. Please try again.', $result->error->message());
        $this->assertSame(self::ACTIONS, $result->submittedText, 'The form can show the text again.');
        $this->assertSame($before, $this->data->workOrder($workOrder), 'Nothing was saved.');

        $this->assertMatchesRegularExpression(
            '#MedAsset technical failure: operation=complete_work_order exception=PDOException sqlstate=P0001 at src/data/work_orders\.php:\d+#',
            $logged
        );
        $this->assertStringNotContainsString('Simulated completion failure', $logged);
        $this->assertStringNotContainsString('alarm speaker', $logged);
    }

    public function testNormalRejectionsAreNotLogged(): void
    {
        $assigned = $this->createWorkOrder('assigned');
        $inProgress = $this->createWorkOrder('in_progress');

        $log = new ErrorLogCapture();
        $results = [
            start_intervention($this->pdo, $this->users['other_technician'], $assigned),
            start_intervention($this->pdo, $this->users['technician'], $inProgress),
            complete_work_order($this->pdo, $this->users['technician'], $inProgress, '   '),
            complete_work_order($this->pdo, $this->users['manager'], $inProgress, self::ACTIONS),
        ];
        $logged = $log->stop();

        $this->assertSame(
            [WorkOrderError::NotAuthorized, WorkOrderError::InvalidState,
             WorkOrderError::InvalidCorrectiveActions, WorkOrderError::NotAuthorized],
            array_map(fn ($result) => $result->error, $results)
        );
        $this->assertSame('', $logged);
    }

    // ==== Helpers ========================================================

    /**
     * Creates a work order in the given state, assigned to 'technician' by
     * 'manager', on its own equipment item.
     */
    private function createWorkOrder(string $state, array $overrides = []): int
    {
        $equipment = $this->data->createEquipment('eq' . ++$this->equipmentCount);
        $columns = $overrides + TestData::workOrderInState($state, $this->users['technician'], $this->users['manager']);

        return $this->data->createReportWithWorkOrder($equipment, $this->users['hp'], $columns)['work_order_id'];
    }

    private function assertRejectedWithoutChanges(int $workOrder, WorkOrderError $expected, callable $action): object
    {
        $before = $this->data->workOrder($workOrder);

        $result = $action();

        $this->assertSame($expected, $result->error);
        $this->assertNull($result->recordedAt);
        $this->assertSame($before, $this->data->workOrder($workOrder), 'A rejected request must not change the work order.');

        return $result;
    }

    private function assertOnlyColumnsChanged(array $before, array $after, array $changed): void
    {
        foreach (array_keys($before) as $column) {
            if (!in_array($column, $changed, true)) {
                $this->assertSame($before[$column], $after[$column], "Column {$column} must not change.");
            }
        }
    }
}
