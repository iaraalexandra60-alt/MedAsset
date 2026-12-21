# MedAsset - Decisions

Each decision uses the same structure: date, status, context,
decision, rationale and consequences.

## D001 — Explicit intervention start

- Date: 2026-11-17
- Status: Accepted

### Context

A technician may begin an intervention some time after
a manager assigns the work order.

### Decision

Use separate "Assigned" and "In progress" states.
The assigned technician explicitly starts the intervention
using the "Start intervention" action.

### Rationale

Assignment and the actual start of work are different moments.
Recording them separately shows whether maintenance has begun.

### Consequences

The application records assignment and intervention start
as separate events.

The technician interface requires a "Start intervention" button.
The dashboard can count work orders where the intervention
has actually started.

## D002 — One pending work order per equipment

- Date: 2026-11-17
- Status: Accepted

### Context

A fault report makes equipment unavailable until maintenance
is completed and return to service is approved.

### Decision

Allow at most one pending work order per piece of equipment.
A completed work order awaiting approval still counts as pending.

Additional problems discovered during the intervention are
documented in the same work order.

### Rationale

One pending work order per equipment avoids duplicate reports for
the same malfunction and keeps a single traceable maintenance record.

### Consequences

The application prevents new fault reports while equipment
has a pending work order.

Approval makes the equipment available and allows future reports,
while preserving the maintenance history.

The application must enforce this rule for repeated and
simultaneous submissions. D009 defines how.

## D003 — PHP and PostgreSQL technology stack

- Date: 2026-11-17
- Status: Accepted

### Context

The MVP requires interactive pages, authentication, server-side
validation and persistent relational data.

The technology choices should remain aligned with the course
materials and the intended FEUP hosting environment.

### Decision

Use:
- HTML and CSS for the interface.
- PHP for server-side processing.
- PostgreSQL for persistent data.
- PDO with the PostgreSQL driver for database access.
- PHP sessions for authentication.
- JavaScript for small interface enhancements when justified.

### Rationale

These technologies follow the approach presented in the classes
and support the workflows required by the MVP.

They allow the implementation to connect interface forms,
application rules and relational data in a way the developer
can understand and explain.

### Consequences

Local development requires a working PHP and PostgreSQL setup.

The available PHP version, PDO PostgreSQL extension and database
connection details must be verified for the FEUP environment.

Database tests require a separate test database.

## D004 — Single application with a layered architecture

- Date: 2026-11-17
- Status: Accepted

### Context

MedAsset has a limited MVP scope, but its interface, maintenance
rules and database operations need clear organization.

The developer must be able to locate, understand and test
each part of the implementation.

### Decision

Build one server-rendered PHP application with separate
responsibilities for:
- Presentation and request handling.
- Business rules and permissions.
- Database access.

Use the folder structure defined in ARCHITECTURE.md.

### Rationale

A layered architecture is appropriate for the size of the MVP
and is one of the approaches presented in the course materials.

Separating responsibilities makes business rules easier to
review and test, while keeping the application manageable
as a single project.

### Consequences

Some features will require coordinated changes across several
small files.

The separation between layers must be maintained throughout
development.

Templates display information, application logic applies the
workflow rules, and the data layer executes database queries.

## D005 — Fault reporting restricted to Healthcare Professionals

- Date: 2026-11-17
- Status: Accepted

### Context

The user stories assign fault reporting to Healthcare
Professionals, but the documents did not state whether managers
or technicians could also submit reports.

### Decision

Only Healthcare Professionals can submit fault reports.
SPEC.md section 8.3 defines an explicit permission matrix for all
roles and operations.

### Rationale

Fault reports come from the point of care. A single reporting role
keeps the workflow and its permission checks simple and testable.
The matrix makes every permission explicit for implementation
and review.

### Consequences

The server rejects fault reports from managers and technicians.
The "Report fault" action is shown only to Healthcare Professionals.
Tests cover rejected reports from the other roles.

## D006 — No work order reassignment in the MVP

- Date: 2026-11-17
- Status: Accepted

### Context

The relationships section suggested that a work order could change
technician over time, while the lifecycle defined assignment only
from "Open" to "Assigned".

### Decision

Assignment occurs only from "Open" to "Assigned".
Reassignment is outside the MVP scope.

### Rationale

A single assignment keeps the lifecycle linear, avoids a history of
assignment changes and keeps work order ownership unambiguous.

### Consequences

Each work order records one assigned technician, one assigning
manager and one assignment timestamp.
Attempts to assign a work order that is not "Open" are rejected.

## D007 — Corrective actions saved together with completion

- Date: 2026-11-17
- Status: Accepted

### Context

The interface description separated entering corrective actions
from completing the work order, without stating whether partial
text could be saved.

### Decision

While the work order is "In progress", the assigned technician
enters the corrective actions. The text and the completion are
saved together when the technician selects "Complete work order".
There is no draft saving. Validation errors preserve the entered
text.

Additional problems discovered during the intervention are
described in the corrective actions record. This refines D002.
The MVP does not add comments or additional reports.

### Rationale

A single submission keeps completion atomic: a completed work order
always has corrective actions, and an "In progress" order never has
a partial record. It also avoids an extra comment workflow.

### Consequences

The completion form posts the corrective actions and the completion
request in one operation.
Text entered but not submitted is not stored.
A rejected completion leaves the work order "In progress".

## D008 — Any manager can approve return to service

- Date: 2026-11-17
- Status: Accepted

### Context

The documents did not state whether approval was restricted to the
manager who assigned the work order.

### Decision

Any Clinical Engineering Manager can approve a completed work order,
regardless of who assigned it. The other approval conditions remain
unchanged.

### Rationale

Approval should not be blocked when the assigning manager is
unavailable. The approval record still identifies the responsible
manager.

### Consequences

The permission check for approval verifies the role, not the
assigning manager.
Tests include approval by a manager who did not assign the order.

## D009 — Equipment row lock for pending work order consistency

- Date: 2026-11-17
- Status: Accepted

### Context

D002 requires at most one pending work order per equipment, even
for simultaneous submissions. The pending status depends on work
order data, so a single-table unique constraint cannot express it.

### Decision

Every work order creation path runs in a READ COMMITTED transaction,
locks the equipment row with `SELECT ... FOR UPDATE`, then checks the
pending work orders in a later SQL statement. It creates the fault
report and work order together, or rejects the submission without
creating either.

