-- MedAsset migration 002: external fault reports (D028).
--
-- Converts the Assignment 3 structure (migration 001 applied) to the
-- current structure (database/schema.sql):
-- - users.role also accepts 'external_system': one technical account per
--   API client, created on its first report. It never signs in and has
--   no permission in the web interface (SPEC.md section 11.5);
-- - new table external_fault_reports: for a fault report received
--   through the API, the client, the idempotency key with the SHA-256 of
--   the request, and the user of the external application who reported
--   it (as declared by that application, for traceability);
-- - schema_migrations records this version.
--
-- Run it only through database/setup/migrate_database.php, in one
-- transaction with the checks before and after. No row is changed or
-- deleted; existing users keep their roles.

ALTER TABLE users DROP CONSTRAINT users_role_check;
ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN (
    'healthcare_professional',
    'clinical_engineering_manager',
    'maintenance_technician',
    'external_system'
));

CREATE TABLE external_fault_reports (
    fault_report_id bigint       NOT NULL,
    client          varchar(40)  NOT NULL,
    idempotency_key varchar(100) NOT NULL,
    request_sha256  char(64)     NOT NULL,
    reporter_id     varchar(100) NOT NULL,
    reporter_name   varchar(100) NOT NULL,
    reporter_role   varchar(40)  NOT NULL,
    department_code varchar(10)  NOT NULL,
    received_at     timestamptz  NOT NULL DEFAULT now(),

    CONSTRAINT external_fault_reports_pkey PRIMARY KEY (fault_report_id),
    CONSTRAINT external_fault_reports_fault_report_id_fkey FOREIGN KEY (fault_report_id)
        REFERENCES fault_reports (id) ON DELETE RESTRICT,
    CONSTRAINT external_fault_reports_department_code_fkey FOREIGN KEY (department_code)
        REFERENCES departments (code) ON DELETE RESTRICT,
    -- Idempotency: one fault report per key and client.
    CONSTRAINT external_fault_reports_client_idempotency_key_key UNIQUE (client, idempotency_key),
    CONSTRAINT external_fault_reports_client_format CHECK (client ~ '^[a-z][a-z0-9_]{0,39}$'),
    CONSTRAINT external_fault_reports_idempotency_key_format CHECK (idempotency_key ~ '^[A-Za-z0-9._:-]{8,100}$'),
    CONSTRAINT external_fault_reports_request_sha256_format CHECK (request_sha256 ~ '^[0-9a-f]{64}$'),
    CONSTRAINT external_fault_reports_reporter_id_not_blank CHECK (reporter_id ~ '[^[:space:]]'),
    CONSTRAINT external_fault_reports_reporter_name_not_blank CHECK (reporter_name ~ '[^[:space:]]'),
    CONSTRAINT external_fault_reports_reporter_role_not_blank CHECK (reporter_role ~ '[^[:space:]]')
);

INSERT INTO schema_migrations (version) VALUES ('002_external_fault_reports');
