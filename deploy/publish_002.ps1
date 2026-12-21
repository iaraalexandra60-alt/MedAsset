# MedAsset - update of the published Assignment 3 to the version with
# migration 002 (D028), step by step. Prepared; each step runs only with
# the developer's explicit authorization. This version routes
# POST /api/v1/fault-reports (D029, D030); -Step publish and -Step verify
# check it with a GET that must answer 405 (nothing is created).
#
# Before: publish_a3.ps1 -Step hide, production_backup.ps1 (it records
# the structure migration_001) and restore_rehearsal.ps1 (rehearses
# migration 002 and the rollback to migration_001) - prepare_migration.ps1
# runs the three.
#
# The new version goes to a NEW private folder ~/medasset_app_d028. The
# published ~/medasset_app_a3 is never changed: rolling back the code is
# pointing app_root.php to it again.
#
#   -Step migrate              Requires: hidden; latest backup taken after
#                              hiding, structure migration_001, server
#                              copies present, rehearsal PASSED; release of
#                              the clean HEAD. Installs the release in
#                              ~/medasset_app_d028 (checksums, syntax),
#                              copies the configuration (with the API keys)
#                              and logs of ~/medasset_app_a3, reads what the
#                              Must have features show with the published
#                              code, runs migration 002 (dry run, then
#                              real) and checks: every row of the backup
#                              unchanged, structure current, no external
#                              report or technical account yet, the same
#                              Must have data with the new code, still
#                              hidden.
#   -Step verify-migration     Repeats those checks (read-only).
#   -Step publish              app_root.php -> ~/medasset_app_d028, public
#                              files of the release (index.php last), then
#                              the read-only verification of publish_a3.ps1.
#   -Step verify               That verification alone.
#   -Step restore-application  Code rollback to ~/medasset_app_a3 (public
#                              files of the code backup, index.php of the
#                              published release). After migration 002,
#                              restore the database first with
#                              production_db_rollback.ps1 and add
#                              -DatabaseRestored.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\publish_002.ps1 -Step <step>