Return-to-service approval locks the same equipment row before
recording the approval.

ARCHITECTURE.md section 5.1 defines the full procedure.

### Rationale

The row lock makes concurrent submissions for the same equipment
run one after another. In READ COMMITTED, the later statement sees
work orders committed by the transaction that held the lock.
The approach uses standard PostgreSQL features and keeps the schema
normalised.

### Consequences

All creation paths must reuse the same data layer function.
Submissions for the same equipment wait briefly for each other.
A concurrency test with independent database connections is required.

## D010 — PHPUnit from the official PHAR

- Date: 2026-11-17
- Status: Accepted

### Context

The verification plan requires unit, integration and end-to-end
tests, but no test tool had been selected.

### Decision

Use PHPUnit from its official PHAR distribution, with a pinned
version compatible with the local PHP version, for unit and
integration tests.

Keep the automated end-to-end test of the complete workflow with
separate user sessions, and the manual interface checks.

Record `mbstring` and the other required extensions as setup
requirements. Installation is a later step.

### Rationale

PHPUnit is the standard PHP test framework. The PHAR avoids adding
Composer as a project dependency, and a pinned version keeps test
results reproducible.

### Consequences

README.md must record the PHPUnit version and verified test
commands after installation.
The required PHP extensions must be checked before running tests.
PHPUnit is not deployed to FEUP.

## D011 — Demonstration credentials kept out of version control

- Date: 2026-11-17
- Status: Accepted

### Context

The MVP uses preconfigured demonstration accounts, and the project
rules forbid exposing credentials in source control.

### Decision

README.md documents how to configure the demonstration accounts
locally. Real passwords and database credentials stay out of Git.
Any example uses fictional placeholder values.

### Rationale

Keeping real credentials out of the repository prevents accidental
disclosure while still allowing the setup to be reproduced.

### Consequences

Private configuration files must be excluded by `.gitignore`.
The demonstration account setup requires a local configuration step.

## D012 — Database schema

- Date: 2026-11-18
- Status: Accepted

### Context

SPEC.md defines four entities and the work order lifecycle.
D002 and D009 define the pending work order rule and its locking
procedure. The schema must represent them simply and reject
impossible data.

### Decision

Use four tables, defined in `database/schema.sql`: `users`,
`equipment`, `fault_reports` and `work_orders`.

- Roles are text values limited by a CHECK constraint.
- `department` and `location` are text columns of `equipment`.
- Availability is not stored. A work order is pending while
  `approved_at IS NULL`.
- Approval is stored in `work_orders` (`approved_by_manager_id`,
  `approved_at`), without a new state (SPEC.md section 5.6).
- CHECK constraints define the fields required and forbidden in each
  state, the all-or-nothing assignment and approval, non-blank text
  and the chronological order of the recorded timestamps.
- Roles, permissions and the one-pending-work-order rule are checked
  by the application code, with tests.

### Rationale

Text roles with CHECK and text departments are the simplest choice
for the MVP scope. Deriving availability avoids two sources of truth.
State-specific CHECK constraints make invalid combinations impossible
even if the code has an error, while role and permission rules stay
in one place in the code, where the permission matrix is applied.

### Consequences

What the database guarantees, and its limits:

- The UNIQUE NOT NULL foreign key `work_orders.fault_report_id`
  guarantees at most one work order per fault report. The existence of
  that work order comes from creating the report and the work order
  together in one transaction (SPEC.md section 9.2).
- `ON DELETE RESTRICT` prevents deleting referenced records. On its
  own it does not make the whole history immutable: updates and
  deletes of unreferenced rows are controlled by the application,
  which provides no delete operation.
- Each user has one role. The several references to `users` in a work
  order (assigning manager, assigned technician, approving manager)
  and in a fault report (reporter) represent distinct participants.
  Their roles are checked by the code against the permission matrix
  in SPEC.md section 8.3, not by the foreign keys.

Implementation requirements:

- Approval must update the work order only when
  `state = 'completed' AND approved_at IS NULL`. Checking only
  `state = 'completed'` would allow a second approval to overwrite the
  recorded manager and timestamp.
- Each transition updates the row only when it is in the expected
  current state, so repeated requests preserve recorded outcomes.
- The application must check that `assigned_at` is not earlier than
  the fault report's `submitted_at`, because the comparison spans
  two tables.

## D013 — Web sessions, environment selection and demonstration accounts

- Date: 2026-11-19
- Status: Accepted

### Context

The first browser version needs authentication, a protected inventory
page and fictional demonstration accounts. HTTP tests must use only the
test database, and credentials must stay out of Git.

### Decision

- The environment is selected by the server through the `MEDASSET_ENV`
  environment variable (`development` by default, or `test`), limited
  to an allowlist. It is never read from HTTP parameters, headers or
  cookies. Before connecting, the configured database name must match
  the environment.
- The session stores only the user id and a CSRF token. The user is
  reloaded from the database on each protected request, so the role is
  never taken from the form or the session alone.
- Session cookies are HttpOnly and SameSite=Lax, Secure under HTTPS,
  with strict mode. The session id is regenerated after sign-in.
- Every state-changing request (sign-in and sign-out included) requires
  the session's CSRF token. Sign-out accepts POST only.
- Invalid credentials get one generic message; unknown usernames also
  run `password_verify()` so both cases take similar time.
- `database/setup/setup_dev_database.php` creates the demonstration
  accounts with random passwords, stores only `password_hash` values in
  `medasset_dev`, and appends the passwords to the ignored file
  `config/local.demo-accounts.txt`. Existing accounts are never changed.

### Rationale

A server-side variable cannot be changed by a client, so tests cannot be
redirected to the development database and users cannot select the test
database. Reloading the user keeps permissions tied to stored data.
Generated passwords avoid shared or committed credentials.

### Consequences

- The local server is started without `MEDASSET_ENV` (development);
  HTTP tests start their own server with `MEDASSET_ENV=test`.
- Losing `config/local.demo-accounts.txt` means the passwords of
  existing demonstration accounts cannot be recovered by the setup
  script; it does not reset them.
- The provisional layout must be compared with the Assignment 1 mockups
  when they are added.

## D014 — Dashboard calculations and display

- Date: 2026-11-19
- Status: Accepted

### Context

SPEC.md section 7.5 defines the dashboard counts and indicators, their
record sets and units ("hours and minutes", "percentage", "—" for
indicators without eligible records, 0 for empty counts). It does not
define the tie-break of the recent reports or the rounding.

