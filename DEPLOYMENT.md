# MedAsset - FEUP Deployment Guide

**Status (Assignment 3, current):** published on 2026-12-17 with the
scripts of "Assignment 3 publication" (migration 001, version in
`~/medasset_app_a3`, API and PharmaFlow client working) and updated on
2026-12-21 with migration 002 (version in `~/medasset_app_d028`, with
`POST /api/v1/fault-reports`); official verification PASSED on
2026-12-21. Results in "Execution record". The earlier folders
(`~/medasset_app`, `~/medasset_app_a3`) and the backups are kept for
rollback until the assessment is over (phase 8).

The sections below keep the plans as they were prepared; each title
says whether and when it was executed.

**Status (Assignment 2):** deployed on 2026-11-21 (commit `ad7fa3f`), steps 1 to 10
executed by the developer with explicit authorization; results in
"Execution record" below. The application works with the FEUP VPN (or
on the FEUP network). It is **not reachable from the public Internet**:
`gnomo.fe.up.pt` has no public DNS record (step 10). See decisions D018
and D019 and ARCHITECTURE.md section 8.

## Conventions

| Name | Value |
|---|---|
| `<user>` | The developer's FEUP username (the same in the SSH login and the URL) |
| Home folder | `/home/<user>` (mode 700) |
| Private application folder | `/home/<user>/medasset_app` |
| Public application folder | `/home/<user>/public_html/medasset` |
| Expected URL | `https://gnomo.fe.up.pt/~<user>/medasset/` (confirmed in step 4) |
| Source | The local project at the commit that contains this guide, with `git status` clean |

All server commands run in the developer's own SSH session
(`ssh <user>@gnomo.fe.up.pt`, with the FEUP VPN connected). Files are
copied with FileZilla (SFTP) or `scp`. Passwords are typed only on the
server and are never copied from or into the local project.

**Never transferred:** `tests/`, `tools/`, `deploy/` (except the
diagnostic page in step 4 and the temporary pre-check script of phase
S), `config/local*` files from the local project,
`config/local.demo-accounts.txt`, `.git/`, `phpunit.xml`, the Markdown
documents, and the local-only scripts `database/setup/create_local_databases.sql`,
`setup_local_databases.ps1`, `check_connection.php`,
`apply_test_schema.php` and `setup_dev_database.php`.

## Step 1 - Read-only checks

```
ls -la ~ ~/public_html
```

Expected: no `medasset_app` in the home folder and no `medasset` in
`public_html`. If either exists, stop and review it before continuing.

## Step 2 - Folders

```
mkdir -p ~/medasset_app/config ~/medasset_app/logs ~/medasset_app/src/data ~/medasset_app/src/web ~/medasset_app/views ~/medasset_app/database/setup
mkdir -p ~/public_html/medasset/assets
chmod 700 ~/medasset_app ~/medasset_app/config ~/medasset_app/logs
chmod 755 ~/public_html/medasset ~/public_html/medasset/assets
```

| Folder | Mode | Contents |
|---|---|---|
| `/home/<user>/medasset_app` | 700 | Private application folder |
| `/home/<user>/medasset_app/config` | 700 | Private configuration (step 3) and production demonstration passwords (step 7) |
| `/home/<user>/medasset_app/logs` | 700 | Private log file `php-errors.log` |
| `/home/<user>/medasset_app/src` | inherited | Application code |
| `/home/<user>/medasset_app/src/data` | inherited | Data layer |
| `/home/<user>/medasset_app/src/web` | inherited | Request handling |
| `/home/<user>/medasset_app/views` | inherited | Templates |
| `/home/<user>/medasset_app/database` | inherited | `schema.sql` |
| `/home/<user>/medasset_app/database/setup` | inherited | Production setup scripts |
| `/home/<user>/public_html/medasset` | 755 | Public entry point |
| `/home/<user>/public_html/medasset/assets` | 755 | Stylesheet |

## Step 3 - Private configuration (created on the server)

Create each file with `nano` on the server.

`/home/<user>/medasset_app/config/local.environment.php`:

```php
<?php

return 'production';
```

`/home/<user>/medasset_app/config/local.production.php` (replace every
`<...>` with the values given by the course staff; type the password here
only):

```php
<?php

return [
    'environment' => 'production',
    'db' => [
        'host' => '<database host>',
        'port' => 5432,
        'name' => '<database name>',
        'user' => '<database user>',
        'password' => '<database password>',
        // Own schema of MedAsset (D019): never "public".
        'schema' => 'medasset',
    ],
    'app' => [
        'error_log' => '/home/<user>/medasset_app/logs/php-errors.log',
    ],
];
```

```
chmod 600 ~/medasset_app/config/local.environment.php ~/medasset_app/config/local.production.php
```

## Step 4 - Temporary diagnostic page (before the application)

1. Copy the local file `deploy/feup_diagnostic.php` to
   `/home/<user>/public_html/medasset/diag-7f3a9c2e5b41.php`.
2. With the VPN connected, open
   `https://gnomo.fe.up.pt/~<user>/medasset/diag-7f3a9c2e5b41.php`.
   This also confirms the URL format.
3. Copy the output (it contains no user names, database names or
   passwords) and compare it with the expected results.
4. Delete the page immediately, then reload the URL and confirm it
   returns "Not Found":

```
rm ~/public_html/medasset/diag-7f3a9c2e5b41.php
```

| Output line | Expected | If different |
|---|---|---|
| PHP version | 8.3.x (8.2 or later) | Stop |
| Extension pdo_pgsql, mbstring, session | yes | Stop |
| display_errors in php.ini | `'1'` (index.php turns it off at runtime) | Note only |
| open_basedir set | no | If yes, check that it includes `/home/<user>/medasset_app` |
| PHP runs as the owner of this file | yes | Stop: the private folder would not be readable |
| HTTPS | yes | Note: the session cookie would not get the Secure flag |
| Application URL path (cookie path) | `/~<user>/medasset/` | Note the real path; use it as the application URL |
| Private folder exists / readable by PHP | yes / yes | Stop |
| Production configuration readable by PHP | yes | Stop |
| Log folder writable / error_log can write | yes / yes | Note: logs would go to syslog (not readable) |
| Session can be started and saved | yes | Stop |
| Connection | OK | Stop: check the configuration and the database access |
| PostgreSQL server | 17.x | Note |
| MedAsset schema exists / tables present in the schema | no / 0 of 4 (before step 7) | If the schema exists, stop and review |

Note: the first version of this page (used on 2026-11-21) counted the
tables through `information_schema` in `public`. That view hides tables
on which the account has no privileges, so "0 of 4" did not prove that
the database was empty (see the execution record). The current version
checks only the configured schema, with `to_regclass()`.

The page writes one test line to
`/home/<user>/medasset_app/logs/php-errors.log`; it can be kept.

## Step 5 - Private application files

Copy each local file to the exact server path:

| Local file (project root) | Server path |
|---|---|
| `src/auth.php` | `/home/<user>/medasset_app/src/auth.php` |
| `src/bootstrap.php` | `/home/<user>/medasset_app/src/bootstrap.php` |
| `src/dashboard.php` | `/home/<user>/medasset_app/src/dashboard.php` |
| `src/equipment.php` | `/home/<user>/medasset_app/src/equipment.php` |
| `src/fault_reports.php` | `/home/<user>/medasset_app/src/fault_reports.php` |
| `src/logging.php` | `/home/<user>/medasset_app/src/logging.php` |
| `src/permissions.php` | `/home/<user>/medasset_app/src/permissions.php` |
| `src/roles.php` | `/home/<user>/medasset_app/src/roles.php` |
| `src/validation.php` | `/home/<user>/medasset_app/src/validation.php` |
| `src/work_orders.php` | `/home/<user>/medasset_app/src/work_orders.php` |
| `src/data/dashboard.php` | `/home/<user>/medasset_app/src/data/dashboard.php` |
| `src/data/database.php` | `/home/<user>/medasset_app/src/data/database.php` |
| `src/data/equipment.php` | `/home/<user>/medasset_app/src/data/equipment.php` |
| `src/data/fault_reports.php` | `/home/<user>/medasset_app/src/data/fault_reports.php` |
| `src/data/users.php` | `/home/<user>/medasset_app/src/data/users.php` |
| `src/data/work_orders.php` | `/home/<user>/medasset_app/src/data/work_orders.php` |
| `src/web/environment.php` | `/home/<user>/medasset_app/src/web/environment.php` |
| `src/web/handlers.php` | `/home/<user>/medasset_app/src/web/handlers.php` |
| `src/web/http.php` | `/home/<user>/medasset_app/src/web/http.php` |
| `src/web/session.php` | `/home/<user>/medasset_app/src/web/session.php` |
| `views/dashboard.php` | `/home/<user>/medasset_app/views/dashboard.php` |
| `views/equipment.php` | `/home/<user>/medasset_app/views/equipment.php` |
| `views/error.php` | `/home/<user>/medasset_app/views/error.php` |
| `views/inventory.php` | `/home/<user>/medasset_app/views/inventory.php` |
| `views/layout.php` | `/home/<user>/medasset_app/views/layout.php` |
| `views/login.php` | `/home/<user>/medasset_app/views/login.php` |
| `views/report_confirmation.php` | `/home/<user>/medasset_app/views/report_confirmation.php` |
| `views/report_form.php` | `/home/<user>/medasset_app/views/report_form.php` |
| `views/work_order.php` | `/home/<user>/medasset_app/views/work_order.php` |
| `views/work_orders.php` | `/home/<user>/medasset_app/views/work_orders.php` |
| `database/schema.sql` | `/home/<user>/medasset_app/database/schema.sql` |
| `database/setup/schema_setup.php` | `/home/<user>/medasset_app/database/setup/schema_setup.php` |
| `database/setup/demo_data.php` | `/home/<user>/medasset_app/database/setup/demo_data.php` |
| `database/setup/setup_production_database.php` | `/home/<user>/medasset_app/database/setup/setup_production_database.php` |

Then remove access for other users (the home folder already blocks them):

```
chmod -R go-rwx ~/medasset_app
```

## Step 6 - Check the private files

```
find ~/medasset_app -type f | sort
```

Expected: exactly 36 files - the 34 files of step 5, plus
`config/local.environment.php` and `config/local.production.php`, plus
`logs/php-errors.log` if step 4 created it (37 in that case).

```
cd ~/medasset_app && for f in $(find src views database -name '*.php'); do php -l "$f" | grep -v '^No syntax'; done
```

