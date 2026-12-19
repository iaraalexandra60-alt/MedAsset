# MedAsset - Architecture

This document defines the planned architecture for the MVP.
Functional requirements and acceptance criteria are defined in SPEC.md.

## 1. Architectural approach

MedAsset will be a single PHP web application with a layered structure.

The application will separate:
- Presentation and request handling.
- Business rules and permissions.
- Database access.

PHP will generate the HTML pages on the server.
The browser will display those pages and submit forms.

The implementation should use small, readable functions and avoid
unnecessary abstractions.

## 2. Technology choices

| Technology | Purpose |
|---|---|
| HTML | Page structure, forms and tables. |
| CSS | Layout, visual consistency and responsive presentation. |
| PHP | Request handling, authentication, validation and business rules. |
| PostgreSQL | Persistent application data and relational constraints. |
| PDO with the PostgreSQL driver | Database connections and parameterized SQL queries. |
| PHP sessions | Maintain the authenticated user's session. |
| JavaScript | Small interface enhancements when justified. |

Core workflows must work through server-rendered pages and HTML forms.

PHP and PostgreSQL versions must be checked against the FEUP
environment before selecting version-specific features.

## 3. Project structure

| Path | Responsibility |
|---|---|
| public/index.php | Web interface entry point and explicit route selection. |
| public/api.php | REST API entry point (D023): JSON only, no session. |
| public/assets/ | CSS, images and any necessary JavaScript. |
| src/ | Authentication, permissions, validation and business rules. |
| src/web/ | Request handling: environment selection, sessions and CSRF, HTTP helpers and route handlers. |
| src/api/ | REST API: JSON responses and errors, `X-API-Key` authentication and the API route allowlist (D023). |
| src/integration/ | Outgoing calls to PharmaFlow (D026): the HTTP client with PHP streams and one file per contract, which alone reads the PharmaFlow JSON. |
| deploy/ | Temporary server diagnostic pages and server-specific examples (not part of the application). |
| src/data/ | Shared PDO connection and database queries. |
| views/ | PHP templates that display data and forms (no SQL). |
| config/ | Configuration examples (committed) and private local configuration and credentials (ignored by Git). |
| database/ | Versioned SQL scripts and fictional demonstration data. |
| database/migrations/ | SQL migrations that convert an existing database to the current structure (D022). |
| database/setup/ | Local role and database setup, the PDO connection check, schema application, migrations (`migrate_database.php`) and fictional demonstration data. |
| tests/ | Automated tests for logic, persistence and critical workflows. |
| tests/Fixtures/ | Fixed test inputs, such as the Assignment 2 schema used by the migration tests. |
| API.md | Agreed decisions and draft contracts of the PharmaFlow integration. |
| SPEC.md | Product scope, requirements and acceptance criteria. |
| ARCHITECTURE.md | Technical organization and boundaries. |
| CLAUDE.md | Project instructions for the coding agent. |
| DECISIONS.md | Important decisions and their reasons. |
| README.md | Verified setup, execution, testing and deployment instructions. |

Routes must use an explicit allowlist.
User input must never directly determine a PHP file to include.

Templates must not contain SQL queries or implement workflow rules.
Database access must use the shared connection configuration.

## 4. Request handling

GET requests display pages and retrieve information.
POST requests perform actions that change application data.

For each protected request, the application must:
1. Check the authenticated session.
2. Check the user's permissions and, when relevant, work order ownership.
3. Validate submitted data on the server.
4. Execute the required business operation.
5. Display the result or a clear validation message.

After a successful POST, redirect to a result or detail page.
This reduces accidental form resubmission on refresh.
Server-side checks must still prevent duplicate operations.

The initial routing approach may use URLs such as
index.php?page=inventory, without requiring URL rewriting.

Implemented routes (`src/web/handlers.php`):