### Decision

- Counts and indicators follow SPEC.md section 7.5 exactly, using all
  stored records. "Ongoing" counts only "In progress" work orders.
  Availability uses the shared pending definition (`approved_at IS NULL`).
- MTTA is the average of `assigned_at - submitted_at` over assigned work
  orders; mean downtime is the average of `approved_at - submitted_at`
  over approved work orders; record completeness is the percentage of
  "completed" work orders (approved or not) with a linked fault report,
  an assigned technician, non-empty corrective actions and a completion
  timestamp.
- Recent fault reports: the five with the latest `submitted_at`; equal
  timestamps are ordered by the higher report id.
- Durations are rounded to the nearest minute and shown as
  "H h MM min" (hours are not converted to days). Percentages are
  rounded to one decimal place, without ".0" for whole numbers.
- No other metrics, filters or charts.

### Rationale

A fixed tie-break makes the list deterministic and testable. Rounding to
the minute matches the "hours and minutes" unit.

### Consequences

With the schema constraints, every completed work order has a
technician, corrective actions and a completion timestamp, so record
completeness is 100% whenever completed work orders exist. It is still
calculated from the stored data as specified.

## D015 — Supported PHP versions

- Date: 2026-11-19
- Status: Accepted

### Context

The local environment runs PHP 8.5.12. The developer confirmed over SSH
that the FEUP command-line PHP is 8.3.6, with `pdo_pgsql`, `mbstring`
and `session`. PHPUnit 13.4.7 requires PHP 8.4.1 or later.

### Decision

- The published application must run on PHP 8.2 or later and must not
  use functions or syntax introduced in PHP 8.4 or 8.5 (for example
  `mb_trim()`, `array_find()`, property hooks or asymmetric visibility).
- The local test tools may require a newer PHP. PHPUnit 13.4.7 stays the
  local test runner and is never deployed.
- Test support code also avoids version-specific functions where a
  portable alternative exists (the HTTP test client reads response
  headers with `stream_get_meta_data()`).

### Rationale

The FEUP server, not the local machine, defines the production PHP
version. Keeping the application on PHP 8.2 features leaves a margin
below the confirmed 8.3.6.

### Consequences

- New code must be checked against PHP 8.3 before publication.
- A local PHP 8.3.36 with PHPUnit 12.5.44 (both verified downloads,
  Git-ignored) runs the full suite: `OK (266 tests, 1276 assertions)` on
  2026-11-19. This is a local check, not a check of the FEUP server.
- Test support starts child processes from the project root with relative
  paths, because PHP 8.3 on Windows cannot pass non-ASCII absolute paths
  to `proc_open()`.
- The web (Apache) PHP version must still be confirmed on the server.

## D016 — Keep the current interface after the mockup comparison

- Date: 2026-11-21
- Status: Accepted

### Context

SPEC.md sections 9.3 and 10.2 use the Assignment 1 mockups as the
initial design reference and require recording the differences and the
reasons for accepting them. The developer compared pages 7–10 of the
Assignment 1 PDF with the implemented screens.

### Decision

Keep the current interface. The accepted differences are:
- a top header instead of a sidebar, and blue instead of teal;
- a reorganized dashboard with the same counts, indicators and recent
  reports;
- equipment details and history on their own page;
- the fault report form and confirmation on successive pages, with
  numeric IDs without the mockups' prefixes;
- maintenance actions separated by role and state, keeping intervention
  start, completion and approval;
- navigation limited to each role's permissions, and no new fault report
  while maintenance is pending;
- different fictional data.

The full list with the reasons is in MANUAL_REVIEW.md (check M1).

### Rationale

The differences keep every function shown in the mockups, adapt the
layout to desktop and phone sizes, and resolve ambiguities of the mockups
according to the permission matrix and the pending work order rule.

### Consequences

The interface is no longer provisional. Future visual changes should be
recorded and checked against MANUAL_REVIEW.md.

## D017 — Private logging of technical failures

- Date: 2026-11-21
- Status: Accepted

### Context

SPEC.md section 9.2 requires an error instead of a success confirmation
when an operation fails. ARCHITECTURE.md section 8 requires private error
logging, and CLAUDE.md forbids credentials in logs. The workflow
operations returned a generic "could not be saved" result on database
errors without logging anything, so technical failures were invisible.

### Decision

- Unexpected technical failures are logged with
  `log_technical_failure()` (`src/logging.php`): the five workflow
  operations when the database fails, and any exception reaching the
  front controller.
- Each log line contains only a fixed operation name, the exception
  class, the SQLSTATE of database errors and the file and line relative
  to the project. It never contains the exception message, stack trace,
  arguments, request data, form text or credentials.
- Validation errors, access refusals and state conflicts are normal
  outcomes: they are shown to the user and not logged.
- The user always gets a generic message for technical failures.
- Lines go to PHP's error log, configured by the server outside the
  public folder.

### Rationale

PostgreSQL messages can include row values ("Failing row contains ..."),
such as descriptions, corrective actions or password hashes, so the
message cannot be logged safely. The fields kept are enough to locate
and diagnose the failure.

### Consequences

- On the FEUP server, `display_errors` stays off (set by the front
  controller) and PHP's `error_log` must point to a private location.
- Diagnosing a failure may need the SQLSTATE and the code location to be
  reproduced locally, because the message is not available.

## D018 — Server installation layout and production environment

- Date: 2026-11-21
- Status: Accepted

### Context

On the FEUP server (`gnomo.fe.up.pt`, Ubuntu 24.04, PHP 8.3.6), files are
published under `~/public_html`; the home folder has mode 700; Apache uses
mod_php with mpm-itk and userdir, and the Apache `php.ini` has
`display_errors = On` and `error_log = syslog` (not readable by the
developer). The FEUP database is PostgreSQL 17.12, UTF8, empty, with
CREATE allowed in `public`; its name is not `medasset_dev` or
`medasset_test`. The host is shared by many users.

### Decision

- Only `index.php` and `assets/` are published, in
  `~/public_html/medasset/`. A file `app_root.php` next to `index.php`
  returns the private application folder (for example
  `~/medasset_app/`); without it, `index.php` uses the project folder, so
  local use is unchanged.
