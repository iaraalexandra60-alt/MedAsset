-- MedAsset migration 001: departments and equipment types (D022).
--
-- Converts a database in the Assignment 2 structure to the current
-- structure (database/schema.sql):
-- - new table departments, with the shared department codes;
-- - equipment.department (free text) replaced by equipment.department_code,
--   a foreign key to departments(code);
-- - new column equipment.equipment_type;
-- - new index on (department_code, equipment_type);
-- - new table schema_migrations, which records this version.
--
-- Run it only through database/setup/migrate_database.php. The script
-- opens one transaction, sets the search_path to the target schema,
-- checks that the database is in the Assignment 2 structure and checks
-- the result before committing. If any statement fails, nothing changes.
--
-- No row is deleted and no id changes. The old department column is
-- dropped only after every equipment row has a department code and a
-- type; an unknown department or equipment name stops the migration.

CREATE TABLE schema_migrations (
    version    varchar(100) NOT NULL,
    applied_at timestamptz  NOT NULL DEFAULT now(),

    CONSTRAINT schema_migrations_pkey PRIMARY KEY (version)
);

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

ALTER TABLE equipment
    ADD COLUMN department_code varchar(10),
    ADD COLUMN equipment_type  varchar(40);

-- Departments: exact department name (surrounding spaces ignored).
UPDATE equipment e
SET department_code = d.code
FROM departments d
WHERE d.name = btrim(e.department);

-- Types: equipment name, ignoring case and surrounding spaces.
UPDATE equipment
SET equipment_type = CASE lower(btrim(name))
    WHEN 'infusion pump' THEN 'infusion_pump'
    WHEN 'patient monitor' THEN 'patient_monitor'
    WHEN 'defibrillator' THEN 'defibrillator'
    WHEN 'ventilator' THEN 'ventilator'
    WHEN 'ultrasound scanner' THEN 'ultrasound_scanner'
    WHEN 'ecg machine' THEN 'ecg_machine'
END;

DO $$
DECLARE
    unknown_departments integer;
    unknown_types integer;
BEGIN
    SELECT count(*) INTO unknown_departments FROM equipment WHERE department_code IS NULL;
    SELECT count(*) INTO unknown_types FROM equipment WHERE equipment_type IS NULL;
    IF unknown_departments > 0 OR unknown_types > 0 THEN
        RAISE EXCEPTION 'Migration 001 stopped: % equipment item(s) with an unknown department and % with an unknown type. No changes made.',
            unknown_departments, unknown_types;
    END IF;
END
$$;

ALTER TABLE equipment
    ALTER COLUMN department_code SET NOT NULL,
    ALTER COLUMN equipment_type SET NOT NULL,
    ADD CONSTRAINT equipment_department_code_fkey FOREIGN KEY (department_code)
        REFERENCES departments (code) ON DELETE RESTRICT,
    ADD CONSTRAINT equipment_equipment_type_check CHECK (equipment_type IN (
        'infusion_pump',
        'patient_monitor',
        'defibrillator',
        'ventilator',
        'ultrasound_scanner',
        'ecg_machine'
    ));

-- Every row now has a department code: the old text column (and its
-- not-blank check) can be removed without losing information.
ALTER TABLE equipment DROP COLUMN department;

CREATE INDEX equipment_department_type_idx ON equipment (department_code, equipment_type);

INSERT INTO schema_migrations (version) VALUES ('001_departments_and_equipment_types');