| Route | Methods | Access |
|---|---|---|
| `login` | GET form, POST sign-in | Everyone |
| `logout` | POST | Signed-in users |
| `inventory` | GET | All three roles |
| `equipment&id=N` | GET | All three roles (details and maintenance history) |
| `report&id=N` | GET form, POST submit | Healthcare Professionals |
| `report-confirmation&id=N` | GET | The user who submitted the report |
| `work-orders` | GET | Managers (all work orders) and technicians (their assigned work orders) |
| `work-order&id=N` | GET | Managers, and the technician assigned to that work order |
| `work-order-assign&id=N` | POST | Managers (`assign_work_order()`) |
| `work-order-start&id=N` | POST | The assigned technician (`start_intervention()`) |
| `work-order-complete&id=N` | POST | The assigned technician (`complete_work_order()`) |
| `work-order-approve&id=N` | POST | Any manager (`approve_work_order()`) |
| `dashboard` | GET | Managers (counts and indicators of SPEC.md section 7.5, decision D014) |

Any other value returns 404; an unsupported method returns 405.
Handlers check the session, the CSRF token and the screen permission,
call the business functions (for example `submit_fault_report()`, which
applies the role, validation and availability rules) and map the
result to an HTTP response. A successful POST redirects (303) to a GET
page, so reloading never resubmits a form.

The environment is selected by the server, never by request data
(decisions D013, D018): the `MEDASSET_ENV` variable if set, otherwise
the private file `config/local.environment.php`, otherwise
`development`. Allowed values: `development` (`medasset_dev`), `test`
(`medasset_test`) and `production` (`config/local.production.php`,
which must declare `'environment' => 'production'` and must not point
to a local database). This is checked before a connection is opened.

## 5. Data and workflow consistency

PostgreSQL is the authoritative source for application data.

The main entities are User, Equipment, FaultReport and WorkOrder.
Their relationships and workflow rules must follow SPEC.md.

Use primary keys, foreign keys, unique constraints and appropriate
NOT NULL and CHECK constraints.

Creating a fault report and its work order must be one transaction.
Either both records are saved or neither is saved.

The rule allowing only one pending work order per equipment must
also hold for concurrent submissions. Checking availability only
in the interface is insufficient.

Equipment availability must be derived from pending work orders,
using the definition in SPEC.md. It is not stored as a separate
column.

Work order completion and return-to-service approval are separate
events. Approval records the manager and approval time without
introducing a new work order status.

### 5.1. Equipment locking procedure

Every code path that creates a fault report and its work order
must follow this procedure:

1. Begin a transaction with the READ COMMITTED isolation level.
2. Lock the equipment row with `SELECT ... FROM equipment
   WHERE id = :id FOR UPDATE`.
3. After the lock is obtained, query the pending work orders for
   that equipment in a separate, later SQL statement.
4. If a pending work order exists, roll back and reject the
   submission. Neither record is created.
5. Otherwise, insert the fault report and its linked work order,
   then commit. Either both records are saved or neither is saved.

The pending check must be a separate statement executed after the
lock. In READ COMMITTED, each statement sees the data committed
before that statement starts. A transaction that waited for the
lock therefore sees the work order committed by the transaction
that held it.

Return-to-service approval follows the same lock:

1. Begin a READ COMMITTED transaction.
2. Find the equipment linked to the work order (through its fault
   report; this link never changes).
3. Lock the equipment row with `SELECT ... FOR UPDATE`.
4. In a later statement, record the approving manager and approval
   timestamp with an update restricted to
   `state = 'completed' AND approved_at IS NULL` and
   `completed_at <= now()`. A completed work order always has
   corrective actions (schema constraint `work_orders_state_fields`).
5. Commit only if the update changed the row. Otherwise, a read-only
   query reports the reason (missing, not completed, already approved
   or completion later than now) and the transaction is rolled back,
   preserving the existing outcome. Checking only the state would let
   a second approval overwrite the recorded manager and timestamp.

Implemented in `approve_work_order_record()` (`src/data/work_orders.php`).
The pending work order check used by fault report submission and by
availability is defined once, in `has_pending_work_order()`
(`src/data/equipment.php`).

Transactions that lock both equipment and work order rows lock the
equipment row first. A consistent lock order prevents deadlocks.

Other state transitions (assignment, start and completion) must
check the expected current state in the same statement that
changes it, so that repeated requests preserve the recorded
outcome and timestamps.

