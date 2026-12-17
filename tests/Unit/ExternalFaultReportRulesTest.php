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
 * from the API key and decides the permissions; the request is checked
 * and hashed independently of its JSON layout; the technical role has no
 * permission in the web interface. Formats of the external user are
 * PROVISIONAL (not agreed with PharmaFlow yet).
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
            'department' => 'ICU',
            'description' => 'Occlusion alarm does not stop.',
            'reported_by' => ['id' => 'PF-123', 'name' => 'Fictional Nurse', 'role' => 'nurse'],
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
            'reporter_id' => 'PF-123',
            'reporter_name' => 'Fictional Nurse',
            'reporter_role' => 'nurse',
        ], validate_external_fault_report(self::body()));
    }

    public static function invalidBodies(): array
    {
        return [
            'not an object' => [['a', 'b'], 'body'],
            'unknown field' => [self::body(['priority' => 'high']), 'body'],
            'reported_by missing' => [array_diff_key(self::body(), ['reported_by' => 1]), 'reported_by'],
            'unknown reporter field' => [self::body(['reported_by' => ['email' => 'x@example.test']]), 'reported_by'],
            'equipment code missing' => [array_diff_key(self::body(), ['equipment_code' => 1]), 'equipment_code'],
            'equipment code with a space' => [self::body(['equipment_code' => 'EQ 0007']), 'equipment_code'],
            'equipment code too long' => [self::body(['equipment_code' => str_repeat('E', 31)]), 'equipment_code'],
            'equipment code as number' => [self::body(['equipment_code' => 7]), 'equipment_code'],
            'department name' => [self::body(['department' => 'Intensive Care Unit']), 'department'],
            'blank description' => [self::body(['description' => "  \n "]), 'description'],
            'description too long' => [self::body(['description' => str_repeat('x', 2001)]), 'description'],
            'reporter id with space' => [self::body(['reported_by' => ['id' => 'PF 123']]), 'reported_by.id'],
            'reporter name blank' => [self::body(['reported_by' => ['name' => ' ']]), 'reported_by.name'],
            'reporter role missing' => [self::body(['reported_by' => ['role' => null]]), 'reported_by.role'],
            'reporter role with spaces' => [self::body(['reported_by' => ['role' => 'head nurse']]), 'reported_by.role'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidBodiesNameTheField(mixed $body, string $field): void
    {
        $this->assertSame($field, validate_external_fault_report($body));
    }

    public function testRequestHashIgnoresJsonLayoutButNotContent(): void
    {
        $a = validate_external_fault_report(self::body());
        $reordered = validate_external_fault_report(json_decode(
            '{"reported_by":{"role":"nurse","name":"Fictional Nurse","id":"PF-123"},"description":"Occlusion alarm does not stop.","department":"ICU","equipment_code":"EQ-0007"}',
            true
        ));
        $other = validate_external_fault_report(self::body(['description' => 'Another fault.']));

        $this->assertSame(external_request_sha256($a), external_request_sha256($reordered));
        $this->assertNotSame(external_request_sha256($a), external_request_sha256($other));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', external_request_sha256($a));
    }
}
