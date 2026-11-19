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
const PERMISSION_VIEW_EQUIPMENT_DETAILS = 'view_equipment_details';
const PERMISSION_REPORT_FAULT = 'report_fault';
const PERMISSION_VIEW_WORK_ORDERS = 'view_work_orders';
const PERMISSION_VIEW_DASHBOARD = 'view_dashboard';

const PERMISSION_ROLES = [
    // SPEC.md sections 7.2 and 8.3: all three roles view the inventory.
    PERMISSION_VIEW_INVENTORY => [
        ROLE_HEALTHCARE_PROFESSIONAL,
        ROLE_CLINICAL_ENGINEERING_MANAGER,
        ROLE_MAINTENANCE_TECHNICIAN,
    ],
    // SPEC.md sections 7.2, 8.2 and 8.3: all three roles view details and history.
    PERMISSION_VIEW_EQUIPMENT_DETAILS => [
        ROLE_HEALTHCARE_PROFESSIONAL,
        ROLE_CLINICAL_ENGINEERING_MANAGER,
        ROLE_MAINTENANCE_TECHNICIAN,
    ],
    // SPEC.md section 8.3 and D005: only Healthcare Professionals open the
    // fault reporting form. submit_fault_report() checks the role again.
    PERMISSION_REPORT_FAULT => [
        ROLE_HEALTHCARE_PROFESSIONAL,
    ],
    // SPEC.md sections 7.4 and 8.3: managers view all work orders;
    // technicians view their own task list. Each action is checked
    // again by its operation (role, ownership and state).
    PERMISSION_VIEW_WORK_ORDERS => [
        ROLE_CLINICAL_ENGINEERING_MANAGER,
        ROLE_MAINTENANCE_TECHNICIAN,
    ],
    // SPEC.md sections 7.5 and 8.3: the dashboard is for managers only.
    PERMISSION_VIEW_DASHBOARD => [
        ROLE_CLINICAL_ENGINEERING_MANAGER,
    ],
];

/**
 * True when the role has the permission. Unknown permissions are denied.
 */
function role_can(string $role, string $permission): bool
{
    return in_array($role, PERMISSION_ROLES[$permission] ?? [], true);
}