Assignment is implemented as one `UPDATE` restricted to
`state = 'open' AND assigned_at IS NULL` and to a fault report whose
`submitted_at` is not later than `now()`. A concurrent attempt waits
for the row lock; PostgreSQL then re-checks the condition on the
updated row and updates nothing. Assignment locks only the work order
row, never the equipment row, so it cannot deadlock with transactions
that follow the equipment-first lock order.

Starting and completing the intervention follow the same pattern:
- Start: one `UPDATE` restricted to `state = 'assigned'`,
  `started_at IS NULL`, the assigned technician and
  `assigned_at <= now()`; it records `started_at`.
- Completion: one `UPDATE` restricted to `state = 'in_progress'`,
  `corrective_actions IS NULL`, `completed_at IS NULL`, the assigned
  technician and `started_at <= now()`; it records the corrective
  actions and `completed_at` together. Approval columns are not set.

When no row is updated, a read-only query reports the reason, checked
in this order: missing work order, not the assigned technician
(including "open" orders, which have none), unexpected state, and
otherwise a previous timestamp later than now.

Generate identifiers and event timestamps on the server.
Store timestamps consistently in UTC and display them using
the Europe/Lisbon time zone.

### 5.2. Database schema

`database/schema.sql` defines the current structure (decisions D012
and D022):

| Table | Purpose | Key relationships |
|---|---|---|
| `schema_migrations` | Migrations included in the database. | — |
| `departments` | Shared department codes and names (reference data). | — |
| `users` | Demonstration accounts, one role each. | — |
| `equipment` | Inventory with code, name, type, department and location. | `department_code` → `departments` |
| `fault_reports` | One reported malfunction. | `equipment_id` → `equipment`, `reported_by_user_id` → `users` |
| `work_orders` | Lifecycle of the maintenance for one report, including approval. | `fault_report_id` → `fault_reports` (UNIQUE), technician and managers → `users` |

Guaranteed by the database:
- Server-generated identifiers; unique `username` and equipment `code`.
- Equipment department codes that exist in `departments`; equipment
  types from a fixed list; department codes of two to ten capital
  letters.
- Existing referenced records, and no deletion of referenced records
  (`ON DELETE RESTRICT`).
- At most one work order per fault report (UNIQUE NOT NULL foreign key).
- Required and forbidden fields in each work order state, complete
  assignment and approval, approval only on completed orders, non-blank
  text and chronological order of the work order timestamps.

Enforced by the application code:
- Exactly one work order per fault report, by creating both in one
  transaction.
- Roles and permissions of each participant (SPEC.md section 8.3).
  The several references to `users` are distinct participants; the
  foreign keys do not check their roles.
- At most one pending work order per equipment (section 5.1).
- Permitted transitions and protection of recorded outcomes, including
  `approved_at IS NULL` when approving.
- Assignment not earlier than the fault report submission.
- History immutability: `ON DELETE RESTRICT` alone does not provide it;
  the application offers no delete operation and only performs the
  permitted updates.

`database/setup/apply_test_schema.php` applies the schema to the test
database after checking the configuration and the effective connection
identity. It never drops or recreates existing tables.

Queries read the department name through `departments` and return it as
`department`, so views did not change when the code table was added.

### 5.3. Migrations

A database created from `database/schema.sql` is already current. An
existing database in the Assignment 2 structure is converted with
`php database/setup/migrate_database.php --environment=<name>`
(`--dry-run` runs it and rolls it back). The setup scripts refuse the
Assignment 2 structure and point to this command. Each migration runs
in one transaction under an advisory lock, stops on data it cannot map,
and is checked against `database/schema.sql` before committing. Applied
versions are recorded in `schema_migrations` (D022).

## 6. Authentication and security

Use the predefined demonstration accounts described in SPEC.md.

Store password hashes using password_hash and verify passwords
using password_verify.

Regenerate the session identifier after successful login.
Logout must invalidate the authenticated session.

Permissions must be enforced on the server for every protected
operation, including requests submitted outside the interface.

Use CSRF tokens for state-changing forms.
Use parameterized SQL queries for submitted values.
Escape dynamic values when inserting them into HTML.

Keep database credentials outside publicly accessible folders
and outside version control. Commit configuration examples
containing placeholders only.

