# MedAsset - Assignment 3 publication on gnomo, step by step
# (DEPLOYMENT.md, phases 3 to 7). Each step is ONE ssh session (FEUP
# password typed in this window) and is run only with the developer's
# explicit authorization. Steps that change the server ask for a typed
# confirmation phrase.
#
#   -Step hide                 Hides the application (moves index.php away).
#                              Then run production_backup.ps1 and
#                              restore_rehearsal.ps1 again.
#   -Step migrate              Requires: hidden, a backup taken after hiding
#                              (server copy present), a PASSED rehearsal of
#                              that backup, a release package of HEAD.
#                              Installs the release in ~/medasset_app_a3
#                              (checksums, syntax), copies the configuration
#                              and logs, runs migration 001 (dry run, then
#                              real) and adds the demonstration equipment.
#   -Step verify-migration     Read-only: repeats the checks made right after
#                              the migration (data of the backup preserved,
#                              structure, 5 new infusion pumps, still hidden).
#   -Step publish              Requires: migrated, keys in ~/.medasset-keys.
#                              Writes the keys into the new configuration
#                              (database section checked unchanged), points
#                              app_root.php to the new folder, copies the
#                              public files and .htaccess (removed at once if
#                              the site answers 500), index.php last.
#   -Step verify               Read-only checks of the real endpoints, of
#                              PharmaFlow with the agreed key, row counts and
#                              the private log. Prints status codes and
#                              counts only.
#   -Step restore-application  Code rollback: restores the Assignment 2
#                              public files (app_root.php -> ~/medasset_app)
#                              from the code backup. If the database was
#                              migrated, restore it first with
#                              production_db_rollback.ps1 and add
#                              -DatabaseRestored.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\publish_a3.ps1 -Step <step>

