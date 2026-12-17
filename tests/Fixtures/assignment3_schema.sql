-- FIXTURE: the Assignment 3 structure as published on 2026-12-17
-- (database/schema.sql at commit 6678518, migration 001 applied, before
-- migration 002). Input of migration 002 in the tests. Do not edit.

-- MedAsset database schema (current structure).
--
-- Tables: schema_migrations, departments, users, equipment,
-- fault_reports and work_orders.
-- Decisions: DECISIONS.md D012 and D022. Workflow rules: SPEC.md section 5.
--
-- A database created from this file is already at the latest version.
-- A database in the Assignment 2 structure is converted with
-- database/setup/migrate_database.php (database/migrations/), which
-- produces exactly this structure.
--
-- Equipment availability is not stored. An equipment item is
-- "Unavailable" when one of its work orders has approved_at IS NULL
-- (open, assigned, in progress, or completed awaiting approval).
--
-- This file only creates objects. It contains no DROP statements and
-- fails if a table already exists. Apply it inside one transaction
-- (database/setup/apply_test_schema.php does this).
--
-- All timestamps are timestamptz and stored in UTC.

-- Applied migrations. A new database records the migrations already
-- included in this file.
CREATE TABLE schema_migrations (
    version    varchar(100) NOT NULL,
    applied_at timestamptz  NOT NULL DEFAULT now(),

    CONSTRAINT schema_migrations_pkey PRIMARY KEY (version)
);

INSERT INTO schema_migrations (version) VALUES ('001_departments_and_equipment_types');

-- Departments: shared codes, also used by the integration with PharmaFlow
-- (D021, D022). Reference data, not demonstration data.
CREATE TABLE departments (
    code varchar(10)  NOT NULL,
    name varchar(100) NOT NULL,

    CONSTRAINT departments_pkey PRIMARY KEY (code),
    CONSTRAINT departments_name_key UNIQUE (name),
    CONSTRAINT departments_code_format CHECK (code ~ '^[A-Z]{2,10}$'),
    CONSTRAINT departments_name_not_blank CHECK (name ~ '[^[:space:]]')
);

INSERT INTO departments (code, name) VALUES
    ('ICU', 'Intensive Care Unit'),
    ('CARD', 'Cardiology'),
    ('ED', 'Emergency Department'),
    ('RAD', 'Radiology'),
    ('ONC', 'Oncology');

-- Users: demonstration accounts. Each user has exactly one role.
CREATE TABLE users (
    id            bigint GENERATED ALWAYS AS IDENTITY,
    username      varchar(50)  NOT NULL,
    full_name     varchar(100) NOT NULL,
    role          varchar(40)  NOT NULL,
    password_hash varchar(255) NOT NULL,

    CONSTRAINT users_pkey PRIMARY KEY (id),
    CONSTRAINT users_username_key UNIQUE (username),
    CONSTRAINT users_username_not_blank CHECK (username ~ '[^[:space:]]'),
    CONSTRAINT users_full_name_not_blank CHECK (full_name ~ '[^[:space:]]'),
    CONSTRAINT users_password_hash_not_blank CHECK (password_hash ~ '[^[:space:]]'),
    CONSTRAINT users_role_check CHECK (role IN (
        'healthcare_professional',
        'clinical_engineering_manager',
        'maintenance_technician'
    ))
);

-- Equipment: the inventory. No availability column (derived).
-- The column order matches the result of migration 001.
CREATE TABLE equipment (
    id              bigint GENERATED ALWAYS AS IDENTITY,
    code            varchar(30)  NOT NULL,
    name            varchar(100) NOT NULL,
    location        varchar(100) NOT NULL,
    department_code varchar(10)  NOT NULL,
    equipment_type  varchar(40)  NOT NULL,

    CONSTRAINT equipment_pkey PRIMARY KEY (id),
    CONSTRAINT equipment_code_key UNIQUE (code),
    CONSTRAINT equipment_code_not_blank CHECK (code ~ '[^[:space:]]'),
    CONSTRAINT equipment_name_not_blank CHECK (name ~ '[^[:space:]]'),
    CONSTRAINT equipment_location_not_blank CHECK (location ~ '[^[:space:]]'),
    CONSTRAINT equipment_department_code_fkey FOREIGN KEY (department_code)
        REFERENCES departments (code) ON DELETE RESTRICT,
    CONSTRAINT equipment_equipment_type_check CHECK (equipment_type IN (
        'infusion_pump',
        'patient_monitor',
        'defibrillator',
        'ventilator',
        'ultrasound_scanner',
        'ecg_machine'
    ))
);

-- Supports the equipment query by department and type (integration).
CREATE INDEX equipment_department_type_idx ON equipment (department_code, equipment_type);