Demonstration account passwords are not committed, either in plain
text or as hashes of real passwords. README.md documents how to
configure the demonstration accounts locally. Any example uses
fictional placeholder values.

Any added dependency must be justified and checked for known
vulnerabilities.

### 6.1. Errors and logging

The application distinguishes three kinds of outcome (decision D017):

| Outcome | Examples | User sees | Logged |
|---|---|---|---|
| Validation error | Blank description or corrective actions, invalid technician | Specific message, entered text kept | No |
| Access refusal or state conflict | 403, 404, 405, 409 (for example, already approved, maintenance pending) | Specific page or message | No |
| Unexpected technical failure | Database error inside an operation, exception reaching the front controller | Generic message ("could not be saved", "Something went wrong") | Yes, one safe line |

`log_technical_failure()` (`src/logging.php`) writes to PHP's error log
only: a fixed operation name, the exception class, the SQLSTATE of
database errors, and the file and line relative to the project. It never
writes the exception message (PostgreSQL messages can contain row values,
such as form text or password hashes), the stack trace, request data or
credentials. The front controller disables `display_errors`; on the
server, PHP's `error_log` must point outside the public folder.

## 7. Testing

Use:
- Unit tests for calculations and isolated business rules.
- Integration tests for database operations, permissions and transactions.
- A small automated end-to-end test covering the main maintenance
  workflow, with a separate user session for each role.
- Manual interface checks, recorded separately from automated tests.

Unit and integration tests use PHPUnit, run from the official PHAR
distribution. The exact PHPUnit version is pinned, must be
compatible with the local PHP version, and is recorded in
README.md during installation. PHPUnit is a development tool only
and is not deployed.

The concurrency test for the equipment locking procedure uses
independent database connections, so that one transaction holds
the equipment lock while another attempts to create a report for
the same equipment. Concurrency tests run two operations in separate
PHP processes (`tests/Support/ConcurrentWorkers.php` and
`tests/Support/concurrent_worker.php`). A third "gate" connection
holds the relevant row lock (equipment for submissions, work order for
work order transitions) until PostgreSQL reports both operations waiting on it
(`pg_stat_activity`), then releases it.
Waits are bounded by time limits and database lock and statement
timeouts; no arbitrary sleeps are used.

Tests that call operations managing their own transactions cannot be
rolled back as a whole. They create fictional rows with unique
suffixes (`tests/Support/TestData.php`) and delete exactly those rows
afterwards, including when the test fails.

Tests must cover the scenarios defined in SPEC.md.

Database tests must use a separate test database with fictional data.
They must not modify demonstration or deployed application records.

Document the selected test tools and verified commands in README.md.
Record actual test results and remaining failures.

## 8. Development and deployment

Develop and test locally using PHP and PostgreSQL.

The local web server must serve the public directory.
Opening PHP files directly from disk does not execute the application.

For FEUP deployment (decisions D018 and D019; exact steps and execution
record in DEPLOYMENT.md; deployed on 2026-11-21, reachable only with the
FEUP VPN or on the FEUP network):
- Publish only `public/index.php` and `public/assets/` under
  `~/public_html/medasset/`, plus a server-specific `app_root.php`
  (see `config/app_root.example.php`) returning the private folder.
- Keep application source, templates, database scripts and private
  configuration in a private folder outside public_html (for example
  `~/medasset_app/`), inside the home folder (mode 700).
- Select the environment with the private file
  `config/local.environment.php` returning `production`, and configure
  `config/local.production.php` (see the example file).
- The session cookie path follows the application folder automatically.
- Set `app.error_log` to a file in the private folder; `index.php`
  disables `display_errors` (the Apache `php.ini` has it On).
- Confirm that PHP can access the private application files.
- The FEUP database is shared and its `public` schema contains objects
  of other accounts (including a `users` table). MedAsset uses only its
  own schema `medasset` (`db.schema` in the production configuration,
  required and never `public`): each connection sets
  `search_path` to that schema only, without `public`, so a missing table
  is an error and never a fallback to another account's table (D019).