param(
    [ValidateSet('migrate', 'verify-migration', 'publish', 'verify', 'restore-application')][string]$Step,
    [switch]$DatabaseRestored
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
# publish_a3.ps1 is loaded as a library; its param() block would reset
# -Step and -DatabaseRestored in this scope, so they are kept and restored.
$requestedStep = $Step; $requestedDatabaseRestored = $DatabaseRestored
$MEDASSET_PUBLISH_LIBRARY_ONLY = $true
. (Join-Path $PSScriptRoot 'publish_a3.ps1')
$Step = $requestedStep; $DatabaseRestored = $requestedDatabaseRestored
$ProjectRoot = Split-Path $PSScriptRoot -Parent

# Read-only PHP run with the bootstrap of a given application folder:
# what the two Must have features show, as one md5 (and the pumps per
# department in clear, which are not personal data).
function Get-FeatureProbe([string]$FolderVariable, [string]$Label) {
    $probe = @'
php -r '
require $argv[1] . "/src/bootstrap.php";
$pdo = MedAsset\Data\connect_database(MedAsset\Data\load_database_config($argv[1] . "/config/local.production.php"));
$pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY");
$equipment = [];
foreach (["CARD", "ED", "ICU", "ONC", "RAD"] as $code) {
    $r = MedAsset\department_equipment($pdo, $code, "infusion_pump");
    $equipment[$code] = array_map(fn ($i) => $i["code"] . " " . $i["availability"]->value, $r->items);
}
$features = ["api" => $equipment, "demand" => MedAsset\Data\count_department_equipment_by_type($pdo, "infusion_pump"), "dashboard" => MedAsset\Data\fetch_dashboard_figures($pdo)];
fwrite(STDERR, "@@LABEL@@_md5=" . md5(json_encode($features)) . "\n");
' "@@FOLDER@@"
'@
    return $probe.Replace('@@LABEL@@', $Label).Replace('@@FOLDER@@', $FolderVariable)
}

function Get-Migrate002Script([string]$BackupTs, [string]$Prefix, [string]$Commit) {
    $script = @'
set -e
umask 077
H="$HOME"; B="$H/medasset_backups"; NEW="$H/medasset_app_d028"; CUR="$H/medasset_app_a3"; P="$H/public_html/medasset"
[ ! -f "$P/index.php" ] || { echo "error=the application is not hidden (run publish_a3.ps1 -Step hide first)" >&2; exit 3; }
[ "$(php -r 'echo require $argv[1];' "$P/app_root.php")" = "$CUR" ] || { echo "error=app_root.php does not point to medasset_app_a3" >&2; exit 3; }
HID="$(cat "$B/hidden-at.txt" 2>/dev/null)"
[ -n "$HID" ] && [ "@@BACKUP_TS@@" \> "$HID" ] || { echo "error=the latest backup was not taken after hiding the application" >&2; exit 3; }
[ -s "$B/@@PREFIX@@db-@@BACKUP_TS@@.dump" ] && [ -s "$B/@@PREFIX@@code-@@BACKUP_TS@@.tar.gz" ] || { echo "error=the server copies of that backup are missing" >&2; exit 3; }
[ ! -e "$NEW" ] || { echo "error=medasset_app_d028 already exists (remove it after checking, then run again)" >&2; exit 3; }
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
@@PROBE_BEFORE@@
mkdir -m 700 "$NEW"
cp -a "$T/r/private/." "$NEW/"
rm -f "$NEW/SHA256SUMS"
cp -a "$CUR/config" "$CUR/logs" "$NEW/" 2>/dev/null || cp -a "$CUR/config" "$NEW/"
RP="$B/release-public-d028-@@COMMIT@@"; rm -rf "$RP"; mkdir -m 700 "$RP"; cp -a "$T/r/public/." "$RP/"
chmod -R go-rwx "$NEW"
echo "installed=medasset_app_d028" >&2
cd "$NEW"
php database/setup/migrate_database.php --environment=production --dry-run 1>&2
php database/setup/migrate_database.php --environment=production 1>&2
date -u +%Y%m%dT%H%M%SZ > "$NEW/.migrated-at"
echo "migrated=yes" >&2
'@
    return $script.Replace('@@PROBE_BEFORE@@', (Get-FeatureProbe '$CUR' 'features_before')).Replace('@@BACKUP_TS@@', $BackupTs).Replace('@@PREFIX@@', $Prefix).Replace('@@COMMIT@@', $Commit) + "`n" + (Get-Migration002CheckScript)
}

# Read-only checks after migration 002, with the new code.
function Get-Migration002CheckScript {
    $sql = Get-TableFingerprintSql 'medasset'
    $script = @'
NEW="$HOME/medasset_app_d028"; P="$HOME/public_html/medasset"
if [ -f "$P/index.php" ]; then echo "check_still_hidden=no" >&2; else echo "check_still_hidden=yes" >&2; fi
cd "$NEW"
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
$out('check_migrations', $value("SELECT string_agg(version, ',' ORDER BY version) FROM schema_migrations"));
$out('check_external_reports', $value('SELECT count(*) FROM external_fault_reports'));
$out('check_technical_accounts', $value("SELECT count(*) FROM users WHERE role = 'external_system'"));
$out('check_equipment_total', $value('SELECT count(*) FROM equipment'));
$rows = $pdo->query("SELECT department_code, count(*) FROM equipment WHERE equipment_type = 'infusion_pump' GROUP BY 1 ORDER BY 1")->fetchAll(PDO::FETCH_NUM);
$out('check_infusion_pumps_by_department', implode(' ', array_map(fn ($r) => $r[0] . ':' . $r[1], $rows)));
PHP
@@PROBE_AFTER@@
'@
    return $script.Replace('@@SQL@@', $sql).Replace('@@PROBE_AFTER@@', (Get-FeatureProbe '$NEW' 'features_after'))
}

function Test-Migration002Result($Info, $Manifest) {
    $lines = [System.Collections.Generic.List[string]]::new(); $state = @{ ok = $true }
    $add = { param($name, $pass, $detail) $lines.Add(('{0}: {1}{2}' -f $name, $(if ($pass) { 'OK' } else { 'FAILED' }), $(if ($detail) { " ($detail)" } else { '' }))); if (-not $pass) { $state.ok = $false } }
    foreach ($table in $Assignment3Tables) {
        $expected = $Manifest.fingerprints.$table
        & $add "Every row unchanged: $table" ("$($Info["fp_$table"])" -eq "$($expected.rows)|$($expected.md5)") "$($expected.rows) rows"
    }
    & $add 'Structure equal to database/schema.sql' ($Info['check_schema_state'] -eq 'current') $Info['check_schema_state']
    & $add 'Migrations 001 and 002 recorded' ($Info['check_migrations'] -eq '001_departments_and_equipment_types,002_external_fault_reports') ''
    & $add 'No external report and no technical account yet' ($Info['check_external_reports'] -eq '0' -and $Info['check_technical_accounts'] -eq '0') ''
    & $add 'Equipment items in total' ($Info['check_equipment_total'] -eq '11') $Info['check_equipment_total']
    & $add 'Infusion pumps by department' ($Info['check_infusion_pumps_by_department'] -eq 'CARD:1 ED:1 ICU:2 ONC:2') $Info['check_infusion_pumps_by_department']
    if ($Info.Contains('features_before_md5')) {
        & $add 'Must have features show the same data with the new code' ($Info['features_after_md5'] -and $Info['features_after_md5'] -eq $Info['features_before_md5']) ''
    } else {
        & $add 'Must have features answer with the new code' ([bool]$Info['features_after_md5']) ''
    }
    & $add 'Application still hidden' ($Info['check_still_hidden'] -eq 'yes') ''
    return @{ lines = $lines; ok = $state.ok }
}

function Get-Publish002Script([string]$Commit) {
    $script = @'
set -e
umask 077
H="$HOME"; B="$H/medasset_backups"; NEW="$H/medasset_app_d028"; P="$H/public_html/medasset"; RP="$B/release-public-d028-@@COMMIT@@"
[ -f "$NEW/.migrated-at" ] || { echo "error=migration 002 was not run by -Step migrate" >&2; exit 3; }
[ -f "$RP/index.php" ] && [ -f "$RP/api.php" ] && [ -f "$RP/assets/app.css" ] || { echo "error=release public files missing (run -Step migrate with this commit)" >&2; exit 3; }
php -r '$c = require $argv[1]; exit(strlen($c["api"]["keys"]["pharmaflow"] ?? "") >= 32 && strlen($c["pharmaflow"]["api_key"] ?? "") >= 32 ? 0 : 1);' "$NEW/config/local.production.php" || { echo "error=the new configuration has no API keys" >&2; exit 3; }
echo "config=keys present (copied from medasset_app_a3)" >&2
printf '<?php\n\nreturn %s;\n' "'$NEW'" > "$P/app_root.php.new" && mv "$P/app_root.php.new" "$P/app_root.php"
mkdir -p "$P/assets"
cp "$RP/api.php" "$P/api.php"; cp "$RP/assets/app.css" "$P/assets/app.css"
[ -f "$P/.htaccess" ] || printf '# MedAsset REST API URL rewriting (D021, D023)\nRewriteEngine On\nRewriteBase /~%s/medasset/\nRewriteRule ^api/v1/(.*)$ api.php/v1/$1 [L,QSA]\n' "$(whoami)" > "$P/.htaccess"
cp "$RP/index.php" "$P/index.php"
chmod 644 "$P/index.php" "$P/api.php" "$P/app_root.php" "$P/assets/app.css" "$P/.htaccess"
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "https://gnomo.fe.up.pt/~$(whoami)/medasset/" || echo 000)"
if [ "$code" = 500 ]; then rm -f "$P/.htaccess"; echo "htaccess=removed (the site answered 500 with it; API at api.php/v1)" >&2; else echo "htaccess=kept" >&2; fi
echo "public_files=$(cd "$P" && find . -type f | sort | tr '\n' ' ')" >&2
'@
    return $script.Replace('@@COMMIT@@', $Commit)
}

