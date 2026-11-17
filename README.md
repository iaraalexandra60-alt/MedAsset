# MedAsset

MedAsset is a web application for managing medical equipment in small
and medium-sized private hospitals. Healthcare professionals report
equipment faults, clinical engineering managers coordinate corrective
maintenance and approve return to service, and maintenance technicians
record their interventions.

It is an academic MVP for the Information Systems Architecture course
at FEUP, built with PHP and PostgreSQL.

**Current stage:** documentation and local version control only.
No application code, database scripts or tests exist yet.

## Project documents

| Document | Content |
|---|---|
| [SPEC.md](SPEC.md) | Scope, user stories, acceptance criteria, workflow rules and permission matrix. |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Technical structure, locking procedure, security, testing and environment requirements. |
| [DECISIONS.md](DECISIONS.md) | Recorded decisions and their reasons. |
| [CLAUDE.md](CLAUDE.md) | Instructions for the coding agent. |

## Verified setup

This section lists only steps that have been executed and checked.
Recorded on 2026-11-17 on Windows 11.

### Local tools

| Check | Command | Observed result |
|---|---|---|
| PHP version | `php -v` | PHP 8.5.12 (CLI, NTS, x64) |
| PHP configuration file | `php --ini` | `C:\tools\php\php.ini` loaded |
| PDO PostgreSQL driver | `php -r "print_r(PDO::getAvailableDrivers());"` | `pgsql` listed |
| PostgreSQL service | `Get-Service *postgres*` (PowerShell) | `postgresql-x64-18` running |
| PostgreSQL port | `Test-NetConnection 127.0.0.1 -Port 5432` (PowerShell) | Port accepts connections |
| psql client | `& "C:\Program Files\PostgreSQL\18\bin\psql.exe" --version` | psql 18.7 |
| Git | `git --version` | git 2.56.1.windows.1 |

The developer also verified a local `psql` connection to the
PostgreSQL server. The agent did not re-run that check.

`psql` is not on the PATH in the PowerShell session checked, so the
full path is used above.

The available `pgsql` driver only shows that PHP can communicate
with PostgreSQL. It does not prove that the application can connect
to its databases.

### Version control

The repository uses the `main` branch.

Private configuration is excluded by [.gitignore](.gitignore).
The ignore rules were verified with `git check-ignore`:

| Path | Status |
|---|---|
| `config/local.php` | Ignored |
| `config/local.test.php` | Ignored |
| `.env`, `.env.*` | Ignored |
| `*.log`, `logs/` | Ignored |
| `.phpunit.cache/`, `.phpunit.result.cache` | Ignored |
| `*.phar` (for example, `tools/phpunit.phar`) | Ignored |
| `config/local.example.php` | Eligible for version control |
| `config/local.test.example.php` | Eligible for version control |
| `.env.example` | Eligible for version control |

Example files must contain fictional placeholder values only.

## Pending work

These items are not done yet. No instructions for them are given
here until they are executed and verified.

| Item | Status |
|---|---|
| Development database, test database and application database user | Not verified whether they exist; not created. |
| PDO connection from PHP to each database | Not tested. |
| Private configuration files (`config/local.php`, `config/local.test.php`) | Not created. |
| `mbstring` PHP extension | Confirmed not loaded. Required by the project. |
| PHPUnit (official PHAR, pinned version) | Not installed. Version and required extensions to be confirmed. |
| Demonstration accounts | Setup procedure not defined yet. It will be documented here, without real passwords. |
| Running the application locally | Not available yet. |
| Running the tests | Not available yet. |
| Assignment 1 mockups | Not included in the project folder. |
| FEUP compatibility | PHP version, PostgreSQL version, `pdo_pgsql` and hosting restrictions not verified. |

See [ARCHITECTURE.md](ARCHITECTURE.md), section 10, for the full list
of open items.

## Credentials

Real passwords and database credentials are never committed.
They belong in the ignored private configuration files.
Any example in this repository uses fictional values.
