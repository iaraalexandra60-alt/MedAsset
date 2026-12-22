# MedAsset

MedAsset is a web application for managing medical equipment in small
and medium-sized private hospitals. Healthcare professionals report
equipment faults, clinical engineering managers coordinate corrective
maintenance and approve return to service, and maintenance technicians
record their interventions.

It is an academic MVP for the Information Systems Architecture course
at FEUP, built with PHP and PostgreSQL.

**Current stage (2026-12-21):** Assignment 3 is complete and published
on gnomo (branch `assignment-3`, migration 002): the maintenance
workflow of Assignment 2 and the PharmaFlow integration
(`GET /api/v1/equipment`, `POST /api/v1/fault-reports`, and the dashboard
section that uses PharmaFlow's `GET /api/v1/equipment-demand`). Automated
verification: 632 PHPUnit tests and 3384 assertions on PHP 8.5 and 8.3,
and 69 checks of the deployment scripts (see "Current results"). A real
fault report from PharmaFlow and the full maintenance workflow were
checked in production (MANUAL_REVIEW.md). Pending: PharmaFlow's
confirmation that EQ-0001 is shown as available again on its side.

## Quick guide for the assessment

1. **Branch.** Use `assignment-3`: it contains the final version of
   Assignment 3 (the branch named `main` holds an earlier state).
2. **Published application.** `https://gnomo.fe.up.pt/~<user>/medasset/`,
   where `<user>` is the FEUP username given in the delivery report.
   It opens only from the FEUP network or with the FEUP VPN. The
   demonstration accounts are listed in [DELIVERY.md](DELIVERY.md); their
   passwords are given in the delivery report, never in this repository.
   What to look at for each feature: [DELIVERY.md](DELIVERY.md),
   sections 4 and 6.
3. **Run it locally** (verified on Windows 11 with PHP 8.5 and 8.3 and
   PostgreSQL 18; other systems were not tested). Requirements: PHP 8.3
   or later with `pdo_pgsql` and `mbstring`, PostgreSQL, Git. Steps, in
   order:
   1. [Local databases](#local-databases): roles, databases and the
      private configuration files (`setup_local_databases.ps1` is a
      PowerShell script; on another system, run
      `database/setup/create_local_databases.sql` with `psql` as a
      superuser, with `MEDASSET_DEV_PASSWORD` and `MEDASSET_TEST_PASSWORD`
      set, and create `config/local.php` and `config/local.test.php`
      from the examples with the same passwords).
   2. [Database schema](#database-schema): test schema
      (`apply_test_schema.php`).
   3. [Development database and demonstration accounts](#development-database-and-demonstration-accounts):
      fictional data; the local passwords go to a private file.
   4. [Running the application locally](#running-the-application-locally):
      `php -S 127.0.0.1:8000 -t public`.
   5. [Test tool: PHPUnit](#test-tool-phpunit) (PHPUnit 13.4.7 needs
      PHP 8.4.1 or later; with PHP 8.3, PHPUnit 12.5) and
      [Automated tests](#automated-tests): `php tools/phpunit.phar`.
   6. Optional, Assignment 3 locally:
      [REST API](#rest-api-locally-assignment-3-d023) and the
      [simulated PharmaFlow](#pharmaflow-client-and-dashboard-demand-section-locally-assignment-3-d026-d027).
4. **Where to find the rest.** Requirements and acceptance criteria:
   [SPEC.md](SPEC.md); requirement-to-test mapping:
   [Requirement coverage](#requirement-coverage); latest results:
   [Current results](#current-results); manual checks:
   [MANUAL_REVIEW.md](MANUAL_REVIEW.md); publication and its record:
   [DEPLOYMENT.md](DEPLOYMENT.md); decisions:
   [DECISIONS.md](DECISIONS.md); integration contracts:
   [API.md](API.md); open items:
   [Status of the delivery items](#status-of-the-delivery-items).

The test evidence named `MedAsset_entrega\test-evidence\...` in this
README is kept by the developer outside the repository; it is not part
of the repository.

## Project documents

| Document | Content |
|---|---|
| [SPEC.md](SPEC.md) | Scope, user stories, acceptance criteria, workflow rules and permission matrix. |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Technical structure, locking procedure, security, testing and environment requirements. |
| [DECISIONS.md](DECISIONS.md) | Recorded decisions and their reasons. |
| [CLAUDE.md](CLAUDE.md) | Instructions for the coding agent. |
| [DEPLOYMENT.md](DEPLOYMENT.md) | Step-by-step FEUP deployment guide with exact folders, file paths, the temporary diagnostic page (`deploy/feup_diagnostic.php`) and the checks, with the execution record (Assignment 2 on 2026-11-21; Assignment 3 on 2026-12-17; migration 002 on 2026-12-21). |
| [API.md](API.md) | PharmaFlow integration (Assignment 3): agreed decisions and endpoint contracts. |
| [MANUAL_REVIEW.md](MANUAL_REVIEW.md) | Manual interface checks per screen (SPEC.md section 10.2): action, expected result, automated evidence, observed result and status. |

## Verified setup

This section lists only steps that have been executed and checked.
Recorded on 2026-11-17 on Windows 11.

### Local tools

| Check | Command | Observed result |
|---|---|---|
| PHP version | `php -v` | PHP 8.5.12 (CLI, NTS, x64) |
| PHP configuration file | `php --ini` | `C:\tools\php\php.ini` loaded |
| PDO PostgreSQL driver | `php -r "print_r(PDO::getAvailableDrivers());"` | `pgsql` listed |
| mbstring extension | `php -r "var_dump(extension_loaded('mbstring'));"` | `bool(true)` (enabled on 2026-11-18, see below) |
| PostgreSQL service | `Get-Service *postgres*` (PowerShell) | `postgresql-x64-18` running |
| PostgreSQL port | `Test-NetConnection 127.0.0.1 -Port 5432` (PowerShell) | Port accepts connections |
| psql client | `& "C:\Program Files\PostgreSQL\18\bin\psql.exe" --version` | psql 18.7 |
| Git | `git --version` | git 2.56.1.windows.1 |

The `php -r` checks were verified in Git Bash. Windows PowerShell 5.1
can alter the inner quotes of `php -r` commands.

The developer also verified a local `psql` connection to the
PostgreSQL server. The agent did not re-run that check.

`psql` is not on the PATH in the PowerShell session checked, so the
full path is used above.

The available `pgsql` driver only shows that PHP can communicate
with PostgreSQL. It does not prove that the application can connect
to its databases.

### Version control

The branch `assignment-3` contains the final version of Assignment 3. It
is the branch to consider for the assessment and the version published
on gnomo. The branch named `main` holds an earlier state of the project
and is kept unchanged.

Private configuration is excluded by [.gitignore](.gitignore).
The ignore rules were verified with `git check-ignore`:

| Path | Status |
|---|---|
| `config/local.php` | Ignored |
| `config/local.test.php` | Ignored |
| `config/local.demo-accounts.txt` (demonstration passwords) | Ignored (rule `config/local*`) |
| `.env`, `.env.*` | Ignored |
| `*.log`, `logs/` | Ignored |
| `.phpunit.cache/`, `.phpunit.result.cache` | Ignored |
| `*.phar`, `*.phar.asc` (for example, `tools/phpunit.phar` and its signature) | Ignored |
| `config/local.example.php` | Eligible for version control |
| `config/local.test.example.php` | Eligible for version control |
| `.env.example` | Eligible for version control |

Example files must contain fictional placeholder values only.

### Local databases

Verified on 2026-11-17 with PostgreSQL 18.7.

| Environment | Database | Role | Private configuration |
|---|---|---|---|
| Development | `medasset_dev` | `medasset_app` | `config/local.php` |
| Test | `medasset_test` | `medasset_test_app` | `config/local.test.php` |

Setup files in [database/setup/](database/setup/):

| File | Purpose |
|---|---|
| `create_local_databases.sql` | Creates missing roles and databases. Existing ones are preserved unchanged. |
| `setup_local_databases.ps1` | Asks for the PostgreSQL superuser password (hidden input), generates random passwords for new roles, writes the private configuration files and runs the SQL script. |
| `check_connection.php` | Verifies the PDO connection and the separation between environments. |

#### 1. Create the roles, databases and private configuration

Run from the project root in a **PowerShell** terminal. Type the
command rather than pasting it if the prompt changes to `>>`.

```powershell
powershell -ExecutionPolicy Bypass -File .\database\setup\setup_local_databases.ps1
```

When prompted, type the PostgreSQL superuser password. Nothing is
shown while typing. The script:

- Reports which roles, databases and configuration files exist.
- For each missing role, generates a random password and writes it
  to the private configuration file created from the matching
  example. If the configuration file already exists, its password
  is reused. Passwords are never displayed.
- Creates each role with `LOGIN` and without superuser,
  database creation, role creation, replication or RLS bypass
  privileges.
- Creates each database with UTF-8 encoding, owned by its own role,
  and revokes the default `PUBLIC` privileges, so only that role
  (and superusers) can connect.

Existing roles, databases and configuration files are not modified.
If a role already exists without a configuration file, create the
file manually from the example with that role's existing password.

The script finishes with `Setup finished`.

#### 2. Verify the PDO connection

```powershell
php database/setup/check_connection.php
```

Observed result: `All checks passed.` (exit code 0), with 12 checks:

| Check | Development | Test |
|---|---|---|
| PDO connection | Passed | Passed |
| Database actually used | `medasset_dev` | `medasset_test` |
| User actually used | `medasset_app` | `medasset_test_app` |
| No superuser or administrative role attributes | Passed | Passed |
| Can create tables in schema `public` of its own database | Passed | Passed |
| Connection to the other environment's database refused (no `CONNECT` privilege) | Passed | Passed |

Database privileges observed after setup:

| Database | Owner | Access control list |
|---|---|---|
| `medasset_dev` | `medasset_app` | `{medasset_app=CTc/medasset_app}` |
| `medasset_test` | `medasset_test_app` | `{medasset_test_app=CTc/medasset_test_app}` |

`CTc` means create, temporary tables and connect. No privileges are
granted to `PUBLIC`.

Known limitation: both roles can still connect to the default
`postgres` maintenance database, because `PUBLIC` keeps its default
`CONNECT` privilege there. That database holds no MedAsset data, and
the setup does not change existing server resources.

### PHP mbstring extension

Verified on 2026-11-18. PHPUnit requires `mbstring`, and the project
uses it for text validation.

1. Back up the loaded `php.ini` (shown by `php --ini`) without
   overwriting earlier copies. Here: `C:\tools\php\php.ini` was
   copied to `C:\tools\php\php.ini.bak-2026-11-18`.
2. Change `;extension=mbstring` to `extension=mbstring`.
3. Check: `php -r "var_dump(extension_loaded('mbstring'));"` prints
   `bool(true)`.

Observed result: the only difference from the backup is that line.

### Test tool: PHPUnit

Verified on 2026-11-18.

| Item | Value |
|---|---|
| Version (pinned) | PHPUnit 13.4.7 |
| Source | `https://phar.phpunit.de/phpunit-13.4.7.phar` and `.phar.asc` (official PHAR distribution) |
| Requirements | PHP >= 8.4.1; extensions `dom`, `filter`, `json`, `libxml`, `mbstring`, `xmlwriter` (from `composer.json` at tag 13.4.7). All loaded locally. |
| Local path | `tools/phpunit.phar` (ignored by Git) |
| Signing key | `D840 6D0D 8294 7747 2937 7831 4AA3 9408 6372 C20A` (Sebastian Bergmann). The official PHPUnit 13.4 documentation lists key ID `0x4AA394086372C20A`. |
| SHA-256 of `phpunit.phar` | `da5986f40f1408a175421587fdbf9339713b29cf7c9abeef395ee0f78ebc1a49` |

#### 1. Download

From the project root (Git Bash):

```bash
mkdir -p tools
curl -sSfL -o tools/phpunit.phar https://phar.phpunit.de/phpunit-13.4.7.phar
curl -sSfL -o tools/phpunit.phar.asc https://phar.phpunit.de/phpunit-13.4.7.phar.asc
```

#### 2. Verify authenticity

GnuPG is included with Git for Windows (Git Bash).

```bash
gpg --keyserver hkps://keys.openpgp.org --recv-keys D8406D0D82947747293778314AA394086372C20A
gpg --verify tools/phpunit.phar.asc tools/phpunit.phar
sha256sum tools/phpunit.phar
```

Observed result: `Good signature from "Sebastian Bergmann
<sb@sebastian-bergmann.de>"`, primary key fingerprint as above, and
the SHA-256 shown in the table. GnuPG also warns that the key is not
certified with a trusted signature. This is expected: the key was
matched to the key ID published in the official documentation.

#### 3. Check the installation

```bash
php tools/phpunit.phar --version
```

Observed result: `PHPUnit 13.4.7 by Sebastian Bergmann and contributors.`

## Database schema

The schema is defined in [database/schema.sql](database/schema.sql)
(tables `schema_migrations`, `departments`, `users`, `equipment`,
`fault_reports`, `work_orders`). See ARCHITECTURE.md sections 5.2 and
5.3 and DECISIONS.md D012 and D022.

Applied to `medasset_test` (below) and to `medasset_dev` (see
"Development database and demonstration accounts").

```bash
php database/setup/apply_test_schema.php
```

The script checks that `config/local.test.php` targets the test
environment before connecting, confirms the effective database and
user, and then:
- applies the schema in one transaction when none of the tables exist;
- changes nothing when all tables exist;
- stops without changes when only some tables exist.

It never drops or recreates tables.

Observed results (2026-11-18, Git Bash):

| Run | Output |
|---|---|
| First | `Connected to medasset_test as medasset_test_app.` / `Schema applied: users, equipment, fault_reports, work_orders.` (exit code 0) |
| Second | `Connected to medasset_test as medasset_test_app.` / `All schema tables already exist. No changes made.` (exit code 0) |

Re-run on 2026-11-19 after the script started using the shared
`database/setup/schema_setup.php` (which also compares the existing
columns with the expected ones): `All schema tables already exist. No changes made.`

### REST API locally (Assignment 3, D023)

The API needs a key in the private configuration
(`'api' => ['keys' => [...]]`, see `config/local.example.php`); without a
usable key it answers `503 service_unavailable`. With the local server
running (`php -S 127.0.0.1:8000 -t public`):

```bash
curl -s -H "X-API-Key: <your local key>" http://127.0.0.1:8000/api.php/v1/status
```

Expected: `{"status":"ok","api_version":"v1"}`. The automated tests use
their own fictional key and need no configuration.

### PharmaFlow client and dashboard demand section locally (Assignment 3, D026, D027)

The "Infusion pump demand" section is the last section of
the dashboard (managers only). It follows the contract agreed with
PharmaFlow (API.md section 5). Without a `'pharmaflow'` section in
`config/local.php` it shows "The connection to PharmaFlow is not
configured." and the MedAsset pump counts; no request is made. The real
PharmaFlow API cannot be reached from the development machine, so local
checks use the **simulated** PharmaFlow of the tests. Its numbers are
not real PharmaFlow data, and the dashboard says so ("Simulated
PharmaFlow data, for testing only.").

From the project root, in Git Bash:

1. Add to `config/local.php` (private file, not committed), inside the
   returned array:

   ```php
   'pharmaflow' => [
       'base_url' => 'http://127.0.0.1:8090/pharmaflow/public/api/v1',
       'api_key' => 'local-fictional-pharmaflow-key-0123456789abcdef',
   ],
   ```

2. Choose the simulated answer (this also creates the folder, outside
   the repository):

   ```bash
   php tests/Support/fake_pharmaflow_scenario.php ../medasset-fake-pharmaflow example
   ```

   Without a scenario name it lists them: `example` (the example sent by
   PharmaFlow), `warning`, `none`, `unknown`, `invalid`, `unavailable`,
   `slow`.

3. Terminal 1, start the simulated PharmaFlow (fictional key):

   ```bash
   FAKE_PHARMAFLOW_STATE_DIR=../medasset-fake-pharmaflow FAKE_PHARMAFLOW_KEY=local-fictional-pharmaflow-key-0123456789abcdef php -S 127.0.0.1:8090 -t tests/Support tests/Support/fake_pharmaflow.php
   ```

4. Terminal 2, start MedAsset: `php -S 127.0.0.1:8000 -t public`.

5. Open `http://127.0.0.1:8000`, sign in as `demo.manager1` (password in
   `config/local.demo-accounts.txt`) and open the dashboard. Run the
   command of step 2 with another scenario and reload the page to see
   it.

Expected with the development data (checked on 2026-12-17, see
"Results"):

| Scenario | Expected in the section |
|---|---|
| `example` | Cardiology 1 of 1, 0, 0; Emergency Department 1 of 1, 0, 0; Intensive Care Unit 2 of 2, 2 open, 1 urgent; Oncology 2 of 2, 1, 0; Radiology 0 of 0, "Not reported by PharmaFlow". No warning |
| `warning` | Radiology 0 of 0, 2 open, 1 urgent, "No operational pump", and the warning "Radiology: 2 open orders (1 urgent)"; Oncology now 0 |
| `none` | 0 in every department except Radiology ("Not reported by PharmaFlow") |
| `unknown` | Below the table: "PharmaFlow codes not in MedAsset (not shown): NEU." |
| `invalid` | "PharmaFlow sent a response that MedAsset could not read." and "Not available" in every row |
| `unavailable` | "PharmaFlow answered with an error." and "Not available" in every row; pump counts still shown |
| `slow` | After about 3 seconds: "PharmaFlow did not answer within 3 seconds." |
| Stop terminal 1 (Ctrl+C) | "PharmaFlow could not be reached." |
| Change one character of `api_key` in `config/local.php` | "PharmaFlow did not accept the MedAsset API key." |
| Sign in as `demo.nurse` or a technician | The dashboard is refused (403), as before |

The other dashboard sections are unchanged, and the list of medications
sent by PharmaFlow is not shown.

Afterwards, **remove the `'pharmaflow'` section from `config/local.php`**,
stop both terminals and delete `../medasset-fake-pharmaflow`. The private
PHP log (terminal 2) shows one `MedAsset integration failure` line per
failure, without the address or the key.

### Migration 001 (Assignment 3, D022)

A database in the Assignment 2 structure is converted with:

```bash
php database/setup/migrate_database.php --environment=test --dry-run
php database/setup/migrate_database.php --environment=test
```

`--environment` is required (`test`, `development` or `production`).
`--dry-run` runs the migration and rolls it back. The setup scripts
(`apply_test_schema.php`, `setup_dev_database.php`,
`setup_production_database.php`) refuse the Assignment 2 structure and
point to this command.

Observed on `medasset_test` (2026-12-15, PHP 8.3.36, Git Bash):

| Run | Output |
|---|---|
| Without `--environment` | Usage message, `No changes made.` (exit code 1) |
| `--dry-run` | `Structure before: assignment2.` / `Dry run: migration 001 would apply successfully. Rolled back; no changes made.` / `Structure after: assignment2.` (exit code 0) |
| Migration | `Structure before: assignment2.` / `Migration 001 applied: departments, department codes and equipment types.` / `Structure after: current.` (exit code 0) |
| Second run | `Structure before: current.` / `Already in the current structure. No changes made.` (exit code 0) |

`medasset_test` had no rows before and after.

`php database/setup/add_demo_equipment.php --environment=development`
(or `production`, with `--dry-run` first) adds the missing
demonstration equipment (EQ-0007 to EQ-0011) after the migration.

#### `medasset_dev` (2026-12-15)

| Step | Observed result |
|---|---|
| Identity (read-only) | `config/local.php` targets `medasset_dev` / `medasset_app`; effective connection the same; PostgreSQL 18.7; structure `assignment2`; 5 users, 6 equipment items, 6 fault reports, 6 work orders |
| Backup | `pg_dump` 18 (custom format, `--no-owner --no-privileges --schema=public`), kept outside Git in the private delivery folder with its SHA-256. A first restore test stopped on `CREATE SCHEMA public` (the target schema already existed) and changed nothing; after excluding that statement from the test restore only, the dump was restored into a temporary schema of `medasset_test`: the 4 tables identical row by row and the 4 identity sequences equal; temporary schema and SQL file removed |
| `--dry-run` | `would apply successfully`, structure still `assignment2` |
| Migration | `assignment2` -> `current` |
| `add_demo_equipment.php --dry-run` | `5 equipment item(s) would be created` |
| `add_demo_equipment.php` | `Equipment created: 5; equipment items in total: 11.`; second run: `Equipment created: 0` |
| Second migration run | `Already in the current structure. No changes made.` |
| Comparison with the state before | Users, fault reports and work orders identical (SHA-256 of all rows); the 6 original items keep ids, codes, names, locations, department names and availability; 5 departments; 6 infusion pumps (ICU 2, CARD 1, ED 1, ONC 2); no orphan rows |
| Application (built-in server, development environment, GET requests only) | Sign-in of `demo.manager1` and `demo.nurse`; inventory with 11 items (8 Available, 3 Unavailable); EQ-0010 details in Oncology; dashboard 8 / 3; work orders and a work order page with the department; nurse report form for EQ-0007; nurse refused on the dashboard (403); API `503 service_unavailable` (no local key); no PHP errors in the server log |

Full suite afterwards (PHP 8.3.36 + PHPUnit 12.5.44, test database):
`OK (410 tests, 2097 assertions)`, exit code 0.

State on 2026-12-15: the production database had not been migrated yet.
Current state: production was migrated to migration 001 on 2026-12-17
and to migration 002 on 2026-12-21, each time after a verified backup and
a restore rehearsal (DEPLOYMENT.md, "Execution record").

## Development database and demonstration accounts

```bash
php database/setup/setup_dev_database.php
```

The script:
- Checks that `config/local.php` targets `medasset_dev` with
  `medasset_app` before connecting, and confirms the effective
  connection identity.
- Applies the schema when no table exists, keeps it when compatible,
  and stops without changes on partial tables or different columns.
- Creates the missing fictional accounts and equipment. Existing rows
  are never changed: repeated runs do not duplicate data or reset
  passwords.
- Generates a random password for each new account, stores only its
  `password_hash` (bcrypt) in the database, and appends the password to
  the private file `config/local.demo-accounts.txt`. Passwords are
  never printed.
- Creates one fictional fault report for `EQ-0003`, once, so the
  inventory shows an unavailable item.

Demonstration accounts (fictional; passwords only in
`config/local.demo-accounts.txt`):

| Username | Role |
|---|---|
| `demo.nurse` | Healthcare Professional |
| `demo.manager1`, `demo.manager2` | Clinical Engineering Manager |
| `demo.technician1`, `demo.technician2` | Maintenance Technician |

`config/local.demo-accounts.txt` is ignored by Git (verified with
`git check-ignore`). If it is lost, the script cannot recover the
passwords of existing accounts and does not reset them.

Observed results (2026-11-19, Git Bash):

| Run | Output |
|---|---|
| Before the first run (read-only check) | `medasset_dev` / `medasset_app`, 0 user objects. |
| First | `Schema applied.`, 5 accounts created, 6 equipment items created, credentials written to the private file, demonstration fault report created (exit code 0). |
| Second | Schema present and compatible, every account `kept, password unchanged`, 0 equipment created, demonstration report kept (exit code 0). |
| Credential check (values not displayed) | 5 lines in the private file; each password verifies against the stored bcrypt hash and the role matches. Database: 5 users, 6 equipment items, 1 fault report, 1 work order. |

On this Windows setup the `config` folder has the read-only attribute,
which makes PHP's `is_writable()` return false although files can be
created there. The script therefore checks by creating and removing a
probe file.

## Running the application locally

From the project root, with `public/` as the web root (verified in Git
Bash on 2026-11-19):

```bash
php -S 127.0.0.1:8000 -t public
```

Open `http://127.0.0.1:8000/` and sign in with a demonstration account.
`MEDASSET_ENV` must not be set (development, `medasset_dev`). The HTTP
tests start their own server with `MEDASSET_ENV=test`.

HTTP checks against the running development server (2026-11-19):

| Request | Observed result |
|---|---|
| `GET /` | 200, sign-in form |
| `GET index.php?page=inventory` without session | 303 to `index.php?page=login` |
| `GET assets/app.css` | 200, `text/css` |
| Sign-in with a wrong password | 401, generic message |
| Sign-in as `demo.nurse`, `demo.manager2`, `demo.technician1` | 303; inventory 200 with the correct role label; EQ-0001 to EQ-0006 listed, EQ-0003 Unavailable, the others Available |
| Sign-out | 303; the inventory then redirects to sign-in |
| Server log | No demonstration password, `PDOException` or `SQLSTATE`. |

Equipment details and fault reporting, GET requests only so that no
data was created (2026-11-19):

| Request | Observed result |
|---|---|
| `demo.nurse`: details of EQ-0001 | 200; Available; "Report fault" link; empty history message |
| `demo.nurse`: details of EQ-0003 | 200; Unavailable; "Equipment already reported — maintenance pending"; history with the demonstration report and its "Open" work order |
| `demo.nurse`: report form for EQ-0001 / EQ-0003 | 200 with the form / 200 without the form, with the explanation |
| `demo.manager1`: details of EQ-0003; report form | 200 without "Report fault"; 403 |
| Missing equipment | 404 |
| `medasset_dev` row counts before and after | Unchanged: users 5, equipment 6, fault reports 1, work orders 1 |

Local addresses (development server):
- Sign-in and inventory: `http://127.0.0.1:8000/`
- Equipment details: `http://127.0.0.1:8000/index.php?page=equipment&id=<id>` (open them from the inventory)
- Fault reporting: the "Report fault" button on the details of an available item (Healthcare Professional only)
- Work orders: `http://127.0.0.1:8000/index.php?page=work-orders` (managers: all work orders; technicians: "My Work Orders")
- Dashboard (managers only): `http://127.0.0.1:8000/index.php?page=dashboard`

Dashboard on the development server, GET requests only (2026-11-19,
first check): `demo.manager2` got 200 with Available 4, Unavailable 2,
Open 2, Ongoing 0 and "—" for the three indicators; `demo.nurse` and
`demo.technician2` got 403. At that moment work order #2 (created by
the developer in the browser) was still open.

Current state, read-only check after the developer's manual workflow
(2026-11-19): work order #1 (EQ-0003) open; work order #2 (EQ-0001)
completed and approved. Computed directly and through `GET
index.php?page=dashboard` as `demo.manager1`, with the same result:
Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA "0 h 03 min",
mean downtime "0 h 06 min", record completeness "100%", recent reports
#2 and #1. Check of the durations from the stored timestamps (UTC):
assignment 01:07:25 − report 01:04:55 = 2 min 30 s, rounded to 3 min;
approval 01:10:32 − report = 5 min 37 s, rounded to 6 min. Row counts
were unchanged by the check.

### Manual check performed by the developer (not by the agent)

On 2026-11-19 the developer ran the main workflow in a browser on
`medasset_dev`, signing out between accounts:

| Step | Account | Observed by the developer |
|---|---|---|
| 1 | `demo.nurse` | Created fault report #2 and work order #2 for EQ-0001. |
| 2 | `demo.manager1` | Assigned the work order to Carlos Pinto. |
| 3 | `demo.technician1` | Started and completed the intervention with corrective actions. |
| 4 | — | The work order showed "Completed" with "Awaiting approval". |
| 5 | `demo.manager2` (Marta Lopes) | Approved return to service. |
| 6 | — | EQ-0001 showed Available again; the history kept the report, assignment, start, corrective actions, completion and approval. |

The stored data matches this record (read-only check by the agent):
work order #2 assigned to Carlos Pinto by Rui Matos, started,
completed with corrective actions and approved by Marta Lopes.

The developer also checked the dashboard visually in the browser on
2026-11-19: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA
"0 h 03 min", mean downtime "0 h 06 min", record completeness "100%",
recent reports in the order #2, #1. These match the agent's read-only
check above. The first dashboard numbers reported by the agent (Available
4, Unavailable 2, Open 2) were read before the developer had completed
this workflow.

### Manual checks reported by the developer on 2026-11-21

The developer reported further browser checks on `medasset_dev`; the
detailed record per check is in [MANUAL_REVIEW.md](MANUAL_REVIEW.md).
Summary of the 32 checks: 32 Done.

- Done: sign-in, wrong password and sign-out with the keyboard (S1–S3);
  inventory and details (E1, E2); new report #3 on EQ-0001 after the
  approval of #2, reload without resubmission and the pending explanation
  (R1, R3, R4); the corrected R5 retested on EQ-0005; assignment of #3 with
  the keyboard and the required technician field (W1, W2); start,
  completion and approval of #3 (W3, W5); empty task list (W7); all six
  access refusals (A1–A6); dashboard after approving #3 (D1: Available 5,
  Unavailable 1, Open 1, Ongoing 0, MTTA 4 min, downtime 7 min, 100%; the
  averages were not compared with the stored timestamps in that session).
- Completed later the same day (first reported as partial): desktop and
  375 px presentation, keyboard navigation with visible focus and 200%
  zoom on every screen of the checklist (G1, G2, G4); navigation for the
  three roles (N1); the empty history message (E3); the link from the
  not-found page to the inventory (E4); blank description and blank
  corrective actions rejected with the spaces kept in the field, the work
  order staying "In progress" (R2, W4).
- Second approval of work order #4 (W6): "Return to service has already
  been approved." and the first approval (Rui Matos and its time) kept;
  the stored data matches (read-only check by the agent).
- Contrast (G3), measured by the developer: Available 6.77:1,
  Unavailable 7.43:1, Return to service approved 6.77:1, normal text
  14.75:1, blue link 6.66:1, blue button text 6.66:1, error message
  7.43:1; the remaining elements confirmed above 4.5:1 without exact
  values.
- Mockups (M1): Assignment 1 PDF pages 7–10 (kept outside the repository)
  compared with the application; the differences were recorded in
  MANUAL_REVIEW.md and accepted, and the current interface is kept (D016).

Work order screens on the development server, GET requests only
(2026-11-19): `demo.manager1` sees the list with work order #1 and the
assignment form (200); `demo.technician1` sees an empty task list and
gets 403 on work order #1, which is not assigned to them;
`demo.nurse` gets 403 on both. The navigation shows "Work Orders" for
managers, "My Work Orders" for technicians and only the inventory for
healthcare professionals. `medasset_dev` row counts were unchanged.

**Not verified by the agent:** the visual result in a browser (no
browser was available to the agent), keyboard use and focus, contrast,
and phone-sized layout. These were checked by the developer and are
recorded separately in MANUAL_REVIEW.md.

## Automated tests

### Organization

| Path | Content |
|---|---|
| `phpunit.xml` | PHPUnit configuration: `Unit`, `Integration` and `Http` test suites, strict failure on warnings, notices, deprecations and risky tests. |
| `tests/bootstrap.php` | Loads the shared code (no Composer autoloader). |
| `tests/Support/test_database.php` | Opens the test database connection after checking that `config/local.test.php` targets `medasset_test` with `medasset_test_app`. It refuses any other database, including `medasset_dev`, before connecting. |
| `tests/Unit/` | Tests without a database connection. |
| `tests/Integration/` | Tests that use the test database. |
| `tests/Http/` | Tests through real HTTP requests to the application on PHP's built-in server, started by `tests/Support/HttpServer.php` with `MEDASSET_ENV=test` (test database only). Each `HttpClient` has its own cookies, so each one is a separate session. |
| `tests/Support/FakePharmaFlow.php`, `tests/Support/fake_pharmaflow.php`, `tests/Support/fake_pharmaflow_scenario.php` | A **simulated** PharmaFlow API for tests and manual checks only (D026, D027; the scenario script chooses its answer for a manual check): a second built-in server whose answer (status, body, delay, redirect) each test chooses, and which records the requests it receives (never the key). The application reaches it only in the `test` environment, through `MEDASSET_TEST_PHARMAFLOW_URL` and `MEDASSET_TEST_PHARMAFLOW_KEY`. |

The shared connection code is in `src/data/database.php`
(`load_database_config()` and `connect_database()`).

### Commands

Run from the project root (verified in Git Bash on 2026-11-18):

```bash
php tools/phpunit.phar                          # all suites
php tools/phpunit.phar --testsuite Unit         # no database needed
php tools/phpunit.phar --testsuite Integration  # requires config/local.test.php and the test schema
php tools/phpunit.phar --testsuite Http         # starts its own server with MEDASSET_ENV=test
```

### Current results

Final validation for the Assignment 3 delivery (2026-12-21/22, Git Bash
and PowerShell, code of commit `3e86e3d`, equal to the published code):
PHP 8.5.12 + PHPUnit 13.4.7 and PHP 8.3.36 + PHPUnit 12.5.44, both
`OK (632 tests, 3384 assertions)`, exit code 0; `medasset_test` had no
rows afterwards. Deployment scripts with fictional data, 69 checks
PASSED: `deploy\test_deploy_002.ps1` 18, `deploy\test_deploy_scripts.ps1`
34, `deploy\test_rotate_demo_passwords.ps1` 17. Evidence:
`MedAsset_entrega\test-evidence\2026-12-21_final-documentation\`.

Demonstration password rotation prepared (2026-12-21, local, fictional
data, D031):
`deploy\test_rotate_demo_passwords.ps1` 17 checks PASSED;
`deploy\test_deploy_002.ps1` 18 and `deploy\test_deploy_scripts.ps1` 34
checks PASSED. Evidence:
`MedAsset_entrega\test-evidence\2026-12-21_demo-password-rotation\`.

Verification fix after the publication with migration 002 (2026-12-21,
local, fictional data): `deploy\test_deploy_002.ps1` 18 checks PASSED
(2 new checks of the publish/verify verdict) and
`deploy\test_deploy_scripts.ps1` 34 checks PASSED. Evidence:
`MedAsset_entrega\test-evidence\2026-12-21_verify-route-fix\`.

Final validation before the publication with migration 002 (2026-12-21,
Git Bash, code of commit `5015e97`): PHP 8.5.12 + PHPUnit 13.4.7 and
PHP 8.3.36 + PHPUnit 12.5.44, both `OK (632 tests, 3384 assertions)`,
exit code 0; `medasset_test` had no rows afterwards. Deployment script
tests with fictional data: `deploy\test_deploy_002.ps1` 16 checks
PASSED and `deploy\test_deploy_scripts.ps1` 34 checks PASSED, after the
UTF-8 console fix of `Invoke-GnomoScript` (DEPLOYMENT.md, 2026-12-21).
Evidence: `MedAsset_entrega\test-evidence\2026-12-21_final-publication-precheck\`.

UI improvements of the integration (2026-12-19, commit `c36eb70` and
the follow-up): regression tests only, as agreed: Unit and Integration
`OK (472 tests, 1665 assertions)` on PHP 8.5.12; dashboard, work order,
equipment and external report HTTP tests `OK (75 tests, 850 assertions)`
on PHP 8.5.12 and PHP 8.3.36. Visual check approved by the developer
(MANUAL_REVIEW.md U1, U2); automated checks on the preview U3 to U6
(phone-sized screen not checked in a browser). Full suite to run at the
final validation.

Manual check X1 (2026-12-19, developer, local, simulated data): the
whole external fault report flow in the browser passed (MANUAL_REVIEW.md
X1). The temporary environment was deleted; the development database is
unchanged (same snapshot as after its migration on 2026-12-18).

Assignment 3, `POST /api/v1/fault-reports` implemented locally with a
candidate contract (D029, not published; 2026-12-19, Git Bash): PHP
8.5.12 + PHPUnit 13.4.7 and PHP 8.3.36 + PHPUnit 12.5.44, both
`OK (630 tests, 3336 assertions)`, exit code 0; `medasset_test` had no
rows afterwards. New: `ExternalFaultReportHttpTest` (6, over HTTP:
report and work order shown to the manager with "nurse.icu03 (ICU) via
...", pump unavailable then back in service after approval, repeat
returns the original response, two simultaneous requests from separate
processes create one report, keys and clients, unknown equipment, wrong
department, invalid fields, invalid JSON, missing Idempotency-Key, 405,
413, 415); `ExternalFaultReportRulesTest` updated to the candidate
request. Evidence: `MedAsset_entrega\test-evidence\2026-12-19_external-fault-reporting-endpoint\`.

Full suite at commit `e8cc69c` (2026-12-18, Git Bash, clean tree):
PHP 8.5.12 + PHPUnit 13.4.7 and PHP 8.3.36 + PHPUnit 12.5.44, both
`OK (623 tests, 3157 assertions)`, exit code 0; `medasset_test` had no
rows afterwards. Evidence: `MedAsset_entrega\test-evidence\2026-12-18_full-suite-e8cc69c\`.
At that date production was unchanged (`migration_001`) and
POST `/api/v1/fault-reports` was not routed; both changed on 2026-12-21
(migration 002 applied and the endpoint published).

Assignment 3, migration 002 tooling (2026-12-18): development database
migrated with `deploy/migrate_development.ps1` (backup proven
restorable, every row and the Must have data unchanged: PASSED);
`deploy/test_deploy_002.ps1` 15 checks PASSED (migration_001 -> current
and rollback to migration_001 with fictional data); Must have tests
`OK (169 tests, 944 assertions)` on PHP 8.5.12 and 8.3.36. Nothing was
run on gnomo then; production stayed on `migration_001` until
2026-12-21, when migration 002 was applied (DEPLOYMENT.md).

Assignment 3, external fault reporting prepared locally (D028, not
routed, not published; 2026-12-17, Git Bash). Migration 002 applied to
the test database `medasset_test` (fictional data) and, on 2026-12-18,
to the development database.

New tests: `Migration002Test` (7: from the published Assignment 3
structure, every row and the features preserved, structure identical to
`schema.sql`, dry run, second run, refusals), `ExternalFaultReportTest`
(11: report and "open" work order, technical account that cannot sign
in, users unchanged, replay with the original result also after the
workflow and a new report, conflicts, other client, pending equipment,
department, client permission, invalid input),
`ExternalFaultReportConcurrencyTest` (3, independent processes and
connections: same key for different equipment, same request twice,
different keys for one equipment), `ExternalFaultReportRulesTest` (19),
`ApiClientPermissionHttpTest` (4), one new reset test. The timing test
of the dashboard now signs in before measuring (the bcrypt sign-in had
made it exceed 4 s on this computer, also with the previous code).

Assignment 3, read-only production pre-check `deploy/feup_a3_precheck.php`
(2026-12-17, Git Bash), DEPLOYMENT.md phase S. Tested only against
temporary schemas of `medasset_test` with fictional data; not run on the
server yet:

| Run | Result |
|---|---|
| PHP 8.3.36 + PHPUnit 12.5.44 | `OK (577 tests, 3005 assertions)`, exit code 0 |
| PHP 8.5.12 + PHPUnit 13.4.7 | `OK (577 tests, 3005 assertions)`, exit code 0 |

New tests: `ProductionPrecheckTest` (9: Assignment 2 structure
compatible, unknown departments and equipment names listed, agreement
with migration 001, missing or partial schema, no changes, invalid
schema names, name lists equal to migration 001, printed report without
connection details, usage message). After the runs, `medasset_test` had
no rows.

Assignment 3, agreed `GET /api/v1/equipment-demand` contract and the
"Urgent orders" column (2026-12-17, Git Bash). All PharmaFlow answers
were **simulated**; no request reached the real PharmaFlow (the FEUP
server name does not resolve from the development computer):

| Run | Result |
|---|---|
| PHP 8.3.36 + PHPUnit 12.5.44 | `OK (568 tests, 2976 assertions)`, exit code 0 |
| PHP 8.5.12 + PHPUnit 13.4.7 | `OK (568 tests, 2976 assertions)`, exit code 0 |
| Negative control (96 demand tests, file restored and compared byte by byte) | Shared departments not filled with zero: 5 failures. `urgent_orders` above `open_orders` accepted: 3 failures. `total_open_orders` not checked: 4 failures |
| Manual-style check with the development data (simulated PharmaFlow, `demo.manager1`, read-only) | Scenarios `example`, `warning` and `unavailable` gave the rows listed in the PharmaFlow section above |

Changed tests (+19): `EquipmentDemandContractTest` (35: the PharmaFlow
example, zero for shared departments, `RAD` not assumed zero, order of
the list, `code`, urgent and total checks), `PharmaFlowClientTest` (33),
`MedicationEquipmentDemandTest` (9, urgent figures),
`DashboardDemandHttpTest` (19: "Urgent orders" column, Radiology not
reported, medications not shown, `400`, `404`, urgent above open).
After the runs, `medasset_test` had no rows.

Assignment 3, PharmaFlow client and "Medication-related equipment
demand" with the provisional contract (2026-12-16, Git Bash). All PharmaFlow answers were
**simulated**; no request reached the real PharmaFlow:

| Run | Result |
|---|---|
| PHP 8.3.36 + PHPUnit 12.5.44 | `OK (549 tests, 2850 assertions)`, exit code 0 |
| PHP 8.5.12 + PHPUnit 13.4.7 | `OK (549 tests, 2850 assertions)`, exit code 0 |
| Negative control | Temporary changes, files restored afterwards (byte comparison). Run together: a department missing from the answer counted as zero, and negative, decimal or text counts accepted: 11 of 77 demand tests failed (4 and 7). Redirects: enabling only `follow_location` was not detected, because `max_redirects` 1 still blocked them (the second protection works); enabling both was detected by 2 tests |

New tests (102): `EquipmentDemandContractTest` (24, request and JSON
checks, no server), `PharmaFlowSettingsTest` (24, configuration, HTTPS
rule, key format, hidden key, request options, status line),
`PharmaFlowClientTest` (30, over HTTP against the simulated PharmaFlow:
valid answer for several departments in one request, key only in the
header, invalid key, error statuses, redirect not followed, invalid
JSON, missing fields, negative and invalid counts, wrong content type,
too large, 3-second timeout, no server, private log without key or
address), `MedicationEquipmentDemandTest` (8, with the test database:
operational pumps, zero orders, not reported, unknown codes, warnings,
failure), `DashboardDemandHttpTest` (15, dashboard over HTTP: display,
source, warnings, previous sections unchanged, unknown codes, failures,
timeout, warning removed after approval, other roles refused and
PharmaFlow not called), and one new test in `DashboardHttpTest` (no
configuration). After the runs, `medasset_test` had no rows.

Fixed during this work: on Windows, PHP can mark a stream read as
"timed out" although it returned data; the client now treats only an
empty read as a timeout. On PHP 8.3 for Windows, the simulated server is
started with paths relative to the project root, because absolute paths
with "Á" were not passed correctly to the server process.

Assignment 3, `GET /api/v1/equipment` with a provisional contract
(2026-12-16, Git Bash):

| Run | Result |
|---|---|
| PHP 8.3.36 + PHPUnit 12.5.44 | `OK (447 tests, 2407 assertions)`, exit code 0 |
| PHP 8.5.12 + PHPUnit 13.4.7 | `OK (447 tests, 2407 assertions)`, exit code 0 |
| Negative control | `available` forced to `true` in `equipment_response_body()`: 3 of 19 endpoint HTTP tests failed; file restored (same SHA-256) |

New tests: `ApiEquipmentFormatTest` (18, parameters and JSON shape, no
server) and `ApiEquipmentHttpTest` (19, over HTTP: filters, unknown
department and type, invalid parameters, empty departments, counts,
completed work orders awaiting approval, approved work orders, missing
or invalid key, method, JSON structure). After the runs, `medasset_test`
had no rows.

Assignment 3, API infrastructure and department equipment query
(2026-12-15, Git Bash):

| Run | Result |
|---|---|
| PHP 8.3.36 + PHPUnit 12.5.44 | `OK (410 tests, 2097 assertions)`, exit code 0 |
| PHP 8.5.12 + PHPUnit 13.4.7 | `OK (410 tests, 2097 assertions)`, exit code 0 |
| Query tests during development | One failure in a test expectation (items are ordered by code, so `TEST-icu-monitor-…` comes before `TEST-icu-pump-…`); expectation corrected |
| Negative control | The key check in `src/api/router.php` disabled: 8 of 24 API HTTP tests failed; file restored (same SHA-256) |

New tests: `ApiAuthTest` (13), `ApiHttpTest` (24), `DepartmentEquipmentQueryTest`
(12). Compared with the Assignment 2 baseline (322 tests), only the data
set "equipment without department" was replaced (see below). After the
runs, `medasset_test` had no rows.

Assignment 3, data model (2026-12-15, Git Bash, `medasset_test` migrated):

| Run | Result |
|---|---|
| Baseline before any Assignment 3 change, PHP 8.3.36 + PHPUnit 12.5.44 | `OK (322 tests, 1492 assertions)`, exit code 0 |
| First full run after the changes, PHP 8.3.36 | 10 failures, all in test expectations: HTTP tests expecting the old fixture department text `Test Department`, a fixed equipment count of 6 in the reset test, and three wrong SQLSTATE or data choices in the new department tests (`23001` for ON DELETE RESTRICT, `22001` for a code longer than `varchar(10)`, a duplicate-name case that also broke the code format). Expectations corrected; no application code changed |
| Second run, PHP 8.3.36 | 1 failure: a second fixed count of 6 in the reset test; corrected |
| Final run, PHP 8.3.36 + PHPUnit 12.5.44 | `OK (361 tests, 1625 assertions)`, exit code 0 |
| Final run, PHP 8.5.12 + PHPUnit 13.4.7 | `OK (361 tests, 1625 assertions)`, exit code 0 |
| Negative control | `location` changed to `varchar(120)` in `schema.sql`: the structure comparison test failed; file restored (same SHA-256) |

Compared with the baseline JUnit report, no test was removed: the data
set "equipment without department" became "equipment without department
code" plus "equipment without type"; 39 more tests in total
(MigrationTest 12, DepartmentAndEquipmentTypeTest 22, DemoEquipmentTest 4,
SchemaConstraintsTest +1). After the runs, `medasset_test` had no rows
and no temporary schemas.

Earlier result (Assignment 2): observed result of `php tools/phpunit.phar` (2026-11-22, Git Bash, after
the demonstration activity reset, D020): `OK (322 tests, 1492 assertions)`,
exit code 0. The same suite with
`tools/php83/php.exe tools/phpunit-12.phar` (PHP 8.3.36):
`OK (322 tests, 1492 assertions)`, exit code 0.

Checks of the reset (2026-11-22): negative control without
`RESTART IDENTITY` made the identifier test fail (restored); a simulation
of the command in a temporary copy (temporary schema in `medasset_test`,
local-database guard disabled only in the copy) showed usage without an
option, `--backup` without database changes, `--reset` with a new backup
and 5 accounts and 6 equipment kept, and a second `--reset` on empty
tables. The first simulation found two backups in the same second with
the same name (the reset stopped safely); a random suffix was added.

One earlier PHP 8.5.12 run on the same code was unusually slow (more than
10 minutes instead of about 2.5) and ended with 2 errors; the failing tests
were not captured, so the cause is not known. The probable cause is a
slow machine at that moment (time limits in HTTP or concurrency tests),
but this was not confirmed. The next two runs passed.

The implemented features are the workflow operations and derived
availability, plus sign-in, sign-out, the inventory, equipment details
with history, the fault reporting form, the work order screens and the
dashboard. The other tests check infrastructure and
database constraints.

| Test | Type | What it checks |
|---|---|---|
| `Unit/TestDatabaseGuardTest` (4 tests) | Infrastructure | Accepts the test configuration; rejects `medasset_dev` and the development user; the rejection message contains no password. No connection is opened. |
| `Integration/DatabaseConnectionTest` (5 tests) | Infrastructure | A simple query runs; the database actually used is `medasset_test`; the user is `medasset_test_app`; the session uses UTC and is read-only; a failed connection does not expose the password or user in its message. |
| `Integration/SchemaConstraintsTest` (54 tests) | Schema constraints | Accepts the four states, including completed with and without approval. Rejects missing foreign keys, a second work order for one report, duplicate username and equipment code, missing required fields, unknown roles and states, incomplete assignment and approval, corrective actions or completion data before completion, empty or whitespace-only text, and timestamps in the wrong order. Each rejection is checked by SQLSTATE and constraint name. |
| `Integration/FaultReportSubmissionTest` (24 tests) | Feature: fault report submission | Valid submission creates exactly one linked report and "open" work order; non-ASCII text accepted; unknown user, manager and technician rejected; missing equipment rejected; empty, whitespace-only, Unicode-whitespace and invalid UTF-8 descriptions rejected; each pending state (open, assigned, in progress, completed awaiting approval) blocks a new report; an approved work order allows a new report and stays unchanged; a repeated submission is rejected; a simulated work order failure leaves no orphan report. |
| `Integration/FaultReportConcurrencyTest` (1 test) | Feature: concurrent submission | Two submissions in separate processes and connections, with overlapping transactions on the same equipment: exactly one creates the report and work order, the other is rejected as "equipment unavailable". |
| `Integration/WorkOrderAssignmentTest` (15 tests) | Feature: work order assignment | Valid assignment records technician, manager, timestamp and "assigned" state together, with the timestamp not earlier than the report; the order appears in the technician's assigned work orders; unknown user, healthcare professional and technician rejected as assigning user; unknown user, healthcare professional and manager rejected as assignee; missing work order rejected; assigned, in progress, completed and approved orders rejected; repeated request and reassignment attempt keep the original assignment; assignment earlier than the report rejected. Every rejection leaves the work order unchanged. |
| `Integration/WorkOrderAssignmentConcurrencyTest` (1 test) | Feature: concurrent assignment | Two managers assign the same open work order to different technicians from separate processes and connections: exactly one succeeds, the other is rejected as "invalid state", and the stored technician, manager and timestamp all belong to the winner. |
| `Integration/WorkOrderInterventionTest` (32 tests) | Feature: start and completion | Start records "in progress" and `started_at` (not earlier than assignment); completion records the corrective actions (including additional problems), `completed_at` and "completed" without approval fields. Both reject an unknown user, a healthcare professional, a manager and another technician; a missing work order; invalid source states ("open" has no assigned technician and is rejected as not authorized); and timestamps earlier than the previous step. Completion rejects empty, whitespace-only, Unicode-whitespace and invalid UTF-8 corrective actions and returns the submitted text. Repeated requests keep the original timestamps and actions. Every rejection leaves the work order unchanged. |
| `Integration/WorkOrderInterventionConcurrencyTest` (2 tests) | Feature: concurrent start and completion | The same transition requested twice at once from separate processes: exactly one succeeds, the other is rejected as "invalid state", and the stored timestamp (and corrective actions) belong to the winner. |
| `Integration/WorkOrderApprovalTest` (11 tests) | Feature: return-to-service approval | Approval by the assigning manager and by a different manager records manager and `approved_at` together, keeps "completed" and all other fields, and makes the equipment Available. Rejects an unknown user, a healthcare professional and a technician; a missing work order; open, assigned and in-progress orders; approval earlier than completion. A repeated approval (same or other manager) is rejected as "already approved" and keeps the original manager and timestamp. Every rejection leaves the work order unchanged and the transaction rolled back. |
| `Integration/WorkOrderApprovalConcurrencyTest` (3 tests) | Feature: concurrent approval | Two simultaneous approvals: exactly one succeeds, the stored manager and timestamp belong to the winner. Approval versus a new report on the shared equipment lock, in both orders: if the report gets the lock first it is rejected and the approval then succeeds; if the approval commits first, the following report is created. Never two pending work orders. |
| `Integration/EquipmentAvailabilityTest` (7 tests) | Feature: derived availability | Available without work orders; Unavailable for open, assigned, in-progress and completed-awaiting-approval orders; Available after approval; no availability for missing equipment. |
| `Unit/PermissionsTest` (2 tests) | Permissions | All three roles can view the inventory; unknown roles and permissions are denied. |
| `Unit/WebEnvironmentTest` (20 tests) | Infrastructure | The environment defaults to development, accepts development, test and production, and rejects other values; the private file `config/local.environment.php` selects it when `MEDASSET_ENV` is not set, the variable takes precedence, and invalid file values are rejected. Development and test require their own database; production requires `'environment' => 'production'` and its own `db.schema`, and rejects `medasset_dev`, `medasset_test`, a missing schema and `public`. The configured private log file is used only when its folder exists. |
| `Unit/SessionPathTest` (4 tests) | Infrastructure | The session cookie path is the folder of the entry point: `/`, `/~user/medasset/`, `/medasset/`; `/` without `SCRIPT_NAME`. |
| `Unit/DatabaseSchemaConfigTest` (10 tests) | Infrastructure (D019) | A configuration without `db.schema` is still accepted; a valid schema is kept and quoted; empty, uppercase, quoted, spaced, digit-first, `pg_`-prefixed, too long and non-string names are rejected. No connection. |
| `Integration/ProductionSchemaTest` (8 tests) | Setup (D019) | The schema is created owned by the current account without privileges for PUBLIC (privileges granted to PUBLIC are revoked; a second run changes nothing); `public` is refused; checks look only in the configured schema (an empty schema is reported as empty although `public` has the tables); `schema.sql` is applied only in the schema, all tables owned by the account, idempotent; partial tables stop without changes; a connection with `db.schema` has `search_path` = the schema only, demonstration data lands there, and a missing table raises `42P01` instead of reading `public`. Temporary schemas with random names in `medasset_test`, dropped afterwards; the `public` row counts are checked unchanged. |
| `Integration/DemoActivityResetTest` (6 tests) | Setup (D020) | The export holds only fault report and work order columns (no password or hash); the backup is a new file, mode 600 on Linux, never overwritten; the reset deletes every report and work order and keeps the accounts, password hashes and equipment byte for byte; every item becomes Available and the dashboard has no history (counts 0, indicators null); identifiers restart (the next report and work order are number 1); `public` is refused; a table referencing `work_orders` stops the reset without changes. Temporary schemas in `medasset_test`; `public` row counts checked unchanged. |
| `Integration/DemoDataTest` (2 tests) | Setup | Shared demonstration data: missing accounts and equipment created once, a second run creates nothing, only password hashes stored and verifiable; the credentials file has one header and one line per new account. Rolled-back transaction on `medasset_test`. |
| `Http/SubfolderDeploymentHttpTest` (2 tests) | HTTP: server layout | Only `index.php`, `assets/` and `app_root.php` in a `medasset/` subfolder: sign-in and inventory work, the session cookie path is `/medasset/` and redirects stay in the subfolder; a missing private folder gives a generic 500 page without paths and a fixed log line. Uses `medasset_test`. |
| `Http/AuthenticationHttpTest` (15 tests) | HTTP: authentication | Sign-in page with CSRF token, HttpOnly and SameSite=Lax session cookie (no Secure flag on plain HTTP) and security headers; inventory redirects without session; forged session ids are not accepted; valid sign-in changes the session id and shows the user; wrong password and unknown user get the same generic message without internal details and no session; sign-in without, with a wrong, or with another session's CSRF token is rejected even with valid credentials; submitted `user_id`, `role` or `username` parameters do not change the identity; HTTP parameters and headers cannot select the environment; sign-out without CSRF token or with GET is rejected; sign-out removes the cookie and the old session id no longer works; routes outside the allowlist return 404. |
| `Http/EquipmentDetailHttpTest` (11 tests) | HTTP: equipment details and history | Each role sees code, department, location, derived availability and the history (newest first) with reporter, technician, managers, corrective actions and Lisbon times; two completed work orders show the same "Completed" state with "Awaiting approval" or "Return to service approved"; "Report fault" only for Healthcare Professionals on available equipment, the pending message otherwise; empty history message; missing or invalid ids return 404; authentication required; HTML in descriptions and corrective actions is escaped. |
| `Http/FaultReportHttpTest` (17 tests) | HTTP: fault reporting | A submission blocked because the equipment became unavailable (second tab of the same form, stale form or second report) keeps the form with the entered text (HTML-escaped), shows one explanation and disables "Submit report"; a forced resubmission is still rejected (409) and creates nothing. |
| `Http/FaultReportHttpTest` (continued) | HTTP: fault reporting | Sign-in → inventory → details → form → submit → 303 → confirmation with the report and work order ids; exactly one linked report and "open" work order; reloading the confirmation creates nothing; details and inventory then show Unavailable. Managers and technicians get 403 on the form and on direct POST; unauthenticated requests are redirected; the reporter comes from the session, not from submitted ids; the confirmation is only shown to the reporter; invalid CSRF token (400), missing equipment (404) and invalid descriptions (422) create nothing and keep the description; a second report (409) and a stale form submitted after another report are rejected with the pending explanation; HTML in the description is stored as text and shown escaped. |
| `Http/WorkOrderManagerHttpTest` (16 tests) | HTTP: manager work order screens | The list shows every work order with work order id, equipment code and name, state, assigned technician ("Not assigned" when none) and approval label; healthcare professionals get 403 on the list and details and see no work order link; missing or invalid ids return 404. Assignment offers only technicians, records the technician and the manager from the session, shows a one-time confirmation and no reassignment form; a repeated assignment (409), an assignee who is a healthcare professional, a manager or a missing user (422), a technician (403) and an invalid CSRF token (400) change nothing. A different manager approves: state stays "Completed", approver and Available shown; an approval sent from a page opened before another manager's approval returns 409 "already approved"; approval of open, assigned or in-progress orders (409) and by a technician (403) changes nothing. |
| `Http/WorkOrderTechnicianHttpTest` (14 tests) | HTTP: technician screens | "My Work Orders" lists only the user's work orders; empty list message; 403 on another technician's work order. Start records "In progress" with a one-time confirmation; a repeated start returns 409 and keeps the timestamp. Another technician (403), a manager and a healthcare professional (403) cannot start or complete. Completion records the corrective actions and shows "Awaiting approval" and Unavailable; empty or whitespace actions return 422, keep the text in the form and save no draft; an invalid CSRF token keeps the (escaped) text; a repeated completion returns 409 and keeps the original actions. |
| `Http/MaintenanceWorkflowHttpTest` (1 test) | HTTP: complete workflow (T08 criteria) | Five separate sessions (healthcare professional, two managers, two technicians) use only routes and forms, each with its own CSRF token: report → assign → start → complete → approval by the other manager. Availability shown on the details page: Available, Unavailable from the report until approval, Available after approval. The other technician gets 403; the task list shows the order only to the assigned technician; the report form is not offered while awaiting approval. After sign-out and sign-in the results are still shown. A later report is accepted and the history keeps the earlier report, corrective actions and approval. |
| `Unit/TechnicalFailureLoggingTest` (3 tests) | Technical failure logging | The log line has the operation, exception class, SQLSTATE and relative file and line; it never contains the exception message, even when the message holds form text, a password hash or a password; invalid SQLSTATE values and line breaks in the operation name are not written. |
| `Integration/FaultReportSubmissionTest`, `Integration/WorkOrderInterventionTest` (logging cases) | Technical failure logging | A simulated database failure while creating the work order, or while completing a work order, returns the generic message (and the corrective actions back to the form), saves nothing and writes one safe line without the database message or the user's text. Validation errors, access refusals and state conflicts write nothing to the log. |
| `Http/TechnicalFailureHttpTest` (1 test) | HTTP: unexpected failure | With an unsupported `MEDASSET_ENV`, a request that needs the database returns the generic 500 page without internal details, and the server log gets one safe line without the exception message. No database is used. |
| `Unit/DashboardFormattingTest` (13 tests) | Dashboard units | Durations in hours and minutes rounded to the nearest minute (including more than 24 h), percentages with at most one decimal, completeness rate, and "—" without data. |
| `Integration/DashboardTest` (3 tests) | Dashboard values | Empty database: counts 0 and indicators "—". Known scenario of seven equipment items: Available 3, Unavailable 4 (completed awaiting approval included), Open 1, Ongoing 1, MTTA "6 h 06 min", mean downtime "17 h 00 min", completeness "100%"; the five most recent reports in the expected order with ties broken by the higher id, the oldest excluded. Assigned and completed orders are not counted as Ongoing. Runs in a rolled-back transaction on an empty test database. |
| `Integration/DashboardWorkflowTest` (1 test) | Dashboard coherence | Values after each real operation of one cycle: report (Unavailable 1, Open 1), assign (Open 0, MTTA shown), start (Ongoing 1), complete (Ongoing 0, still Unavailable, completeness 100%), approve (Available 1, downtime shown). |
| `Http/DashboardHttpTest` (5 tests) | HTTP: dashboard | The manager sees the counts, indicators with units, "—" for empty indicators, the recent reports and the Dashboard link; an empty database shows 0 and "—"; healthcare professionals and technicians get 403 and no link; unauthenticated requests are redirected. |
| `Http/InventoryHttpTest` (5 tests) | HTTP: inventory | Each role sees the inventory with its role label, the five columns, department and location, and the derived availability as text and colour class (no work order, completed awaiting approval, approved); equipment text is HTML-escaped; POST is not allowed. |
| `Integration/MaintenanceWorkflowTest` (1 test) | Integration: complete workflow without sessions | Real operations in sequence: report, assign, start, complete, approve, new report. Availability is Available before the report, Unavailable from the report until approval (a report while awaiting approval is rejected), Available after approval, and Unavailable again after the new report. Timestamps follow the workflow order and the earlier work order stays unchanged in the history. **Not T08**, which requires separate user sessions through the interface. |

`DatabaseConnectionTest` does not create, delete or change data. It
sets its own session to `default_transaction_read_only = on`. The
shared application connection is not read-only.

`SchemaConstraintsTest` creates temporary fictional rows inside a
transaction that is rolled back after each test.
The fault report, work order and workflow tests create rows with unique
suffixes and delete exactly those rows afterwards; concurrency tests
also terminate their worker processes.
After a full run, all four tables contained 0 rows, with no temporary
triggers, functions or worker sessions left.

Additional checks performed on 2026-11-18:

| Check | Observed result |
|---|---|
| Submission concurrency test repeated 10 times | Passed 10/10. |
| Both concurrency tests repeated 10 times (after the assignment was added) | Passed 10/10. |
| Negative control: assignment `UPDATE` temporarily allowed on "assigned" orders in `src/data/work_orders.php`, then restored | 3 tests failed as expected (the concurrency test showed both assignments succeeding, the second overwriting the first). |
| Negative control: assigned technician condition temporarily removed from the start `UPDATE`, then restored | 1 test failed as expected (start by another technician). |
| Negative control: completion `UPDATE` temporarily allowed on "completed" orders, then restored | 4 tests failed as expected (the concurrency test showed both completions succeeding, the second overwriting the corrective actions). |
| All three concurrency test classes repeated 10 times (after start and completion were added) | Passed 10/10. |
| Negative control: `approved_at IS NULL` temporarily removed from the approval `UPDATE`, then restored | 2 tests failed as expected (both concurrent approvals succeeded; a repeated approval overwrote the manager and timestamp). |
| Negative control: equipment lock temporarily removed from the approval, then restored | The 3 approval concurrency tests failed as expected (the approval no longer waited on the shared equipment lock). |
| All four concurrency test classes repeated 10 times (after approval was added) | Passed 10/10. |
| Negative control: CSRF check of sign-in and session id regeneration temporarily disabled, then restored | 4 HTTP tests failed as expected (session id unchanged after sign-in; sign-in accepted without, with a wrong, and with another session's CSRF token). |
| After the full suite | No PHP built-in server process left running. |
| Negative control: CSRF check of the fault reporting POST temporarily disabled, then restored | The CSRF test failed as expected. |
| Negative control: exception message temporarily appended to the log line, then restored | 5 logging tests failed as expected (unit, both integration cases and HTTP). |
| Negative control: logging call temporarily removed from `submit_fault_report()`, then restored | The simulated failure test failed as expected. |
| Negative control: "Ongoing" temporarily counted assigned and in-progress orders, then restored | 3 dashboard tests failed as expected. |
| Negative control: recent reports tie-break temporarily reversed, then restored | The known-scenario test failed as expected. |
| Negative control: work order visibility temporarily allowed for every technician, then restored | The "another technician's work order" test failed as expected; that technician's actions stayed rejected by the operations (ownership is also checked there). |
| Negative control: pending work order check temporarily disabled in `src/data/fault_reports.php`, then restored | 6 tests failed as expected (the concurrency test showed both submissions creating a report), confirming the tests detect the defect. |

### Requirement coverage

| Requirement | Module | Tests | Status |
|---|---|---|---|
| AC1.1 Equipment and description required | `src/fault_reports.php`, `src/validation.php` | `FaultReportSubmissionTest` | Covered (operation level) |
| AC1.2 Report ID and timestamp generated | `src/data/fault_reports.php` | `FaultReportSubmissionTest` | Covered |
| AC1.3 Report visible to managers | `views/work_orders.php`, `views/work_order.php`, `views/dashboard.php` | `MaintenanceWorkflowHttpTest` (the manager finds the new work order in the list), `DashboardHttpTest` (the report appears in the recent reports) | Covered (HTTP) |
| AC1.4 Only when available; repeated and simultaneous submissions create at most one report and work order; clear explanation | `src/data/fault_reports.php` (D009), `src/fault_reports.php` | `FaultReportSubmissionTest`, `FaultReportConcurrencyTest` | Covered at operation level; the explanation in the interface is covered by the AC1.4 row below |
| AC1.5 Only Healthcare Professionals submit | `src/fault_reports.php`, `src/web/handlers.php` | `FaultReportSubmissionTest`, `FaultReportHttpTest` | Covered (operation level and HTTP: the other roles cannot open or submit the form) |
| Section 9.2 Report and work order saved together | `src/data/fault_reports.php` | `FaultReportSubmissionTest` (simulated failure) | Covered |
| T01 | | | Covered: linked report and work order with IDs and timestamp, invalid input creates neither, visible to the manager (HTTP). |
| T02 | | | Covered for the submission operation: all pending states, approved history, repeated and simultaneous submissions. |
| AC2.1 Only managers assign, only "open" orders | `src/work_orders.php`, `src/data/work_orders.php` | `WorkOrderAssignmentTest`, `WorkOrderAssignmentConcurrencyTest`, `WorkOrderManagerHttpTest` | Covered (operation level and HTTP: a technician cannot assign; only technicians can be assigned) |
| AC2.2 Order appears in the technician's task list | `src/data/work_orders.php`, `views/work_orders.php` | `WorkOrderAssignmentTest`, `WorkOrderTechnicianHttpTest`, `MaintenanceWorkflowHttpTest` | Covered (HTTP) |
| AC2.3 Technician and assignment timestamp recorded | `src/data/work_orders.php` | `WorkOrderAssignmentTest` | Covered |
| Section 5.3 / D006 No reassignment; repeated requests keep the original | `src/data/work_orders.php` | `WorkOrderAssignmentTest`, `WorkOrderAssignmentConcurrencyTest` | Covered |
| T03 | | | Covered: assignment operation (including concurrent attempts), assignment screen and technician task list (HTTP). |
| Section 5.4 Only the assigned technician starts; "assigned" → "in progress" | `src/work_orders.php`, `src/data/work_orders.php` | `WorkOrderInterventionTest`, `WorkOrderInterventionConcurrencyTest`, `WorkOrderTechnicianHttpTest` | Covered (operation level and HTTP: another technician and the other roles cannot start) |
| AC3.1 / Section 5.5 / D007 Corrective actions mandatory, saved together with completion, no drafts, text returned on rejection | `src/work_orders.php`, `src/validation.php`, `src/data/work_orders.php` | `WorkOrderInterventionTest`, `WorkOrderInterventionConcurrencyTest`, `WorkOrderTechnicianHttpTest` | Covered (operation level and HTTP: invalid corrective actions are rejected and kept in the form) |
| AC3.2 Responsible technician and completion date recorded | `src/data/work_orders.php` | `WorkOrderInterventionTest`, `MaintenanceWorkflowTest` | Covered |
| AC3.3 Completed work order linked to the original report | `src/data/work_orders.php` | `MaintenanceWorkflowTest` | Covered |
| Section 5.7 Completed awaiting approval still blocks new reports | `src/data/fault_reports.php` | `FaultReportSubmissionTest`, `MaintenanceWorkflowTest` | Covered |
| T04 | | | Covered for the start and completion operations, including concurrent requests. |
| AC4.1 / D008 Only managers approve; any manager | `src/work_orders.php` | `WorkOrderApprovalTest`, `WorkOrderManagerHttpTest` | Covered (operation level and HTTP: a technician cannot approve; another manager approves) |
| AC4.2 Approval requires a completed work order with intervention details | `src/data/work_orders.php`, schema | `WorkOrderApprovalTest` | Covered |
| AC4.3 After approval, availability changes to Available (derived) | `src/data/equipment.php`, `src/equipment.php` | `WorkOrderApprovalTest`, `EquipmentAvailabilityTest`, `MaintenanceWorkflowTest`, `WorkOrderManagerHttpTest`, `InventoryHttpTest` | Covered (operation level and HTML); status label and colour checked by the developer (MANUAL_REVIEW.md E1–E4, G3) |
| Section 5.6 / D012 Approval recorded once, state stays "completed", equipment lock (D009) | `src/data/work_orders.php` | `WorkOrderApprovalTest`, `WorkOrderApprovalConcurrencyTest` | Covered |
| Section 6.2 Availability derived from pending work orders | `src/data/equipment.php`, `src/equipment.php` | `EquipmentAvailabilityTest` | Covered (query level) |
| T05 | | | Covered for the approval operation, including concurrent approvals and approval versus a new report. |
| SPEC section 8.1 Sign-in, generic error, sign-out | `src/auth.php`, `src/web/` | `AuthenticationHttpTest` | Covered |
| SPEC section 8.2 Screens require authentication | `src/web/handlers.php` | `AuthenticationHttpTest`, `InventoryHttpTest` | Covered for the implemented screens |
| AC5.1 / AC5.2 / Section 7.2 Inventory and details with status label and colour, department and location | `src/equipment.php`, `views/inventory.php`, `views/equipment.php` | `InventoryHttpTest`, `EquipmentDetailHttpTest` | Covered by HTML checks; visual check done by the developer (MANUAL_REVIEW.md E1–E4, G1–G4) |
| Section 7.2 / 8.2 Maintenance history readable by all roles; approval shown separately from the state | `src/data/equipment.php`, `src/equipment.php`, `views/equipment.php` | `EquipmentDetailHttpTest` | Covered by HTML checks |
| Section 7.3 Fault reporting form, server validation, preserved description, confirmation with ids and timestamp | `src/web/handlers.php` (calls `submit_fault_report()`), `views/report_form.php`, `views/report_confirmation.php` | `FaultReportHttpTest` | Covered by HTML checks |
| AC1.4 Clear explanation of a rejected submission in the interface | `views/report_form.php`, `views/equipment.php` | `FaultReportHttpTest`, `EquipmentDetailHttpTest` | Covered |
| Section 7.4 Work order list, details, manager and technician actions, approval shown separately | `src/web/handlers.php` (calls the operations), `src/work_orders.php`, `views/work_orders.php`, `views/work_order.php` | `WorkOrderManagerHttpTest`, `WorkOrderTechnicianHttpTest` | Covered by HTML checks. The SPEC defines no list filters, so none were added. |
| Section 7.5 Dashboard counts, recent reports and indicators, managers only | `src/data/dashboard.php`, `src/dashboard.php`, `views/dashboard.php` (D014) | `DashboardFormattingTest`, `DashboardTest`, `DashboardWorkflowTest`, `DashboardHttpTest` | Covered |
| Section 11.4 Infusion pump demand: pumps from MedAsset, open and urgent orders from PharmaFlow, source, warning, zero (shared departments) vs not reported (RAD) vs not available, unknown codes, failures keep the dashboard, managers only (D026, D027) | `src/integration/pharmaflow.php`, `src/integration/equipment_demand.php`, `src/equipment_demand.php`, `src/data/equipment.php`, `views/dashboard.php` | `EquipmentDemandContractTest`, `PharmaFlowSettingsTest`, `PharmaFlowClientTest`, `MedicationEquipmentDemandTest`, `DashboardDemandHttpTest`, `DashboardHttpTest` | Covered with a **simulated** PharmaFlow (automated tests); checked in production with the real PharmaFlow API, HTTPS certificate verification and in a browser (DEPLOYMENT.md, verification PASSED on 2026-12-17 and 2026-12-21; MANUAL_REVIEW.md P1, P4, P5) |
| Section 11.3 Departments, equipment types; migrations 001 and 002 keep every record (D022, D028) | `database/migrations/`, `database/setup/migrations.php`, `database/setup/schema_setup.php` | `MigrationTest`, `Migration002Test`, `DepartmentAndEquipmentTypeTest`, `DemoEquipmentTest` | Covered; production migrated after verified backups and restore rehearsals (DEPLOYMENT.md) |
| Section 11.2 / API.md section 4 `GET /api/v1/equipment`: equipment of a department with availability | `src/api/equipment.php`, `src/data/equipment.php` | `ApiEquipmentHttpTest`, `ApiEquipmentFormatTest`, `DepartmentEquipmentQueryTest` | Covered; used by PharmaFlow in production (confirmed by the PharmaFlow developer on 2026-12-19) |
| API.md section 1 / D023 / D028 One API key per client, permissions per client, error format, HTTPS in production | `src/api/auth.php`, `src/api/http.php`, `src/api/router.php` | `ApiAuthTest`, `ApiHttpTest`, `ApiClientPermissionHttpTest` | Covered |
| Section 11.5 `POST /api/v1/fault-reports`: report and work order together, department check, idempotency, simultaneous requests, errors (D028 to D030) | `src/external_fault_reports.php`, `src/api/fault_reports.php`, `src/data/fault_reports.php` | `ExternalFaultReportRulesTest`, `ExternalFaultReportTest`, `ExternalFaultReportConcurrencyTest`, `ExternalFaultReportHttpTest` | Covered; real report from PharmaFlow in production (work order #11, MANUAL_REVIEW.md P2–P4); P6 pending |
| T06 | | | **Covered by automated tests (operation and HTTP level).** Compared with the exact criteria: invalid credentials — `AuthenticationHttpTest`; operations not permitted by the matrix in section 8.3, entry by entry — fault reports by managers and technicians, work order screens for healthcare professionals, assignment by technicians and healthcare professionals, start and completion by managers, healthcare professionals and other technicians, approval by technicians and healthcare professionals, dashboard for healthcare professionals and technicians; actions by another technician; reassignment attempts; invalid state transitions — all rejected without changing data; repeated actions preserve timestamps and outcomes. Some refusals are tested at operation level only (for example, approval by a healthcare professional), others also through HTTP. |
| T07 | | | **Covered by automated tests.** Compared with the exact criteria: inventory labels, department, location and availability — `InventoryHttpTest`, `EquipmentDetailHttpTest`, `EquipmentAvailabilityTest`; dashboard counts and indicators match stored data — `DashboardTest` (known scenario), `DashboardWorkflowTest`, `DashboardHttpTest`; empty indicator datasets display "—" — `DashboardTest`, `DashboardHttpTest`, `DashboardFormattingTest`. These are HTML and value checks; the visual review in a browser is a separate manual check (SPEC.md section 10.2), done by the developer (MANUAL_REVIEW.md G1–G4, E1–E4, D1). |
| T08 | | | **Criteria met at HTTP level, not in a browser.** `MaintenanceWorkflowHttpTest` uses separate user sessions to complete report, assignment, start, completion and approval through the routes and forms; reloading (including after sign-out and sign-in) preserves the results; a later report retains the previous history. In addition, the developer performed the main workflow manually in a browser on 2026-11-19 (report, assignment, start, completion, approval, Available again, history kept; see "Manual check performed by the developer"). On 2026-11-21 the developer also created a new report in the browser after an approval (report and work order #3 on EQ-0001, after #2 had been approved), with the earlier history preserved, and took #3 through assignment, start, completion and approval (see MANUAL_REVIEW.md). `MaintenanceWorkflowTest` is the operation-level integration test. |

## FEUP hosting compatibility

Historical record of the checks made before the first publication
(2026-11-19 to 2026-11-21). At that time nothing had been published or
transferred to the FEUP server. The application was then published on
2026-11-21 (Assignment 2) and on 2026-12-17 and 2026-12-21
(Assignment 3); see DEPLOYMENT.md.

### Network checks by the agent (2026-11-19, read-only)

| Check | Result |
|---|---|
| `gnomo.fe.up.pt` without VPN | Did not resolve (public FEUP names did). |
| `gnomo.fe.up.pt` with the FEUP VPN (GlobalProtect) | Resolves to an internal address; ports 22, 80 and 443 reachable. |
| `GET /` (HTTP and HTTPS) | 200, `Server: Apache`; no PHP version in the headers. |
| SSH host key | The ED25519 key stored by the developer's FileZilla (`hostkeys.xml`) has fingerprint `SHA256:/OZ1yHqYHuZyKRLZ1WS9UpTN5Q8qS3zOOM/QUzvX3Aw`, the same as the key presented by the server in the developer's screenshot. FileZilla's key comes from an earlier connection, not from an official FEUP publication. |

### Checks by the developer over SSH (2026-11-19)

| Item | Result reported by the developer |
|---|---|
| Command-line PHP | 8.3.6 |
| `pdo_pgsql`, `mbstring`, `session` | Available |
| `psql` client | 16.15 |
| `public_html` | `/home/<user>/public_html` exists |

### Further read-only checks by the developer over SSH (2026-11-21)

Server, folders and PHP (block A):

| Item | Result | Assessment |
|---|---|---|
| System | Ubuntu 24.04.5 LTS | — |
| Home folder | mode 700, owned by the developer | Other users cannot enter it, so a private folder inside it is protected from them |
| `public_html` | mode 755 | — |
| PHP CLI | 8.3.6; `display_errors` Off; `log_errors` On; `error_log` not set; `open_basedir` not set; `date.timezone` UTC | Command-line configuration only |
| Apache PHP (configuration files) | mod_php 8.3 (`/etc/php/8.3/apache2/php.ini`): `display_errors = On`, `log_errors = On`, `error_log = syslog` | `index.php` turns `display_errors` off at runtime; syslog is private but not readable by the developer, hence the private log file option |
| Apache modules | `mpm_itk`, `userdir` | With mpm-itk, userdir requests normally run as the folder owner. Not confirmed at runtime |
| Apache logs | `/var/log/apache2` mode 750, `root:adm` | Private; not readable by the developer |

PostgreSQL (block B; the password was typed only in the terminal):

| Item | Result | Assessment |
|---|---|---|
| Server version | PostgreSQL 17.12 | The schema needs 10 or later |
| Encoding | UTF8 | — |
| CREATE in `public` | Allowed | The schema can be applied |
| Existing tables | 0 (only schema `public`) | No conflict |

The database and user names are not recorded in versioned files.

### Deployment progress on the FEUP server (developer, 2026-11-21)

Steps 1 to 4 of [DEPLOYMENT.md](DEPLOYMENT.md) were executed by the
developer with explicit authorization (details in its "Execution
record"): folders checked and created, private configuration created on
the server (mode 600), and the temporary diagnostic page uploaded
(SHA-256 verified), run and deleted ("Not Found" afterwards).

The diagnostic confirmed, on the web server at runtime: PHP 8.3.6
(`apache2handler`) with `pdo_pgsql`, `mbstring` and `session`; PHP runs as
the developer's user; HTTPS; application URL path `/~<user>/medasset/`;
private folder and configuration readable; private log writable and used
by `error_log`; sessions working; read-only database connection OK
(PostgreSQL 17.12, no MedAsset tables). `display_errors` is On in the
Apache `php.ini`, as expected; `index.php` turns it off.

Steps 5 and 6 were executed later on 2026-11-21; the step 7 `--check`
found a table `public.users` of another account and stopped the
deployment (DEPLOYMENT.md, execution record). This corrects the earlier
reading of "MedAsset tables 0 of 4" as an empty database:
`information_schema` hides tables without privileges. See D019.

### API server checks (developer, 2026-12-15)

Run on gnomo by the developer, following DEPLOYMENT.md "API server
checks" (part A read-only over SSH, part B with a temporary,
token-protected page that was then deleted). Results are in
DEPLOYMENT.md. Summary: the Apache PHP 8.3.6 has `openssl`, `curl`,
`allow_url_fopen` and `mod_rewrite`; PATH_INFO, custom headers and a
`.htaccess` rewrite to `api/v1/...` work; outgoing HTTPS works (200 to
gnomo, 404 from the not-yet-published PharmaFlow base URL). Decision
D024: keep the agreed base URL with the rewrite rule and use PHP streams
for the PharmaFlow client. The agent's checks of the diagnostic page
were local only (PHP built-in server, without HTTPS or Apache).

### Production deployment (2026-11-21)

Deployed commit: `ad7fa3f`. URL: `https://gnomo.fe.up.pt/~<user>/medasset/`
(requires the FEUP VPN or the FEUP network; no public DNS record).
Database objects only in the schema `medasset`, owned by the developer's
account. Checks and results: DEPLOYMENT.md, "Execution record". Elements
for the delivery PDF: DELIVERY.md.

### Own production schema (agent, 2026-11-21, decision D019)

| Need | Change |
|---|---|
| Never use tables of other accounts | `db.schema` (required in production, never `public`); each connection sets `search_path` to that schema only, without `public` (`src/data/database.php`) |
| Explicit checks | `to_regclass()` with the qualified name and `information_schema` filtered by schema; `schema.sql` applied with `SET LOCAL search_path` (`database/setup/schema_setup.php`) |
| Owned schema with restricted access | `CREATE SCHEMA ... AUTHORIZATION CURRENT_USER` and `REVOKE ALL ON SCHEMA ... FROM PUBLIC`; stops without changes if another role owns it |
| Production script and diagnostic | `--check` reports the schema state (exists, owner, PUBLIC privileges) and the tables in it; the diagnostic page counts only tables of the configured schema |

| Check (2026-11-21) | Observed result |
|---|---|
| PHP 8.5.12 + PHPUnit 13.4.7, full suite | `OK (316 tests, 1445 assertions)` (first run of Unit and Integration: 1 failure in the new test's own expectation, `SHOW search_path` prints the name without quotes; expectation corrected) |
| PHP 8.3.36 + PHPUnit 12.5.44, full suite | `OK (316 tests, 1445 assertions)` |
| Negative control: `SET search_path` removed | 2 failures in `ProductionSchemaTest` (search_path and the fallback to `public`); code restored, 8 tests OK |
| `--check` simulation in a temporary copy (test account, database `postgres`, schema `medasset`) | Reports "Schema exists: no", "MedAsset tables present in the schema: none", "No changes made"; copy removed |
| Diagnostic page, local simulation with an uncreated schema | "MedAsset schema exists: no", "0 of 4"; no sensitive values; no probe file left |
| `setup_dev_database.php` re-run | Schema already present; accounts, passwords, equipment and fault report kept |
| After the runs | `medasset_test`: only the schema `public`, all row counts 0; `medasset_dev` unchanged (no `db.schema`, still `public`) |

### Local preparation for publication (agent, 2026-11-21)

Prepared and tested locally only; nothing was transferred to the server
(decision D018):

| Need | Change |
|---|---|
| Private folder outside `public_html` | `public/index.php` reads `app_root.php` next to it, if present, to find the private folder (example: `config/app_root.example.php`); otherwise it uses the project folder as before |
| Production environment | `production` added to the allowlist; `config/local.production.php` must declare `'environment' => 'production'` and must not point to `medasset_dev` or `medasset_test`; selected by `config/local.environment.php` when `MEDASSET_ENV` is not set (examples in `config/`) |
| Cookie on a shared host | The session cookie path is the application folder, derived from `SCRIPT_NAME` (`/` locally, `/~user/medasset/` on the server) |
| Private log | Optional `app.error_log` in the production configuration, used only if its folder exists and is writable |
| Database preparation | `database/setup/setup_production_database.php`, with a read-only `--check` mode; the demonstration data logic is shared with the development script (`database/setup/demo_data.php`) |

The local development and test environments are unchanged: re-running
`php database/setup/setup_dev_database.php` after the refactoring kept
every account, password and equipment item; without a production
configuration, `setup_production_database.php --check` stops with
"config/local.production.php was not found. No changes made."

### Application code review for PHP 8.3 (agent)

- No function or syntax of PHP 8.4 or later in the application code
  (`public/`, `src/`, `views/`, `config/`, `database/`). In particular,
  `mb_trim()` is not used; Unicode whitespace validation uses
  `preg_match()` with `\p{Z}` (`src/validation.php`).
- The newest features used are readonly classes and
  `#[\SensitiveParameter]` (PHP 8.2), enums (8.1), `match` and
  `str_contains()` (8.0).
- Test code: `tests/Support/HttpClient.php` used
  `http_get_last_response_headers()` (PHP 8.4). It now reads the headers
  with `stream_get_meta_data()`, which works on all PHP 8 versions
  without the PHP 8.5 deprecation of `$http_response_header`. Full
  suite after the change, on local PHP 8.5.12: `OK (266 tests, 1276 assertions)`.
- Possible difference, not an incompatibility: PHP 8.4 changed the
  implementation of `round()`, used for dashboard durations (nearest
  minute) and percentages (one decimal). Results can differ only for
  values within floating-point error of a rounding boundary.

### Local verification with PHP 8.3 (agent, 2026-11-19)

A portable PHP 8.3 and a PHPUnit version that supports it were installed
in separate, Git-ignored locations. The main PHP (`C:\tools\php`, 8.5.12)
and PHPUnit 13.4.7 were not changed.

| Item | Value |
|---|---|
| PHP | 8.3.36 (`php-8.3.36-1-nts-Win32-vs16-x64.zip`) from `https://downloads.php.net/~windows/releases/` (the official target of `windows.php.net/downloads`), extracted to `tools/php83/` |
| PHP authenticity | SHA-256 `1a097d52b7a68622cdc723073b61cc70caf79c941218ff65b2d8441dbc6b10d4`, equal to both official `sha256sum.txt` and `releases.json`. PHP 8.3.6 (the FEUP version) was not used: its archive only has SHA-1 checksums. |
| PHP configuration | `tools/php83/php.ini`: `extension_dir = "tools/php83/ext"` (relative, see limitations), `extension=mbstring`, `extension=pdo_pgsql`, `date.timezone = UTC`. Loaded: `pdo_pgsql`, `mbstring`, `session`, `dom`, `json`, `libxml`, `xmlwriter`, `tokenizer`, `filter`, `phar`. |
| PHPUnit | 12.5.44 (requires PHP >= 8.3 and the extensions above), `tools/phpunit-12.phar` |
| PHPUnit authenticity | `Good signature` from key `D840 6D0D 8294 7747 2937 7831 4AA3 9408 6372 C20A`; SHA-256 `15714cd301c8d19377e8e5e5cd72712b8f921f4889621389f3a17344ddd2f1db` |
| Configuration | The same `phpunit.xml` is accepted by PHPUnit 12.5.44 without warnings (3 suites, 266 tests). |

Commands (from the project root):

```bash
tools/php83/php.exe -l <file>                     # syntax check with PHP 8.3
tools/php83/php.exe tools/phpunit-12.phar         # full suite with PHP 8.3
```

Results:

| Check | Result |
|---|---|
| `php -l` of all 70 project PHP files with PHP 8.3.36 | 0 errors |
| Full suite, PHP 8.3.36 + PHPUnit 12.5.44, first run | 266 tests, 7 errors: all concurrency tests. On PHP 8.3, `proc_open()` on Windows passed the non-ASCII absolute project path incorrectly, so the worker script was not found. All other tests, including the HTTP tests, passed. |
| Fix (test support only) | `tests/Support/ConcurrentWorkers.php` starts workers in the project root with a relative script path, as `HttpServer` already did. |
| Full suite, PHP 8.3.36 + PHPUnit 12.5.44, after the fix | `OK (266 tests, 1276 assertions)`, exit code 0 |
| Full suite, PHP 8.5.12 + PHPUnit 13.4.7, after the fix | `OK (266 tests, 1276 assertions)`, exit code 0 |
| Both suites again on 2026-11-21, after the R5 correction | `OK (268 tests, 1299 assertions)` on PHP 8.3.36 and on PHP 8.5.12 |
| Both suites again on 2026-11-21, after adding technical failure logging | `OK (275 tests, 1335 assertions)` on PHP 8.3.36 and on PHP 8.5.12 |
| Both suites on 2026-11-21, after the local preparation for the FEUP server | PHP 8.3.36: `OK (296 tests, 1402 assertions)`. PHP 8.5.12: one slow run with 2 unidentified errors, then two runs `OK (296 tests, 1402 assertions)` |
| Negative controls for the FEUP preparation | Session cookie path fixed to `/`: the subfolder test failed. Production check without the local database refusal: 2 configuration tests failed. Both restored. |
| After both runs | `medasset_test` empty; `medasset_dev` unchanged (5 users, 6 equipment, 2 reports, 2 work orders) |

In the PHP 8.3 run, the HTTP test servers and concurrency workers are
started with `PHP_BINARY`, so the application itself was served by
PHP 8.3 (built-in web server), using only `medasset_test`.

**Limitations:**
- PHP 8.3.36, not the FEUP's 8.3.6: same language version, different
  bug-fix release.
- Windows build and PHP's built-in web server, not the FEUP's Linux
  server with Apache. The FEUP web (Apache) PHP version and configuration
  are still unconfirmed; confirming them requires a page on the server,
  which needs the developer's explicit authorization to publish.
- The local PHP 8.3 needs commands to run from the project root, because
  `php.ini` cannot contain the non-ASCII absolute path of this folder.
- The FEUP PostgreSQL server version and database connection are still
  unverified (the developer has received the access details from the
  course staff; the connection has not been tested yet).

## Status of the delivery items

| Item | Status |
|---|---|
| FEUP publication (Assignment 2) | Done on 2026-11-21 (DEPLOYMENT.md, "Execution record"). |
| Assignment 3 publication | Done: migration 001 and the integration on 2026-12-17; migration 002 and `POST /api/v1/fault-reports` on 2026-12-21; official verification PASSED (DEPLOYMENT.md). |
| Production API keys and PharmaFlow client configuration | Done on 2026-12-17, in the private configuration on gnomo (never in Git). |
| Server checks for the integration | Done on 2026-12-15 (DEPLOYMENT.md, "API server checks"); see D024. |
| Real fault report from PharmaFlow | Done: work order #11 for EQ-0001; maintenance workflow completed in production (MANUAL_REVIEW.md, P2 to P5). |
| EQ-0001 shown as available again in PharmaFlow | Pending: confirmation by the PharmaFlow developer (MANUAL_REVIEW.md, P6). |
| Demonstration passwords | Kept by decision (D031); rotation procedure available (DEPLOYMENT.md). |
| Clean-up of backups (DEPLOYMENT.md, phase 8) | After the assessment. |

See [ARCHITECTURE.md](ARCHITECTURE.md), section 10, for the environment
items.

## Credentials

Real passwords and database credentials are never committed. On
2026-12-22 the two production API keys were compared with the whole Git
history and the working tree, by SHA-256 hashes only, and were not found
in it (DEPLOYMENT.md, "Execution record").
They belong in the ignored private configuration files.
Any example in this repository uses fictional values.