function Get-Restore002Script([string]$BackupTs, [string]$Prefix, [bool]$DatabaseRestored) {
    $script = @'
set -e
H="$HOME"; B="$H/medasset_backups"; P="$H/public_html/medasset"; NEW="$H/medasset_app_d028"; CUR="$H/medasset_app_a3"
if [ -f "$NEW/.migrated-at" ] && [ "@@DB_RESTORED@@" != 1 ]; then
  echo "error=migration 002 was run: restore the database first (production_db_rollback.ps1), then run with -DatabaseRestored" >&2; exit 3
fi
CODE="$B/@@PREFIX@@code-@@BACKUP_TS@@.tar.gz"
[ -s "$CODE" ] || { echo "error=code backup @@PREFIX@@code-@@BACKUP_TS@@.tar.gz not found" >&2; exit 3; }
[ -d "$CUR" ] || { echo "error=medasset_app_a3 not found" >&2; exit 3; }
# index.php of the published Assignment 3 release (the backup was taken
# while the application was hidden, so it has no public index.php).
A3PUB="$(ls -d "$B"/release-public-* 2>/dev/null | grep -v '/release-public-d028-' || true)"
[ "$(printf '%s\n' "$A3PUB" | grep -c .)" = 1 ] && [ -f "$A3PUB/index.php" ] || { echo "error=expected exactly one release-public folder of the published version" >&2; exit 3; }
rm -f "$P/index.php" "$P/api.php"
tar -C "$H" -xzf "$CODE" public_html/medasset
[ -f "$P/index.php" ] || cp "$A3PUB/index.php" "$P/index.php"
chmod 644 "$P/index.php"
[ -f "$NEW/.migrated-at" ] && mv "$NEW/.migrated-at" "$NEW/.migrated-at.rolled-back-$(date -u +%Y%m%dT%H%M%SZ)" || true
echo "state=published Assignment 3 restored" >&2
echo "app_root_points_to=$(basename "$(php -r 'echo require $argv[1];' "$P/app_root.php")")" >&2
echo "public_files=$(cd "$P" && find . -type f | sort | tr '\n' ' ')" >&2
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "https://gnomo.fe.up.pt/~$(whoami)/medasset/" || echo 000)"
echo "web_status=$code" >&2
'@
    return $script.Replace('@@BACKUP_TS@@', $BackupTs).Replace('@@PREFIX@@', $Prefix).Replace('@@DB_RESTORED@@', $(if ($DatabaseRestored) { '1' } else { '0' }))
}