param(
    [ValidateSet('hide', 'migrate', 'verify-migration', 'publish', 'verify', 'restore-application')][string]$Step,
    [switch]$DatabaseRestored
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$ProjectRoot = Split-Path $PSScriptRoot -Parent

function Get-HideScript {
    return @'
set -e
umask 077
B="$HOME/medasset_backups"; P="$HOME/public_html/medasset"
mkdir -p "$B"; chmod 700 "$B"
if [ -f "$P/index.php" ]; then
  if [ -f "$B/index.php.a2" ]; then mv "$P/index.php" "$B/index.php.hidden-$(date -u +%Y%m%dT%H%M%SZ)"; else mv "$P/index.php" "$B/index.php.a2"; fi
  date -u +%Y%m%dT%H%M%SZ > "$B/hidden-at.txt"
  echo "state=hidden" >&2
else
  echo "state=already hidden" >&2
fi
echo "hidden_at=$(cat "$B/hidden-at.txt" 2>/dev/null)" >&2
echo "public_files=$(cd "$P" && find . -type f | sort | tr '\n' ' ')" >&2
'@
}

function Get-MigrateScript([string]$BackupTs, [string]$Commit, [int]$EquipmentBefore) {
    $script = @'
set -e
umask 077
H="$HOME"; B="$H/medasset_backups"; N="$H/medasset_app_a3"; OLD="$H/medasset_app"; P="$H/public_html/medasset"
[ ! -f "$P/index.php" ] || { echo "error=the application is not hidden (run -Step hide first)" >&2; exit 3; }
HID="$(cat "$B/hidden-at.txt" 2>/dev/null)"
[ -n "$HID" ] && [ "@@BACKUP_TS@@" \> "$HID" ] || { echo "error=the latest backup was not taken after hiding the application" >&2; exit 3; }
[ -s "$B/a2-db-@@BACKUP_TS@@.dump" ] && [ -s "$B/a2-code-@@BACKUP_TS@@.tar.gz" ] || { echo "error=the server copies of that backup are missing" >&2; exit 3; }
[ ! -e "$N" ] || { echo "error=medasset_app_a3 already exists (remove it after checking, then run again)" >&2; exit 3; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
cat > "$T/release.tar.gz"
echo "release_sha256=$(sha256sum "$T/release.tar.gz" | cut -d' ' -f1)" >&2
mkdir "$T/r"; tar -C "$T/r" -xzf "$T/release.tar.gz"
(cd "$T/r/private" && sha256sum -c --quiet SHA256SUMS) || { echo "error=release checksums differ" >&2; exit 3; }
echo "release_private_files=$(cd "$T/r/private" && find . -type f ! -name SHA256SUMS | wc -l)" >&2
bad=0
for f in $(cd "$T/r/private" && find src views database -name '*.php'); do php -l "$T/r/private/$f" >/dev/null 2>&1 || bad=$((bad+1)); done
[ "$bad" = 0 ] || { echo "error=$bad PHP file(s) with syntax errors" >&2; exit 3; }
echo "php_syntax=ok" >&2
mkdir -m 700 "$N"
cp -a "$T/r/private/." "$N/"
rm -f "$N/SHA256SUMS"
cp -a "$OLD/config" "$OLD/logs" "$N/"
RP="$B/release-public-@@COMMIT@@"; rm -rf "$RP"; mkdir -m 700 "$RP"; cp -a "$T/r/public/." "$RP/"
chmod -R go-rwx "$N"
echo "installed=medasset_app_a3" >&2
cd "$N"
php database/setup/migrate_database.php --environment=production --dry-run 1>&2
php database/setup/migrate_database.php --environment=production 1>&2
php database/setup/add_demo_equipment.php --environment=production --dry-run 1>&2
php database/setup/add_demo_equipment.php --environment=production 1>&2
date -u +%Y%m%dT%H%M%SZ > "$N/.migrated-at"
echo "migrated=yes" >&2
'@
    return $script.Replace('@@BACKUP_TS@@', $BackupTs).Replace('@@COMMIT@@', $Commit) + "`n" + (Get-MigrationCheckScript $EquipmentBefore)
}

# Read-only checks right after the migration, with the new code on gnomo
# (no tunnel, no database password). Prints "key=value" lines only: the
# fingerprints of the data of the backup and facts about the structure.
function Get-MigrationCheckScript([int]$EquipmentBefore) {
    $sql = Get-FingerprintSql -Migrated -FirstEquipment $EquipmentBefore
    $script = @'
cd "$HOME/medasset_app_a3"
P="$HOME/public_html/medasset"
if [ -f "$P/index.php" ]; then echo "check_still_hidden=no" >&2; else echo "check_still_hidden=yes" >&2; fi
php <<'PHP'
<?php
require 'src/bootstrap.php';
require 'database/setup/schema_setup.php';
$db = MedAsset\Data\load_database_config('config/local.production.php');
$pdo = MedAsset\Data\connect_database($db);
$pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
$out = function (string $k, $v): void { fwrite(STDERR, $k . '=' . $v . "\n"); };
$out('check_schema_state', schema_state($pdo, $db['schema']));
$sql = <<<'SQL'
@@SQL@@
SQL;
foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as $r) { $out('fp_' . $r[0], $r[1] . '|' . $r[2]); }
$value = fn (string $q) => $pdo->query($q)->fetchColumn();
$out('check_departments', $value('SELECT count(*) FROM departments'));
$out('check_migration_recorded', $value("SELECT count(*) FROM schema_migrations WHERE version = '001_departments_and_equipment_types'"));
$out('check_equipment_total', $value('SELECT count(*) FROM equipment'));
$out('check_new_infusion_pumps', $value("SELECT count(*) FROM equipment WHERE equipment_type = 'infusion_pump' AND code IN ('EQ-0007', 'EQ-0008', 'EQ-0009', 'EQ-0010', 'EQ-0011')"));
$rows = $pdo->query("SELECT department_code, count(*) FROM equipment WHERE equipment_type = 'infusion_pump' GROUP BY 1 ORDER BY 1")->fetchAll(PDO::FETCH_NUM);
$out('check_infusion_pumps_by_department', implode(' ', array_map(fn ($r) => $r[0] . ':' . $r[1], $rows)));
PHP
'@
    return $script.Replace('@@SQL@@', $sql)
}

# Compares the check lines with the manifest of the backup used for the
# migration. Returns the report lines and whether everything passed.
function Test-MigrationResult($Info, $Manifest) {
    $lines = [System.Collections.Generic.List[string]]::new(); $ok = $true
    $add = { param($name, $pass, $detail) $lines.Add(('{0}: {1}{2}' -f $name, $(if ($pass) { 'OK' } else { 'FAILED' }), $(if ($detail) { " ($detail)" } else { '' }))); if (-not $pass) { Set-Variable -Name ok -Value $false -Scope 1 } }
    foreach ($set in 'users', 'fault_reports', 'work_orders', 'equipment_core', 'equipment_departments') {
        $expected = $Manifest.fingerprints.$set
        $actual = "$($Info["fp_$set"])"
        & $add "Data preserved: $set" ($actual -eq "$($expected.rows)|$($expected.md5)") "$($expected.rows) rows"
    }
    & $add 'Structure equal to database/schema.sql' ($Info['check_schema_state'] -eq 'current') $Info['check_schema_state']
    & $add 'Departments table (5 shared codes)' ($Info['check_departments'] -eq '5') $Info['check_departments']
    & $add 'Migration 001 recorded' ($Info['check_migration_recorded'] -eq '1') ''
    & $add 'Five new infusion pumps (EQ-0007 to EQ-0011)' ($Info['check_new_infusion_pumps'] -eq '5') $Info['check_new_infusion_pumps']
    & $add 'Equipment items in total' ($Info['check_equipment_total'] -eq '11') $Info['check_equipment_total']
    & $add 'Infusion pumps by department' ($Info['check_infusion_pumps_by_department'] -eq 'CARD:1 ED:1 ICU:2 ONC:2') $Info['check_infusion_pumps_by_department']
    & $add 'Application still hidden' ($Info['check_still_hidden'] -eq 'yes') ''
    return @{ lines = $lines; ok = $ok }
}

function Get-PublishScript([string]$Commit, [string]$PharmaFlowUser) {
    $script = @'
set -e
umask 077
H="$HOME"; B="$H/medasset_backups"; N="$H/medasset_app_a3"; K="$H/.medasset-keys"; P="$H/public_html/medasset"
# The public files of the release installed by -Step migrate (same version
# as the private code), whatever the local commit is now.
set -- "$B"/release-public-*
[ "$#" = 1 ] && [ -d "$1" ] || { echo "error=expected exactly one release-public folder from -Step migrate" >&2; exit 3; }
RP="$1"; echo "release_public=$(basename "$RP")" >&2
[ -f "$N/.migrated-at" ] || { echo "error=the database was not migrated by -Step migrate" >&2; exit 3; }
[ -s "$K/incoming.key" ] && [ -s "$K/outgoing.key" ] || { echo "error=keys missing in ~/.medasset-keys (run production_keys.ps1)" >&2; exit 3; }
[ -f "$RP/index.php" ] && [ -f "$RP/api.php" ] && [ -f "$RP/assets/app.css" ] || { echo "error=release public files missing (run -Step migrate)" >&2; exit 3; }
php <<'PHP'
<?php
$home = getenv('HOME');
$file = "$home/medasset_app_a3/config/local.production.php";
$config = require $file;
$in = trim((string) file_get_contents("$home/.medasset-keys/incoming.key"));
$out = trim((string) file_get_contents("$home/.medasset-keys/outgoing.key"));
if (strlen($in) < 32 || strlen($out) < 32 || $in === $out || !is_array($config['db'] ?? null)) {
    fwrite(STDERR, "error=invalid keys or configuration\n");
    exit(3);
}
$new = $config;
$new['api']['keys']['pharmaflow'] = $in;
$new['pharmaflow'] = ['base_url' => 'https://gnomo.fe.up.pt/~@@PHARMAFLOW_USER@@/pharmaflow/public/api/v1', 'api_key' => $out];
$tmp = $file . '.new';
umask(077);
file_put_contents($tmp, "<?php\n\n// Private production configuration (never in Git). Written by\n// deploy/publish_a3.ps1 from the Assignment 2 file plus the API keys.\n\nreturn " . var_export($new, true) . ";\n");
$check = require $tmp;
if ($check['db'] !== $config['db'] || ($check['environment'] ?? null) !== ($config['environment'] ?? null)
    || $check['api']['keys']['pharmaflow'] !== $in || $check['pharmaflow']['api_key'] !== $out) {
    unlink($tmp);
    fwrite(STDERR, "error=configuration check failed; nothing changed\n");
    exit(3);
}
rename($tmp, $file);
chmod($file, 0600);
fwrite(STDERR, "config=keys written, database section unchanged\n");
PHP
printf '<?php\n\nreturn %s;\n' "'$N'" > "$P/app_root.php.new" && mv "$P/app_root.php.new" "$P/app_root.php"
mkdir -p "$P/assets"
cp "$RP/api.php" "$P/api.php"; cp "$RP/assets/app.css" "$P/assets/app.css"
printf '# MedAsset REST API URL rewriting (D021, D023)\nRewriteEngine On\nRewriteBase /~%s/medasset/\nRewriteRule ^api/v1/(.*)$ api.php/v1/$1 [L,QSA]\n' "$(whoami)" > "$P/.htaccess"
cp "$RP/index.php" "$P/index.php"
chmod 644 "$P/index.php" "$P/api.php" "$P/app_root.php" "$P/assets/app.css" "$P/.htaccess"
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "https://gnomo.fe.up.pt/~$(whoami)/medasset/" || echo 000)"
if [ "$code" = 500 ]; then rm -f "$P/.htaccess"; echo "htaccess=removed (the site answered 500 with it; API at api.php/v1)" >&2; code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "https://gnomo.fe.up.pt/~$(whoami)/medasset/" || echo 000)"; else echo "htaccess=installed" >&2; fi
echo "web_status=$code" >&2
echo "public_files=$(cd "$P" && find . -type f | sort | tr '\n' ' ')" >&2
'@
    return $script.Replace('@@COMMIT@@', $Commit).Replace('@@PHARMAFLOW_USER@@', $PharmaFlowUser)
}

