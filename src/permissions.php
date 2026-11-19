<?php

/*
 * Screen and operation permissions (SPEC.md section 8.3).
 *
 * Only the permissions used by implemented screens are listed. Workflow
 * operations (report, assign, start, complete, approve) check roles and
 * ownership in their own business functions.
 */

declare(strict_types=1);

namespace MedAsset;

const PERMISSION_VIEW_INVENTORY = 'view_inventory';

const PERMISSION_ROLES = [
    // SPEC.md sections 7.2 and 8.3: all three roles view the inventory.
    PERMISSION_VIEW_INVENTORY => [
        ROLE_HEALTHCARE_PROFESSIONAL,
        ROLE_CLINICAL_ENGINEERING_MANAGER,
        ROLE_MAINTENANCE_TECHNICIAN,
    ],
];

/**
 * True when the role has the permission. Unknown permissions are denied.
 */
function role_can(string $role, string $permission): bool
{
    return in_array($role, PERMISSION_ROLES[$permission] ?? [], true);
}