- A third environment, `production`, uses `config/local.production.php`.
  The file must declare `'environment' => 'production'` and must not
  point to `medasset_dev` or `medasset_test`. The environment is chosen by
  the server only: `MEDASSET_ENV` if set, otherwise the private file
  `config/local.environment.php`, otherwise `development`.
- The session cookie path is the application folder, derived from
  `SCRIPT_NAME` (`/` locally, `/~user/medasset/` on the server).
- The production configuration may set `app.error_log` to a file in the
  private folder; it is used only if its folder exists and is writable.
- `database/setup/setup_production_database.php` prepares the production
  database with the same protections as the local scripts, and has a
  read-only `--check` mode.

### Rationale

The private folder keeps code and credentials outside `public_html`, and
the 700 home folder keeps it away from other users. A cookie limited to
the application folder is not sent to other applications on the shared
host. A private log file makes technical failures readable by the
developer without exposing them. Explicit declaration of the production
environment avoids connecting to the wrong database.

### Consequences

- `app_root.php`, `config/local.environment.php`,
  `config/local.production.php` and the production credentials file are
  created on the server and never committed.
- The private folder can only be read by the web server's PHP if it runs
  as the developer's user (expected with mpm-itk); this, the Apache PHP
  version and extensions, and the log file must be confirmed after
  publication.

## D019 — Own PostgreSQL schema for MedAsset in production

**Date:** 2026-11-21
**Status:** Accepted

### Context

The FEUP database is shared by the course. Its `public` schema already
contains tables and sequences of other accounts, including a table
`users` owned by another account, on which the MedAsset account has no
privileges. The first diagnostic missed it because `information_schema`
hides tables without privileges; the read-only `--check` found it with
`to_regclass()` and stopped the deployment. MedAsset also needs tables
named `users`, and must not depend on, read or change objects of other
accounts. The MedAsset account can create schemas.

### Decision

- In production, MedAsset keeps its tables only in its own schema,
  `medasset`, configured as `db.schema` in `config/local.production.php`.
  The production configuration must name a schema, and it cannot be
  `public`.
- Every connection with `db.schema` runs `SET search_path TO "medasset"`,
  without `public`. A table missing from the schema raises an error
  instead of falling back to a table with the same name in `public`.
- The setup checks name the schema explicitly (`to_regclass()` with the
  qualified name; `information_schema` filtered by the schema), and
  `schema.sql` is applied with `SET LOCAL search_path` inside its
  transaction.
- The production setup creates the schema with
  `CREATE SCHEMA medasset AUTHORIZATION CURRENT_USER` and runs
  `REVOKE ALL ON SCHEMA medasset FROM PUBLIC`. It stops without changes if
  the schema belongs to another role. Nothing is dropped.
- The schema name is validated (lowercase letters, digits, underscores;
  no `pg_` prefix) before being used as a quoted identifier.
- Development and test keep using `public` of their own local databases
  (no `db.schema`), so their behavior is unchanged.

### Rationale

A separate schema isolates MedAsset from the other accounts without
touching their objects, and keeps the table names of the specification.
A search_path without `public` makes a configuration mistake visible as
an error instead of a silent use of another account's table. Revoking
the privileges of PUBLIC means that other accounts cannot list or use the
MedAsset tables, even if a table privilege were granted by mistake.

### Consequences

- The production configuration on the server needs `'schema' => 'medasset'`.
- The four changed files must be copied again before step 7
  (DEPLOYMENT.md, step 6b).
- `tests/Integration/ProductionSchemaTest.php` uses temporary schemas with
  random names in `medasset_test` and drops only those schemas.
- The course staff can be told that MedAsset uses the schema `medasset`.

## D020 — Reset of the demonstration activity in production

**Date:** 2026-11-22
**Status:** Accepted

### Context

After the deployment checks, the production database contains test
activity (fault reports and work orders). The developer wants every
equipment item Available and a dashboard without history for the
delivery and the evaluation, while keeping the five accounts, their
passwords and the six equipment items.

### Decision

- `database/setup/reset_production_demo_activity.php` has two modes:
  `--backup` (read-only towards the database: private JSON-lines backup
  of the two activity tables, also printed without account data) and
  `--reset` (new backup, then
  `TRUNCATE ... work_orders, fault_reports RESTART IDENTITY` in the
  configured schema, in one transaction).
- The reset refuses `public`, a schema owned by another role, missing
  tables, and any other table that references the activity tables;
  TRUNCATE is used without CASCADE so PostgreSQL itself refuses if a
  reference exists.
- Before committing it compares a fingerprint of the accounts (including
  the password hashes) and of the equipment, and requires that no
  activity row remains.

### Rationale

Only `fault_reports` and `work_orders` hold activity: availability and
the dashboard are derived from them, sessions hold only the user id, the
CSRF token and a flash message, and nothing references `work_orders`.
Restarting the identifiers makes the first report after the reset number
1. The private backup allows the deleted rows to be restored.

### Consequences

- Backups are kept in the private folder `backups/` (ignored by Git).
- Re-running `setup_production_database.php` recreates the demonstration
  fault on EQ-0003.

## D021 — Integration with PharmaFlow through REST APIs

**Date:** 2026-12-15
**Status:** Accepted (contracts of the endpoints still to be agreed)

### Context

Assignment 3 integrates MedAsset with PharmaFlow, a hospital application
for medicines and medication orders developed by another student. Both
applications run on the FEUP server (gnomo) with their own code and
databases. The two Must have features need data from the other
application: available infusion pumps (PharmaFlow asks MedAsset) and the
demand for infusion pumps per department (MedAsset asks PharmaFlow).

### Decision

- The applications exchange data only through REST APIs. Neither reads
  the other's database.
- HTTPS and JSON; paths versioned under `/api/v1`.
- Each application authenticates with the header `X-API-Key`. There is
  one key per direction. Keys are kept only in the private configuration
  files, never in Git, logs or documentation.
- Requests to the other application time out after 3 seconds.
  Unavailability, invalid responses and errors are handled without
  breaking the calling page.
- Common error format: `{"error": {"code": "...", "message": "..."}}`.
- Shared department codes (D022) and the equipment type `infusion_pump`.
- Managers are not assigned to departments; MedAsset shows the demand
  for every department.
- Reporting faults from PharmaFlow (Should have) is postponed until the
  Must have features are complete.
- API.md records what is agreed and which contracts are still pending.

### Rationale

