# MedAsset

MedAsset is a web application for managing medical equipment in small and
medium-sized private hospitals. Healthcare professionals report equipment
faults, clinical engineering managers coordinate corrective maintenance
and approve return to service, and maintenance technicians record their
interventions. In Assignment 3, MedAsset is integrated with PharmaFlow, a
separate pharmacy application, through REST APIs.

It is an academic MVP for the Information Systems Architecture course at
FEUP, built with PHP and PostgreSQL.

**Version to assess:** the branch `assignment-3` contains the final
version of Assignment 3 and is the version published on gnomo. The branch
named `main` holds an earlier state of the project and is kept unchanged.

## Main features

| Role | What the role can do |
|---|---|
| Healthcare Professional | View the equipment inventory and details; report a fault on an available item |
| Clinical Engineering Manager | View and assign work orders; approve return to service (any manager); dashboard |
| Maintenance Technician | View the work orders assigned to them; start the intervention; complete it with corrective actions |

- **Workflow:** fault report → work order "Open" → "Assigned" →
  "In progress" → "Completed" (awaiting approval) → return to service
  approved. Completion and approval are separate events; reassignment is
  outside the MVP.
- **Availability** is derived, not stored: an item is Unavailable while it
  has a pending work order, including a completed one awaiting approval.
  An item can have at most one pending work order; simultaneous
  submissions are serialised with an equipment lock.
- **Dashboard (managers):** available and unavailable equipment, open and
  ongoing work orders, mean time to assignment (MTTA), mean downtime, record
  completeness rate and the most recent reports.
- **Security:** sessions with CSRF protection, permissions checked on the
  server for every operation, passwords stored only as bcrypt hashes.

Full requirements, acceptance criteria and the permission matrix:
[SPEC.md](SPEC.md).

## PharmaFlow integration

| Feature | Priority | Direction |
|---|---|---|
| PharmaFlow warns the nurse when no infusion pump is available in the department | Must have | PharmaFlow calls MedAsset `GET /api/v1/equipment` |
| MedAsset shows managers, per department, the open medication orders that need an infusion pump | Must have | MedAsset calls PharmaFlow `GET /api/v1/equipment-demand` |
| PharmaFlow shows the equipment of a department | Should have | PharmaFlow calls MedAsset `GET /api/v1/equipment` |
| A fault reported in PharmaFlow creates a fault report and a work order in MedAsset | Should have | PharmaFlow calls MedAsset `POST /api/v1/fault-reports` |

All four features are implemented, published and validated, including
an end-to-end test in production (MANUAL_REVIEW.md, P1 to P6). Each
application authenticates the
other with its own API key (`X-API-Key`). If PharmaFlow is unavailable,
MedAsset keeps working and shows "Not available" for the PharmaFlow
figures. Contracts: [API.md](API.md); dependency during the assessment:
[DELIVERY.md](DELIVERY.md), section 5.

## Quick guide for the assessment

1. **Application:** `https://gnomo.fe.up.pt/~up202400750/medasset/`. It
   opens only from the FEUP network or with the FEUP VPN.
2. **Accounts:** five demonstration accounts (one Healthcare
   Professional, two managers, two technicians) are listed in
   [DELIVERY.md](DELIVERY.md). Their passwords are given in the delivery
   report, never in this repository.
3. **What to look at:** [DELIVERY.md](DELIVERY.md), sections 4 (each
   integration feature), 5 (what depends on PharmaFlow) and 7 (screens).
   Access to PharmaFlow: its `assignment-3` branch is the default branch
   of its repository, and the academic report links to it (confirmed by
   the PharmaFlow developer).
4. **Evidence:** automated results in [DEVELOPMENT.md](DEVELOPMENT.md) ("Current results",
   "Requirement coverage"); manual checks, including the checks in
   production, in [MANUAL_REVIEW.md](MANUAL_REVIEW.md); publication
   record in [DEPLOYMENT.md](DEPLOYMENT.md).

## Technology stack

| Part | Technology |
|---|---|
| Application | PHP without a framework or Composer: server-rendered pages (`public/index.php`) and a REST API (`public/api.php`) |
| Database | PostgreSQL with PDO; own schema `medasset` in production (D019) |
| Server | gnomo.fe.up.pt: Apache with PHP 8.3.6, PostgreSQL 17.12 |
| Development | Windows 11, PHP 8.5.12 and PHP 8.3.36, PostgreSQL 18.7, Git |
| Tests | PHPUnit 13.4.7 (PHP 8.5) and 12.5.44 (PHP 8.3), as PHAR files outside Git |
| Deployment scripts | PowerShell and Bash over SSH (`deploy/`) |

## Local installation and configuration

Verified on Windows 11; other systems were not tested. Requirements:
PHP 8.3 or later with `pdo_pgsql` and `mbstring`, PostgreSQL, Git. Each
step is described in detail in [DEVELOPMENT.md](DEVELOPMENT.md).

