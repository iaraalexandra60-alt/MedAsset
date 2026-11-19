<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpTestCase;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\Attributes\DataProvider;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Technician screens through HTTP (SPEC.md section 7.4; part of T04 and
 * T06): own task list, start and completion.
 */
final class WorkOrderTechnicianHttpTest extends HttpTestCase
{
    private const ACTIONS = "Replaced the alarm speaker.\nAlso found a loose connector; reseated it.";

    private int $reporter;
    private int $manager;
    private int $technician;
    private int $otherTechnician;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reporter = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician', self::PASSWORD);
        $this->otherTechnician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician2', self::PASSWORD);
    }

    public function testTaskListShowsOnlyTheTechniciansOwnWorkOrders(): void
    {
        $mine = $this->createWorkOrder('assigned', 'mine');
        $theirs = $this->createWorkOrder('assigned', 'theirs', $this->otherTechnician);

        $response = $this->signedInClient('technician')->get('index.php?page=work-orders');

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('My Work Orders', $response->body);
        $this->assertStringContainsString("index.php?page=work-order&amp;id={$mine}", $response->body);
        $this->assertStringNotContainsString("index.php?page=work-order&amp;id={$theirs}", $response->body);
    }

    public function testEmptyTaskList(): void
    {
        $response = $this->signedInClient('technician')->get('index.php?page=work-orders');

        $this->assertStringContainsString('There are no work orders to show.', $response->body);
    }

    public function testTechnicianCannotOpenAnotherTechniciansWorkOrder(): void
    {
        $theirs = $this->createWorkOrder('assigned', 'theirs', $this->otherTechnician);

        $this->assertSame(403, $this->signedInClient('technician')->get("index.php?page=work-order&id={$theirs}")->status);
    }

    // ---- Start --------------------------------------------------------------

    public function testAssignedTechnicianStartsTheIntervention(): void
    {
        $workOrder = $this->createWorkOrder('assigned', 'eq');
        $client = $this->signedInClient('technician');
        $page = $client->get("index.php?page=work-order&id={$workOrder}");
        $this->assertStringContainsString('Start intervention', $page->body);

        $response = $client->post("index.php?page=work-order-start&id={$workOrder}", ['csrf_token' => $page->csrfToken()]);

        $this->assertSame(303, $response->status);
        $this->assertSame('in_progress', $this->data->workOrder($workOrder)['state']);
        $after = $client->get($response->header('Location'));
        $this->assertStringContainsString('The intervention was started.', $after->body);
        $this->assertStringContainsString('<label for="corrective_actions">', $after->body);
    }

    public function testRepeatedStartKeepsTheOriginalTimestamp(): void
    {
        $workOrder = $this->createWorkOrder('assigned', 'eq');
        $client = $this->signedInClient('technician');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $client->post("index.php?page=work-order-start&id={$workOrder}", ['csrf_token' => $token]);
        $original = $this->data->workOrder($workOrder);
        $second = $client->post("index.php?page=work-order-start&id={$workOrder}", ['csrf_token' => $token]);

        $this->assertSame(409, $second->status);
        $this->assertSame($original, $this->data->workOrder($workOrder));
    }

    public function testAnotherTechnicianCannotStartOrComplete(): void
    {
        $assigned = $this->createWorkOrder('assigned', 'assigned');
        $inProgress = $this->createWorkOrder('in_progress', 'progress');
        $client = $this->signedInClient('technician2');
        $token = $client->get('index.php?page=work-orders')->csrfToken();
        $before = [$this->data->workOrder($assigned), $this->data->workOrder($inProgress)];

        $start = $client->post("index.php?page=work-order-start&id={$assigned}", ['csrf_token' => $token]);
        $complete = $client->post("index.php?page=work-order-complete&id={$inProgress}", [
            'csrf_token' => $token,
            'corrective_actions' => self::ACTIONS,
        ]);

        $this->assertSame(403, $start->status);
        $this->assertSame(403, $complete->status);
        $this->assertSame($before, [$this->data->workOrder($assigned), $this->data->workOrder($inProgress)]);
    }

    public static function rolesThatCannotStart(): array
    {
        return ['manager' => ['manager'], 'healthcare professional' => ['nurse']];
    }

    #[DataProvider('rolesThatCannotStart')]
    public function testOtherRolesCannotStart(string $user): void
    {
        $workOrder = $this->createWorkOrder('assigned', 'eq');
        $client = $this->signedInClient($user);
        $token = $client->get('index.php?page=inventory')->csrfToken();

        $response = $client->post("index.php?page=work-order-start&id={$workOrder}", ['csrf_token' => $token]);

        $this->assertSame(403, $response->status);
        $this->assertSame('assigned', $this->data->workOrder($workOrder)['state']);
    }

    // ---- Completion ---------------------------------------------------------

    public function testAssignedTechnicianCompletesWithCorrectiveActions(): void
    {
        $workOrder = $this->createWorkOrder('in_progress', 'eq');
        $client = $this->signedInClient('technician');
        $page = $client->get("index.php?page=work-order&id={$workOrder}");

        $response = $client->post("index.php?page=work-order-complete&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
            'corrective_actions' => self::ACTIONS,
        ]);

        $this->assertSame(303, $response->status);
        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $stored['state']);
        $this->assertSame(self::ACTIONS, $stored['corrective_actions']);
        $this->assertNull($stored['approved_at']);

        $after = $client->get($response->header('Location'));
        $this->assertStringContainsString('The work order was completed.', $after->body);
        $this->assertMatchesRegularExpression('#approval--pending">Awaiting approval#', $after->body);
        $this->assertMatchesRegularExpression('#status--unavailable">Unavailable#', $after->body);
        $this->assertStringNotContainsString('Complete work order</button>', $after->body);
    }

    public static function invalidCorrectiveActions(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'no-break spaces' => ["\u{00A0}\u{3000}"]];
    }

    #[DataProvider('invalidCorrectiveActions')]
    public function testInvalidCorrectiveActionsAreRejectedAndKeptInTheForm(string $actions): void
    {
        $workOrder = $this->createWorkOrder('in_progress', 'eq');
        $client = $this->signedInClient('technician');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $response = $client->post("index.php?page=work-order-complete&id={$workOrder}", ['csrf_token' => $token, 'corrective_actions' => $actions]);

        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('Enter the corrective actions performed.', $response->body);
        $this->assertMatchesRegularExpression(
            '#<textarea id="corrective_actions"[^>]*>' . preg_quote(htmlspecialchars($actions), '#') . '</textarea>#',
            $response->body
        );
        $this->assertSame('in_progress', $this->data->workOrder($workOrder)['state']);
        $this->assertNull($this->data->workOrder($workOrder)['corrective_actions'], 'No draft is saved.');
    }

    public function testCorrectiveActionsWithHtmlAreKeptAsTextAfterACsrfError(): void
    {
        $workOrder = $this->createWorkOrder('in_progress', 'eq');
        $client = $this->signedInClient('technician');
        $client->get("index.php?page=work-order&id={$workOrder}");
        $text = '<script>alert(1)</script> replaced fuse';

        $response = $client->post("index.php?page=work-order-complete&id={$workOrder}", ['csrf_token' => 'invalid', 'corrective_actions' => $text]);

        $this->assertSame(400, $response->status);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $response->body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; replaced fuse', $response->body);
        $this->assertSame('in_progress', $this->data->workOrder($workOrder)['state']);
    }

    public function testRepeatedCompletionKeepsTheOriginalActions(): void
    {
        $workOrder = $this->createWorkOrder('in_progress', 'eq');
        $client = $this->signedInClient('technician');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $client->post("index.php?page=work-order-complete&id={$workOrder}", ['csrf_token' => $token, 'corrective_actions' => self::ACTIONS]);
        $original = $this->data->workOrder($workOrder);
        $second = $client->post("index.php?page=work-order-complete&id={$workOrder}", ['csrf_token' => $token, 'corrective_actions' => 'Different text.']);

        $this->assertSame(409, $second->status);
        $this->assertSame($original, $this->data->workOrder($workOrder));
    }

    private function createWorkOrder(string $state, string $equipmentName, ?int $technician = null): int
    {
        $equipment = $this->data->createEquipment($equipmentName);

        return $this->data->createReportWithWorkOrder($equipment, $this->reporter,
            TestData::workOrderInState($state, $technician ?? $this->technician, $this->manager))['work_order_id'];
    }
}