REST over HTTPS with JSON is simple to implement in plain PHP, needs no
new dependency and keeps the applications independent. A key per
direction lets each side change or revoke its key. A short timeout keeps
the MedAsset pages usable when PharmaFlow is slow or down.

### Consequences

- SPEC.md section 3 now includes the integration with PharmaFlow;
  integration with other systems stays out of scope.
- The API, its authentication and the PharmaFlow client are not
  implemented yet. Their contracts must be agreed before implementation.
- The server must support the agreed URL `/medasset/api/v1` and outgoing
  HTTPS requests; this has not been checked on gnomo yet.

## D022 — Departments, equipment types and migration 001

**Date:** 2026-12-15
**Status:** Accepted

### Context

The integration needs department codes shared with PharmaFlow and a way
to find infusion pumps. In Assignment 2, `equipment.department` was free
text and there was no equipment type. The development and production
databases already contain data that must be kept, and the code had no
migration mechanism: the setup scripts only create a schema or accept
one that already matches.

### Decision

- New table `departments (code, name)` with the codes ICU, CARD, ED,
  RAD and ONC. It is reference data, created with the schema.
- `equipment.department` (text) is replaced by `equipment.department_code`,
  a foreign key to `departments(code)` with ON DELETE RESTRICT. Queries
  join `departments` and return the name with the same alias
  (`department`), so the screens show the same names.
- New column `equipment.equipment_type` with a fixed list (CHECK):
  `infusion_pump`, `patient_monitor`, `defibrillator`, `ventilator`,
  `ultrasound_scanner`, `ecg_machine`.
- New index on `(department_code, equipment_type)`.
- New table `schema_migrations (version, applied_at)`.
- `database/migrations/001_departments_and_equipment_types.sql` converts
  the Assignment 2 structure, run by `database/setup/migrate_database.php`
  (`--environment=test|development|production`, optional `--dry-run`):
  - one transaction, with a transaction-level advisory lock;
  - department codes from the exact department names, types from the
    equipment names; an unknown value stops the migration with no change;
  - the old column is dropped only after every row has a code and a type;
  - the result must match `database/schema.sql` before committing;
  - a database already in the current structure is left unchanged.
- `database/schema.sql` describes the final structure and records the
  migration, so new databases start at the current version. The setup
  scripts refuse the Assignment 2 structure and point to the migration.
- Five infusion pumps (EQ-0007 to EQ-0011) are added to the
  demonstration data by `create_missing_demo_equipment()`, which only
  creates missing codes and never changes accounts, fault reports or
  work orders (`database/setup/add_demo_equipment.php`).

### Rationale

A code table keeps department codes consistent between the applications
and prevents typing errors, while the interface keeps the full names. A
CHECK list for types follows the existing pattern for user roles. A
small, explicit migration with checks keeps every record and identifier
and is easy to explain and test.

### Consequences

- Availability and the maintenance workflow are unchanged: they still
  depend only on work orders.
- `tests/Fixtures/assignment2_schema.sql` (a copy of the Assignment 2
  schema) is used to test the migration in temporary schemas.
- The test database has been migrated. The development and production
  databases still use the Assignment 2 structure and must be migrated
  (with a dry run and a backup first) before the new code is deployed.
- The demonstration-activity reset (D020) now includes the new columns
  in its equipment fingerprint.

## D023 — REST API infrastructure

**Date:** 2026-12-15
**Status:** Accepted (implemented on `assignment-3`; published on 2026-12-17)

### Context

D021 agreed REST over HTTPS with JSON, `/api/v1` paths, the `X-API-Key`
header and a common error format. The endpoint contracts are not agreed
yet, but the infrastructure they share can be built and tested now.
Whether the FEUP server rewrites URLs for `/medasset/api/v1` is not known.

### Decision

- `public/api.php` is a separate entry point. It never starts a session,
  sets cookies or renders HTML. The API code is in `src/api/`, separate
  from the web routes in `src/web/`; business rules stay in `src/`.
- The path comes from PATH_INFO: `/medasset/api.php/v1/...` works without
  any server configuration; `/medasset/api/v1/...` needs a rewrite rule
  (`deploy/api.htaccess.example`), to be installed only after the server
  checks.
- Order of checks: HTTPS in production (403 `https_required`), at least
  one usable key (503 `service_unavailable`), a valid `X-API-Key`
  (401 `unauthorized`), a known path (404 `not_found`), an allowed method
  (405 `method_not_allowed` with `Allow`). Authentication comes before
  routing. Unexpected failures give 500 `internal_error` and one safe line
  in the private log (D017).
- Keys are read from `'api' => ['keys' => [client => key]]` in the private
  configuration. Keys shorter than 32 characters or starting with
  `replace-with` (the example placeholder) are ignored. The provided key
  is compared with every configured key using `hash_equals()`. Keys are
  never logged or returned. The key is accepted only in the header.
- The automated tests use a fictional key passed to the test server
  through `MEDASSET_TEST_API_KEY`, which is read only when the
  environment is `test`.
- `GET /api/v1/status` is a technical endpoint of MedAsset: it returns
  `{"status": "ok", "api_version": "v1"}` and does not use the database.
  It lets both teams check the key, HTTPS and the URL before the business
  endpoints exist. It is not part of the agreed contracts.
- The department equipment query (`department_equipment()`) is
  implemented in `src/equipment.php` and returns a typed result, but no
  endpoint exposes it until its JSON contract is agreed.

### Rationale

A separate entry point keeps the web security model (sessions, CSRF,
HTML) and the API model (stateless keys, JSON) apart, so neither can
weaken the other. PATH_INFO works on any Apache with mod_php, so the API
does not depend on URL rewriting being allowed. Checking the key before
routing avoids revealing which paths exist.

### Consequences

- Production keys are not generated or configured yet.
- The server checks (rewrite rules, outgoing HTTPS) are prepared
  (`deploy/feup_api_diagnostic.php`) but not executed.

## D024 — API base URL and HTTP client after the server checks

**Date:** 2026-12-16
**Status:** Accepted

### Context

The server checks on gnomo (DEPLOYMENT.md, "API server checks", parts A
and B, run by the developer on 2026-12-15) showed that the PHP used by
Apache (8.3.6, `apache2handler`) receives PATH_INFO, that `.htaccess`
rewrite rules work (`AllowOverride All`, `mod_rewrite`), that custom
request headers reach PHP, and that both PHP streams and cURL can make
outgoing HTTPS requests with certificate verification. The command-line
PHP has no `curl` extension.