1. **Databases and private configuration** ([details](DEVELOPMENT.md#local-databases)):
   `powershell -ExecutionPolicy Bypass -File .\database\setup\setup_local_databases.ps1`
   creates `medasset_dev` and `medasset_test`, their roles and the ignored
   files `config/local.php` and `config/local.test.php`. On another
   system, run `database/setup/create_local_databases.sql` with `psql` as
   a superuser (with `MEDASSET_DEV_PASSWORD` and `MEDASSET_TEST_PASSWORD`
   set) and create the two files from the examples. Check with
   `php database/setup/check_connection.php`.
2. **Test schema** ([details](DEVELOPMENT.md#database-schema)):
   `php database/setup/apply_test_schema.php`.
3. **Development data** ([details](DEVELOPMENT.md#development-database-and-demonstration-accounts)):
   `php database/setup/setup_dev_database.php` creates the schema and the
   fictional accounts and equipment; the local passwords go to the
   ignored file `config/local.demo-accounts.txt`.
4. **Run** ([details](DEVELOPMENT.md#running-the-application-locally)):
   `php -S 127.0.0.1:8000 -t public`, then open `http://127.0.0.1:8000/`.
5. **Optional, Assignment 3 locally:** the API needs a local key in
   `config/local.php`, and the dashboard section can use a simulated
   PharmaFlow ([details](DEVELOPMENT.md#assignment-3-features-locally)).

On the server, `public/app_root.php` (example:
`config/app_root.example.php`) points to the private application folder
outside `public_html` ([DEPLOYMENT.md](DEPLOYMENT.md)).

## Testing and validation

PHPUnit is downloaded to `tools/phpunit.phar` and its signature checked
([version, source and SHA-256](DEVELOPMENT.md#test-tool-phpunit)). From the project
root:

```bash
php tools/phpunit.phar                          # all suites
php tools/phpunit.phar --testsuite Unit         # no database needed
php tools/phpunit.phar --testsuite Integration  # test database
php tools/phpunit.phar --testsuite Http         # starts its own server (MEDASSET_ENV=test)
```

**Final results (code of the published version):** `OK (632 tests, 3384
assertions)` on PHP 8.5.12 with PHPUnit 13.4.7 and on PHP 8.3.36 with
PHPUnit 12.5.44. The deployment scripts were tested with fictional data
only: 69 checks passed (`deploy\test_deploy_002.ps1` 18,
`deploy\test_deploy_scripts.ps1` 34, `deploy\test_rotate_demo_passwords.ps1`
17). The HTTP tests use a simulated PharmaFlow; the integration with the
real PharmaFlow was checked in production (MANUAL_REVIEW.md, P1 to P5).

More: [Current results](DEVELOPMENT.md#current-results) (with earlier results),
[Requirement coverage](DEVELOPMENT.md#requirement-coverage) and the manual checks
in [MANUAL_REVIEW.md](MANUAL_REVIEW.md).

## Project structure

| Path | Content |
|---|---|
| `public/` | Web root: `index.php` (pages), `api.php` (REST API), `assets/app.css` |
| `src/` | Application code: business rules, `data/` (SQL), `web/` (pages, sessions), `api/` (REST API), `integration/` (PharmaFlow client) |
| `views/` | Page templates (no SQL) |
| `database/` | `schema.sql`, `migrations/` (001, 002) and `setup/` scripts |
| `config/` | Configuration examples with fictional values; the real files are ignored by Git |
| `tests/` | `Unit/`, `Integration/`, `Http/`, `Support/` and `Fixtures/` |
| `deploy/` | Publication, backup, restore, rollback and their local tests |

## Documentation

| Document | Content |
|---|---|
| [SPEC.md](SPEC.md) | Scope, user stories, acceptance criteria, workflow rules and permission matrix |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Technical structure, locking procedure, security and environment |
| [API.md](API.md) | PharmaFlow integration: agreed decisions and endpoint contracts |
| [DECISIONS.md](DECISIONS.md) | Recorded decisions and their reasons (D001 to D031) |
| [DEVELOPMENT.md](DEVELOPMENT.md) | Local setup, commands, automated test results and requirement coverage |
| [MANUAL_REVIEW.md](MANUAL_REVIEW.md) | Manual interface checks, including the checks in production |
| [DEPLOYMENT.md](DEPLOYMENT.md) | FEUP publication procedures and their execution record |
| [DELIVERY.md](DELIVERY.md) | Elements for the assessment: URL, accounts, data model, features, screens |
| [CLAUDE.md](CLAUDE.md) | Instructions for the coding agent used during development |

## Known limitations and current status

| Item | Status |
|---|---|
| Assignment 2 publication | Done on 2026-11-21 (DEPLOYMENT.md, "Execution record") |
| Assignment 3 publication | Done: migration 001 and the integration on 2026-12-17; migration 002 and `POST /api/v1/fault-reports` on 2026-12-21; official verification PASSED |
| Real fault report from PharmaFlow | Done: work order #11 for EQ-0001; maintenance workflow completed in production (MANUAL_REVIEW.md, P2 to P5) |
| End-to-end test (EQ-0001 available again in PharmaFlow) | Done: confirmed by the PharmaFlow developer (confirmation received on 2026-12-23; the check was made by the PharmaFlow developer, not by us) (MANUAL_REVIEW.md, P6) |

Limitations:
- The application is reachable only from the FEUP network or VPN.
- The PharmaFlow figures and the features started in PharmaFlow need
  PharmaFlow to be online (DELIVERY.md, section 5). PharmaFlow does not
  report Radiology (`RAD`), shown as "Not reported by PharmaFlow".
- The demonstration passwords are kept by decision (D031); a rotation
  procedure is available (DEPLOYMENT.md).
- The demonstration activity must not be reset, and the backups and
  keys must not be cleaned up, before the assessment is over
  (DEPLOYMENT.md, "Demonstration activity reset" and phase 8).
- The local setup was verified on Windows 11 only.

## Credentials

Real passwords, API keys and database credentials are never committed:
they belong in the ignored private configuration files, and every example
in this repository uses fictional values. On 2026-12-22 the two
production API keys were compared with the whole Git history, by SHA-256
hashes only, and were not found in it (DEPLOYMENT.md, "Execution
record").
