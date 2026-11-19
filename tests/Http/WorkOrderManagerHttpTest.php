<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpTestCase;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\Attributes\DataProvider;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Manager work order screens through HTTP (SPEC.md section 7.4; part of
 * T03, T05 and T06): list, details, assignment and approval.
 */
final class WorkOrderManagerHttpTest extends HttpTestCase
{
    private int $reporter;
    private int $manager;
    private int $technician;
    private int $otherTechnician;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reporter = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2', self::PASSWORD);
        $this->technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician', self::PASSWORD);
        $this->otherTechnician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician2', self::PASSWORD);
    }

    // ---- List and details -------------------------------------------------

    public function testManagerListShowsEveryWorkOrderWithTheSpecFields(): void
    {
        $open = $this->createWorkOrder('open', 'open');
        $mine = $this->createWorkOrder('in_progress', 'progress');
        $theirs = $this->createWorkOrder('completed', 'awaiting', $this->otherTechnician);
        $approved = $this->createWorkOrder('approved', 'approved');

        $response = $this->signedInClient('manager')->get('index.php?page=work-orders');

        $this->assertSame(200, $response->status);
        foreach (['Work order', 'Equipment', 'State', 'Assigned technician', 'Approval'] as $heading) {
            $this->assertStringContainsString("<th scope=\"col\">{$heading}</th>", $response->body);
        }
        foreach ([$open, $mine, $theirs, $approved] as $workOrder) {
            $this->assertStringContainsString("index.php?page=work-order&amp;id={$workOrder}", $response->body);
        }
        $this->assertStringContainsString($this->data->equipmentCode('open') . ' — Fictional Infusion Pump', $response->body);
        $this->assertStringContainsString('Not assigned', $response->body);
        $this->assertStringContainsString('Fictional technician2', $response->body);
        $this->assertStringContainsString('<span class="state">In progress</span>', $response->body);
        $this->assertMatchesRegularExpression('#approval--pending">Awaiting approval#', $response->body);
        $this->assertMatchesRegularExpression('#approval--approved">Return to service approved#', $response->body);
        $this->assertStringContainsString('>Work Orders</a>', $response->body, 'Navigation for managers.');
    }

    public function testHealthcareProfessionalCannotOpenWorkOrderScreens(): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('nurse');

        $this->assertSame(403, $client->get('index.php?page=work-orders')->status);
        $this->assertSame(403, $client->get("index.php?page=work-order&id={$workOrder}")->status);
        $this->assertStringNotContainsString('Work Orders</a>', $client->get('index.php?page=inventory')->body);
    }

    public function testMissingWorkOrderReturnsNotFound(): void
    {
        $client = $this->signedInClient('manager');

        $this->assertSame(404, $client->get('index.php?page=work-order&id=999999999')->status);
        $this->assertSame(404, $client->get('index.php?page=work-order&id=abc')->status);
    }

    // ---- Assignment ---------------------------------------------------------

    public function testManagerAssignsAnOpenWorkOrder(): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('manager');

        $page = $client->get("index.php?page=work-order&id={$workOrder}");
        $this->assertStringContainsString('<label for="technician_id">Maintenance technician</label>', $page->body);
        $this->assertStringContainsString('Fictional technician2', $page->body, 'Only technicians are offered.');
        $this->assertStringNotContainsString('Fictional nurse</option>', $page->body);

        $response = $client->post("index.php?page=work-order-assign&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
            'technician_id' => (string) $this->technician,
        ]);

        $this->assertSame(303, $response->status);
        $this->assertSame("index.php?page=work-order&id={$workOrder}", $response->header('Location'));
        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('assigned', $stored['state']);
        $this->assertSame($this->technician, $stored['assigned_technician_id']);
        $this->assertSame($this->manager, $stored['assigned_by_manager_id'], 'The manager comes from the session.');

        $confirmation = $client->get($response->header('Location'));
        $this->assertStringContainsString('The work order was assigned.', $confirmation->body);
        $this->assertStringNotContainsString('The work order was assigned.', $client->get($response->header('Location'))->body, 'Shown once.');
        $this->assertStringNotContainsString('Assign technician', $confirmation->body, 'No reassignment offered.');
    }

    public function testRepeatedAssignmentKeepsTheFirstOne(): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('manager');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $client->post("index.php?page=work-order-assign&id={$workOrder}", ['csrf_token' => $token, 'technician_id' => (string) $this->technician]);
        $original = $this->data->workOrder($workOrder);
        $second = $client->post("index.php?page=work-order-assign&id={$workOrder}", ['csrf_token' => $token, 'technician_id' => (string) $this->otherTechnician]);

        $this->assertSame(409, $second->status);
        $this->assertStringContainsString('This action is not allowed in the current work order state.', $second->body);
        $this->assertSame($original, $this->data->workOrder($workOrder));
    }

    public static function invalidAssignees(): array
    {
        return ['healthcare professional' => ['nurse'], 'manager' => ['manager2'], 'missing user' => [null]];
    }

    #[DataProvider('invalidAssignees')]
    public function testAssignmentToAUserWhoIsNotATechnicianIsRejected(?string $assignee): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('manager');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();
        $assigneeId = $assignee === null ? '999999999' : (string) $this->userId($assignee);

        $response = $client->post("index.php?page=work-order-assign&id={$workOrder}", ['csrf_token' => $token, 'technician_id' => $assigneeId]);

        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('Select a valid maintenance technician.', $response->body);
        $this->assertSame('open', $this->data->workOrder($workOrder)['state']);
    }

    public function testTechnicianCannotAssign(): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('technician');
        $token = $client->get('index.php?page=inventory')->csrfToken();

        $response = $client->post("index.php?page=work-order-assign&id={$workOrder}", ['csrf_token' => $token, 'technician_id' => (string) $this->technician]);

        $this->assertSame(403, $response->status);
        $this->assertSame('open', $this->data->workOrder($workOrder)['state']);
    }

    public function testAssignmentWithInvalidCsrfTokenIsRejected(): void
    {
        $workOrder = $this->createWorkOrder('open', 'eq');
        $client = $this->signedInClient('manager');
        $client->get("index.php?page=work-order&id={$workOrder}");

        $response = $client->post("index.php?page=work-order-assign&id={$workOrder}", ['csrf_token' => str_repeat('b', 64), 'technician_id' => (string) $this->technician]);

        $this->assertSame(400, $response->status);
        $this->assertSame('open', $this->data->workOrder($workOrder)['state']);
    }

    // ---- Approval -----------------------------------------------------------

    public function testAnotherManagerApprovesAndEquipmentBecomesAvailable(): void
    {
        $workOrder = $this->createWorkOrder('completed', 'eq');
        $client = $this->signedInClient('manager2');

        $page = $client->get("index.php?page=work-order&id={$workOrder}");
        $this->assertStringContainsString('Approve return to service', $page->body);
        $this->assertStringContainsString('awaiting return-to-service approval', $page->body);
        $this->assertStringContainsString('Fictional corrective actions.', $page->body, 'Actions are shown for review.');

        $response = $client->post("index.php?page=work-order-approve&id={$workOrder}", ['csrf_token' => $page->csrfToken()]);

        $this->assertSame(303, $response->status);
        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $stored['state']);
        $this->assertSame($this->userId('manager2'), $stored['approved_by_manager_id']);

        $after = $client->get($response->header('Location'));
        $this->assertStringContainsString('Return to service was approved. The equipment is available.', $after->body);
        $this->assertMatchesRegularExpression('#approval--approved">Return to service approved</span>\s*by Fictional manager2#', $after->body);
        $this->assertMatchesRegularExpression('#status--available">Available#', $after->body);
        $this->assertStringNotContainsString('Approve return to service</button>', $after->body);
    }

    public function testRepeatedApprovalKeepsTheOriginalApproval(): void
    {
        $workOrder = $this->createWorkOrder('completed', 'eq');
        $first = $this->signedInClient('manager');
        $token = $first->get("index.php?page=work-order&id={$workOrder}")->csrfToken();
        $other = $this->signedInClient('manager2');
        $otherToken = $other->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $this->assertSame(303, $first->post("index.php?page=work-order-approve&id={$workOrder}", ['csrf_token' => $token])->status);
        $original = $this->data->workOrder($workOrder);
        $late = $other->post("index.php?page=work-order-approve&id={$workOrder}", ['csrf_token' => $otherToken]);

        $this->assertSame(409, $late->status, 'The page was opened before the first approval.');
        $this->assertStringContainsString('Return to service has already been approved.', $late->body);
        $this->assertSame($original, $this->data->workOrder($workOrder));
    }

    public static function statesThatCannotBeApproved(): array
    {
        return ['open' => ['open'], 'assigned' => ['assigned'], 'in progress' => ['in_progress']];
    }

    #[DataProvider('statesThatCannotBeApproved')]
    public function testApprovalBeforeCompletionIsRejected(string $state): void
    {
        $workOrder = $this->createWorkOrder($state, 'eq');
        $client = $this->signedInClient('manager');
        $page = $client->get("index.php?page=work-order&id={$workOrder}");
        $before = $this->data->workOrder($workOrder);

        $response = $client->post("index.php?page=work-order-approve&id={$workOrder}", ['csrf_token' => $page->csrfToken()]);

        $this->assertStringNotContainsString('Approve return to service</button>', $page->body);
        $this->assertSame(409, $response->status);
        $this->assertSame($before, $this->data->workOrder($workOrder));
    }

    public function testTechnicianCannotApprove(): void
    {
        $workOrder = $this->createWorkOrder('completed', 'eq');
        $client = $this->signedInClient('technician');
        $token = $client->get("index.php?page=work-order&id={$workOrder}")->csrfToken();

        $response = $client->post("index.php?page=work-order-approve&id={$workOrder}", ['csrf_token' => $token]);

        $this->assertSame(403, $response->status);
        $this->assertNull($this->data->workOrder($workOrder)['approved_at']);
    }

    // ---- Helpers ------------------------------------------------------------

    private function createWorkOrder(string $state, string $equipmentName, ?int $technician = null): int
    {
        $equipment = $this->data->createEquipment($equipmentName);

        return $this->data->createReportWithWorkOrder($equipment, $this->reporter,
            TestData::workOrderInState($state, $technician ?? $this->technician, $this->manager))['work_order_id'];
    }

    private function userId(string $name): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM users WHERE username = :username');
        $statement->execute(['username' => $this->data->username($name)]);

        return $statement->fetchColumn();
    }
}