### Decision

- Keep the agreed base URL `https://gnomo.fe.up.pt/~<user>/medasset/api/v1`,
  using the rewrite rule in `deploy/api.htaccess.example` (installed as
  `~/public_html/medasset/.htaccess` when the API is published).
  `.../medasset/api.php/v1` remains a fallback that needs no rewriting.
- The PharmaFlow client uses PHP streams (`openssl` and
  `allow_url_fopen`), not cURL.

### Rationale

The checks removed the main hosting risk for the agreed URL. PHP streams
are available in both the Apache and the command-line PHP, need no
extra extension and are already used by the test client, so the same
code can be tested locally and run on the server.

### Consequences

- Publishing the API needs `public/api.php`, the private API files, the
  `.htaccess` file and a production key; none of this is done yet.
- The PharmaFlow business endpoints have not been checked; only HTTPS
  connectivity to their base URL is confirmed.

## D025 — Provisional contract for GET /api/v1/equipment

**Date:** 2026-12-16
**Status:** Accepted. Proposed as provisional; PharmaFlow accepted the
contract without changes on 2026-12-17 (D027)

### Context

PharmaFlow needs the infusion pumps of a department and their
availability (Must have 1). The JSON contract has not been agreed yet,
and the PharmaFlow repository is not available, but the endpoint can be
built and tested with the existing query (`department_equipment()`).

### Decision

- `GET /api/v1/equipment?department=<code>[&type=<type>]`, behind the
  existing API checks (key, HTTPS in production, allowlist).
- The response has `department` (code, name), `type` (or `null`),
  `counts` (total, available, unavailable) and `equipment` (code, name,
  type, department code, location, `available` as a boolean), ordered by
  code. `available` uses the existing pending work order rule.
- Errors: `invalid_parameter` (400) for missing, unknown, repeated or
  malformed parameters; `unknown_equipment_type` (400); `unknown_department`
  (404); a known department without matching items is `200` with an empty
  list.
- The format is isolated in `src/api/equipment.php`
  (`read_equipment_query()`, `equipment_response_body()`); the business
  rules are not changed.

### Rationale

Implementing the proposal lets both teams test against real responses,
while the isolation keeps a later change of the contract small and
limited to one file and its tests. Rejecting unknown parameters makes
typing errors in the client visible instead of silently ignored.

### Consequences

- API.md marks the contract as provisional, with examples.
- The endpoint is not deployed and no production key exists yet.

## D026 — PharmaFlow client and medication-related equipment demand

**Date:** 2026-12-16
**Status:** Accepted. The provisional contract below was replaced by
the agreed contract in D027; the rest still applies

### Context

Must have 2 (SPEC.md section 11.2): managers see, per department, the
open medication orders that need an infusion pump, next to the
operational pumps. PharmaFlow has not confirmed its contract yet. The
open states were agreed: Submitted, In preparation and Partially sent.
The server checks showed that PHP streams can make HTTPS requests with
certificate verification on gnomo (D024). The local PHP builds have no
`openssl` extension, so HTTPS cannot be exercised locally.

### Decision

- **Contract (provisional):** one request for every department,
  `GET {base}/equipment-demand?type=infusion_pump&departments=CARD,ED,ICU,ONC,RAD`.
  The response has `type` and a `departments` list of
  `{department, open_orders}`. A known department without open orders
  is `0`; an unknown department is left out, and MedAsset shows it as
  "Not reported by PharmaFlow", never as zero. One invalid entry makes
  the whole response invalid. Extra fields are ignored.
- **Separation:** `src/integration/pharmaflow.php` (transport, generic),
  `src/integration/equipment_demand.php` (the only code that reads the
  JSON of this contract), `src/equipment_demand.php` (business rule,
  receives the PharmaFlow call as a function).
- **Client:** PHP streams; HTTPS with `verify_peer` and
  `verify_peer_name`; plain HTTP only for `127.0.0.1` or `localhost`
  outside production; key only in `X-API-Key` and only from the private
  configuration; 3 seconds for the whole request; redirects not
  followed; status 200, JSON content type, at most 64 KiB, a JSON object.
- **Failures:** six reasons (`not_configured`, `unreachable`, `timeout`,
  `unauthorized`, `error_status`, `invalid_response`), each with a safe
  message. They are logged in one fixed line without URL, key or
  response, except `not_configured`, which is a setup state.
- **Dashboard:** the section is added last; it always shows the MedAsset
  pump counts; a PharmaFlow failure affects only the open-orders column.
  A warning is shown only for a reported number above zero with no
  operational pump. No priorities, reservations or role changes.
- **Simulated PharmaFlow for tests only:** `tests/Support/fake_pharmaflow.php`,
  reached through test-only variables read only in the `test`
  environment. When the configured address is a local test server, the
  dashboard says that the numbers are not real PharmaFlow data.
- **Wiring:** only handlers listed in `HANDLERS_USING_PHARMAFLOW`
  receive the settings loader (passing it to every handler broke
  handlers with optional parameters).

### Rationale

One request keeps the page within one 3-second limit and makes one log
line per failure. Keeping "not reported" apart from zero avoids showing
a false "no demand". Rejecting a partly invalid answer avoids showing
numbers that cannot be trusted. Isolating the JSON in one file keeps a
change of contract small. Not following redirects and validating the key
format keep the key from leaving the agreed address or splitting the
request header.

### Consequences

- Tested only with simulated responses; real integration tests with
  PharmaFlow, including HTTPS certificate verification, are pending.
- Each dashboard load makes one request to PharmaFlow (no cache); a slow
  PharmaFlow can delay the page by up to about 3 seconds.
- On Windows, PHP can set the stream "timed_out" flag on a read that
  returned data; the client treats only an empty read as a timeout.
- The production configuration needs the PharmaFlow base URL and key;
  not done yet.

## D027 — Agreed contract for GET /api/v1/equipment-demand

**Date:** 2026-12-17
**Status:** Accepted

### Context

PharmaFlow confirmed its contract for `GET /api/v1/equipment-demand`,
which differs from MedAsset's provisional proposal (D026), and accepted
MedAsset's `GET /api/v1/equipment` (D025) without changes. PharmaFlow's
API is published on the FEUP server. PharmaFlow lists only departments
with at least one relevant open order. Both applications use `ICU`,
`CARD`, `ED` and `ONC`; `RAD` is not confirmed in PharmaFlow yet.

