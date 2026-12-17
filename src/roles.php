<?php

/*
 * User roles, as stored in users.role (database/schema.sql).
 * Permissions per role: SPEC.md section 8.3.
 */

declare(strict_types=1);

namespace MedAsset;

const ROLE_HEALTHCARE_PROFESSIONAL = 'healthcare_professional';
const ROLE_CLINICAL_ENGINEERING_MANAGER = 'clinical_engineering_manager';
const ROLE_MAINTENANCE_TECHNICIAN = 'maintenance_technician';

/**
 * Technical account of an API client (D028), the recorded reporter of
 * the fault reports received through the API. It never signs in and has
 * no permission in the web interface (it is in no PERMISSION_ROLES list).
 */
const ROLE_EXTERNAL_SYSTEM = 'external_system';

/**
 * Label shown in the interface for a stored role.
 */
function role_label(string $role): string
{
    return match ($role) {
        ROLE_HEALTHCARE_PROFESSIONAL => 'Healthcare Professional',
        ROLE_CLINICAL_ENGINEERING_MANAGER => 'Clinical Engineering Manager',
        ROLE_MAINTENANCE_TECHNICIAN => 'Maintenance Technician',
        ROLE_EXTERNAL_SYSTEM => 'External system',
        default => 'Unknown role',
    };
}
