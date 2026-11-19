<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpTestCase;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * SPEC.md test T08 at HTTP level: separate user sessions complete the
 * report, assignment, start, completion and approval sequence through the
 * application's routes and forms. Each participant uses its own session
 * and the CSRF token of the form it submits. No business function is
 * called directly.
 *
 * This is not a check in a real browser.
 */
final class MaintenanceWorkflowHttpTest extends HttpTestCase
{
    public function testCompleteWorkflowThroughFormsWithSeparateSessions(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager1', self::PASSWORD);
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager2', self::PASSWORD);
        $technicianId = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician1', self::PASSWORD);
        $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician2', self::PASSWORD);
        $equipment = $this->data->createEquipment();

        $nurse = $this->signedInClient('nurse');
        $manager1 = $this->signedInClient('manager1');
        $technician1 = $this->signedInClient('technician1');
        $technician2 = $this->signedInClient('technician2');
        $manager2 = $this->signedInClient('manager2');

        $this->assertAvailability($nurse, $equipment, 'Available');

        // 1. The healthcare professional reports the fault.
        $form = $nurse->get("index.php?page=report&id={$equipment}");
        $reported = $nurse->post("index.php?page=report&id={$equipment}", [
            'csrf_token' => $form->csrfToken(),
            'description' => 'Display flickers and turns off.',
        ]);
        $this->assertSame(303, $reported->status);
        $workOrder = $this->data->workOrdersFor($equipment)[0]['id'];
        $this->assertAvailability($nurse, $equipment, 'Unavailable');

        // 2. A manager assigns technician 1, using the form of the work order page.
        $page = $manager1->get('index.php?page=work-orders');
        $this->assertStringContainsString("index.php?page=work-order&amp;id={$workOrder}", $page->body);
        $page = $manager1->get("index.php?page=work-order&id={$workOrder}");
        $this->assertSame(303, $manager1->post("index.php?page=work-order-assign&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
            'technician_id' => (string) $technicianId,
        ])->status);

        // The work order appears in technician 1's task list only.
        $this->assertStringContainsString("id={$workOrder}\"", $technician1->get('index.php?page=work-orders')->body);
        $this->assertStringNotContainsString("id={$workOrder}\"", $technician2->get('index.php?page=work-orders')->body);

        // Technician 2 cannot act on it.
        $other = $technician2->post("index.php?page=work-order-start&id={$workOrder}", [
            'csrf_token' => $technician2->get('index.php?page=work-orders')->csrfToken(),
        ]);
        $this->assertSame(403, $other->status);

        // 3. Technician 1 starts the intervention.
        $page = $technician1->get("index.php?page=work-order&id={$workOrder}");
        $this->assertSame(303, $technician1->post("index.php?page=work-order-start&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
        ])->status);
        $this->assertAvailability($nurse, $equipment, 'Unavailable');

        // 4. Technician 1 completes it with corrective actions.
        $page = $technician1->get("index.php?page=work-order&id={$workOrder}");
        $this->assertSame(303, $technician1->post("index.php?page=work-order-complete&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
            'corrective_actions' => 'Replaced the display cable.',
        ])->status);
        $this->assertAvailability($nurse, $equipment, 'Unavailable');
        $blocked = $nurse->get("index.php?page=report&id={$equipment}");
        $this->assertStringNotContainsString('Submit report', $blocked->body, 'Still pending while awaiting approval.');

        // 5. Another manager approves return to service.
        $page = $manager2->get("index.php?page=work-order&id={$workOrder}");
        $this->assertStringContainsString('Replaced the display cable.', $page->body);
        $this->assertSame(303, $manager2->post("index.php?page=work-order-approve&id={$workOrder}", [
            'csrf_token' => $page->csrfToken(),
        ])->status);
        $this->assertAvailability($nurse, $equipment, 'Available');

        // Results persist after reloading and signing out and in again.
        $token = $manager1->get('index.php?page=inventory')->csrfToken();
        $manager1->post('index.php?page=logout', ['csrf_token' => $token]);
        $manager1 = $this->signedInClient('manager1');
        $reloaded = $manager1->get("index.php?page=work-order&id={$workOrder}");
        $this->assertStringContainsString('<span class="state">Completed</span>', $reloaded->body);
        $this->assertMatchesRegularExpression('#Return to service approved</span>\s*by Fictional manager2#', $reloaded->body);
        $this->assertStringContainsString('Fictional technician1 (assigned by Fictional manager1', $reloaded->body);

        $stored = $this->data->workOrder($workOrder);
        $this->assertSame('completed', $stored['state']);
        $this->assertSame($technicianId, $stored['assigned_technician_id']);
        $this->assertNotNull($stored['approved_at']);

        // 6. A later report is accepted and the previous history remains.
        $form = $nurse->get("index.php?page=report&id={$equipment}");
        $this->assertSame(303, $nurse->post("index.php?page=report&id={$equipment}", [
            'csrf_token' => $form->csrfToken(),
            'description' => 'Battery does not charge.',
        ])->status);
        $this->assertAvailability($nurse, $equipment, 'Unavailable');

        $history = $nurse->get("index.php?page=equipment&id={$equipment}")->body;
        $this->assertStringContainsString('Display flickers and turns off.', $history);
        $this->assertStringContainsString('Replaced the display cable.', $history);
        $this->assertStringContainsString('Battery does not charge.', $history);
        $this->assertMatchesRegularExpression('#approval--approved">\s*Return to service approved#', $history);
        $this->assertCount(2, $this->data->workOrdersFor($equipment));
    }

    private function assertAvailability(HttpClient $client, int $equipment, string $expected): void
    {
        $class = $expected === 'Available' ? 'available' : 'unavailable';
        $this->assertMatchesRegularExpression(
            "#status--{$class}\">\s*{$expected}#",
            $client->get("index.php?page=equipment&id={$equipment}")->body,
            "Equipment should be {$expected}."
        );
    }
}