### Decision

- **Request:** `GET {base}/equipment-demand?type=infusion_pump`. The
  optional `department` parameter is not used: one answer has every
  department.
- **Fields read:** `type`; `departments[]` with `code`, `open_orders`
  and `urgent_orders`; `total_open_orders`. Checked: integers, zero or
  more, `urgent_orders` not above `open_orders`, each code at most once,
  `total_open_orders` equal to the sum. Not used: `name`, `medications`,
  `counted_statuses`, `generated_at`.
- **Missing departments:** a missing code from
  `PHARMAFLOW_DEPARTMENT_CODES` (`CARD`, `ED`, `ICU`, `ONC`) means zero
  orders; any other missing MedAsset department (`RAD`) stays "Not
  reported by PharmaFlow". This is decided in
  `src/integration/equipment_demand.php`, with the rest of the contract.
- **Errors:** `400`, `404` and other statuses than `200` are
  `error_status`; `401`/`403` are `unauthorized`. The error body is not
  read.
- **Dashboard:** a new "Urgent orders" column; the warning line adds the
  number of urgent orders. The medication list is not shown.
- **Shorter texts (same day, after the developer's browser check):**
  title "Infusion pump demand", headers "Operational pumps" and "Open
  medication orders", one line naming the two sources, a short notice
  for simulated data, and the "Not reported by PharmaFlow" note only
  when a row has that state. It says that no number was received, not
  that the department does not exist in PharmaFlow.
- Transport, security, timeout and failure handling are unchanged (D026).

### Rationale

Filling zeros only for the confirmed shared departments follows
PharmaFlow's rule without inventing a zero for a department PharmaFlow
does not know. Checking the total and the urgent count catches answers
that are inconsistent, which MedAsset should not show. Not showing the
medications keeps the section about equipment, as agreed for the MVP.

### Consequences

- Only `src/integration/equipment_demand.php`, the view and their tests
  changed; the business rule only gained the urgent figure.
- The automated tests use a simulated PharmaFlow. The first real call
  was made by the published MedAsset on 2026-12-17 (HTTP 200 with the
  agreed key; dashboard checked visually in production).
- If PharmaFlow confirms `RAD`, add it to `PHARMAFLOW_DEPARTMENT_CODES`.

## D028 — External fault reporting through the API (prepared)

**Date:** 2026-12-17
**Status:** Accepted by the developer. Data model, client authorization,
idempotency and their tests implemented locally on `assignment-3`;
the endpoint is NOT routed or published, and the formats of the
external user are provisional until PharmaFlow confirms them.

### Context

Should have 2 (SPEC.md section 11.2): a fault reported in PharmaFlow
creates a fault report and a work order in MedAsset. The critical rule
"only Healthcare Professionals submit fault reports" refers to MedAsset
users; a nurse of PharmaFlow is not a MedAsset user, and MedAsset cannot
check what PharmaFlow declares about its users. A retried request must
not create a second report.

### Decision

- **Rule extended:** in the web interface, only Healthcare Professionals
  report faults (unchanged). Through the API, only an **authenticated
  client with the `report_faults` permission** reports faults, on behalf
  of a user of that client.
- **Authorization by client:** the API key identifies the client
  (`authenticated_api_client()`); `API_CLIENT_PERMISSIONS` gives each
  client its permissions (`pharmaflow`: `read_equipment`,
  `report_faults`). A valid key of a client without the permission gets
  `403 forbidden`. The role declared in the request never grants
  anything; it is recorded for traceability only.
- **Technical account:** one MedAsset user per client
  (`external.<client>`, role `external_system`), created on first use,
  recorded as `reported_by_user_id`. It cannot sign in (stored value is
  not a password hash, and sign-in and the session refuse the role), has
  no permission in the web interface, and changes no existing user.
- **Table `external_fault_reports`** (migration 002): client,
  idempotency key, SHA-256 of the normalised request, declared external
  user (id, name, role), declared department, reception time. One row
  per external fault report; unique (client, idempotency key).
- **Transaction** (reusing the helpers of the web form path): advisory
  lock on (client, idempotency key), so requests with the same key wait
  for each other even for different equipment; key already used: the
  original result (same request) or a conflict (different request);
  equipment locked (ARCHITECTURE.md section 5.1); department check;
  pending check; account, report, "open" work order and external record;
  commit.
- **Original result on replay:** built from the records created at that
  time (ids, submission time, the work order as created, "open"), so it
  does not depend on later changes.
- **Migration 002:** adds the role value and the table; no existing row
  changes. `migrate_schema()` applies the missing migrations in order
  (Assignment 2: 001 and 002; published Assignment 3: 002) in one
  transaction.
- **Reset:** the demonstration reset also backs up and empties
  `external_fault_reports`; accounts, including technical accounts, are
  kept.

### Rationale

Keeping `reported_by_user_id` mandatory with a technical account leaves
every existing query and page unchanged. Authorizing by client keeps the
trust where it can be verified (the key). The advisory lock on the key
makes idempotency hold even for simultaneous requests for different
equipment, which the equipment lock alone does not serialise.

### Consequences

- Production needs migration 002 before the endpoint is published. The
  procedure is prepared and tested locally (DEPLOYMENT.md, "Migration
  002 update of the published Assignment 3"; new version in
  `~/medasset_app_d028`, published `~/medasset_app_a3` kept for the
  rollback). The development database was migrated on 2026-12-18.
- Pending with PharmaFlow: formats of the user id and roles, which roles
  may report, departments of its users, use of `Idempotency-Key` and
  `equipment_code`.

## D029 — Candidate contract of POST /api/v1/fault-reports, implemented locally

**Date:** 2026-12-19
**Status:** Accepted by the developer as a candidate. Implemented and
tested locally on `assignment-3`, not published. Confirmed by PharmaFlow
without changes on 2026-12-21 (D030).

### Context

PharmaFlow has not answered the questions about external fault
reporting. Its repository (read-only copy, 2026-12-19) has
`docs/INTEGRATION_SPEC.md` with an endpoint E2 for this feature and
shows: users with an integer id and a lowercase `username`
(`^[a-z0-9._]{3,40}$`), no full name, roles `nurse`, `pharmacist` and
`admin`, each nurse in exactly one ward identified by a department code,
and a ward equipment panel listing the ward's infusion pumps from
`GET /api/v1/equipment`. Nothing of this was confirmed with PharmaFlow.

### Decision

- Implement `POST /api/v1/fault-reports` with the request and answers of
  E2 as a **candidate** (API.md section 7), on top of D028: technical
  account, authorization by client, idempotency with an advisory lock,
  report and work order in one transaction.
- Request: `equipment_code`, `description`, `reported_by` (`username`,
  `role`, `department`), optional `source`; unknown fields ignored. The
  username is recorded as the external user's id and name.
- Answers: 201 with `fault_report_id`, `work_order_id`,
  `work_order_state`, `created_at` (plus `equipment`); 200 with the
  original body and `Idempotent-Replayed: true` on a repeat; errors in the
  agreed format with the codes of E2 (`unknown_equipment`,
  `validation_failed` with `fields`) and MedAsset's own cases (403, 409,
  413, 415).