# Verdict of -Step publish and -Step verify: the checks of publish_a3.ps1
# plus the route of POST /api/v1/fault-reports (a GET with the key answers
# 405). Every value is read BEFORE the details are removed from the output
# (on 2026-12-21 the route value was read after its removal, so the check
# reported "FAILED ()" although the server answered 405).
function Test-Publish002Verify($Info, $Manifest) {
    $evaluation = Test-VerifyResult $Info $Manifest
    $routeStatus = "$($Info['api_fault_reports_get'])"
    $routed = $routeStatus -eq '405'
    $evaluation.lines.Add(('POST /api/v1/fault-reports routed (a GET answers 405): {0} ({1})' -f $(if ($routed) { 'OK' } else { 'FAILED' }), $routeStatus))
    if (-not $routed) { $evaluation.medasset = $false }
    $evaluation.pharmaflowStatus = "$($Info['pharmaflow_equipment_demand'])"
    return $evaluation
}

# Keeps only the non-detailed values for the printed output.
function Remove-VerifyDetails($Info) {
    $keep = 'config', 'htaccess', 'public_files', 'active_folder'
    foreach ($k in @($Info.Keys)) { if ($k -notin $keep) { $Info.Remove($k) } }
}

# The tests dot-source this file with $MEDASSET_PUBLISH002_LIBRARY_ONLY set.
if ($MEDASSET_PUBLISH002_LIBRARY_ONLY) { return }
if (-not $Step) { throw 'Choose a step: -Step migrate | verify-migration | publish | verify | restore-application' }