function Get-VerifyScript {
    return @'
set -e
umask 077
K="$HOME/.medasset-keys"; U="https://gnomo.fe.up.pt/~$(whoami)/medasset"
# The private folder the published application uses (app_root.php).
N="$(php -r 'echo require getenv("HOME")."/public_html/medasset/app_root.php";')"
echo "active_folder=$(basename "$N")" >&2
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
printf 'X-API-Key: %s\n' "$(cat "$K/incoming.key")" > "$T/in.h"
printf 'X-API-Key: %s\n' "$(cat "$K/outgoing.key")" > "$T/out.h"
c() { curl -s -o "$T/body" -w '%{http_code}' --max-time 10 "$@" || echo 000; }
echo "web_sign_in_page=$(c "$U/") (password field: $(grep -c 'name="password"' "$T/body" || true))" >&2
echo "web_private_config_url=$(c "https://gnomo.fe.up.pt/~$(whoami)/$(basename "$N")/config/local.production.php")" >&2
echo "api_status_without_key=$(c "$U/api/v1/status")" >&2
echo "api_status_with_key=$(c -H @"$T/in.h" "$U/api/v1/status")" >&2
echo "api_status_path_info=$(c -H @"$T/in.h" "$U/api.php/v1/status")" >&2
s="$(c -H @"$T/in.h" "$U/api/v1/equipment?department=ICU&type=infusion_pump")"
echo "api_equipment_icu=$s $(php -r '$j=json_decode((string)file_get_contents($argv[1]),true); echo isset($j["counts"]["total"]) ? "total ".$j["counts"]["total"].", available ".$j["counts"]["available"] : "not the expected JSON";' "$T/body")" >&2
echo "api_unknown_department=$(c -H @"$T/in.h" "$U/api/v1/equipment?department=NEU")" >&2
# Read-only: a GET answers 405 when POST /api/v1/fault-reports is routed
# (version with migration 002), 404 before. Nothing is created.
echo "api_fault_reports_get=$(c -H @"$T/in.h" "$U/api/v1/fault-reports")" >&2
PF="$(php -r '$c=require $argv[1]; echo $c["pharmaflow"]["base_url"] ?? "";' "$N/config/local.production.php")"
s="$(c -H @"$T/out.h" "$PF/equipment-demand?type=infusion_pump")"
echo "pharmaflow_equipment_demand=$s $(php -r '$j=json_decode((string)file_get_contents($argv[1]),true); echo is_array($j) && ($j["type"] ?? "")==="infusion_pump" ? "type infusion_pump, departments ".count($j["departments"] ?? [])." , total_open_orders ".($j["total_open_orders"] ?? "?") : "not the expected JSON";' "$T/body")" >&2
cd "$N"
php -r 'require "src/bootstrap.php"; $pdo = MedAsset\Data\connect_database(MedAsset\Data\load_database_config("config/local.production.php")); foreach (["users","equipment","fault_reports","work_orders","departments"] as $t) { fwrite(STDERR, "rows_$t=" . $pdo->query("SELECT count(*) FROM $t")->fetchColumn() . "\n"); }'
# Dashboard as the demonstration manager: the password is read from the
# private file on gnomo into a temporary file (never printed, never on a
# command line) and sent with --data-urlencode password@file.
D="$N/config/local.production-demo-accounts.txt"
awk -F' [|] ' '$2=="demo.manager1"{printf "%s", $3}' "$D" > "$T/pw" 2>/dev/null || true
if [ -s "$T/pw" ]; then
  J="$T/cookies"
  c -c "$J" -b "$J" "$U/index.php?page=login" >/dev/null
  TOKEN="$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$T/body" | head -1)"
  echo "dashboard_sign_in=$(c -c "$J" -b "$J" --data-urlencode "csrf_token=$TOKEN" --data-urlencode "username=demo.manager1" --data-urlencode "password@$T/pw" "$U/index.php?page=login")" >&2
  echo "dashboard_page=$(c -c "$J" -b "$J" "$U/index.php?page=dashboard")" >&2
  php -r '$b = (string) file_get_contents($argv[1]);
    if (!preg_match("#<section[^>]*data-section=\"medication-demand\".*?</section>#s", $b, $m)) { fwrite(STDERR, "dashboard_demand=section not found\n"); exit; }
    $s = $m[0];
    fwrite(STDERR, "dashboard_simulated_notice=" . (str_contains($s, "data-demand-source=\"local-test-server\"") ? "yes" : "no") . "\n");
    fwrite(STDERR, "dashboard_demand=" . (preg_match("#data-demand-failure=\"([a-z_]+)\"#", $s, $f) ? "failure " . $f[1] : "reported") . "\n");
    preg_match_all("#<tr data-department=\"([A-Z]+)\">(.*?)</tr>#s", $s, $rows, PREG_SET_ORDER);
    $out = [];
    foreach ($rows as $r) {
      $cell = fn ($attr) => preg_match("#data-" . $attr . "=\"[^\"]*\">(.*?)</td>#s", $r[2], $x) ? trim(preg_replace("/\\s+/", " ", strip_tags($x[1]))) : "?";
      $out[] = $r[1] . " pumps " . $cell("operational-pumps") . ", open " . $cell("open-orders") . ", urgent " . $cell("urgent-orders");
    }
    fwrite(STDERR, "dashboard_rows=" . implode("; ", $out) . "\n");' "$T/body"