- The equipment must belong to `reported_by.department`
  (`422 validation_failed`); a pending work order gives
  `409 equipment_unavailable` (MedAsset's one-pending rule).
- The work order and the equipment history show the external user:
  "<username> (<department>) via PharmaFlow".
- The description follows the web form rule (meaningful text, no
  length limit other than the 16 KiB body).

### Rationale

Following the request PharmaFlow already documented makes its side
simple to build and keeps changes small if the contract is confirmed;
the formats are in constants and one validation function, so a
different answer from PharmaFlow changes only those.

### Consequences

- The work order and equipment pages read `external_fault_reports`: the
  new code needs migration 002 (as the publication procedure does).
- Publication only after PharmaFlow confirms (DEPLOYMENT.md, "Migration
  002 update of the published Assignment 3"; release of 50 private
  files).


## D030 — Contract of POST /api/v1/fault-reports confirmed by PharmaFlow

**Date:** 2026-12-21
**Status:** Accepted. Reported by the developer; PharmaFlow's
`docs/INTEGRATION_SPEC.md` v1.1 (2026-12-20) records E2 as the final
contract. Published on gnomo on 2026-12-21 with migration 002.

### Context

PharmaFlow (Maria) confirmed the whole contract of D029 (API.md
section 7) and published its "Report fault" button. She also confirmed:
- the username is unique, permanent and matches `^[a-z0-9._]{3,40}$`;
- only nurses report faults in PharmaFlow, and every nurse belongs to
  one department;
- the description has 10 to 1000 characters;
- one UUID per report, reused for one more attempt after a timeout;
- every field, answer and error code of the contract.

### Decision

- The contract of D029 is final: no functional change to MedAsset.
- MedAsset keeps its own checks: any meaningful description within the
  16 KiB body (PharmaFlow's 10 to 1000 characters always fits), any role
  is recorded, and the permission comes from the key, not the role.
- PharmaFlow's specification puts "wrong types" under 400; MedAsset
  answers 422 `validation_failed` for a field of the wrong type. This is
  recorded as a wording difference and not changed: PharmaFlow always
  sends strings and handles both as a refusal it does not retry.

### Rationale

PharmaFlow's rules are stricter than MedAsset's, so every request it
sends is accepted by MedAsset's checks. Keeping MedAsset's own rules
means MedAsset does not depend on another system's rules.

### Consequences

- The endpoint can be published with migration 002 (DEPLOYMENT.md,
  "Migration 002 update of the published Assignment 3"), only with the
  developer's authorization.
- A retry with the same `Idempotency-Key` after a timeout gets the
  original answer (200, `Idempotent-Replayed: true`) and never a
  duplicate, as tested in `ExternalFaultReportConcurrencyTest` and
  `ExternalFaultReportHttpTest`.

## D031 — Rotation of the exposed demonstration passwords

**Date:** 2026-12-21
**Status:** Accepted by the developer. Script prepared and tested locally
with fictional data; not run in production yet.

### Context

During a read-only audit, an agent command printed by mistake the
passwords of `demo.manager1` and `demo.manager2` (taken from the delivery
document `MedAsset_Delivery_v3.docx`). They appeared in the agent
session only; they are not in Git, in the GitHub history or in any other
file found (checked without printing them). The values were not reused
for other accounts or configurations found locally. A later check found
that the same output also showed 15 of the 16 characters of the
password of `demo.technician2` (the document splits it into two text
runs). With one character missing, the developer considers that
password compromised too and decided to include the account.

### Decision

- Change only `demo.manager1` and `demo.manager2` (role
  `clinical_engineering_manager`) and `demo.technician2` (role
  `maintenance_technician`), each only if it has that role and its
  current password still equals the exposed value
  (`deploy/rotate_demo_passwords.ps1`). The new passwords are distinct
  from each other and from every exposed value.
- After the change, each rotated account signs in over HTTPS separately
  (sign-in 303, then the inventory page 200, open to every role); the
  result is shown per account.
- New passwords are generated on gnomo (16 random characters, the
  generator of the demonstration accounts) and written only to the
  private files `config/local.production-demo-accounts.txt` of every
  application folder (mode 600). They never appear in the output, in
  command lines, in logs, in Git or in test evidence.
- Recovery between the database and the files: the new files are
  written first next to the current ones (`*.rotation-new`), then the
  hashes change in one transaction, then the files are moved into place.
  After an interruption, `-Step recover` installs the pending files if
  the database already has those passwords, or discards them if not. A
  new rotation is refused while files are pending.
- Sessions: not invalidated per account. The application keeps only the
  user id in the session and uses PHP's default session storage, shared
  by the server and not listable, so a selective invalidation would need
  an application change, which is avoided in the final phase. Open
  sessions end when the browser closes (cookie lifetime 0) or when PHP
  removes idle sessions (`session.gc_maxlifetime`, 1440 s by default; the
  value on gnomo is shown by `-Step check`).
- After the rotation: `publish_002.ps1 -Step verify` and a new backup.
  `production_backup.ps1` now also backs up `~/medasset_app_d028` (the
  published folder), still without any `config` folder in the local
  copy, and sends the dump without the UTF-8 BOM problem.

### Consequences

- No application code changes; the API keys, the PharmaFlow integration
  and the other accounts are not touched (tested: other users' rows
  unchanged).
- The delivery document and any credentials already given to the
  professors must be updated with the new passwords, read by the
  developer in their own SSH session.
- Backups taken before the rotation still hold the old values (hashes
  in the dumps, plain text in the server code backups) until the
  clean-up of phase 8. A database rollback to such a backup brings the
  old passwords back and would need a new rotation.
