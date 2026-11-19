<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\TestCase;

use function MedAsset\role_can;

use const MedAsset\PERMISSION_VIEW_INVENTORY;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

/**
 * Screen permissions implemented so far (SPEC.md section 8.3).
 */
final class PermissionsTest extends TestCase
{
    public function testAllThreeRolesCanViewTheInventory(): void
    {
        $this->assertTrue(role_can(ROLE_HEALTHCARE_PROFESSIONAL, PERMISSION_VIEW_INVENTORY));
        $this->assertTrue(role_can(ROLE_CLINICAL_ENGINEERING_MANAGER, PERMISSION_VIEW_INVENTORY));
        $this->assertTrue(role_can(ROLE_MAINTENANCE_TECHNICIAN, PERMISSION_VIEW_INVENTORY));
    }

    public function testUnknownRoleOrPermissionIsDenied(): void
    {
        $this->assertFalse(role_can('administrator', PERMISSION_VIEW_INVENTORY));
        $this->assertFalse(role_can('', PERMISSION_VIEW_INVENTORY));
        $this->assertFalse(role_can(ROLE_CLINICAL_ENGINEERING_MANAGER, 'unknown_permission'));
    }
}