else
  echo "dashboard_sign_in=skipped (demonstration manager not found)" >&2
fi
LOG="$(php -r '$c=require "config/local.production.php"; echo $c["app"]["error_log"] ?? "";')"
if [ -n "$LOG" ] && [ -f "$LOG" ]; then
  echo "log_integration_failures=$(grep -c 'MedAsset integration failure' "$LOG" || true)" >&2
  echo "log_lines_last_hour=$(find "$LOG" -mmin -60 | wc -l) file(s) changed in the last hour" >&2
fi
'@
}

function Get-RestoreApplicationScript([string]$BackupTs, [bool]$DatabaseRestored) {
    $script = @'
set -e
H="$HOME"; B="$H/medasset_backups"; P="$H/public_html/medasset"; N="$H/medasset_app_a3"
if [ -f "$N/.migrated-at" ] && [ "@@DB_RESTORED@@" != 1 ]; then
  echo "error=the database was migrated: restore it first (production_db_rollback.ps1), then run with -DatabaseRestored" >&2; exit 3
fi
CODE="$B/a2-code-@@BACKUP_TS@@.tar.gz"
[ -s "$CODE" ] || { echo "error=code backup a2-code-@@BACKUP_TS@@.tar.gz not found" >&2; exit 3; }
# A backup taken while the application was hidden has no public index.php:
# the original one was kept by -Step hide as index.php.a2.
tar -tzf "$CODE" public_html/medasset/index.php >/dev/null 2>&1 || [ -f "$B/index.php.a2" ] || { echo "error=no Assignment 2 index.php in the code backup or in medasset_backups" >&2; exit 3; }
rm -f "$P/index.php" "$P/api.php" "$P/.htaccess"
tar -C "$H" -xzf "$CODE" public_html/medasset
[ -f "$P/index.php" ] || cp "$B/index.php.a2" "$P/index.php"
chmod 644 "$P/index.php"
[ -f "$N/.migrated-at" ] && mv "$N/.migrated-at" "$N/.migrated-at.rolled-back-$(date -u +%Y%m%dT%H%M%SZ)" || true
echo "state=Assignment 2 application restored" >&2
echo "app_root_points_to=$(php -r 'echo basename(require getenv("HOME")."/public_html/medasset/app_root.php");')" >&2
echo "public_files=$(cd "$P" && find . -type f | sort | tr '\n' ' ')" >&2
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "https://gnomo.fe.up.pt/~$(whoami)/medasset/" || echo 000)"
echo "web_status=$code" >&2
'@
    return $script.Replace('@@BACKUP_TS@@', $BackupTs).Replace('@@DB_RESTORED@@', $(if ($DatabaseRestored) { '1' } else { '0' }))
}