$settings = Get-SavedSettings
$m = Get-LatestManifest
$result = $null
switch ($Step) {
    'migrate' {
        if (-not $m -or "$($m.structure)" -ne 'migration_001') { throw 'The latest backup is not of the published Assignment 3 (structure migration_001). Run prepare_migration.ps1 first.' }
        $prefix = Get-BackupPrefix $m.structure
        $dumpBase = "${prefix}db-$($m.taken_utc)"
        $passed = Get-ChildItem (Join-Path (Split-Path $ProjectRoot -Parent) 'MedAsset_entrega\test-evidence') -Recurse -Filter "rehearsal-$dumpBase.txt" -ErrorAction SilentlyContinue |
            Where-Object { (Get-Content $_.FullName -Raw) -match 'Rehearsal: PASSED' }
        if (-not $passed) { throw "No PASSED rehearsal for the backup $($m.taken_utc). Run restore_rehearsal.ps1 first." }
        Push-Location $ProjectRoot
        try { $commit = (git rev-parse --short HEAD).Trim(); $dirty = [bool](git status --porcelain) } finally { Pop-Location }
        $package = Join-Path $DeployDir "release-$commit.tar.gz"
        if ($dirty -or -not (Test-Path $package)) { throw "No release package for the clean commit $commit. Run build_release.ps1." }
        "Backup used: $($m.taken_utc) (structure migration_001, rehearsal PASSED). Release: $commit."
        'APPLIES MIGRATION 002 TO THE PRODUCTION DATABASE and installs the new version in ~/medasset_app_d028.'
        Confirm-Phrase 'MIGRATE PRODUCTION 002'
        $result = Invoke-GnomoScript $settings (Get-Migrate002Script $m.taken_utc $prefix $commit) -InputFile $package
    }
    'verify-migration' {
        $result = Invoke-GnomoScript $settings ("set -e`n" + (Get-Migration002CheckScript))
    }
    'publish' {
        Push-Location $ProjectRoot
        try { $commit = (git rev-parse --short HEAD).Trim() } finally { Pop-Location }
        'Makes the version with migration 002 available (app_root.php -> ~/medasset_app_d028).'
        Confirm-Phrase 'PUBLISH 002'
        $result = Invoke-GnomoScript $settings ((Get-Publish002Script $commit) + "`n" + (Get-VerifyScript))
    }
    'verify' {
        $result = Invoke-GnomoScript $settings (Get-VerifyScript)
    }
    'restore-application' {
        if (-not $m) { throw 'No backup manifest: the code backup to restore is unknown.' }
        'Brings back the published Assignment 3 (app_root.php -> ~/medasset_app_a3).'
        Confirm-Phrase 'RESTORE APPLICATION'
        $result = Invoke-GnomoScript $settings (Get-Restore002Script $m.taken_utc (Get-BackupPrefix $m.structure) $DatabaseRestored.IsPresent)
    }
}

if ($Step -in 'migrate', 'verify-migration' -and $result.info.Contains('check_schema_state')) {
    $evaluation = Test-Migration002Result $result.info $m
    foreach ($k in @($result.info.Keys)) { if ($k -like 'fp_*' -or $k -like 'check_*' -or $k -like 'features_*') { $result.info.Remove($k) } }
    Write-RemoteResult $result
    ''
    'Checks after migration 002 (read-only):'
    $evaluation.lines
    if (-not $evaluation.ok) {
        ''
        'MIGRATION 002 CHECKS FAILED. Keep the application hidden and do not publish. To go back:'
        '  1. powershell -ExecutionPolicy Bypass -File deploy\production_db_rollback.ps1'
        '  2. powershell -ExecutionPolicy Bypass -File deploy\publish_002.ps1 -Step restore-application -DatabaseRestored'
        exit 1
    }
} elseif ($Step -in 'publish', 'verify' -and $result.exit -eq 0) {
    $evaluation = Test-Publish002Verify $result.info $m
    Remove-VerifyDetails $result.info
    Write-RemoteResult $result
    Write-VerifyVerdict $evaluation $evaluation.pharmaflowStatus
    if (-not $evaluation.medasset) {
        ''
        'A check FAILED. Send this output before anything else. To go back to the published Assignment 3:'
        '  1. powershell -ExecutionPolicy Bypass -File deploy\publish_a3.ps1 -Step hide'
        '  2. powershell -ExecutionPolicy Bypass -File deploy\production_db_rollback.ps1'
        '  3. powershell -ExecutionPolicy Bypass -File deploy\publish_002.ps1 -Step restore-application -DatabaseRestored'
        exit 1
    }
} else {
    Write-RemoteResult $result
}
if ($result.exit -ne 0) {
    "Step '$Step' FAILED" + $(if ($result.info['error']) { ": $($result.info['error'])" } else { ' (SSH login or connection, or a command on the server).' })
    if ($Step -eq 'migrate') { 'The application stays hidden. The migration runs in one transaction: if it stopped, the database is unchanged.' }
    exit 1
}
"Step '$Step' finished."