- Apply the database with `database/setup/setup_production_database.php`
  (`--check` first, read-only). It creates the schema owned by the
  configured account, revokes all privileges of PUBLIC on it, and stops
  without changes if the schema belongs to another role.
- Verify the published URL and main workflows.

Before implementation and deployment, confirm the available PHP
version, PostgreSQL connection details, PDO PostgreSQL extension
and hosting restrictions.

Update this document if a confirmed hosting constraint requires
an architectural change.

## 9. Environment requirements

Version requirements are separate for the published application and
for the local test tools (decision D015):
- Published application (`public/`, `src/`, `views/`, `config/`):
  PHP 8.2 or later with `pdo_pgsql`, `session` and `mbstring`. Its newest
  language features are readonly classes and `#[\SensitiveParameter]`
  (PHP 8.2). The FEUP command-line PHP is 8.3.6.
- Local tests: PHPUnit 13.4.7 requires PHP 8.4.1 or later. PHPUnit is
  not deployed.

The local environment must provide:
- PHP with the `pdo_pgsql`, `session` and `mbstring` extensions.
- The extensions required by the pinned PHPUnit version,
  confirmed against its official requirements during installation.
- A running PostgreSQL server.
- A development database and a separate test database, accessed
  by a dedicated application database user.
- A tested PDO connection from PHP to each database.
- A Git repository with a `.gitignore` that excludes private
  configuration.

## 10. Open items

Status recorded on 2026-11-17. "Confirmed absent" means a query
showed the resource missing. "Not verified" means it has not been
checked yet.

