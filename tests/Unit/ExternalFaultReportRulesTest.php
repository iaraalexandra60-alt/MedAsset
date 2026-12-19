<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Api\api_client_can;
use function MedAsset\Api\authenticated_api_client;
use function MedAsset\external_request_sha256;
use function MedAsset\role_can;
use function MedAsset\validate_external_fault_report;

use const MedAsset\Api\API_PERMISSION_READ_EQUIPMENT;
use const MedAsset\Api\API_PERMISSION_REPORT_FAULTS;
use const MedAsset\PERMISSION_ROLES;
use const MedAsset\ROLE_EXTERNAL_SYSTEM;

/**
 * External fault reporting (D028), without a database: the client comes
 * from the API key and decides the permissions; the request (CANDIDATE
 * contract, API.md section 7) is checked and hashed independently of its
 * JSON layout; the technical role has no permission in the web interface.
 */
final class ExternalFaultReportRulesTest extends TestCase
{
    private const KEYS = [
        'pharmaflow' => 'fictional-pharmaflow-client-key-000000000001',
        'other' => 'fictional-other-client-key-0000000000000002',
    ];

    private static function body(array $changes = []): array
    {
        return array_replace_recursive([
            'equipment_code' => 'EQ-0007',
            'description' => 'Occlusion alarm does not stop.',
            'reported_by' => ['username' => 'nurse.icu03', 'role' => 'nurse', 'department' => 'ICU'],
            'source' => 'pharmaflow',
        ], $changes);
    }

    public function testTheKeyIdentifiesTheClient(): void
    {
        $this->assertSame('pharmaflow', authenticated_api_client(self::KEYS['pharmaflow'], self::KEYS));
        $this->assertSame('other', authenticated_api_client(self::KEYS['other'], self::KEYS));
        $this->assertNull(authenticated_api_client('fictional-unknown-key-000000000000000000', self::KEYS));
        $this->assertNull(authenticated_api_client(null, self::KEYS));
        $this->assertNull(authenticated_api_client('', self::KEYS));
    }

    public function testPermissionsComeFromTheClient(): void
    {
        $this->assertTrue(api_client_can('pharmaflow', API_PERMISSION_REPORT_FAULTS));
        $this->assertTrue(api_client_can('pharmaflow', API_PERMISSION_READ_EQUIPMENT));
        $this->assertFalse(api_client_can('other', API_PERMISSION_REPORT_FAULTS), 'A valid key of an unlisted client gives no permission.');
        $this->assertFalse(api_client_can('tests_limited', API_PERMISSION_READ_EQUIPMENT));
        $this->assertFalse(api_client_can('pharmaflow', 'delete_everything'));
    }

    public function testTechnicalRoleHasNoWebPermission(): void
    {
        foreach (array_keys(PERMISSION_ROLES) as $permission) {
            $this->assertFalse(role_can(ROLE_EXTERNAL_SYSTEM, $permission), $permission);
        }
    }

    public function testValidBodyIsNormalised(): void
    {
        $this->assertSame([
            'equipment_code' => 'EQ-0007',
            'department_code' => 'ICU',
            'description' => 'Occlusion alarm does not stop.',
            'reporter_id' => 'nurse.icu03',
            'reporter_name' => 'nurse.icu03',
            'reporter_role' => 'nurse',
        ], validate_external_fault_report(self::body(), 'pharmaflow'));
    }

    public function testOptionalAndUnknownFieldsAreAccepted(): void
    {
        $withoutSource = self::body();
        unset($withoutSource['source']);
        $extra = self::body(['priority' => 'high', 'reported_by' => ['ward_name' => 'ICU']]);

        $this->assertArrayHasKey('reporter_id', validate_external_fault_report($withoutSource, 'pharmaflow'), '"source" is optional.');
        $this->assertArrayHasKey('reporter_id', validate_external_fault_report($extra, 'pharmaflow'), 'Added optional fields are not breaking.');
    }

    public static function invalidBodies(): array
    {
        $without = function (string $field): array {
            $body = self::body();
            unset($body[$field]);
            return $body;
        };

        return [
            'not an object' => [['a', 'b'], ['body']],
            'equipment code missing' => [$without('equipment_code'), ['equipment_code']],
            'equipment code with a space' => [self::body(['equipment_code' => 'EQ 0007']), ['equipment_code']],
            'equipment code too long' => [self::body(['equipment_code' => str_repeat('E', 31)]), ['equipment_code']],
            'equipment code as number' => [self::body(['equipment_code' => 7]), ['equipment_code']],
            'blank description' => [self::body(['description' => "  \n "]), ['description']],
            'description missing' => [$without('description'), ['description']],
            'reported_by missing' => [$without('reported_by'), ['reported_by']],
            'username with capitals' => [self::body(['reported_by' => ['username' => 'Nurse.ICU03']]), ['reported_by.username']],
            'username too short' => [self::body(['reported_by' => ['username' => 'ab']]), ['reported_by.username']],
            'role missing' => [self::body(['reported_by' => ['role' => null]]), ['reported_by.role']],
            'role with spaces' => [self::body(['reported_by' => ['role' => 'head nurse']]), ['reported_by.role']],
            'department name instead of code' => [self::body(['reported_by' => ['department' => 'Intensive Care Unit']]), ['reported_by.department']],
            'source of another client' => [self::body(['source' => 'other']), ['source']],
            'several fields' => [self::body(['equipment_code' => '', 'description' => '']), ['equipment_code', 'description']],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidBodiesListTheFields(mixed $body, array $fields): void
    {
        $this->assertSame($fields, validate_external_fault_report($body, 'pharmaflow'));
    }

    public function testRequestHashIgnoresJsonLayoutAndOptionalFieldsButNotContent(): void
    {
        $a = validate_external_fault_report(self::body(), 'pharmaflow');
        $reordered = validate_external_fault_report(json_decode(
            '{"reported_by":{"department":"ICU","role":"nurse","username":"nurse.icu03"},"description":"Occlusion alarm does not stop.","equipment_code":"EQ-0007"}',
            true
        ), 'pharmaflow');
        $other = validate_external_fault_report(self::body(['description' => 'Another fault.']), 'pharmaflow');

        $this->assertSame(external_request_sha256($a), external_request_sha256($reordered));
        $this->assertNotSame(external_request_sha256($a), external_request_sha256($other));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', external_request_sha256($a));
    }
}
