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
 * Equipment details and maintenance history through HTTP
 * (SPEC.md sections 7.2 and 8.2; part of T07).
 */
final class EquipmentDetailHttpTest extends HttpTestCase
{
    public static function roles(): array
    {
        return [
            'healthcare professional' => [ROLE_HEALTHCARE_PROFESSIONAL],
            'clinical engineering manager' => [ROLE_CLINICAL_ENGINEERING_MANAGER],
            'maintenance technician' => [ROLE_MAINTENANCE_TECHNICIAN],
        ];
    }

    #[DataProvider('roles')]
    public function testEveryRoleSeesDetailsAndHistoryDistinguishingApproval(string $role): void
    {
        $this->data->createUser($role, 'viewer', self::PASSWORD);
        $reporter = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'reporter');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $equipment = $this->data->createEquipment();

        $approved = $this->data->createReportWithWorkOrder($equipment, $reporter,
            TestData::workOrderInState('approved', $technician, $manager), '2026-11-18 07:00:00+00');
        $awaiting = $this->data->createReportWithWorkOrder($equipment, $reporter,
            TestData::workOrderInState('completed', $technician, $manager), '2026-11-18 08:00:00+00');

        $response = $this->signedInClient('viewer')->get("index.php?page=equipment&id={$equipment}");

        $this->assertSame(200, $response->status);
        $body = $response->body;
        $this->assertStringContainsString($this->data->equipmentCode(), $body);
        $this->assertStringContainsString('Intensive Care Unit', $body); // Department name of the fixture's code ICU (D022).
        $this->assertStringContainsString('Test Room 1', $body);
        $this->assertMatchesRegularExpression('#status--unavailable">\s*Unavailable#', $body);
        $this->assertStringContainsString('Equipment already reported — maintenance pending', $body);

        // History: both reports and work orders, newest first.
        $this->assertStringContainsString("Fault report #{$awaiting['fault_report_id']}", $body);
        $this->assertStringContainsString("Work order #{$approved['work_order_id']}", $body);
        $this->assertLessThan(
            strpos($body, "Fault report #{$approved['fault_report_id']}"),
            strpos($body, "Fault report #{$awaiting['fault_report_id']}"),
            'Newest report first.'
        );
        $this->assertStringContainsString('Fictional corrective actions.', $body);
        $this->assertStringContainsString('Fictional technician', $body);
        $this->assertStringContainsString('Fictional manager', $body);

        // Completed awaiting approval vs approved: same state, different approval label.
        $this->assertSame(2, substr_count($body, '<span class="state">Completed</span>'));
        $this->assertMatchesRegularExpression('#approval--pending">\s*Awaiting approval#', $body);
        $this->assertMatchesRegularExpression('#approval--approved">\s*Return to service approved#', $body);

        // Times are shown in Lisbon time (UTC+0 in November).
        $this->assertStringContainsString('2026-11-18 12:00', $body, 'Approval time.');
    }

    public function testReportFaultActionOnlyForHealthcareProfessionalOnAvailableEquipment(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician', self::PASSWORD);
        $equipment = $this->data->createEquipment();

        $asNurse = $this->signedInClient('nurse')->get("index.php?page=equipment&id={$equipment}");
        $asTechnician = $this->signedInClient('technician')->get("index.php?page=equipment&id={$equipment}");

        $this->assertStringContainsString('>Report fault</a>', $asNurse->body);
        $this->assertStringContainsString("index.php?page=report&amp;id={$equipment}", $asNurse->body);
        $this->assertStringNotContainsString('>Report fault</a>', $asTechnician->body);
        $this->assertMatchesRegularExpression('#status--available">\s*Available#', $asNurse->body);
        $this->assertStringContainsString('No fault reports have been recorded for this equipment.', $asNurse->body);
    }

    public static function invalidIds(): array
    {
        return [
            'missing equipment' => ['999999999'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'not a number' => ['abc'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testMissingOrInvalidEquipmentReturnsNotFound(string $id): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);

        $response = $this->signedInClient('nurse')->get('index.php?page=equipment&id=' . rawurlencode($id));

        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('The requested equipment does not exist.', $response->body);
    }

    public function testDetailsRequireAuthentication(): void
    {
        $equipment = $this->data->createEquipment();

        $response = $this->client()->get("index.php?page=equipment&id={$equipment}");

        $this->assertSame(303, $response->status);
        $this->assertSame('index.php?page=login', $response->header('Location'));
    }

    public function testUserTextInHistoryIsShownAsText(): void
    {
        $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'viewer', self::PASSWORD);
        $reporter = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'reporter');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $equipment = $this->data->createEquipment();
        $created = $this->data->createReportWithWorkOrder($equipment, $reporter,
            TestData::workOrderInState('completed', $technician, $manager));
        $this->pdo->prepare('UPDATE fault_reports SET description = :text WHERE id = :id')
            ->execute(['text' => '<img src=x onerror=alert(1)> broken & "noisy"', 'id' => $created['fault_report_id']]);
        $this->pdo->prepare('UPDATE work_orders SET corrective_actions = :text WHERE id = :id')
            ->execute(['text' => '<script>alert(2)</script>', 'id' => $created['work_order_id']]);

        $body = $this->signedInClient('viewer')->get("index.php?page=equipment&id={$equipment}")->body;

        $this->assertStringNotContainsString('<img src=x', $body);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; broken &amp; &quot;noisy&quot;', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $body);
    }
}