# Evaluates the verification lines. Two verdicts: the MedAsset publication
# itself, and the communication with PharmaFlow (which depends on the key
# PharmaFlow gave and on its server).
function Test-VerifyResult($Info, $Manifest) {
    $lines = [System.Collections.Generic.List[string]]::new(); $state = @{ medasset = $true; pharmaflow = $true }
    $add = { param($group, $name, $pass, $value) $lines.Add(('{0}: {1} ({2})' -f $name, $(if ($pass) { 'OK' } else { 'FAILED' }), $value)); if (-not $pass) { $state[$group] = $false } }
    $v = { param($k) "$($Info[$k])" }
    & $add medasset 'Sign-in page served' ((& $v 'web_sign_in_page') -match '^200 .*password field: [1-9]') (& $v 'web_sign_in_page')
    & $add medasset 'Private configuration not reachable' ((& $v 'web_private_config_url') -in '403', '404') (& $v 'web_private_config_url')
    & $add medasset 'API without key refused' ((& $v 'api_status_without_key') -eq '401') (& $v 'api_status_without_key')
    & $add medasset 'API status with the MedAsset key' ((& $v 'api_status_with_key') -eq '200') (& $v 'api_status_with_key')
    & $add medasset 'API through api.php (fallback)' ((& $v 'api_status_path_info') -eq '200') (& $v 'api_status_path_info')
    & $add medasset 'API equipment ICU infusion pumps' ((& $v 'api_equipment_icu') -match '^200 total 2,') (& $v 'api_equipment_icu')
    & $add medasset 'API unknown department' ((& $v 'api_unknown_department') -eq '404') (& $v 'api_unknown_department')
    foreach ($t in 'users', 'fault_reports', 'work_orders') { & $add medasset "Rows $t" ((& $v "rows_$t") -eq "$($Manifest.fingerprints.$t.rows)") (& $v "rows_$t") }
    & $add medasset 'Rows equipment' ((& $v 'rows_equipment') -eq '11') (& $v 'rows_equipment')
    & $add medasset 'Rows departments' ((& $v 'rows_departments') -eq '5') (& $v 'rows_departments')
    & $add medasset 'Dashboard sign-in (demonstration manager)' ((& $v 'dashboard_sign_in') -eq '303') (& $v 'dashboard_sign_in')
    & $add medasset 'Dashboard page' ((& $v 'dashboard_page') -eq '200') (& $v 'dashboard_page')
    & $add medasset 'No simulated-data notice' ((& $v 'dashboard_simulated_notice') -eq 'no') (& $v 'dashboard_simulated_notice')
    & $add pharmaflow 'PharmaFlow API with the agreed key' ((& $v 'pharmaflow_equipment_demand') -match '^200 type infusion_pump') (& $v 'pharmaflow_equipment_demand')
    & $add pharmaflow 'Dashboard section with PharmaFlow data' ((& $v 'dashboard_demand') -eq 'reported') (& $v 'dashboard_demand')
    if ($Info.Contains('dashboard_rows')) { $lines.Add('Dashboard rows: ' + (& $v 'dashboard_rows')) }
    if ($Info.Contains('log_integration_failures')) { $lines.Add('Integration failures in the private log: ' + (& $v 'log_integration_failures')) }
    return @{ lines = $lines; medasset = $state.medasset; pharmaflow = $state.pharmaflow }
}