| Item | Status | Evidence or next check |
|---|---|---|
| `mbstring` extension | Done | Enabled in the loaded `php.ini` on 2026-11-18. |
| PHPUnit PHAR | Done | PHPUnit 13.4.7 in `tools/phpunit.phar`, signature verified. See README.md. |
| Git repository and `.gitignore` | Done | Repository initialized on `main`. Ignore rules verified with `git check-ignore`. |
| README.md | Done (initial version) | Lists verified setup steps and pending work. |
| Assignment 1 mockups | Done | Compared by the developer on 2026-11-21 against the Assignment 1 PDF (pages 7–10, kept outside the repository); differences accepted and the current interface kept (MANUAL_REVIEW.md, D016). |
| `psql` on the terminal PATH | Confirmed absent in the PowerShell session checked | Installed under the PostgreSQL 18 `bin` folder. Optional convenience. |
| Development and test databases and their roles | Done | `medasset_dev` / `medasset_app` and `medasset_test` / `medasset_test_app`, created by `database/setup/`. |
| PDO connection from PHP to PostgreSQL | Done | `check_connection.php` passed for both databases, including the separation between environments. |
| Database schema | Current structure (D022) in `medasset_test` and `medasset_dev`; Assignment 2 structure in production | Both local databases migrated on 2026-12-15 (`medasset_dev` after a verified backup, see README.md). Production keeps its data and must be migrated with `migrate_database.php` (dry run and backup first) before the new code runs there. |
| URL `/medasset/api/v1` on gnomo | Done (server checks, 2026-12-15) | Apache PHP 8.3.6 (`apache2handler`) received PATH_INFO for `index.php/v1/check` and, with a `.htaccess` rewrite rule, for `api/v1/check` (`AllowOverride All`, `mod_rewrite` loaded). Custom request headers reach PHP. The agreed base URL is kept with `deploy/api.htaccess.example` (D024); not installed in the published application yet. |
| Outgoing HTTPS requests from the Apache PHP on gnomo | Done (server checks, 2026-12-15) | Apache PHP: `openssl`, `curl`, `allow_url_fopen` and the `https` wrapper available. PHP streams and cURL reached `https://gnomo.fe.up.pt/` (200) and the planned PharmaFlow base URL (404 = connected, nothing published there yet), with certificate verification. The command-line PHP has no `curl`. The PharmaFlow client uses PHP streams (D024). |
| Extensions required by PHPUnit | Done | `dom`, `filter`, `json`, `libxml`, `mbstring` and `xmlwriter` loaded. |
| FEUP PHP version, PostgreSQL version, `pdo_pgsql` and hosting restrictions | Not verified | Confirm before version-specific features and before deployment. On 2026-11-19, from the development machine: without VPN, `gnomo.fe.up.pt` (the host in the developer's FileZilla site) did not resolve. With the FEUP VPN (GlobalProtect): it resolves to an internal address, ports 22, 80 and 443 accept connections, and the web server answers `Server: Apache` without revealing PHP. Confirmed by the developer over SSH: command-line PHP 8.3.6 with `pdo_pgsql`, `mbstring` and `session`; `psql` client 16.15; `/home/<user>/public_html` exists. Also confirmed by the developer (2026-11-21): Ubuntu 24.04.5; home folder mode 700; `public_html` mode 755; Apache with mod_php 8.3, mpm-itk and userdir; Apache `php.ini` with `display_errors = On`, `error_log = syslog`; Apache logs not readable by the developer; PostgreSQL server 17.12, UTF8, CREATE allowed in `public`. Correction (2026-11-21): "no tables" was wrong; the query used `information_schema`, which hides tables without privileges. The step 7 `--check` (with `to_regclass()`) found `public.users` owned by another account, and `public` contains many objects of other accounts; MedAsset therefore uses its own schema `medasset` (D019), and the account can create schemas. Locally, the full suite passes on PHP 8.3.36 with PHPUnit 12.5.44. Confirmed at runtime by the temporary diagnostic page (DEPLOYMENT.md step 4, 2026-11-21): Apache PHP 8.3.6 (`apache2handler`) with `pdo_pgsql`, `mbstring` and `session`; PHP runs as the developer's user; HTTPS; private folder, configuration and log usable; database connection OK from the web server. Deployed on 2026-11-21 (commit `ad7fa3f`, schema `medasset`); browser checks with the VPN passed. Limitation: `gnomo.fe.up.pt` has no public DNS record, so the application is reachable only with the FEUP VPN or on the FEUP network; no public address of this hosting was found (DEPLOYMENT.md, execution record). |

## 11. Integration with PharmaFlow

Decisions: D021 to D027. Agreed points, implemented behaviour and
contracts: API.md.

### 11.1. Implemented (branch `assignment-3`, published on 2026-12-17)

- **Data model:** departments and equipment types (D022).
- **Department equipment query:** `department_equipment()` in
  `src/equipment.php` returns, for a department code and an optional
  type, each item with its availability and the counts, or the reason
  for rejection (unknown department or type). Availability reuses
  `PENDING_WORK_ORDER_EXISTS_SQL`. The result is a typed object,
  independent of the JSON contract.
- **API infrastructure (D023):** `public/api.php` and `src/api/`. No
  session, cookies, CSRF or HTML. The path comes from PATH_INFO
  (`api.php/v1/...`; `api/v1/...` with the server rewrite rule). Checks in
  order: HTTPS in production, configured key, `X-API-Key` (`hash_equals`
  against every key, never logged), path allowlist, method. JSON
  responses with the agreed error format; unexpected failures give a
  generic `internal_error` and a safe line in the private log (D017).
- **Technical endpoint:** `GET /api/v1/status`.
- **`GET /api/v1/equipment` (D025, contract accepted by PharmaFlow on
  2026-12-17):** in `src/api/equipment.php`; the query parameters and the
  JSON body are two small functions on top of `department_equipment()`.

- **PharmaFlow client (D026):** `src/integration/pharmaflow.php` is the
  generic transport: settings from the private configuration
  (`'pharmaflow' => ['base_url', 'api_key']`), one GET with PHP streams,
  HTTPS with certificate verification, the key in `X-API-Key`, a
  3-second limit for the whole request, no redirects, and checks of the
  status (200 only), content type, size (64 KiB) and JSON object. Every
  failure is a `PharmaFlowFailure` value with a safe message; failures
  are logged privately without URL, key or response (D017).
  `src/integration/equipment_demand.php` holds the agreed
  `GET /api/v1/equipment-demand` contract (D027): it builds the query
  (`type` only) and turns the JSON into a map "department code => open
  and urgent orders", adding zero for the departments PharmaFlow uses
  (`PHARMAFLOW_DEPARTMENT_CODES`) when they are missing from the answer.
- **Infusion pump demand (D026, D027):**
  `medication_equipment_demand()` in `src/equipment_demand.php` combines
  `count_department_equipment_by_type()` (one aggregate query, same
  availability rule) with that map, and returns rows with a demand state
  (`Reported`, `NotReported`, `Unavailable`) and the warnings. It
  receives the PharmaFlow call as a function, so it is tested without a
  network. `show_dashboard()` calls it after the permission check;
  `views/dashboard.php` only displays the result.
- **Wiring:** `public/index.php` passes a lazy settings loader
  (`load_pharmaflow_settings()`) to `handle_request()`, which gives it
  only to the handlers listed in `HANDLERS_USING_PHARMAFLOW` (the
  dashboard). Other pages never read the PharmaFlow settings.

The rest of the web interface is unchanged: it keeps its own entry
point, routes, sessions and CSRF checks.

Layers of the demand feature:

```
views/dashboard.php            display only (no SQL, no JSON)
src/web/handlers.php           permission check, then the two calls below
src/equipment_demand.php       business rule: combine, states, warnings
  |- src/data/equipment.php    SQL: pumps per department (MedAsset)
  '- src/integration/          PharmaFlow: contract + HTTP transport
```

Tests of the client and the dashboard use a simulated PharmaFlow
(`tests/Support/FakePharmaFlow.php`, a PHP built-in server with
`tests/Support/fake_pharmaflow.php`), reached through the test-only
variables `MEDASSET_TEST_PHARMAFLOW_URL` and `MEDASSET_TEST_PHARMAFLOW_KEY`,
which are read only when the environment is `test`.

### 11.2. Planned

- **`GET /api/v1/equipment`:** deploy it (contract agreed).
- **`GET /api/v1/equipment-demand`:** test against the real PharmaFlow
  API on the server, including HTTPS certificate verification, which
  cannot be tested locally (the local PHP builds have no `openssl`).
  If PharmaFlow confirms `RAD`, add it to `PHARMAFLOW_DEPARTMENT_CODES`.
- **Configuration.** Production keys (incoming and outgoing) and the
  real PharmaFlow base URL in the private production configuration,
  only when authorised.

### 11.3. Implemented locally, not published: external fault reporting (D028, D029)

- **Client authorization:** `authenticated_api_client()` (`src/api/auth.php`)
  returns the client of the key; `API_ROUTES` gives each route the
  permission it needs, checked with `api_client_can()` against
  `API_CLIENT_PERMISSIONS` (403 `forbidden` otherwise).
- **Business rule:** `submit_external_fault_report()` in
  `src/external_fault_reports.php`: client permission (again), key
  format, provisional request validation, SHA-256 of the normalised
  request.
- **Data:** `create_external_fault_report()` in `src/data/fault_reports.php`
  shares `lock_equipment_for_report()` and
  `insert_report_with_open_work_order()` with the web form path; adds the
  idempotency advisory lock (`IDEMPOTENCY_LOCK_SQL`), the replay or
  conflict, the department check and `ensure_external_account()`.
- **Migration 002** (`database/migrations/002_external_fault_reports.sql`)
  and `schema_state()` with the new state `migration_001` (published
  Assignment 3); `migrate_schema()` applies the missing migrations in
  order.
- **Reset:** `DEMO_ACTIVITY_TABLES` includes `external_fault_reports`.
- **Sign-in:** `authenticate_user()` and `require_signed_in_user()`
  refuse the role `external_system`.
- **Endpoint:** `POST /api/v1/fault-reports` routed in `API_ROUTES`
  (permission `report_faults`); `src/api/fault_reports.php` reads the
  JSON body (content type, 16 KiB, valid JSON) and maps the result to
  201/200 and the error codes (API.md section 7).
- **Display:** `REPORTED_BY_SQL` and `EXTERNAL_REPORT_JOIN_SQL`
  (`src/data/fault_reports.php`) return the external user and
  department; `views/partials/submitted_by.php` shows them with a "Via
  PharmaFlow" label in the work order details and the equipment
  history (internal reports unchanged).
- **Dashboard totals:** `demand_summary()` (`src/equipment_demand.php`)
  sums the rows already built, for display only.