Expected: no output (no syntax errors with the server's PHP 8.3).

## Step 6b - Update for the MedAsset schema (D019)

Needed once, because steps 5 and 6 were executed before D019.

1. Copy again these four files (same server paths as in step 5):
   `src/data/database.php`, `src/web/environment.php`,
   `database/setup/schema_setup.php`,
   `database/setup/setup_production_database.php`.
2. Add the line `'schema' => 'medasset',` to the `db` section of
   `/home/<user>/medasset_app/config/local.production.php` with `nano`
   (as in step 3).
3. Check the SHA-256 of the four files against the values given for the
   deployed commit, the syntax (`php -l`), and that the file list of step
   6 is unchanged (34 application files).

## Step 7 - Database

```
cd ~/medasset_app
php database/setup/setup_production_database.php --check
```

Expected (read-only): "Connected to the configured production
database.", "PostgreSQL: 17.x", "MedAsset schema: medasset",
"Schema exists: no", "MedAsset tables present in the schema: none",
"Check finished. No changes made." Tables of other accounts in
`public` are not MedAsset tables and are ignored.

If the schema already exists, the check also reports whether the
configured user owns it and whether other roles have privileges on it;
stop and review unless it is owned by the configured user and has no
MedAsset tables or all of them with the expected columns.

Only if the check is as expected:

```
php database/setup/setup_production_database.php
chmod 600 ~/medasset_app/config/local.production-demo-accounts.txt
```

Expected: "Schema medasset created, owned by the configured user,
without privileges for other roles.", "Schema applied.", five accounts
created, six equipment items
created, the passwords written to
`/home/<user>/medasset_app/config/local.production-demo-accounts.txt`
(not displayed), the demonstration fault report created, "Production
database ready." The demonstration passwords are read with
`cat` in the SSH session only.

## Step 8 - Make the application available

In this order (until `index.php` exists, nothing of the application is
served):

1. Create `/home/<user>/public_html/medasset/app_root.php` with `nano`:

   ```php
   <?php

   return '/home/<user>/medasset_app';
   ```

2. Copy `public/assets/app.css` to `/home/<user>/public_html/medasset/assets/app.css`.
3. Copy `public/index.php` to `/home/<user>/public_html/medasset/index.php`.

```
chmod 644 ~/public_html/medasset/index.php ~/public_html/medasset/app_root.php ~/public_html/medasset/assets/app.css
find ~/public_html/medasset -type f | sort
```

Expected: exactly `app_root.php`, `assets/app.css` and `index.php`.

## Step 9 - Verification with the VPN

| Check | Expected |
|---|---|
| Open `https://gnomo.fe.up.pt/~<user>/medasset/` | Sign-in page with the stylesheet |
| Sign in with a production demonstration account | Inventory with EQ-0001 to EQ-0006; EQ-0003 Unavailable |
| Browser developer tools, session cookie | `MEDASSET_SESSION`, `Path=/~<user>/medasset/`, `HttpOnly`, `SameSite=Lax`, `Secure` |
| Main workflow (report, assign, start, complete, approve) with the demonstration accounts | As in MANUAL_REVIEW.md R1, W1, W3, W5 |
| Access refusals (for example A2, A3, A5) | "Access denied" |
| Open `https://gnomo.fe.up.pt/~<user>/medasset/app_root.php` | Empty page (no path shown) |
| Open `https://gnomo.fe.up.pt/~<user>/medasset_app/config/local.production.php` | Not Found (the private folder is not under public_html) |
| `tail -n 5 ~/medasset_app/logs/php-errors.log` | Only the diagnostic test line (no technical failures) |

## Step 10 - Access without the VPN

Disconnect the VPN and open `https://gnomo.fe.up.pt/~<user>/medasset/`
from the same computer (or from a phone on mobile data). Record whether
the page opens. On 2026-11-19 `gnomo.fe.up.pt` did not resolve without
the VPN, so the application may be reachable only from the FEUP network
or VPN; this affects how the professors can open it.

## Assignment 3 publication (historical plan, executed on 2026-12-17)

> **Historical plan.** Prepared on 2026-12-17 and executed by the
> developer the same day (phases S to 6; see "Execution record"). Phase 8
> (clean-up) waits for the end of the assessment. The published version
> was later updated with migration 002 (next section). The text below is
> the plan as it was prepared.

Prepared on 2026-12-17. Each phase needs the developer's authorization; stop at the first
result that differs from the expected one. Commands run in the
developer's SSH session on gnomo (VPN connected) unless marked "local".

Why the order matters: the Assignment 3 code reads `departments` and
`equipment.department_code`, and the migration removes
`equipment.department`, which the deployed Assignment 2 code reads. Old
code and new database (or the reverse) do not work together, so the
application is hidden during phases 3 to 5.

The new version goes to a **new private folder**
(`~/medasset_app_a3`); the deployed one (`~/medasset_app`) stays
untouched until the end, so a code rollback is a one-line change in
`app_root.php`.

Key rules for every phase:
- Passwords and API keys are typed or generated **on the server only**,
  never in Git, documentation, chat or e-mail.
- Never put a key or password in a command line (`ps` shows command
  lines to other users of the server). Use files with mode 600 and
  `curl -H @file`.
- Print lengths or "match/differ", never values.

### Order with the scripts (prepared 2026-12-17)

All scripts are in `deploy/`, run in PowerShell from the project root
with the VPN connected (`powershell -ExecutionPolicy Bypass -File deploy\<script>`).
Each `publish_a3.ps1` step that changes the server asks for a typed
phrase. Nothing below runs without the developer's authorization.

| # | Command | Passwords | Changes |
|---|---|---|---|
| 1 | `production_keys.ps1` | FEUP | Only `~/.medasset-keys` (MedAsset key generated, PharmaFlow key stored); the MedAsset key goes to the clipboard for a private message to PharmaFlow |
| 2 | `build_release.ps1` | - | Local package of the pushed commit |
| 3 | `publish_a3.ps1 -Step hide` | FEUP | Application hidden |
| 4 | `production_backup.ps1` | database, FEUP x2 | Backups only (read-only on the database) |
| 5 | `restore_rehearsal.ps1` | - | Local only: restore, migration and rollback rehearsal of that backup |
| 6 | `publish_a3.ps1 -Step migrate` | FEUP | **Production database migrated**, new version installed in `~/medasset_app_a3` |
| 7 | `publish_a3.ps1 -Step publish` | FEUP | Keys in the new configuration; new version available |
| 8 | `publish_a3.ps1 -Step verify` | FEUP | Read-only checks of the real endpoints and of PharmaFlow |
| R1 | `production_db_rollback.ps1` | database, FEUP | Database back to the backup of step 4 (migrated schema kept aside) |
| R2 | `publish_a3.ps1 -Step restore-application [-DatabaseRestored]` | FEUP | Assignment 2 application back |

Steps 3 to 5 in one command, which stops at the first failure and never
migrates: `prepare_migration.ps1` (it also checks over HTTPS that the
sign-in page is no longer served).

Step 6 refuses to run unless the application is hidden, the latest
backup was taken after hiding (with its server copies), its rehearsal
PASSED, and a release package of the clean commit exists. Step 7
refuses without the migration of step 6 and both keys. Step R2 refuses
after a migration unless the database was restored first.

### Phase S - Server checks (read-only)

Goal: confirm, before any change, which backup tools the server has
and that migration 001 can convert the production data. Nothing
is changed except a temporary copy of the check script in the home
folder, removed at the end.

1. Copy the local file `deploy/feup_a3_precheck.php` with FileZilla to
   the home folder (`~`, **not** `public_html`). Local:
   `sha256sum deploy/feup_a3_precheck.php`.
2. In the SSH session:

   ```
   sha256sum ~/feup_a3_precheck.php
   php -v | head -1; php -m | grep -i '^pdo_pgsql$'
   pg_dump --version; pg_restore --version; psql --version
   curl --version | head -1
   df -h ~ | tail -1
   du -sh ~/medasset_app ~/public_html/medasset
   umask
   cd ~ && stat -c '%a %n' . medasset_app medasset_app/config medasset_app/logs public_html public_html/medasset medasset_app/config/* public_html/medasset/*
   find ~/medasset_app ~/public_html/medasset ! -user "$(whoami)" | wc -l
   ls -d ~/medasset_app_a3 ~/medasset_backups ~/.medasset-keys 2>&1
   ls ~/medasset_app/database/setup/
   php ~/feup_a3_precheck.php ~/medasset_app
   rm ~/feup_a3_precheck.php
   ```

| Command | Purpose | Expected |
|---|---|---|
| `sha256sum` | The uploaded script is the reviewed one | Same hash as the local file |
| `php -v`, `php -m` | The command-line PHP can run the scripts and reach PostgreSQL | 8.3.x; `pdo_pgsql` |
| `pg_dump`, `pg_restore`, `psql` | Backup tools exist and support the server version | Version 17 or later (server 17.12). Older or missing: the backup is made with PostgreSQL 17 tools on the development computer (phase 2) |
| `curl --version` | `curl -H @file` (phase 6) needs 7.55 or later | 7.55 or later |
| `df -h`, `du -sh` | Space for the backups and the second private folder | Free space well above the size of both folders plus the schema size |
| `umask` | New files private by default | `0077` or `0022` (the procedure sets modes explicitly) |
| `stat` | Current modes | `700` for `.`, `medasset_app`, `config`, `logs`; `600` for the configuration files; `755`/`644` under `public_html/medasset` |
| `find ... ! -user` | Every file belongs to the developer | `0` |
| `ls -d` | No leftovers of an earlier attempt | "No such file or directory" for all three |
| `ls .../setup/` | Which setup and reset scripts are deployed | Recorded (the old reset script must be replaced, phase 5) |
| `feup_a3_precheck.php` | PostgreSQL version, schema owner and rights, structure, row counts, schema size, values migration 001 cannot convert | `Structure: assignment2`, owner and create `yes`, unknown departments and names `none`, `Migration 001 compatible: yes` |

The script prints no host, database name, user or password, and runs in
a READ ONLY transaction. Send the developer's output to the agent
without the user name. **Any "NO", "missing" or unknown value: stop.**

### Phase 0 - Local preparation

1. Local: `git status` clean on `assignment-3`, full suite passed on both
   PHP versions, and the commit to publish recorded (`git rev-parse
   --short HEAD`).
2. Local: list of the private files (47 for the Assignment 3
   publication; 51 since D028, D029 and the UI changes of 2026-12-19, with
   `src/external_fault_reports.php`, `src/api/fault_reports.php`,
   `views/partials/submitted_by.php` and migration 002) and their checksums (the file
   `SHA256SUMS-a3.txt` contains no secret and is uploaded with them):

   ```bash
   git ls-files src views database/schema.sql database/migrations database/setup/schema_setup.php database/setup/demo_data.php database/setup/setup_production_database.php database/setup/migrations.php database/setup/migrate_database.php database/setup/add_demo_equipment.php database/setup/demo_activity.php database/setup/reset_production_demo_activity.php > ../deploy-a3-files.txt
   wc -l < ../deploy-a3-files.txt          # expected: 51 (47 before D028)
   xargs sha256sum < ../deploy-a3-files.txt > ../SHA256SUMS-a3.txt
   sha256sum public/index.php public/api.php public/assets/app.css
   ```

3. Agree a time with PharmaFlow (their dashboard warning depends on
   `GET /api/v1/equipment` during phases 3 to 5).

### Phase 1 - API keys (production)

Two keys, one per direction (API.md section 1):

| Key | Who generates it | Where MedAsset keeps it |
|---|---|---|
| Incoming: PharmaFlow calls MedAsset | MedAsset, on gnomo | `'api' => ['keys' => ['pharmaflow' => ...]]` |
| Outgoing: MedAsset calls PharmaFlow | PharmaFlow | `'pharmaflow' => ['base_url' => ..., 'api_key' => ...]` |

1. Generate the incoming key into a private file (nothing is printed):

   ```
   mkdir -m 700 -p ~/.medasset-keys
   (umask 077; php -r 'echo bin2hex(random_bytes(32));' > ~/.medasset-keys/incoming.key)
   wc -c ~/.medasset-keys/incoming.key     # expected: 64
   ```

2. Give it to PharmaFlow through a private channel agreed between the
   two developers (for example in person, read in the SSH session), never
   by e-mail, Git, chat history or documents. Receive PharmaFlow's key for
   MedAsset the same way and store it in
   `~/.medasset-keys/outgoing.key` with `(umask 077; cat > ~/.medasset-keys/outgoing.key)`
   (paste, Enter, Ctrl+D).
3. The keys are written into the configuration in phase 4, step 3.

### Phase 2 - Backup and restore check

**Why the backup is made from the development computer.** Phase S
(2026-12-17) found PostgreSQL 17.12 on the database server but only
`pg_dump`, `pg_restore` and `psql` 16.16 on gnomo, which cannot dump a
newer server. Nothing is installed on gnomo. Instead, PostgreSQL 17
client tools run on the development computer and reach the database
through an **SSH tunnel** via gnomo, so the database sees the same
origin as the application. The same tools make the backup, the
mandatory isolated restore, and the rollback restore into production.

Local commands in this phase run in **PowerShell** (password prompts of
`psql` and `pg_dump` do not work reliably in Git Bash). Local folders are
**outside OneDrive and the repository**:

| Local folder | Contents |
|---|---|
| `%LOCALAPPDATA%\pgsql17` | PostgreSQL 17 binaries (zip, no installer, no administrator rights) |
| `%LOCALAPPDATA%\medasset-backups` | The production dump (private; contains the demonstration password hashes) |
| `%LOCALAPPDATA%\medasset-pg17-rehearsal` | Temporary PostgreSQL 17 instance for the restore and migration rehearsal |

1. **Local tools** (done on 2026-12-17, see the execution record):
   PostgreSQL 17.12 binaries in `%LOCALAPPDATA%\pgsql17`. Check them at
   any time with fictional data only (temporary instance on
   `127.0.0.1:5434`, deleted afterwards; it also rehearses the rollback
   method and a read-only session):

   ```powershell
   powershell -ExecutionPolicy Bypass -File deploy\pg17_selftest.ps1
   ```

   Expected: `Self-test: PASSED`.
2. **Tunnel and read-only connection check** in one script. It checks
   the tools, the VPN and the local port, opens the SSH tunnel in a
   separate window (127.0.0.1:15432 -> database host:5432 via gnomo),
   runs `psql` with `default_transaction_read_only=on`, and closes the
   tunnel. It reads the database host, port, name and user from
   `~/medasset_app/config/local.production.php` on gnomo over SSH (never
   the password), compares them with the values saved before (prints
   only match/differ) and keeps them in
   `%LOCALAPPDATA%\medasset-deploy\connection.json`; nothing is printed.
   Tunnel errors are written to a private log and explained in plain
   words (forwarding not allowed, connection refused, unknown host,
   timeout, SSH login refused). Passwords are typed only at the `ssh`
   (twice: configuration read and tunnel) and `psql` prompts:

   ```powershell
   powershell -ExecutionPolicy Bypass -File deploy\production_readonly_check.ps1
   ```

   Expected: `PostgreSQL server: 17.12`, `Read-only session: on`,
   `Connected as the configured user: yes`, the row counts of phase S,
   `Tunnel closed: yes`.
3. The same tunnel (`ssh -N -L 127.0.0.1:15432:<database host>:5432
   <user>@gnomo.fe.up.pt`, in its own window) is used by the backup and
   restore commands below; `$P17` is
   `"$env:LOCALAPPDATA\pgsql17\pgsql\bin"`.
**Automated (2026-12-17).** Steps 4 to 6 are done by one script, and
step 7 by another; the manual commands below document what they do.

```powershell
powershell -ExecutionPolicy Bypass -File deploy\production_backup.ps1     # steps 4-6, needs the passwords
powershell -ExecutionPolicy Bypass -File deploy\restore_rehearsal.ps1    # step 7, local only, no password
```

- `production_backup.ps1`: read-only session through the tunnel;
  fingerprints of every table (rows and md5 of all rows, no data shown)
  before and after `pg_dump` (must be equal); archive check; one SSH
  session that stores a second copy of the dump on gnomo (SHA-256
  checked there), makes the full code backup on gnomo, and downloads a
  local code copy **without** `medasset_app/config`; a manifest with
  hashes and fingerprints. Files in `%LOCALAPPDATA%\medasset-backups`
  and `~/medasset_backups` (700/600).
- `restore_rehearsal.ps1`: temporary PostgreSQL 17 on `127.0.0.1:5433`;
  full restore by a non-superuser role with the production role's name;
  fingerprints equal to production; pre-check; migration dry run and
  real run (users, fault reports, work orders, equipment identity and
  departments unchanged; second run changes nothing); rollback rehearsal
  (rename the migrated schema, restore the dump, data equal to production
  again); instance deleted. Report without data in
  `MedAsset_entrega\test-evidence\<date>_assignment3-restore-rehearsal`.
  `deploy/rehearsal_migrate.php` refuses anything but that local
  instance.
- Tested on 2026-12-17 with a **fictional** Assignment 2 database
  (rehearsal PASSED; with one fingerprint altered it FAILED as expected;
  the remote part of the backup and the binary transfer tested with a
  fictional home folder and `bash` in place of `ssh`).
- The application stays online until phase 3, so data can change after
  this backup. **Run `production_backup.ps1` again inside the
  maintenance window** (after hiding the application, phase 3 step 1)
  and use that dump for the migration and any rollback.

4. **Code backup on the server** (SSH session):

   ```
   mkdir -m 700 -p ~/medasset_backups
   tar -C ~ -czf ~/medasset_backups/a2-code-$(date -u +%Y%m%dT%H%MZ).tar.gz medasset_app public_html/medasset
   chmod 600 ~/medasset_backups/*.tar.gz
   tar -tzf ~/medasset_backups/a2-code-*.tar.gz | wc -l
   ```

5. **Row counts before the backup** (read-only, through the tunnel):

   ```powershell
   & "$P17\psql.exe" -h 127.0.0.1 -p 15432 -U <database user> -d <database name> -W -c "SELECT (SELECT count(*) FROM medasset.users) AS users, (SELECT count(*) FROM medasset.equipment) AS equipment, (SELECT count(*) FROM medasset.fault_reports) AS fault_reports, (SELECT count(*) FROM medasset.work_orders) AS work_orders"
   ```

   Phase S reported 5, 6, 10 and 10.
6. **Database backup** (custom format, only the `medasset` schema):

   ```powershell
   $B = "$env:LOCALAPPDATA\medasset-backups"; New-Item -ItemType Directory -Force $B | Out-Null
   $F = "$B\a2-db-$((Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmZ')).dump"
   & "$P17\pg_dump.exe" -h 127.0.0.1 -p 15432 -U <database user> -d <database name> -W -n medasset -Fc -f $F
   Get-FileHash $F -Algorithm SHA256
   & "$P17\pg_restore.exe" -l $F | Select-String 'SCHEMA|TABLE '
   ```

   Expected: the schema `medasset` and the four tables (definitions and
   `TABLE DATA`). Keep a second copy on the server: copy the dump with
   FileZilla to `~/medasset_backups/`, then `chmod 600` it and compare
   `sha256sum` with the local hash.
7. **Mandatory: full restore and migration rehearsal in an isolated
   PostgreSQL 17** (the same version as production). No production
   migration until every item passes. A temporary local instance, not
   a Windows service, only on `127.0.0.1:5433`, deleted afterwards:

   ```powershell
   $R = "$env:LOCALAPPDATA\medasset-pg17-rehearsal"
   & "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale
   & "$P17\pg_ctl.exe" -D $R -o "-p 5433 -c listen_addresses=127.0.0.1" -l "$R\server.log" start
   & "$P17\createdb.exe" -h 127.0.0.1 -p 5433 -U postgres medasset_restore_check
   & "$P17\pg_restore.exe" -h 127.0.0.1 -p 5433 -U postgres -d medasset_restore_check --no-owner --no-privileges --exit-on-error --single-transaction $F
   ```

   Then, against `medasset_restore_check` (script and exact commands
   prepared for this step, not run against production):
   - a. the row counts equal those of step 5;
   - b. `feup_a3_precheck.php` gives `Migration 001 compatible: yes`;
   - c. migration 001 dry run, then real: success, same counts,
     structure `assignment3`;
   - d. **rollback rehearsal**: `ALTER SCHEMA medasset RENAME TO
     medasset_failed_a3`, restore the dump again as above, and the
     counts and structure are those before the migration (step a).

   Afterwards: `& "$P17\pg_ctl.exe" -D $R stop`, delete `$R`, and record the
   results (no data) in the execution record. Any failure: stop.

### Phase 3 - Maintenance window and migration

1. Hide the application (keeps the file for rollback):

   ```
   mv ~/public_html/medasset/index.php ~/medasset_backups/index.php.a2
   ```

   The address must now answer "Not Found" or a directory error, not the
   sign-in page.
2. Create the new private folder with the configuration and log of the
   deployed one:

   ```
   mkdir -m 700 ~/medasset_app_a3
   cp -rp ~/medasset_app/config ~/medasset_app/logs ~/medasset_app_a3/
   ```

3. Copy the 47 files of phase 0 with FileZilla into `~/medasset_app_a3`,
   keeping their folders, plus `SHA256SUMS-a3.txt`. Then:

   ```
   cd ~/medasset_app_a3 && sha256sum -c SHA256SUMS-a3.txt | grep -v ': OK$'; echo "checked"
   for f in $(find src views database -name '*.php'); do php -l "$f" | grep -v '^No syntax'; done
   chmod -R go-rwx ~/medasset_app_a3
   ```

   Expected: only `checked` (every file OK, no syntax error).
4. Migration, first without keeping anything, then for real:

   ```
   cd ~/medasset_app_a3
   php database/setup/migrate_database.php --environment=production --dry-run
   php database/setup/migrate_database.php --environment=production
   php database/setup/add_demo_equipment.php --environment=production --dry-run
   php database/setup/add_demo_equipment.php --environment=production
   ```

   Expected: the dry run reports success and "rolled back"; the real run
   commits once; the equipment script creates only the missing
   demonstration items. Then repeat the counts of phase 2 step 3 (from
   `~/medasset_app_a3`): same users, fault reports and work orders, and
   more equipment only by the items just added.

### Phase 4 - Publish the new version

1. Point the public folder to the new private folder:

   ```
   printf '<?php\n\nreturn %s;\n' "'$HOME/medasset_app_a3'" > ~/public_html/medasset/app_root.php && chmod 644 ~/public_html/medasset/app_root.php
   ```

2. Copy with FileZilla `public/index.php`, `public/api.php` and
   `public/assets/app.css` to `~/public_html/medasset/` (and `assets/`),
   compare their SHA-256 with phase 0, then
   `chmod 644 ~/public_html/medasset/*.php ~/public_html/medasset/assets/app.css`.
3. Keys into the configuration. Edit
   `~/medasset_app_a3/config/local.production.php` with `nano` and add the
   `api` and `pharmaflow` sections as in
   `config/local.production.example.php`, pasting each key from its file
   (open it with `nano ~/.medasset-keys/incoming.key` in another SSH
   window). The PharmaFlow `base_url` is
   `https://gnomo.fe.up.pt/~<pharmaflow-user>/pharmaflow/public/api/v1`.
   Check without printing the keys:

   ```
   cd ~/medasset_app_a3 && php -r '$c=require "config/local.production.php"; $in=trim(file_get_contents(getenv("HOME")."/.medasset-keys/incoming.key")); $out=trim(file_get_contents(getenv("HOME")."/.medasset-keys/outgoing.key")); echo "incoming ", hash_equals($in, $c["api"]["keys"]["pharmaflow"] ?? "") ? "match" : "differ", PHP_EOL, "outgoing ", hash_equals($out, $c["pharmaflow"]["api_key"] ?? "") ? "match" : "differ", PHP_EOL, "base_url https: ", str_starts_with($c["pharmaflow"]["base_url"] ?? "", "https://") ? "yes" : "no", PHP_EOL;'
   chmod 600 config/local.production.php
   ```

4. URL rewriting for the agreed API address (D024), created on the
   server from `deploy/api.htaccess.example`:

   ```
   printf '# MedAsset REST API URL rewriting (D021, D023)\nRewriteEngine On\nRewriteBase /~%s/medasset/\nRewriteRule ^api/v1/(.*)$ api.php/v1/$1 [L,QSA]\n' "$(whoami)" > ~/public_html/medasset/.htaccess && chmod 644 ~/public_html/medasset/.htaccess
   ```

   If the sign-in page then answers 500, remove `.htaccess` at once; the
   API still works at `.../medasset/api.php/v1/...`.
5. Expected public files: `.htaccess`, `api.php`, `app_root.php`,
   `assets/app.css`, `index.php` (`find ~/public_html/medasset -type f | sort`).

### Phase 5 - Reset mechanism

The deployed reset script reads the removed `equipment.department`
column; the new `database/setup/demo_activity.php` and
`reset_production_demo_activity.php` were copied in phase 3. Check them
read-only:

```
cd ~/medasset_app_a3 && php database/setup/reset_production_demo_activity.php --backup
```

Expected: a new private file in `backups/` and the current fault reports
and work orders printed (no accounts or hashes). Run `--reset` only when
the developer decides to empty the demonstration activity (section
"Demonstration activity reset").

### Phase 6 - Tests of the real application and endpoints

With the VPN, after phase 4. Prepare a private header file for the
incoming key (`curl -H @file` keeps the key out of the command line):

```
H=~/.medasset-keys/incoming.header
(umask 077; printf 'X-API-Key: %s\n' "$(cat ~/.medasset-keys/incoming.key)" > "$H")
B="https://gnomo.fe.up.pt/~$(whoami)/medasset"
curl -sS -w ' %{http_code}\n' "$B/api/v1/status"                                   # 401, error unauthorized
curl -sS -w ' %{http_code}\n' -H @"$H" "$B/api/v1/status"                          # 200 {"status":"ok","api_version":"v1"}
curl -sS -w ' %{http_code}\n' -H @"$H" "$B/api/v1/equipment?department=ICU&type=infusion_pump"   # 200, counts and list
curl -sS -w ' %{http_code}\n' -H @"$H" "$B/api/v1/equipment?department=NEU"        # 404 unknown_department
curl -sS -w ' %{http_code}\n' -H @"$H" "$B/api.php/v1/status"                      # 200 (PATH_INFO fallback)
rm "$H"
```

Then:

| Check | Expected |
|---|---|
| Browser: sign-in, inventory, main workflow, refusals (as in Step 9) | As before; the inventory shows the departments and the added equipment |
| Browser as a manager: dashboard, "Infusion pump demand" | No "Simulated" notice; open and urgent orders equal to PharmaFlow's own numbers for the same moment; Radiology "Not reported by PharmaFlow" unless PharmaFlow lists it |
| PharmaFlow calls `GET /api/v1/equipment` from their server | Their page shows MedAsset's pumps; record the date and result |
| `tail -n 20 ~/medasset_app_a3/logs/php-errors.log` | No `MedAsset integration failure` and no technical failure (or a reason that explains a problem) |
| Session cookie, private URLs (as in Step 9) | Unchanged |

Record the results in "Execution record", as **real**
integration tests (the simulated ones stay recorded separately).

### Phase 7 - Rollback

Choose by the phase reached. Each needs the developer's decision.

| Situation | Rollback |
|---|---|
| Before phase 3 step 4 (database not migrated) | `mv ~/medasset_backups/index.php.a2 ~/public_html/medasset/index.php`; if `app_root.php` was changed, set it back to `'$HOME/medasset_app'`; remove `api.php` and `.htaccess`. The old application works again |
| Migration failed | It runs in one transaction: nothing was kept. Same as the row above |
| After the migration (problem in phases 4 to 6) | Prefer a fix in the new version. If the old version must come back: hide the application (move `index.php` away), restore the database from the phase 2 dump, then the code as in the first row |

Database restore into production (only with the dump verified in
phase 2 and the rollback rehearsal of phase 2 step 7d passed). The
application stays hidden. Local PowerShell, tunnel of phase 2 step 2
open, PostgreSQL 17 tools:

1. Keep the migrated schema for analysis instead of deleting it (needs
   no other change and is undone by renaming it back):

   ```powershell
   & "$P17\psql.exe" -h 127.0.0.1 -p 15432 -U <database user> -d <database name> -W -c "ALTER SCHEMA medasset RENAME TO medasset_failed_a3"
   ```

2. Restore the Assignment 2 schema from the dump, in one transaction
   (it recreates the schema `medasset` owned by the configured user,
   with the same rights):

   ```powershell
   & "$P17\pg_restore.exe" -h 127.0.0.1 -p 15432 -U <database user> -d <database name> -W --exit-on-error --single-transaction $F
   ```

3. Repeat the counts of phase 2 step 5: they must equal the counts
   before the migration. Then the code rollback (first row of the table
   above).
4. `medasset_failed_a3` is removed later, only by a separate decision.

### Phase 8 - Clean-up (not done yet: after the assessment)

**Only after the assessment is over.** Before that, the folders, keys
and backups below are needed for verification and rollback.

After the tests pass and PharmaFlow confirms:
- `rm -r ~/.medasset-keys` (the keys are in the configuration). Impact:
  the application keeps working (it reads the keys from its private
  configuration), but `publish_a3.ps1 -Step publish` stops with "keys
  missing in ~/.medasset-keys", and the read-only verification of
  `publish_a3.ps1` and `publish_002.ps1` (`-Step publish` and
  `-Step verify`) reads the keys from that folder, so its API and
  PharmaFlow checks fail; `production_keys.ps1` would generate a new
  MedAsset key, which would then have to be given to PharmaFlow again.
  Remove the folder only when no further publication or verification is
  planned;
- keep `~/medasset_backups` (mode 700) and the local
  `%LOCALAPPDATA%\medasset-backups` until the Assignment is graded, then
  delete both; they contain the database dump;
- the PostgreSQL 17 binaries in `%LOCALAPPDATA%\pgsql17` can be deleted
  after that too (they were never installed as a service);
- remove the old private folder `~/medasset_app` only by a separate
  decision (it is the code rollback);
- remove `config/local.production.php.bak-d019` (pending since
  2026-11-21);
- update "Status" at the top of this guide.

## Migration 002 update of the published Assignment 3 (executed on 2026-12-21)

Prepared on 2026-12-18 (D028); executed by the developer on 2026-12-21
(execution record below). Each step needs the developer's authorization. Since 2026-12-19 this
version also routes `POST /api/v1/fault-reports` (contract agreed with
PharmaFlow on 2026-12-21, D030).

The published version stays in `~/medasset_app_a3`; the new version goes
to `~/medasset_app_d028`, so the code rollback is pointing
`app_root.php` back. The backups now record the structure of the
database (`migration_001` here) and use the names `db-<time>` and
`code-<time>` (the Assignment 2 backups keep `a2-`); the code backup
includes `~/medasset_app_a3`, and its local copy has no `config` folder.

| # | Command | Passwords | Changes |
|---|---|---|---|
| 1 | `build_release.ps1` | - | Local package of the pushed commit (51 private files, with `POST /api/v1/fault-reports`) |
| 2 | `prepare_migration.ps1` | FEUP, database | Hides the application, backs up (structure `migration_001`), rehearses migration 002 and the rollback to `migration_001` locally (every row, Must have data) |
| 3 | `publish_002.ps1 -Step migrate` | FEUP | **Migration 002 in production**; new version in `~/medasset_app_d028`; checks: every row of the backup unchanged, structure current, migrations 001 and 002, no external report or technical account, 11 items, pumps CARD 1, ED 1, ICU 2, ONC 2, Must have data equal with the published and the new code, still hidden |
| 4 | `publish_002.ps1 -Step publish` | FEUP | `app_root.php` -> `~/medasset_app_d028` (keys copied with the configuration), public files, then the read-only verification (endpoints, PharmaFlow, dashboard, and `POST /api/v1/fault-reports` routed: a GET with the key answers 405; no report is created) |
| R1 | `production_db_rollback.ps1` | database, FEUP | Database back to the backup of step 2 (`migration_001`), migrated schema kept aside |
| R2 | `publish_002.ps1 -Step restore-application -DatabaseRestored` | FEUP | `app_root.php` -> `~/medasset_app_a3`, public files of the published version |

Tested locally with fictional data only (`deploy/test_deploy_002.ps1`,
evidence `MedAsset_entrega\test-evidence\2026-12-18_deployment-scripts-002\`).

## API server checks (D023, historical plan, executed on 2026-12-15)

> **Historical plan.** Parts A and B were run by the developer on
> 2026-12-15 (results recorded under parts A and B, and in D024); part C
> was carried out with the publication of 2026-12-17 (`.htaccess` and API
> files installed, production keys configured).

Goal: find out whether the agreed URL `/medasset/api/v1/...` can work on
gnomo (URL rewriting in `.htaccess`), whether PATH_INFO works as the
fallback (`/medasset/api.php/v1/...`), and whether the PHP used by Apache
can call another application over HTTPS (needed by the PharmaFlow
client). The command-line PHP and the Apache PHP are different programs
with different settings: only part B shows the Apache PHP.

### Part A - read-only commands over SSH

Nothing is created or changed. Some files may not be readable; then the
answer is "unknown".

```
php -v | head -1
php -m | grep -iE '^(openssl|curl)$'
php -r 'echo "allow_url_fopen=", ini_get("allow_url_fopen"), PHP_EOL;'
ls /etc/apache2/mods-enabled/ | grep -E 'rewrite|userdir|php'
grep -n -i 'AllowOverride' /etc/apache2/mods-enabled/userdir.conf
curl -sS -o /dev/null -w '%{http_code}\n' --max-time 5 https://gnomo.fe.up.pt/
curl -sS -o /dev/null -w '%{http_code}\n' --max-time 5 https://gnomo.fe.up.pt/~<pharmaflow-user>/pharmaflow/public/api/v1/
```

The last command reaches the PharmaFlow API base URL without a key; any
HTTP code (for example 401 or 404) shows that the server can reach it,
while `000` means no connection. These commands describe the
command-line PHP, the command-line `curl` and the Apache configuration
files, not the PHP used by Apache.
`AllowOverride` must include `FileInfo` (or `All`) for rewrite rules in
`.htaccess`.

Results reported by the developer (2026-12-15, part A only):

| Check | Result |
|---|---|
| Command-line PHP extensions | `openssl` present; `curl` absent |
| `allow_url_fopen` (command line) | `1` |
| Apache modules enabled | `php8.3`, `rewrite`, `userdir` |
| `userdir.conf` | `AllowOverride All` |
| `curl` to `https://gnomo.fe.up.pt/` | HTTP 200 |
| `curl` to the planned PharmaFlow API base URL | HTTP 404 (the server reaches it; nothing is published there yet) |

### Part B - temporary diagnostic folder (needs authorization)

Isolation and access:
- The page lives in its own randomly named folder
  `~/public_html/medasset-apidiag-<random>/` (mode 700). It does not read
  `~/medasset_app` or `~/public_html/medasset`.
- The token and the optional target address are stored outside
  `public_html`, in `~/.medasset-apidiag/` (mode 700, files 600), so a
  browser cannot reach them.
- The token is sent in the request header `X-Diagnostic-Token`, which is
  not written to the access logs (unlike a URL). The requests are made
  with `curl` in the SSH session itself, reading the token from its
  file, so the token is never displayed or typed.
- Without the right header the page answers "Not Found". It shows no
  user names, paths, keys or the target address.

All commands run in the developer's SSH session on gnomo (with the VPN).

1. Create the private folder, the public folder and the token (only the
   public folder name is printed):

   ```
   P=~/.medasset-apidiag
   D=~/public_html/medasset-apidiag-$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')
   mkdir -m 700 "$P" && mkdir -m 700 "$D" && (umask 077; head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$P/token.txt") && basename "$D"
   ```

   If `mkdir` reports that `~/.medasset-apidiag` exists, stop and remove
   the leftovers of an earlier check (step 6) first.

2. Copy `deploy/feup_api_diagnostic.php` with FileZilla into the folder
   printed in step 1, then:

   ```
   mv "$D/feup_api_diagnostic.php" "$D/index.php" && chmod 600 "$D/index.php" && sha256sum "$D/index.php"
   ```

   Compare the hash with the local file.

3. Optional - the PharmaFlow address for the outgoing HTTPS test (kept
   private, never shown by the page):

   ```
   (umask 077; printf '%s\n' 'https://gnomo.fe.up.pt/~<pharmaflow-user>/pharmaflow/public/api/v1/' > "$P/target.txt")
   ```

4. PATH_INFO, the Apache PHP and outgoing HTTPS:

   ```
   U="https://gnomo.fe.up.pt/~$(whoami)/$(basename "$D")"
   curl -sS -o /dev/null -w 'without token: %{http_code}\n' "$U/index.php/v1/check"
   curl -sS -o /dev/null -w 'token file via the web: %{http_code}\n' "https://gnomo.fe.up.pt/~$(whoami)/.medasset-apidiag/token.txt"
   curl -sS -H "X-Diagnostic-Token: $(cat "$P/token.txt")" "$U/index.php/v1/check"
   ```

   Expected: `without token: 404`, `token file via the web: 404`, then the
   page with `PATH_INFO received: /v1/check`,
   `Custom request header received: yes` (so `X-API-Key` will also reach
   PHP) and the lines for `openssl`, `curl`, `allow_url_fopen`,
   `mod_rewrite` and the outgoing HTTPS tests. If the page answers 403,
   run `chmod 755 "$D" && chmod 644 "$D/index.php"` and repeat.

5. URL rewriting:

   ```
   printf 'RewriteEngine On\nRewriteBase /~%s/%s/\nRewriteRule ^api/v1/(.*)$ index.php/v1/$1 [L]\n' "$(whoami)" "$(basename "$D")" > "$D/.htaccess" && chmod 644 "$D/.htaccess"
   curl -sS -H "X-Diagnostic-Token: $(cat "$P/token.txt")" "$U/api/v1/check"
   ```

   Expected: `PATH_INFO received: /v1/check` and
   `Reached through URL rewriting: yes`. A 500 error means rewrite rules
   are not allowed in `.htaccess` (only this folder is affected).

6. Delete everything and check:

   ```
   rm -r "$D" "$P"
   ls -la ~ ~/public_html
   curl -sS -o /dev/null -w 'page after removal: %{http_code}\n' "$U/index.php/v1/check"
   ```

   Expected: no `medasset-apidiag-*` folder in `public_html`, no
   `.medasset-apidiag` in the home folder, and `page after removal: 404`.

Results of part B, reported by the developer (2026-12-15). The SHA-256
of the uploaded page matched the local file
(`938006052e9535e333619eec0e65ca2abf2df5bfbe688dccf163b9f92edf1989`).

| Check (PHP used by Apache) | Result |
|---|---|
| PHP version / Server API | 8.3.6 / `apache2handler` |
| Extensions `openssl`, `curl`, `json` | yes, yes, yes (unlike the command-line PHP, the Apache PHP has `curl`) |
| `allow_url_fopen` / `https` stream wrapper | yes / yes |
| `mod_rewrite` loaded | yes |
| Request without the token | HTTP 404 |
| Token file requested through the web | HTTP 404 |
| HTTPS / custom request header reached PHP | yes / yes |
| `index.php/v1/check` (PATH_INFO) | `PATH_INFO received: /v1/check` |
| `api/v1/check` with the `.htaccess` rewrite rule | `PATH_INFO received: /v1/check`, `Reached through URL rewriting: yes` |
| Outgoing HTTPS to `https://gnomo.fe.up.pt/` | PHP streams: HTTP 200, certificate verified, 34 ms; cURL: HTTP 200, certificate verified |
| Outgoing HTTPS to the planned PharmaFlow API base URL | PHP streams: HTTP 404, certificate verified, 30 ms; cURL: HTTP 404, certificate verified |
| Cleanup | Both temporary folders removed; the page then answered 404 |

The 404 from PharmaFlow confirms HTTPS connectivity only; it says
nothing about PharmaFlow's business endpoints. The published application
and the production database were not changed.

Conclusion (D024): the agreed base URL `.../medasset/api/v1` can be used
with `deploy/api.htaccess.example`; the PharmaFlow client uses PHP streams.

### Part C - after the checks (needs authorization)

- If part B step 3 works: install `deploy/api.htaccess.example` as
  `~/public_html/medasset/.htaccess` (with `<user>` replaced) together
  with the API files. Otherwise, agree with PharmaFlow on the base URL
  `.../medasset/api.php/v1`.
- If the outgoing HTTPS test fails in the Apache PHP, the PharmaFlow
  client cannot work as planned; record it and discuss it before
  implementing the client.
- API files to publish later: `public/api.php` (to
  `~/public_html/medasset/api.php`) and the private files `src/api/*.php`
  and the updated `src/bootstrap.php`, plus the private `api` section of
  `config/local.production.php` with a production key (not generated
  yet).

## Demonstration activity reset (D020)

> **Do not run before the assessment is over.** Since migration 002 the
> reset also empties `external_fault_reports`, so it would delete the
> evidence of the real integration with PharmaFlow, including work order
> #11 (MANUAL_REVIEW.md, P2 to P4).

Empties the fault reports and work orders of the schema `medasset`, so
that every equipment item is Available and the dashboard has no history.
The five accounts (and their passwords) and the six equipment items are
kept. Nothing in `public` is read or changed.

1. Copy `database/setup/demo_activity.php` and
   `database/setup/reset_production_demo_activity.php` to
   `/home/<user>/medasset_app/database/setup/` and check their SHA-256.
2. Backup and export (read-only towards the database):

   ```
   cd ~/medasset_app && php database/setup/reset_production_demo_activity.php --backup
   ```

   Writes `backups/demo-activity-<UTC time>Z-<random>.jsonl` (folder 700,
   file 600) and prints the same rows: no accounts, passwords or hashes.
3. Only after the developer's approval:

   ```
   cd ~/medasset_app && php database/setup/reset_production_demo_activity.php --reset
   ```

   Writes another backup, then runs, in one transaction,
   `TRUNCATE TABLE "medasset".work_orders, "medasset".fault_reports RESTART IDENTITY`
   (without CASCADE), after checking that the schema belongs to the
   configured user, that the four tables exist and that no other table
   references the two activity tables. It rolls back if the accounts,
   password hashes or equipment changed or a row remains.

Do not run `setup_production_database.php` again afterwards unless the
demonstration fault on EQ-0003 should come back: it creates that fault
when EQ-0003 has no report.

## Demonstration password rotation (D031, available, not executed)

Prepared for later use; on 2026-12-21 the MedAsset developer decided to
keep the current passwords (DECISIONS.md D031). It changes only the
demonstration accounts listed in `deploy/rotate_demo_passwords.ps1`,
each only with its expected role and only while its password still
equals the exposed value, read in memory from a private document given
with `-ExposedDocument`. Each step runs in the developer's own PowerShell
window (FEUP password typed there), with the VPN connected.

| # | Command | Changes |
|---|---|---|
| 1 | `deploy\rotate_demo_passwords.ps1 -Step check -ExposedDocument <path>` | Nothing: per account, whether the current password is still the exposed one, whether the private files agree with the database, pending files, PHP session settings |
| 2 | `deploy\rotate_demo_passwords.ps1 -Step apply -ExposedDocument <path>` (phrase `ROTATE DEMO PASSWORDS`) | New random, distinct passwords generated on gnomo; staged files, one database transaction, files moved into place; checks and an HTTPS sign-in per rotated account, shown per account |
| R | `deploy\rotate_demo_passwords.ps1 -Step recover` (phrase `RECOVER ROTATION`) | Only after an interrupted apply: installs or discards the pending `*.rotation-new` files |
| 3 | `deploy\publish_002.ps1 -Step verify` | Nothing (read-only): sign-in of the demonstration manager, API, PharmaFlow |
| 4 | `deploy\production_backup.ps1` | New backup (database and code, including `~/medasset_app_d028`); earlier backups kept |

The new passwords are written only to the private credentials files on
gnomo and read by the developer only in their own SSH session. Tested
locally with fictional data (`deploy\test_rotate_demo_passwords.ps1`).

## Rollback (Assignment 2 guide)

- Hide the application: `rm ~/public_html/medasset/index.php` (or
  remove `~/public_html/medasset`).
- The private folder and the schema `medasset` with its tables stay;
  removing them needs a separate decision. Nothing outside the schema
  `medasset` is ever created, changed or removed by MedAsset.

## Recording

Record in "Execution record" the commit deployed, the diagnostic output, the
results of steps 7, 9 and 10, and any difference from this guide.

## Hosting checks and publication preparation (records, 2026-11-19 to 2026-11-21)

Records of the checks made before the first publication, moved from
README.md on 2026-12-22. At that time nothing had been published on the
FEUP server; the publication itself is in "Execution record" below.
The agent's checks of the diagnostic pages were local only (PHP built-in
server, without HTTPS or Apache); the checks on gnomo were run by the
developer.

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

## Execution record

### 2026-11-21 - steps 1 to 4 (executed by the developer)

Source: commit `ee25018`. Commands run in the developer's SSH session and
FileZilla; results reported by the developer.

| Step | Result |
|---|---|
| 1 | No `medasset_app` in the home folder; `public_html` empty. Home folder mode 700. |
| 2 | 11 folders created: `medasset_app`, `config` and `logs` with mode 700; `src`, `src/data`, `src/web`, `views`, `database`, `database/setup` with mode 755 (protected by the 700 parent folders); `public_html/medasset` and `assets` with mode 755. |
| 3 | `config/local.environment.php` and `config/local.production.php` created on the server, mode 600, no syntax errors; environment `production`; the five database fields set (checked without displaying them). |
| 4 | Diagnostic page uploaded as `diag-7f3a9c2e5b41.php`; SHA-256 verified before opening (`6fe8db0d…0ccca`, equal to the local file). Output below. Page deleted afterwards; the URL then returned "Not Found"; `public_html/medasset` contains only the empty `assets` folder. |

Diagnostic output (all lines as expected; no stop condition):

| Line | Result |
|---|---|
| PHP version / Server API | 8.3.6 / `apache2handler` |
| Extensions `pdo_pgsql`, `mbstring`, `session` | yes |
| `display_errors` in php.ini | `'1'` (expected; `index.php` turns it off at runtime) |
| `open_basedir` set | no |
| PHP runs as the owner of the file | yes (mpm-itk runs the user's requests as the user) |
| HTTPS | yes |
| Application URL path (cookie path) | `/~<user>/medasset/` |
| Private folder exists / readable by PHP | yes / yes |
| Production configuration readable by PHP | yes |
| Log folder writable / error_log can write to the private log | yes / yes |
| Session can be started and saved | yes |
| Database connection (read-only) | OK; PostgreSQL 17.12; MedAsset tables 0 of 4 |

Confirmed URL: `https://gnomo.fe.up.pt/~<user>/medasset/`.
The private log `/home/<user>/medasset_app/logs/php-errors.log` contains
the diagnostic test line.

### 2026-11-21 - steps 5 to 7 (executed by the developer)

Source: commit `6faf940`. Results reported by the developer.

| Step | Result |
|---|---|
| 5 | The 34 application files copied with FileZilla; `chmod -R go-rwx ~/medasset_app`. |
| 6 | All 34 SHA-256 checksums equal to the local files; 37 files in total (34 + two configuration files + `logs/php-errors.log`); no syntax errors with PHP 8.3; no group/other permissions. |
| 7 | `--check` connected with the expected identity and **stopped the deployment**: it reported the table `users` as present. Nothing was created. |

Analysis of the step 7 finding (read-only queries by the developer):

| Finding | Result |
|---|---|
| `public.users` | Exists, ordinary table, owned by **another account** of the course; the MedAsset account has no privileges on it ("permission denied"); statistics show no inserted rows |
| Visibility | Not listed by `information_schema` (it hides tables without privileges), but found by `to_regclass()` |
| Other objects in `public` | Many tables and sequences of other accounts (owner `postgres` or other users); `public` is shared by the course |
| MedAsset account | Can create schemas in the database |

**Correction:** the step 4 result "MedAsset tables 0 of 4" was wrongly
read as "the database is empty". It only meant that no MedAsset table was
visible through `information_schema` in `public`. The database is shared,
and `public` already contains objects of other accounts, including a
`users` table. Decision D019: MedAsset keeps its tables only in its own
schema `medasset`, owned by the developer's account, with no privileges
for other roles, and never reads or changes objects in `public`.

### 2026-11-21 - steps 6b to 10 (executed by the developer)

Source: commit `ad7fa3f`. Commands run in the developer's SSH session and
FileZilla; HTTP checks without a session run by the agent from the
development machine with the VPN; browser checks by the developer.

| Step | Result |
|---|---|
| 6b.1 | Four files copied. First check: `src/data/database.php` FAILED and 38 files: the new file had been dropped into `database/setup/`. Moved to `src/data/` (replacing the old version of the same application file); then the SHA-256 matched, syntax OK, 37 files. |
| 6b.2 | `'schema' => 'medasset'` added after the password line with `sed`, after a backup `config/local.production.php.bak-d019` (mode 600). Check: `production`, schema `medasset`, six `db` keys, both files mode 600. |
| 7 `--check` | Identity confirmed; PostgreSQL 17.12; schema `medasset` absent; no MedAsset table in it. |
| 7 | "Schema medasset created, owned by the configured user, without privileges for other roles."; "Schema applied."; five accounts and six equipment items created; passwords written to the private file (mode 600, not displayed); demonstration fault report for EQ-0003; "Production database ready." Second `--check`: schema owned by the configured user, no PUBLIC privileges, four tables, columns match. Nothing in `public` was created, changed or removed. |
| 8 | `app_root.php` created with `printf` from `$HOME` (it resolves to the private folder). The first FileZilla upload of `index.php` and `app.css` did not happen: the SFTP session had been closed by the server ("Disconnected from server"); an old failed queue entry (the misplaced `database.php`) was removed without retrying. After reconnecting: both SHA-256 OK, syntax OK, exactly three public files with mode 644; 39 private files (37 + demonstration passwords + configuration backup). |
| 9 (agent, no session) | Sign-in page 200 with stylesheet and CSRF field; `app.css` 200 (7797 bytes); `app_root.php` 200 and empty; private configuration URL 404; protected pages redirect (303) to sign-in; login POST without CSRF token 400. Cookie `MEDASSET_SESSION`, `path=/~<user>/medasset/`, `secure`, `HttpOnly`, `SameSite=Lax`. Headers: CSP, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Cache-Control: no-store`. Note: the server adds `X-Frame-Options: SAMEORIGIN` and a second `HttpOnly;Secure` to the cookie; the application sends `DENY` and `frame-ancestors 'none'`, so the stricter rule applies. |
| 9 (developer, browser with VPN) | All 10 checks passed: sign-in and navigation per role (N1); R1 on EQ-0001; A2; W1; A3; W3; A5; W5; dashboard; sign-out and back button. Dashboard afterwards: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 3 min, mean downtime 5 min, completeness 100%. Private log: only the two diagnostic test lines, no technical failures. |
| 10 | On mobile data, without Wi-Fi or VPN, the URL does not open. |
| Temporary files | No diagnostic page on the server (only `app_root.php`, `assets/app.css`, `index.php` under `public_html/medasset`). |

Public address investigation (agent, 2026-11-21, read-only requests):

| Host | Public DNS (8.8.8.8, 1.1.1.1) | Result through the public address |
|---|---|---|
| `gnomo.fe.up.pt` | Not found (resolves only with the VPN, to an internal address) | Not reachable: the cause of step 10 |
| `web.fe.up.pt` | Yes (Cloudflare) | `/~<user>/` redirects to `pages.up.pt/<user>`; `/~<user>/medasset/` redirects to itself (302 loop) |
| `paginas.fe.up.pt`, `pages.up.pt` | Yes (Cloudflare), a different server from `gnomo` | `/~<user>/medasset/` returns 403 "You don't have permission"; the files published on `gnomo` are not served there |

Conclusion: no public address of the current hosting was found. The
U.Porto personal pages service (`pages.up.pt`) appears to be a separate
hosting; its conditions (PHP, PostgreSQL access, activation) could not be
read automatically (the official page refuses automated clients) and
were not verified. Options, to be discussed before any change: ask the
course staff whether `gnomo` is meant to be reached only through the VPN
(likely for course work) or has a public address; or evaluate the
personal pages service. The publication was not changed.

Pending clean-up: `config/local.production.php.bak-d019` (contains the
database password, mode 600) can be removed now that the application
works.

### 2026-12-17 - Phase S, server checks (executed by the developer, read-only)

Source: commit `19f5368`; pre-check script uploaded to the home folder
and removed afterwards. Results reported by the developer.

| Check | Result |
|---|---|
| PHP (command line) / `pdo_pgsql` | 8.3.6 / available |
| PostgreSQL server | 17.12 |
| `pg_dump`, `pg_restore`, `psql` on gnomo | **16.16** (only `/usr/lib/postgresql/16/bin`): cannot dump the 17.12 server. Decision: PostgreSQL 17 tools on the development computer through an SSH tunnel (phase 2) |
| `curl` | 8.5.0 |
| Free space | 478 GB |
| `umask` | 0022 |
| Schema owned by the configured user / can create in it | yes / yes |
| Structure | `assignment2` |
| Rows | users 5, equipment 6, fault reports 10, work orders 10 |
| Schema size | 192 KiB |
| Values migration 001 cannot convert | none (departments and equipment names) |
| Migration 001 compatible | yes |

Nothing was changed on the server or in the database.

### 2026-12-17 - PostgreSQL 17 tools on the development computer (agent)

| Check | Result |
|---|---|
| Download | `postgresql-17.12-2-windows-x64-binaries.zip` from `get.enterprisedb.com` (HTTPS), 386 262 342 bytes (equal to the announced size), SHA-256 `520c8c6f19abb3b31fa83ec5e486e2f769eedd7593d94e60a7cda8a5bfb4df91`; all entries under `pgsql/`, none with `../`; zip deleted after extraction |
| Location | `%LOCALAPPDATA%\pgsql17` (outside OneDrive and Git); no installer, no service, no administrator rights |
| Versions | `pg_dump`, `pg_restore`, `psql`, `initdb`, `pg_ctl`, `createdb`: 17.12 |
| Signatures | `pg_dump`, `pg_restore`, `psql`, `postgres`: valid, EnterpriseDB Corporation |
| `deploy/pg17_selftest.ps1` (fictional data only) | Server 17.12; dump of one schema; rollback method (rename the changed schema, restore in one transaction): 6 rows back, migrated column absent, renamed schema kept; read-only session refuses writes; temporary instance removed. `Self-test: PASSED` |
| `deploy/production_readonly_check.ps1 -PrerequisitesOnly` | psql 17, ssh client, gnomo resolves (VPN), port 15432 free: all yes. The production connection itself needs the developer's passwords and was not run by the agent |

Nothing on gnomo or in the production database was changed.

### 2026-12-17 - First run of the read-only connection check (developer)

Result: prerequisites passed and the tunnel opened, but `psql` reported
"server closed the connection unexpectedly". Diagnosis by the agent
(values not displayed): the database host typed at the first run
resolves to the same address as gnomo (and has the length of
`gnomo.fe.up.pt`), where nothing listens on port 5432 (connection
refused from the development computer; gnomo has no PostgreSQL server,
only the 16.16 client tools). The tunnel therefore pointed to the wrong
host, and ssh closed each forwarded connection. Fix: the script now
reads the connection details from the production configuration on gnomo
and explains tunnel errors. Nothing was changed on the server or in the
database.

### 2026-12-17 - Read-only connection check through the tunnel (developer)

`deploy/production_readonly_check.ps1` (commit `6fb6048`), connection
details read from the production configuration on gnomo. Results
reported by the developer:

| Check | Result |
|---|---|
| PostgreSQL server | 17.12 |
| Read-only session | on |
| Connected as the configured user | yes |
| Rows | users 5, equipment 6, fault reports 10, work orders 10 (same as phase S) |
| Tunnel closed afterwards | yes |

Conclusion: the PostgreSQL 17 tools on the development computer reach
the production database through gnomo (SSH forwarding is allowed).
Nothing was changed.

### 2026-12-17 - Backup and restore rehearsal with production data (developer)

`deploy/production_backup.ps1` then `deploy/restore_rehearsal.ps1`
(commit `1822355`), both reported **PASSED** by the developer. Evidence
without data: `MedAsset_entrega\test-evidence\2026-12-17_assignment3-restore-rehearsal\`
(`backup-20261217T024951Z.txt`, `rehearsal-a2-db-20261217T024951Z.txt`).

| Check | Result |
|---|---|
| Dump | Taken 2026-12-17 02:49:51 UTC from PostgreSQL 17.12 with `pg_dump` 17.12; data unchanged during the dump; SHA-256 recorded; second copy on gnomo with the same SHA-256 |
| Code backup | Full copy on gnomo (58 entries); local copy without `medasset_app/config` (54 entries) |
| Rows | users 5, equipment 6, fault reports 10, work orders 10 |
| Isolated restore (PostgreSQL 17.12, non-superuser role) | Complete, one transaction; fingerprints of every table equal to production |
| Pre-check and migration dry run | Compatible; nothing kept |
| Migration | Applied; structure equal to `database/schema.sql`; users, fault reports, work orders, equipment identity and departments unchanged; second run changes nothing |
| Rollback rehearsal | Migrated schema renamed and dump restored; data and Assignment 2 structure back; migrated schema kept aside |
| Clean-up | Temporary instance stopped and deleted |

This backup is a rehearsal: the application was online. The backup is
repeated with the application hidden before the real migration.

### 2026-12-17 - Publication scripts tested locally (agent, fictional data)

`deploy/test_deploy_scripts.ps1` (evidence:
`MedAsset_entrega\test-evidence\2026-12-17_assignment3-publication-scripts\`):
temporary PostgreSQL 17 with the Assignment 2 structure and fictional
rows, a fictional home folder instead of gnomo, and a fake `curl`. It runs
the real release package and the real migration scripts. Result: all
checks OK (keys, hide, guards, migrate, publish with the `.htaccess`
fallback, verify, database rollback, application rollback).

Problems found and fixed while writing the test:
- The responses of the server were parsed with `[a-z_]+`, so names with
  digits (`release_sha256`) were missed; now `[a-z0-9_]+`.
- A backup taken while the application is hidden has no public
  `index.php`; `restore-application` now uses the original kept by
  `hide` (`index.php.a2`).
- Two mistakes of the first test runs, not of the scripts, now prevented
  by the test itself: (1) a faulty variable made the test's bash use the
  Windows profile folder as home, so it created `.medasset-keys` (a key
  generated by the test and the fictional test key) and an empty
  `medasset_backups` in `C:\Users\<user>`; both were checked and deleted.
  The test now sets the home inside each script and stops if it is not
  the test folder. (2) Git Bash put its own `curl` before the fake one, so
  a few read-only HTTP requests with the fictional test keys reached
  gnomo at non-existent addresses (`~<local user>/medasset`,
  `~fictional-pf/...`); no application or data was reached or changed.
  The fake `curl` is now a bash function, which always takes precedence.

### 2026-12-17 - Production API keys (developer)

`deploy/production_keys.ps1`: MedAsset key generated on gnomo (64
characters), PharmaFlow key for MedAsset stored (48 characters), folder
`~/.medasset-keys` mode 700, files 600. The MedAsset key was sent to
PharmaFlow privately. PharmaFlow has not confirmed the fingerprints yet
(the developer decided to continue; `publish_a3.ps1 -Step verify` will
show whether both keys work). Publication authorized by the developer,
starting with steps 3 to 5 only. (Later: both keys worked in the
verification of the same day, and the PharmaFlow developer confirmed the
calls in both directions on 2026-12-19.)

### 2026-12-17 - Preparation of the migration (developer)

`deploy/prepare_migration.ps1`: application hidden (sign-in page no
longer served), new backup `20261217T032035Z` taken with the application
hidden (users 5, equipment 6, fault reports 10, work orders 10; server
copy of the dump with the same SHA-256), restore, migration and rollback
rehearsal of that backup **PASSED** (evidence
`rehearsal-a2-db-20261217T032035Z.txt`). The application stays hidden.
Real migration authorized by the developer afterwards; publication not
yet.

### 2026-12-17 - Real migration of the production database (developer)

`deploy/publish_a3.ps1 -Step migrate` with backup `20261217T032035Z` and
release `3edf0ae`. All checks after the migration reported OK and the
step finished: data of the backup preserved (users, fault reports, work
orders, the 6 original equipment items with their departments),
structure equal to `database/schema.sql`, departments table with 5
rows, migration 001 recorded, the five new infusion pumps EQ-0007 to
EQ-0011, 11 equipment items, infusion pumps CARD 1, ED 1, ICU 2, ONC 2,
application still hidden. The new version is installed in
`~/medasset_app_a3`; `~/medasset_app` is unchanged. Publication
authorized by the developer afterwards.

### 2026-12-17 - Publication of the new version (developer)

`deploy/publish_a3.ps1 -Step publish` (keys written into the new
configuration, database section unchanged; `app_root.php` points to
`~/medasset_app_a3`; `index.php`, `api.php`, `assets/app.css` and
`.htaccess` installed) with the verification in the same session.
Reported by the developer: **MedAsset publication: PASSED** and
**PharmaFlow communication: PASSED** (sign-in page, private
configuration not reachable, API refused without key and answering with
the MedAsset key, `api.php` fallback, ICU infusion pumps, unknown
department 404, row counts equal to the backup, dashboard as the
demonstration manager without the simulated-data notice, real
`GET equipment-demand` of PharmaFlow with the agreed key).

Visual check of the production dashboard by the developer: Cardiology
and Emergency Department 0 open orders; Intensive Care Unit 2 open
orders, 1 urgent; Oncology 1 open order; Radiology "Not reported by
PharmaFlow"; no simulated-data notice.

Still pending at that date: PharmaFlow's confirmation of the key
fingerprints and of its own calls to `GET /api/v1/equipment` (confirmed
on 2026-12-19, see below); clean-up of phase 8 (keep the backups until
the Assignment is graded).

### 2026-12-17 - Note for the next publication (migration 002, D028)

Superseded by "Migration 002 update of the published Assignment 3"
(prepared on 2026-12-18).

### 2026-12-18 - Development database: migration 002 (agent, authorised)

`deploy/migrate_development.ps1` on the local `medasset_dev` (PostgreSQL
18): backup `dev-20261217T231835Z.dump` (pg_dump 18) proven restorable in
a temporary PostgreSQL 18 (data equal); dry run; migration
(`migration_001` -> `current`); every row of departments (5), users (5),
equipment (11), fault reports (6) and work orders (6) unchanged; no
external report or technical account; the Must have data (equipment API
per department, pumps per department, dashboard figures) equal before
and after. **PASSED.** The backup is kept in
`%LOCALAPPDATA%\medasset-backups` for a rollback
(`pg_restore --clean --if-exists -d medasset_dev <dump>`, only if needed).

### 2026-12-18 - Deployment scripts adapted to migration 002 (agent, fictional data)

- Backup, restore rehearsal and database rollback detect the structure
  (`assignment2`, `migration_001`, `current`) and compare every row of
  every table for the Assignment 3 structures.
- `publish_002.ps1` (migrate, verify-migration, publish, verify,
  restore-application) and `prepare_migration.ps1` for the update.
- Remote scripts are sent gzip-compressed (the long migration script
  exceeded the Windows command-line limit in the first test run).
- Tests: `test_deploy_002.ps1` 15 checks PASSED (hide, backup, rehearsal
  of 002 and of the rollback to `migration_001`, guards, migration with
  the real release, checks, publish, verify, database rollback,
  application rollback, Must have data equal after the rollback);
  `test_deploy_scripts.ps1` (Assignment 2 to 3 flow) 34 checks PASSED;
  rehearsal of the real Assignment 2 backup PASSED; Must have tests
  169 PASSED on PHP 8.5 and 8.3. Nothing was run on gnomo.

### 2026-12-19 - Confirmation by PharmaFlow (reported by the developer)

The PharmaFlow developer confirmed that `GET /api/v1/equipment` works with the
key MedAsset gave it, that its Availability warning and Equipment panel
are published with real MedAsset data, and that the MedAsset dashboard
receives real PharmaFlow data. Three of the four integration features
work in production. External fault reporting: not answered yet.

### 2026-12-19 - POST /api/v1/fault-reports implemented locally (agent)

Candidate contract (API.md section 7, D029), not published: production
still runs `~/medasset_app_a3` with migration 001. The migration 002
update procedure applies unchanged; the release now has 50 private
files, and `publish_002.ps1` also checks that the route answers (GET
with the key: 405). Tested locally only (fictional data).


### 2026-12-21 - Contract of POST /api/v1/fault-reports confirmed (reported by the developer)

The PharmaFlow developer confirmed the contract of API.md section 7 without
changes and published its "Report fault" button (D030). Production
still runs `~/medasset_app_a3` with migration 001; the publication with
migration 002 is prepared and needs the developer's authorization.

### 2026-12-21 - Final checks before the publication (agent, local, fictional data)

- Full suite: PHP 8.5.12 and 8.3.36, both `OK (632 tests, 3384
  assertions)` (DEVELOPMENT.md).
- Release package of `5015e97`: 51 private files + SHA256SUMS and 3
  public files; it holds only `src`, `views`, `database` and `public`, so
  later commits that change only documentation or `deploy/` publish the
  same code.
- **Fault found and fixed:** in a console with code page 65001 (UTF-8),
  Windows PowerShell 5.1 wrote a BOM (3 bytes) in front of the data sent
  on stdin by `Invoke-GnomoScript` (release package, keys). The migrate
  step refused the damaged package before changing the database
  (`test_deploy_002.ps1` FAILED (6), `test_deploy_scripts.ps1` FAILED
  (5); evidence `*-before-fix-FAILED.txt`). Fix in
  `deploy/medasset_deploy_common.ps1`: the process is started with UTF-8
  without BOM, and nothing is sent if a BOM would still be added. New
  check 0 in `test_deploy_002.ps1` sends the package with a UTF-8
  console and compares the SHA-256. After the fix: 16 and 34 checks
  PASSED. The publication of 2026-12-17 was not affected (its checks
  passed).
- Nothing was run on gnomo; production still runs `~/medasset_app_a3`
  with migration 001.

### 2026-12-21 - Preparation, migration 002 and publication (developer)

Results reported by the developer (screenshots); the local files were
checked by the agent.

- `prepare_migration.ps1`: **Preparation PASSED**. Backup
  `db-20261221T184230Z` (structure `migration_001`; departments 5,
  users 5, equipment 11, fault reports 10, work orders 10): dump SHA-256
  equal in the manifest, on gnomo and locally; `pg_restore --list`
  readable; code backups as recorded. Rehearsal PASSED (restore, data
  preserved, migration 002, rollback to `migration_001`). Evidence
  `MedAsset_entrega\test-evidence\2026-12-21_assignment3-restore-rehearsal\`.
- `publish_002.ps1 -Step migrate` with release `610945e`: all checks OK
  (reported by the developer).
- `publish_002.ps1 -Step publish`: `PharmaFlow communication: PASSED`;
  `MedAsset publication: FAILED` with the single line
  `POST /api/v1/fault-reports routed (a GET answers 405): FAILED ()`.

**Cause (script, not the application):** the local part of
`publish_002.ps1` removed the detailed values from the remote result
(to keep them off the screen) **before** reading
`api_fault_reports_get`, so it compared an empty value with 405. The
local tests did not cover this evaluation (they call the remote scripts
directly). Introduced in `d242dbb`.

**Read-only diagnosis** (developer, 2026-12-21, script outside the
repository, `MedAsset_entrega\diagnostics\diagnose_fault_reports_route.ps1`;
GET requests and SELECT queries only, no report created): GET
`/api/v1/fault-reports` and `/api.php/v1/fault-reports` with the key
405 with `Allow: POST`; unknown path 404; active folder
`medasset_app_d028`, migration marker present; migrations 001 and 002
recorded; no external report and no technical account; row counts equal
to the backup; no errors in the private log. From the agent's computer
(no key): sign-in page 200, new `app.css` served, API without key 401.

**Fix** (no change to the published code: the release holds only `src`,
`views`, `database` and `public`): `Test-Publish002Verify` reads every
value before `Remove-VerifyDetails` removes the details; two new checks
in `test_deploy_002.ps1` (route 405 gives PASSED and keeps the value;
404 gives FAILED). `prepare_migration.ps1` no longer suggests
`publish_a3.ps1 -Step restore-application` (that restores the
Assignment 2 files) but moving back the `index.php` kept by the hide
step. Tests: 18 and 34 checks PASSED (local, fictional data).

Pending: the first real report from PharmaFlow.

### 2026-12-21 - Official verification of the publication (developer)

`deploy/publish_002.ps1 -Step verify` at commit `4f21548` (read-only:
GET requests and row counts; nothing published, migrated or created).
Reported by the developer:

```
Integration failures in the private log: 0
POST /api/v1/fault-reports routed (a GET answers 405): OK (405)
MedAsset publication: PASSED
PharmaFlow communication: PASSED
Step 'verify' finished.
```

The publication with migration 002 is complete. Next: visual check of
the published application by the developer and the first real fault
report from the PharmaFlow developer.

### 2026-12-21 - Demonstration password rotation prepared, not executed

`deploy/rotate_demo_passwords.ps1` and its test (17 checks PASSED,
local, fictional data: recovery after a failure before and after the
database change, role check, distinct new passwords, HTTPS sign-in per
account, no password in any output). `production_backup.ps1` now also
backs up `~/medasset_app_d028`, without its `config` in the local copy,
and starts ssh without the UTF-8 BOM. Not executed, by decision of the
MedAsset developer (DECISIONS.md D031); no credential, configuration or
database row in production was changed.

### 2026-12-21 - Real fault report from PharmaFlow and workflow in production (reported by the MedAsset developer)

- A fault reported in PharmaFlow created work order #11 for EQ-0001 in
  MedAsset (`POST /api/v1/fault-reports`, first real report).
- The maintenance workflow of work order #11 was completed manually:
  assignment, intervention, completion and return-to-service approval.
- The dashboard showed 6 of 6 operational infusion pumps, then 5 of 6
  while EQ-0001 had the pending work order, and 6 of 6 after the
  approval; the dashboard was also checked on a phone.
- Pending at that date: the PharmaFlow developer's confirmation that
  EQ-0001 is shown as available again in PharmaFlow (received on
  2026-12-23, see below).

Recorded in MANUAL_REVIEW.md (P2 to P6). Nothing was changed by the
agent in production.

### 2026-12-22 - Production API keys compared with the Git history (developer, read-only)

Script outside the repository
(`MedAsset_entrega\diagnostics\compare_production_keys_with_history.ps1`,
self-test with fictional keys PASSED). This computer sent to gnomo only
the SHA-256 hashes of every run of 32 or more visible characters (and its
pieces between separators) in all commits of all branches and tags and
in the working tree; gnomo compared them with the hashes of its two keys.
No key and no hash of a key was shown or sent. Reported by the
developer:

```
exit=0
hashes_received: 3432
incoming_key_in_git_history: no
outgoing_key_in_git_history: no
```

Neither production key appears in the Git history. The count is one
more than in the self-test (3431) because commit `f5def87` was made in
between.

### 2026-12-23 - End-to-end test completed (confirmation received from the PharmaFlow developer)

Confirmation received on 2026-12-23. The check was made by the PharmaFlow
developer, not by us; the exact time of the check was not given.

- EQ-0001 is available again in PharmaFlow: the Ward equipment panel
  shows both ICU infusion pumps available and the message
  "2 infusion pumps available in ICU".
- With the earlier steps (2026-12-21: report from PharmaFlow, work order
  #11, EQ-0001 unavailable during the maintenance, intervention and
  approval in MedAsset), the end-to-end test of the integration is
  complete (MANUAL_REVIEW.md, P6 Done). The four integration features
  are implemented, published and validated.
- The PharmaFlow developer also confirmed that the `assignment-3` branch
  of PharmaFlow is the default branch of its repository and that the
  academic report links directly to it.

Documentation only; nothing was run or changed in production.