function Write-VerifyVerdict($Evaluation, [string]$PharmaFlowStatus) {
    ''
    'Checks of the published application (read-only):'
    $Evaluation.lines
    ''
    'MedAsset publication: ' + $(if ($Evaluation.medasset) { 'PASSED' } else { 'FAILED' })
    'PharmaFlow communication: ' + $(if ($Evaluation.pharmaflow) { 'PASSED' } else { 'FAILED' })
    if (-not $Evaluation.pharmaflow) {
        $hint = switch -Regex ($PharmaFlowStatus) {
            '^401|^403' { 'PharmaFlow did not accept the key: ask PharmaFlow to compare the fingerprints, then store the right key with production_keys.ps1 -NoClipboard -ReplacePharmaFlowKey and run -Step publish again.'; break }
            '^000' { 'PharmaFlow could not be reached from gnomo (address or server down).'; break }
            '^404' { 'The PharmaFlow address or path is wrong (check the PharmaFlow user name in the base URL).'; break }
            default { 'PharmaFlow answered unexpectedly; the dashboard shows "not available" and the rest works.' }
        }
        "  $hint"
    }
}

function Confirm-Phrase([string]$Phrase) {
    $typed = Read-Host "Type exactly '$Phrase' to continue (anything else cancels)"
    if ($typed -cne $Phrase) { 'Cancelled. Nothing was done.'; exit 1 }
}

