# MedAsset - FEUP Deployment Guide

**Status:** steps 1 to 4 executed by the developer on 2026-11-21, with
explicit authorization (results in "Execution record" below). Steps 5 to
10 are **not authorized yet**: the application files, tables and accounts
have not been transferred or created. Every step on the FEUP server
requires the developer's explicit authorization.
See decision D018 for the layout and ARCHITECTURE.md section 8.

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
diagnostic page in step 4), `config/local*` files from the local project,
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
| MedAsset tables present | 0 of 4 | If not 0, stop and review |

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

## Step 7 - Database

```
cd ~/medasset_app
php database/setup/setup_production_database.php --check
```

Expected (read-only): "Connected to the configured production
database.", "PostgreSQL: 17.x", "MedAsset tables present: none",
"Check finished. No changes made."

Only if the check is as expected:

```
php database/setup/setup_production_database.php
chmod 600 ~/medasset_app/config/local.production-demo-accounts.txt
```

Expected: "Schema applied.", five accounts created, six equipment items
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

## Rollback

- Hide the application: `rm ~/public_html/medasset/index.php` (or
  remove `~/public_html/medasset`).
- The private folder and the database tables stay; removing them needs a
  separate decision.

## Recording

Record in README.md the commit deployed, the diagnostic output, the
results of steps 7, 9 and 10, and any difference from this guide.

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