-- Fault reports: one malfunction reported for one equipment item.
CREATE TABLE fault_reports (
    id                  bigint GENERATED ALWAYS AS IDENTITY,
    equipment_id        bigint      NOT NULL,
    reported_by_user_id bigint      NOT NULL,
    description         text        NOT NULL,
    submitted_at        timestamptz NOT NULL DEFAULT now(),

    CONSTRAINT fault_reports_pkey PRIMARY KEY (id),
    CONSTRAINT fault_reports_equipment_id_fkey FOREIGN KEY (equipment_id)
        REFERENCES equipment (id) ON DELETE RESTRICT,
    CONSTRAINT fault_reports_reported_by_user_id_fkey FOREIGN KEY (reported_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fault_reports_description_not_blank CHECK (description ~ '[^[:space:]]')
);

-- Supports the equipment history and the pending work order check.
CREATE INDEX fault_reports_equipment_id_idx ON fault_reports (equipment_id, submitted_at);

-- Work orders: the corrective maintenance for one fault report,
-- including assignment, intervention, completion and approval.
CREATE TABLE work_orders (
    id                     bigint GENERATED ALWAYS AS IDENTITY,
    fault_report_id        bigint      NOT NULL,
    state                  varchar(20) NOT NULL DEFAULT 'open',
    assigned_technician_id bigint,
    assigned_by_manager_id bigint,
    assigned_at            timestamptz,
    started_at             timestamptz,
    corrective_actions     text,
    completed_at           timestamptz,
    approved_by_manager_id bigint,
    approved_at            timestamptz,

    CONSTRAINT work_orders_pkey PRIMARY KEY (id),

    -- At most one work order per fault report. The work order always
    -- exists because the application creates the report and the work
    -- order in the same transaction.
    CONSTRAINT work_orders_fault_report_id_key UNIQUE (fault_report_id),
    CONSTRAINT work_orders_fault_report_id_fkey FOREIGN KEY (fault_report_id)
        REFERENCES fault_reports (id) ON DELETE RESTRICT,

    -- Each reference identifies a different participant. Their roles
    -- are checked by the application (SPEC.md section 8.3).
    CONSTRAINT work_orders_assigned_technician_id_fkey FOREIGN KEY (assigned_technician_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT work_orders_assigned_by_manager_id_fkey FOREIGN KEY (assigned_by_manager_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT work_orders_approved_by_manager_id_fkey FOREIGN KEY (approved_by_manager_id)
        REFERENCES users (id) ON DELETE RESTRICT,

    CONSTRAINT work_orders_state_check CHECK (state IN ('open', 'assigned', 'in_progress', 'completed')),

    -- Assignment: technician, manager and timestamp are recorded together.
    CONSTRAINT work_orders_assignment_complete CHECK (
        (assigned_technician_id IS NULL AND assigned_by_manager_id IS NULL AND assigned_at IS NULL)
        OR
        (assigned_technician_id IS NOT NULL AND assigned_by_manager_id IS NOT NULL AND assigned_at IS NOT NULL)
    ),

    -- Fields required or forbidden in each state.
    CONSTRAINT work_orders_state_fields CHECK (
        (state = 'open'
            AND assigned_at IS NULL AND started_at IS NULL
            AND corrective_actions IS NULL AND completed_at IS NULL)
        OR
        (state = 'assigned'
            AND assigned_at IS NOT NULL AND started_at IS NULL
            AND corrective_actions IS NULL AND completed_at IS NULL)
        OR
        (state = 'in_progress'
            AND assigned_at IS NOT NULL AND started_at IS NOT NULL
            AND corrective_actions IS NULL AND completed_at IS NULL)
        OR
        (state = 'completed'
            AND assigned_at IS NOT NULL AND started_at IS NOT NULL
            AND corrective_actions IS NOT NULL AND completed_at IS NOT NULL)
    ),

    CONSTRAINT work_orders_corrective_actions_not_blank CHECK (
        corrective_actions IS NULL OR corrective_actions ~ '[^[:space:]]'
    ),

    -- Approval: manager and timestamp together, only on completed orders.
    CONSTRAINT work_orders_approval_complete CHECK (
        (approved_by_manager_id IS NULL AND approved_at IS NULL)
        OR
        (approved_by_manager_id IS NOT NULL AND approved_at IS NOT NULL AND state = 'completed')
    ),

    -- Chronological order of the recorded timestamps.
    CONSTRAINT work_orders_chronology CHECK (
        (started_at IS NULL OR (assigned_at IS NOT NULL AND started_at >= assigned_at))
        AND (completed_at IS NULL OR (started_at IS NOT NULL AND completed_at >= started_at))
        AND (approved_at IS NULL OR (completed_at IS NOT NULL AND approved_at >= completed_at))
    )
);

-- Supports the technician task list.
CREATE INDEX work_orders_assigned_technician_id_idx ON work_orders (assigned_technician_id);