# The tests dot-source this file with $MEDASSET_PUBLISH_LIBRARY_ONLY set.
if ($MEDASSET_PUBLISH_LIBRARY_ONLY) { return }
if (-not $Step) { throw 'Choose a step: -Step hide | migrate | publish | verify | restore-application' }

$settings = Get-SavedSettings
$result = $null
switch ($Step) {
    'hide' {
        'Hides the application: the sign-in page stops being served until -Step publish or -Step restore-application.'
        Confirm-Phrase 'HIDE APPLICATION'
        $result = Invoke-GnomoScript $settings (Get-HideScript)
    }
    'migrate' {
        $m = Get-LatestManifest
        if (-not $m) { throw 'No backup manifest. Run production_backup.ps1 after hiding the application.' }
        $report = Join-Path (Split-Path $ProjectRoot -Parent) 'MedAsset_entrega\test-evidence'
        $passed = Get-ChildItem $report -Recurse -Filter "rehearsal-a2-db-$($m.taken_utc).txt" -ErrorAction SilentlyContinue |
            Where-Object { (Get-Content $_.FullName -Raw) -match 'Rehearsal: PASSED' }
        if (-not $passed) { throw "No PASSED rehearsal for the backup $($m.taken_utc). Run restore_rehearsal.ps1 first." }
        Push-Location $ProjectRoot
        try { $commit = (git rev-parse --short HEAD).Trim(); $dirty = [bool](git status --porcelain) } finally { Pop-Location }
        $package = Join-Path $DeployDir "release-$commit.tar.gz"
        if ($dirty -or -not (Test-Path $package)) { throw "No release package for the clean commit $commit. Run build_release.ps1." }
        "Backup used: $($m.taken_utc) (rehearsal PASSED). Release: $commit."
        'MIGRATES THE PRODUCTION DATABASE (migration 001) and installs the new version in ~/medasset_app_a3.'
        Confirm-Phrase 'MIGRATE PRODUCTION'
        $result = Invoke-GnomoScript $settings (Get-MigrateScript $m.taken_utc $commit ([int]$m.fingerprints.equipment.rows)) -InputFile $package
        if ($result.info['release_sha256'] -and $result.info['release_sha256'] -ne (Get-Sha256 $package)) { 'WARNING: the package changed in transit.' }
    }
    'verify-migration' {
        $m = Get-LatestManifest
        if (-not $m) { throw 'No backup manifest.' }
        $result = Invoke-GnomoScript $settings ("set -e`n" + (Get-MigrationCheckScript ([int]$m.fingerprints.equipment.rows)))
    }
    'publish' {
        Push-Location $ProjectRoot
        try { $commit = (git rev-parse --short HEAD).Trim() } finally { Pop-Location }
        $pfUser = Get-SavedValue $settings 'pharmaflow_user' 'FEUP username of PharmaFlow (in its base URL /~<user>/pharmaflow)'
        'Writes the API keys into the new configuration and makes the new version available.'
        Confirm-Phrase 'PUBLISH'
        $result = Invoke-GnomoScript $settings ((Get-PublishScript $commit $pfUser) + "`n" + (Get-VerifyScript))
    }
    'verify' {
        $result = Invoke-GnomoScript $settings (Get-VerifyScript)
    }
    'restore-application' {
        $m = Get-LatestManifest
        if (-not $m) { throw 'No backup manifest: the code backup to restore is unknown.' }
        "Restores the Assignment 2 public files from the code backup $($m.taken_utc)."
        Confirm-Phrase 'RESTORE APPLICATION'
        $result = Invoke-GnomoScript $settings (Get-RestoreApplicationScript $m.taken_utc $DatabaseRestored.IsPresent)
    }
}
if ($Step -in 'publish', 'verify' -and $result.exit -eq 0) {
    $evaluation = Test-VerifyResult $result.info (Get-LatestManifest)
    $pfStatus = "$($result.info['pharmaflow_equipment_demand'])"
    $keep = 'release_public', 'config', 'htaccess', 'web_status', 'public_files', 'active_folder'
    foreach ($k in @($result.info.Keys)) { if ($k -notin $keep) { $result.info.Remove($k) } }
    Write-RemoteResult $result
    Write-VerifyVerdict $evaluation $pfStatus
    if (-not $evaluation.medasset) {
        ''
        'The application is published but a check FAILED. Send this output before anything else.'
        'To go back to Assignment 2 (database and application):'
        '  1. powershell -ExecutionPolicy Bypass -File deploy\publish_a3.ps1 -Step hide'
        '  2. powershell -ExecutionPolicy Bypass -File deploy\production_db_rollback.ps1'
        '  3. powershell -ExecutionPolicy Bypass -File deploy\publish_a3.ps1 -Step restore-application -DatabaseRestored'
        exit 1
    }
    "Step '$Step' finished."
    exit 0
}
$checkFailed = $false
if ($Step -in 'migrate', 'verify-migration' -and $result.info.Contains('check_schema_state')) {
    $evaluation = Test-MigrationResult $result.info (Get-LatestManifest)
    foreach ($k in @($result.info.Keys)) { if ($k -like 'fp_*' -or $k -like 'check_*') { $result.info.Remove($k) } }
    Write-RemoteResult $result
    ''
    'Checks after the migration (read-only):'
    $evaluation.lines
    $checkFailed = -not $evaluation.ok
    if ($checkFailed) {
        ''
        'MIGRATION CHECKS FAILED. Keep the application hidden and do not publish. To go back:'
        '  1. powershell -ExecutionPolicy Bypass -File deploy\production_db_rollback.ps1'
        '  2. powershell -ExecutionPolicy Bypass -File deploy\publish_a3.ps1 -Step restore-application -DatabaseRestored'
        exit 1
    }
} else {
    Write-RemoteResult $result
}
if ($result.exit -ne 0) {
    "Step '$Step' FAILED" + $(if ($result.info['error']) { ": $($result.info['error'])" } else { ' (SSH login or connection, or a command on the server).' })
    if ($Step -eq 'migrate') {
        'The application stays hidden. The migration runs in one transaction: if it stopped, the database is unchanged.'
        'Send this output before anything else. If medasset_app_a3 was created, it must be checked and removed before a new attempt.'
    }
    exit 1
}
"Step '$Step' finished."
