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
 * Fault reporting through the browser flow (SPEC.md sections 7.3 and 8.3;
 * part of T01, T02 and T06). Not T08: the other screens are missing.
 */
final class FaultReportHttpTest extends HttpTestCase
{
    private const DESCRIPTION = "Alarm does not sound.\nScreen shows E4.";

    private int $equipment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->equipment = $this->data->createEquipment();
    }

    // ---- Complete browser path --------------------------------------------

    public function testSignInInventoryDetailReportAndConfirmation(): void
    {
        $client = $this->signedInClient('nurse');

        // Inventory links to the details.
        $inventory = $client->get('index.php?page=inventory');
        $this->assertStringContainsString("index.php?page=equipment&amp;id={$this->equipment}", $inventory->body);

        // Details offer the report action.
        $details = $client->get("index.php?page=equipment&id={$this->equipment}");
        $this->assertStringContainsString("index.php?page=report&amp;id={$this->equipment}", $details->body);

        // Form shows the equipment and a required description.
        $form = $client->get("index.php?page=report&id={$this->equipment}");
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString($this->data->equipmentCode(), $form->body);
        $this->assertStringContainsString('<label for="description">Fault description (required)</label>', $form->body);
        $this->assertStringContainsString('Submit report', $form->body);

        // Submit: redirect to the confirmation (post/redirect/get).
        $submitted = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $form->csrfToken(),
            'description' => self::DESCRIPTION,
        ]);
        $this->assertSame(303, $submitted->status);
        $this->assertMatchesRegularExpression('#^index\.php\?page=report-confirmation&id=\d+$#', (string) $submitted->header('Location'));

        // Exactly one report and one linked open work order.
        $reports = $this->data->reportsFor($this->equipment);
        $workOrders = $this->data->workOrdersFor($this->equipment);
        $this->assertCount(1, $reports);
        $this->assertCount(1, $workOrders);
        $this->assertSame($reports[0]['id'], $workOrders[0]['fault_report_id']);
        $this->assertSame('open', $workOrders[0]['state']);
        $this->assertSame(self::DESCRIPTION, $reports[0]['description']);
        $this->assertStringEndsWith('&id=' . $reports[0]['id'], $submitted->header('Location'));

        // Confirmation shows both identifiers and the equipment.
        $confirmation = $client->get($submitted->header('Location'));
        $this->assertSame(200, $confirmation->status);
        $this->assertMatchesRegularExpression("#Fault report ID</dt>\s*<dd>{$reports[0]['id']}</dd>#", $confirmation->body);
        $this->assertMatchesRegularExpression("#Work order ID</dt>\s*<dd>{$workOrders[0]['id']}</dd>#", $confirmation->body);
        $this->assertStringContainsString($this->data->equipmentCode(), $confirmation->body);

        // Reloading the confirmation does not submit again.
        $this->assertSame(200, $client->get($submitted->header('Location'))->status);
        $this->assertCount(1, $this->data->reportsFor($this->equipment));

        // The displayed availability changed.
        $this->assertMatchesRegularExpression('#status--unavailable">\s*Unavailable#',
            $client->get("index.php?page=equipment&id={$this->equipment}")->body);
        $this->assertMatchesRegularExpression(
            '#' . preg_quote($this->data->equipmentCode(), '#') . '</a></td>.*?status--unavailable">\s*Unavailable#s',
            $client->get('index.php?page=inventory')->body
        );
    }

    // ---- Permissions --------------------------------------------------------

    public static function rolesNotAllowedToReport(): array
    {
        return [
            'clinical engineering manager' => [ROLE_CLINICAL_ENGINEERING_MANAGER],
            'maintenance technician' => [ROLE_MAINTENANCE_TECHNICIAN],
        ];
    }

    #[DataProvider('rolesNotAllowedToReport')]
    public function testOtherRolesCannotOpenOrSubmitTheForm(string $role): void
    {
        $this->data->createUser($role, 'other', self::PASSWORD);
        $client = $this->signedInClient('other');
        $token = $client->get('index.php?page=inventory')->csrfToken();

        $form = $client->get("index.php?page=report&id={$this->equipment}");
        $post = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $token,
            'description' => self::DESCRIPTION,
        ]);

        $this->assertSame(403, $form->status);
        $this->assertStringNotContainsString('Submit report', $form->body);
        $this->assertSame(403, $post->status);
        $this->assertSame([], $this->data->reportsFor($this->equipment));
    }

    public function testFormRequiresAuthentication(): void
    {
        $get = $this->client()->get("index.php?page=report&id={$this->equipment}");
        $post = $this->client()->post("index.php?page=report&id={$this->equipment}", ['description' => self::DESCRIPTION]);

        $this->assertSame(303, $get->status);
        $this->assertSame(303, $post->status);
        $this->assertSame([], $this->data->reportsFor($this->equipment));
    }

    public function testReporterIdentityComesFromTheSession(): void
    {
        $otherNurse = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse2');
        $client = $this->signedInClient('nurse');
        $form = $client->get("index.php?page=report&id={$this->equipment}");

        $client->post("index.php?page=report&id={$this->equipment}&user_id={$otherNurse}", [
            'csrf_token' => $form->csrfToken(),
            'description' => self::DESCRIPTION,
            'user_id' => (string) $otherNurse,
            'reported_by_user_id' => (string) $otherNurse,
        ]);

        $reports = $this->data->reportsFor($this->equipment);
        $this->assertCount(1, $reports);
        $this->assertNotSame($otherNurse, $reports[0]['reported_by_user_id']);
        $this->assertStringStartsWith('test_nurse_', $this->usernameOf($reports[0]['reported_by_user_id']));
    }

    public function testConfirmationIsOnlyShownToTheReporter(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse2', self::PASSWORD);
        $location = $this->submit($this->signedInClient('nurse'), self::DESCRIPTION)->header('Location');

        $response = $this->signedInClient('nurse2')->get($location);

        $this->assertSame(404, $response->status);
    }

    // ---- CSRF, missing equipment and validation ---------------------------

    public function testInvalidCsrfTokenIsRejectedAndKeepsTheDescription(): void
    {
        $client = $this->signedInClient('nurse');
        $client->get("index.php?page=report&id={$this->equipment}");

        $response = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => str_repeat('a', 64),
            'description' => self::DESCRIPTION,
        ]);

        $this->assertSame(400, $response->status);
        $this->assertStringContainsString('Your session has expired. Please try again.', $response->body);
        $this->assertStringContainsString(htmlspecialchars(self::DESCRIPTION), $response->body);
        $this->assertSame([], $this->data->reportsFor($this->equipment));
    }

    public function testMissingEquipmentReturnsNotFound(): void
    {
        $client = $this->signedInClient('nurse');
        $token = $client->get('index.php?page=inventory')->csrfToken();

        $get = $client->get('index.php?page=report&id=999999999');
        $post = $client->post('index.php?page=report&id=999999999', ['csrf_token' => $token, 'description' => '   ']);

        $this->assertSame(404, $get->status);
        $this->assertSame(404, $post->status, 'No form for missing equipment, even with an invalid description.');
    }

    public static function invalidDescriptions(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['    '],
            'no-break spaces' => ["\u{00A0}\u{00A0}"],
            'new lines' => ["\n\n"],
        ];
    }

    #[DataProvider('invalidDescriptions')]
    public function testInvalidDescriptionIsRejectedAndPreserved(string $description): void
    {
        $response = $this->submit($this->signedInClient('nurse'), $description);

        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('Enter a description of the fault.', $response->body);
        $this->assertMatchesRegularExpression(
            '#<textarea id="description"[^>]*>' . preg_quote(htmlspecialchars($description), '#') . '</textarea>#',
            $response->body
        );
        $this->assertSame([], $this->data->reportsFor($this->equipment));
    }

    // ---- One pending work order per equipment ----------------------------

    public function testSecondReportForEquipmentWithPendingWorkOrderIsRejected(): void
    {
        $client = $this->signedInClient('nurse');
        $this->assertSame(303, $this->submit($client, self::DESCRIPTION)->status);

        $form = $client->get("index.php?page=report&id={$this->equipment}");
        $second = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $client->get('index.php?page=inventory')->csrfToken(),
            'description' => 'Second report.',
        ]);

        $this->assertStringNotContainsString('Submit report', $form->body, 'No form when opening an unavailable item.');
        $this->assertSame(409, $second->status);
        $this->assertBlockedFormKeepsText($second->body, 'Second report.');
        $this->assertCount(1, $this->data->reportsFor($this->equipment));
        $this->assertCount(1, $this->data->workOrdersFor($this->equipment));
    }

    public function testFormOpenedBeforeAnotherReportIsStillCheckedOnSubmit(): void
    {
        $client = $this->signedInClient('nurse');
        $form = $client->get("index.php?page=report&id={$this->equipment}");
        $this->assertStringContainsString('Submit report', $form->body);

        // Meanwhile, another report makes the equipment unavailable.
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');
        $existing = $this->data->createReportWithWorkOrder($this->equipment, $manager,
            TestData::workOrderInState('in_progress', $technician, $manager));

        $response = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $form->csrfToken(),
            'description' => 'Submitted from a stale form.',
        ]);

        $this->assertSame(409, $response->status);
        $this->assertBlockedFormKeepsText($response->body, 'Submitted from a stale form.');
        $this->assertSame([$existing['fault_report_id']], array_column($this->data->reportsFor($this->equipment), 'id'));
    }

    /**
     * Manual check R5: the same form open in two tabs of one session. The
     * second submission is blocked; the form stays visible with the text,
     * one explanation and a disabled submit button. Submitting it anyway
     * (the browser would not, but a client can) is still rejected.
     */
    public function testSecondTabSubmissionKeepsTheFormAndTextAndCreatesNothing(): void
    {
        $client = $this->signedInClient('nurse');
        $firstTab = $client->get("index.php?page=report&id={$this->equipment}");
        $secondTab = $client->get("index.php?page=report&id={$this->equipment}");

        $first = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $firstTab->csrfToken(),
            'description' => 'First tab report.',
        ]);
        $blocked = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $secondTab->csrfToken(),
            'description' => 'The monitor emits an intermittent beep.',
        ]);

        $this->assertSame(303, $first->status);
        $this->assertSame(409, $blocked->status);
        $this->assertBlockedFormKeepsText($blocked->body, 'The monitor emits an intermittent beep.');

        // Forced resubmission from the blocked form.
        $forced = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $blocked->csrfToken(),
            'description' => 'The monitor emits an intermittent beep.',
        ]);
        $this->assertSame(409, $forced->status);
        $this->assertCount(1, $this->data->reportsFor($this->equipment));
        $this->assertCount(1, $this->data->workOrdersFor($this->equipment));
    }

    public function testBlockedFormShowsHtmlTextEscaped(): void
    {
        $client = $this->signedInClient('nurse');
        $this->assertSame(303, $this->submit($client, self::DESCRIPTION)->status);

        $blocked = $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $client->get('index.php?page=inventory')->csrfToken(),
            'description' => '<script>alert("x")</script> beep',
        ]);

        $this->assertSame(409, $blocked->status);
        $this->assertStringNotContainsString('<script>alert("x")</script>', $blocked->body);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; beep</textarea>', $blocked->body);
    }

    private function assertBlockedFormKeepsText(string $body, string $text): void
    {
        $this->assertMatchesRegularExpression(
            '#<textarea id="description"[^>]*>' . preg_quote(htmlspecialchars($text), '#') . '</textarea>#',
            $body,
            'The form stays visible with the entered text.'
        );
        $this->assertSame(1, substr_count($body, 'Equipment already reported — maintenance pending'), 'One explanation.');
        $this->assertStringContainsString('Your description was not saved.', $body);
        $this->assertMatchesRegularExpression('#<button type="submit" class="button" disabled[^>]*>Submit report</button>#', $body);
        $this->assertStringNotContainsString('<button type="submit" class="button">Submit report</button>', $body, 'No enabled submit.');
    }

    public function testHtmlInDescriptionIsStoredAsTextAndShownEscaped(): void
    {
        $client = $this->signedInClient('nurse');
        $html = '<b>Bold</b> <script>alert("x")</script>';

        $this->assertSame(303, $this->submit($client, $html)->status);
        $details = $client->get("index.php?page=equipment&id={$this->equipment}");

        $this->assertSame($html, $this->data->reportsFor($this->equipment)[0]['description']);
        $this->assertStringNotContainsString('<script>alert("x")</script>', $details->body);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $details->body);
    }

    // ---- Helpers ------------------------------------------------------------

    private function submit(HttpClient $client, string $description): \MedAsset\Tests\Support\HttpResponse
    {
        $form = $client->get("index.php?page=report&id={$this->equipment}");

        return $client->post("index.php?page=report&id={$this->equipment}", [
            'csrf_token' => $form->csrfToken(),
            'description' => $description,
        ]);
    }

    private function usernameOf(int $userId): string
    {
        $statement = $this->pdo->prepare('SELECT username FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);

        return $statement->fetchColumn();
    }
}
