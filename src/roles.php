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
 * Label shown in the interface for a stored role.
 */
function role_label(string $role): string
{
    return match ($role) {
        ROLE_HEALTHCARE_PROFESSIONAL => 'Healthcare Professional',
        ROLE_CLINICAL_ENGINEERING_MANAGER => 'Clinical Engineering Manager',
        ROLE_MAINTENANCE_TECHNICIAN => 'Maintenance Technician',
        default => 'Unknown role',
    };
}
