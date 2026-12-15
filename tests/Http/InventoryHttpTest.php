<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Equipment inventory page through HTTP (SPEC.md section 7.2): available
 * to the three roles, with code, name, department, location and the
 * derived availability as text and colour class.
 */
final class InventoryHttpTest extends TestCase
{
    private const PASSWORD = 'Fictional-test-password-2';

    private static HttpServer $server;
    private PDO $pdo;
    private TestData $data;

    public static function setUpBeforeClass(): void
    {
        self::$server = new HttpServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    public static function roles(): array
    {
        return [
            'healthcare professional' => [ROLE_HEALTHCARE_PROFESSIONAL, 'Healthcare Professional'],
            'clinical engineering manager' => [ROLE_CLINICAL_ENGINEERING_MANAGER, 'Clinical Engineering Manager'],
            'maintenance technician' => [ROLE_MAINTENANCE_TECHNICIAN, 'Maintenance Technician'],
        ];
    }

    #[DataProvider('roles')]
    public function testEveryRoleSeesTheInventoryWithDerivedAvailability(string $role, string $roleLabel): void
    {
        $this->data->createUser($role, 'viewer', self::PASSWORD);
        $reporter = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'reporter');
        $manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager');
        $technician = $this->data->createUser(ROLE_MAINTENANCE_TECHNICIAN, 'technician');

        $available = $this->data->createEquipment('available');
        $pending = $this->data->createEquipment('pending');
        $approved = $this->data->createEquipment('approved');
        $this->data->createReportWithWorkOrder($pending, $reporter,
            TestData::workOrderInState('completed', $technician, $manager));
        $this->data->createReportWithWorkOrder($approved, $reporter,
            TestData::workOrderInState('approved', $technician, $manager));

        $client = $this->signedInClient('viewer');
        $response = $client->get('index.php?page=inventory');

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString($roleLabel, $response->body);
        foreach (['Code', 'Name', 'Department', 'Location', 'Availability'] as $heading) {
            $this->assertStringContainsString("<th scope=\"col\">{$heading}</th>", $response->body);
        }

        $this->assertAvailabilityRow($response->body, $this->data->equipmentCode('available'), 'available', 'Available');
        $this->assertAvailabilityRow($response->body, $this->data->equipmentCode('pending'), 'unavailable', 'Unavailable');
        $this->assertAvailabilityRow($response->body, $this->data->equipmentCode('approved'), 'available', 'Available');
        $this->assertStringContainsString('Intensive Care Unit', $response->body); // Department name of the fixture's code ICU (D022).
        $this->assertStringContainsString('Test Room 1', $response->body);
        unset($available, $approved);
    }

    public function testEquipmentTextIsEscaped(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'viewer', self::PASSWORD);
        $equipment = $this->data->createEquipment('escape');
        $this->pdo->prepare('UPDATE equipment SET name = :name WHERE id = :id')
            ->execute(['name' => '<script>alert(1)</script>', 'id' => $equipment]);

        $response = $this->signedInClient('viewer')->get('index.php?page=inventory');

        $this->assertStringNotContainsString('<script>alert(1)</script>', $response->body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $response->body);
    }

    public function testInventoryDoesNotAcceptPost(): void
    {
        $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'viewer', self::PASSWORD);

        $response = $this->signedInClient('viewer')->post('index.php?page=inventory', []);

        $this->assertSame(405, $response->status);
    }

    private function signedInClient(string $name): HttpClient
    {
        $client = new HttpClient(self::$server->baseUrl);
        $form = $client->get('index.php?page=login');
        $response = $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username($name),
            'password' => self::PASSWORD,
        ]);
        $this->assertSame(303, $response->status, 'Sign-in failed: ' . self::$server->log());

        return $client;
    }

    private function assertAvailabilityRow(string $html, string $code, string $class, string $label): void
    {
        // The code links to the equipment details page.
        $pattern = '#<td data-label="Code"><a href="index\.php\?page=equipment&amp;id=\d+">'
            . preg_quote($code, '#') . '</a></td>.*?'
            . '<span class="status status--' . $class . '">\s*' . $label . '\s*</span>#s';
        $this->assertMatchesRegularExpression($pattern, $html, "{$code} should be {$label}.");
    }
}
