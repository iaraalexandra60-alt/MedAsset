# MedAsset - local test of the migration 002 update (D028) with FICTIONAL
# data only. Never connects to gnomo or to production:
#  - "gnomo" is a fictional home folder used by the local Git Bash (bash in
#    place of ssh), with a fake curl function and blocked network tools;
#    its ~/medasset_app_a3 holds the code of the published Assignment 3
#    (commit 3edf0ae) and its public folder points to it;
#  - "production" is a temporary PostgreSQL 17 instance on 127.0.0.1:5439
#    with the published Assignment 3 structure (migration_001).
# Steps: hide, backup (as production_backup.ps1 records it), restore
# rehearsal (migration 002 and rollback to migration_001), migrate with the
# real release package, checks, publish, verify, database rollback,
# application rollback, and the Must have data after the rollback.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\test_deploy_002.ps1
# Needs a release package of HEAD (deploy\build_release.ps1).

$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
. (Join-Path $here 'medasset_deploy_common.ps1')
$MEDASSET_PUBLISH_LIBRARY_ONLY = $true; . (Join-Path $here 'publish_a3.ps1')
$MEDASSET_PUBLISH002_LIBRARY_ONLY = $true; . (Join-Path $here 'publish_002.ps1')
$ProjectRoot = Split-Path $here -Parent
$Bash = 'C:\Program Files\Git\bin\bash.exe'
$Port = 5439; $Role = 'fictional_owner'; $Db = 'fake_production'
$PublishedCommit = '3edf0ae'

Push-Location $ProjectRoot
try { $commit = (git rev-parse --short HEAD).Trim() } finally { Pop-Location }
$package = Join-Path $DeployDir "release-$commit.tar.gz"
if (-not (Test-Path $package)) { throw "No release package for $commit. Run deploy\build_release.ps1 first." }

$root = Join-Path $env:TEMP ('medasset-deploy-test-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
$H = Join-Path $root 'home'; $R = Join-Path $root 'pg'
function ConvertTo-Posix([string]$p) { return '/' + $p.Substring(0, 1).ToLower() + $p.Substring(2).Replace('\', '/') }
$checks = [System.Collections.Generic.List[string]]::new(); $failed = 0
function Check([string]$Name, [bool]$Ok, [string]$Detail = '') {
    $script:checks.Add(('{0}: {1}{2}' -f $(if ($Ok) { 'OK  ' } else { 'FAIL' }), $Name, $(if ($Detail -and -not $Ok) { " ($Detail)" } else { '' })))
    if (-not $Ok) { $script:failed++ }
}
function Show($r) { return (($r.messages + ($r.info.Keys | ForEach-Object { "$_=$($r.info[$_])" })) -join ' | ') }
$FakeCurl = @'
curl() {
  local out=''
  while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift;; esac; shift; done
  if [ -n "$out" ]; then : > "$out"; fi
  printf '%s' "${FAKE_CURL_CODE:-200}"
}
export -f curl
for tool in ssh scp sftp wget nc; do eval "$tool() { echo 'error=$tool blocked in the test' >&2; return 97; }"; export -f "$tool"; done
for tool in curl ssh scp sftp wget nc; do [ "$(type -t "$tool")" = function ] || { echo "error=$tool not blocked" >&2; exit 98; }; done
'@
function Invoke-Fake([string]$Script, [string]$InputFile) {
    $guard = "export HOME='$(ConvertTo-Posix $H)'`ncase `"`$HOME`" in */medasset-deploy-test-*/home) ;; *) echo 'error=not the test home' >&2; exit 99;; esac`ncd `"`$HOME`"`n"
    return Invoke-GnomoScript $null ($guard + ($FakeCurl -replace "`r", '') + "`n" + $Script) -InputFile $InputFile -Program $Bash -Environment @{ FAKE_CURL_CODE = '200' }
}
function Export-Commit([string]$Commit, [string[]]$Paths, [string]$Target) {
    New-Item -ItemType Directory -Force $Target | Out-Null
    $tar = Join-Path $root "export-$([guid]::NewGuid().ToString('N').Substring(0, 6)).tar"
    Push-Location $ProjectRoot
    try { git -c core.autocrlf=false archive --format=tar -o $tar $Commit @Paths } finally { Pop-Location }
    & "$env:SystemRoot\System32\tar.exe" -xf $tar -C $Target
    Remove-Item $tar
}

# --- Fictional gnomo: published Assignment 3 ---------------------------------
New-Item -ItemType Directory -Force "$H\medasset_app\config", "$H\medasset_app\logs", "$H\medasset_app_a3", "$H\public_html\medasset\assets", "$H\medasset_backups\release-public-$PublishedCommit\assets" | Out-Null
Export-Commit $PublishedCommit @('src', 'views', 'database') "$H\medasset_app_a3"
New-Item -ItemType Directory -Force "$H\medasset_app_a3\config", "$H\medasset_app_a3\logs" | Out-Null
$pub = Join-Path $root 'published-public'
Export-Commit $PublishedCommit @('public') $pub
foreach ($f in 'index.php', 'api.php', 'assets\app.css') {
    Copy-Item "$pub\public\$f" "$H\public_html\medasset\$f"
    Copy-Item "$pub\public\$f" "$H\medasset_backups\release-public-$PublishedCommit\$f"
}
$log = (Join-Path $H 'medasset_app_a3\logs\php-errors.log').Replace('\', '/')
$config = "<?php`n`nreturn [`n    'environment' => 'production',`n    'db' => ['host' => '127.0.0.1', 'port' => $Port, 'name' => '$Db', 'user' => '$Role', 'password' => 'fictional-unused', 'schema' => 'medasset'],`n    'api' => ['keys' => ['pharmaflow' => 'fictional-incoming-key-0123456789abcdef0123']],`n    'pharmaflow' => ['base_url' => 'https://gnomo.fe.up.pt/~fictional-pf/pharmaflow/public/api/v1', 'api_key' => 'fictional-outgoing-key-0123456789abcdef'],`n    'app' => ['error_log' => '$log'],`n];`n"
foreach ($folder in 'medasset_app', 'medasset_app_a3') {
    [IO.File]::WriteAllText("$H\$folder\config\local.environment.php", "<?php`n`nreturn 'production';`n")
    [IO.File]::WriteAllText("$H\$folder\config\local.production.php", $config)
}
[IO.File]::WriteAllText("$H\public_html\medasset\app_root.php", "<?php`n`nreturn '$((ConvertTo-Posix $H))/medasset_app_a3';`n")
[IO.File]::WriteAllText("$H\public_html\medasset\.htaccess", "# fictional`n")

& "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
Invoke-PgCtl "-D `"$R`" -o `"-p $Port -c listen_addresses=127.0.0.1`" -l `"$R\server.log`" -w start" "$R\start.out"
try {
    Invoke-Psql $Port 'postgres' 'postgres' "CREATE ROLE $Role LOGIN; CREATE DATABASE $Db;" | Out-Null
    Invoke-Psql $Port 'postgres' $Db "REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT CREATE, CONNECT ON DATABASE $Db TO $Role;" | Out-Null
    Invoke-Psql $Port $Role $Db ("CREATE SCHEMA medasset; REVOKE ALL ON SCHEMA medasset FROM PUBLIC; SET search_path TO medasset;`n" + (Get-Content (Join-Path $ProjectRoot 'tests\Fixtures\assignment3_schema.sql') -Raw)) | Out-Null
    Invoke-Psql $Port $Role $Db @"
SET search_path TO medasset;
INSERT INTO users (username, full_name, role, password_hash) VALUES
 ('demo.nurse','Fictional Nurse','healthcare_professional','fictional-hash-1'), ('demo.manager1','Fictional Manager 1','clinical_engineering_manager','fictional-hash-2'),
 ('demo.manager2','Fictional Manager 2','clinical_engineering_manager','fictional-hash-3'), ('demo.technician1','Fictional Technician 1','maintenance_technician','fictional-hash-4'),
 ('demo.technician2','Fictional Technician 2','maintenance_technician','fictional-hash-5');
INSERT INTO equipment (code, name, location, department_code, equipment_type) VALUES
 ('EQ-0001','Infusion Pump','ICU Room 3','ICU','infusion_pump'), ('EQ-0002','Patient Monitor','ICU Room 5','ICU','patient_monitor'),
 ('EQ-0003','Defibrillator','Resuscitation Bay 1','ED','defibrillator'), ('EQ-0004','Ventilator','ICU Room 1','ICU','ventilator'),
 ('EQ-0005','Ultrasound Scanner','Ultrasound Room 2','RAD','ultrasound_scanner'), ('EQ-0006','ECG Machine','Exam Room 4','CARD','ecg_machine'),
 ('EQ-0007','Infusion Pump','ICU Room 2','ICU','infusion_pump'), ('EQ-0008','Infusion Pump','Cardiac Care Unit Bay 2','CARD','infusion_pump'),
 ('EQ-0009','Infusion Pump','Resuscitation Bay 2','ED','infusion_pump'), ('EQ-0010','Infusion Pump','Day Treatment Unit Bay 1','ONC','infusion_pump'),
 ('EQ-0011','Infusion Pump','Day Treatment Unit Bay 2','ONC','infusion_pump');
INSERT INTO fault_reports (equipment_id, reported_by_user_id, description, submitted_at) VALUES
 (3, 1, 'Fictional: fails its self-test.', '2026-12-10 08:00:00+00'), (1, 1, 'Fictional: alarm.', '2026-12-01 08:00:00+00'),
 (10, 1, 'Fictional: occlusion.', '2026-12-12 08:00:00+00');
INSERT INTO work_orders (fault_report_id, state, assigned_technician_id, assigned_by_manager_id, assigned_at, started_at, corrective_actions, completed_at, approved_by_manager_id, approved_at) VALUES
 (1, 'open', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
 (2, 'completed', 4, 2, '2026-12-01 09:00:00+00', '2026-12-01 10:00:00+00', 'Fictional: replaced the cable.', '2026-12-01 11:00:00+00', 3, '2026-12-01 12:00:00+00'),
 (3, 'in_progress', 5, 2, '2026-12-12 09:00:00+00', '2026-12-12 10:00:00+00', NULL, NULL, NULL, NULL);
"@ | Out-Null
    Check 'Fictional production in the published structure (migration_001)' ("$(Invoke-Psql $Port $Role $Db $StructureSql)" -eq 'migration_001')

    # --- 0. Data sent on stdin arrives unchanged with a UTF-8 console ----------
    $savedInputEncoding = [Console]::InputEncoding
    try {
        [Console]::InputEncoding = New-Object Text.UTF8Encoding($true)   # code page 65001, with BOM
        $sent = Invoke-Fake 'f=$(mktemp); cat > "$f"; echo "received_sha256=$(sha256sum "$f" | cut -d" " -f1)" >&2; rm -f "$f"' -InputFile $package
    } finally { [Console]::InputEncoding = $savedInputEncoding }
    Check '0. Release package sent with a UTF-8 console arrives unchanged (SHA-256)' ($sent.exit -eq 0 -and $sent.info['received_sha256'] -eq (Get-Sha256 $package)) (Show $sent)

    # --- 1. Hide --------------------------------------------------------------
    $hide = Invoke-Fake (Get-HideScript)
    Check '1. Hide: published index.php moved away' ($hide.exit -eq 0 -and -not (Test-Path "$H\public_html\medasset\index.php")) (Show $hide)

    # --- 2. Backup (structure-aware, as production_backup.ps1) -----------------
    Start-Sleep -Seconds 1
    $structure = "$(Invoke-Psql $Port $Role $Db $StructureSql -ReadOnly)"
    $prefix = Get-BackupPrefix $structure
    $ts = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
    $dump = Join-Path $root "${prefix}db-$ts.dump"
    & "$P17\pg_dump.exe" -h 127.0.0.1 -p $Port -U $Role -d $Db -w -n medasset -Fc -f $dump
    $prints = ConvertTo-Fingerprints (Invoke-Psql $Port $Role $Db (Get-StructureFingerprintSql $structure) -ReadOnly)
    $manifest = [ordered]@{ taken_utc = $ts; structure = $structure; dump_sha256 = (Get-Sha256 $dump); fingerprints = $prints }
    $manifest | ConvertTo-Json -Depth 5 | Set-Content -Encoding UTF8 ([IO.Path]::ChangeExtension($dump, '.json'))
    $m = Get-Content ([IO.Path]::ChangeExtension($dump, '.json')) -Raw | ConvertFrom-Json
    Copy-Item $dump "$H\medasset_backups\${prefix}db-$ts.dump"
    & "$env:SystemRoot\System32\tar.exe" -czf "$H\medasset_backups\${prefix}code-$ts.tar.gz" -C $H medasset_app medasset_app_a3 public_html/medasset
    Check '2. Backup records the structure migration_001 and uses neutral names' ($structure -eq 'migration_001' -and $prefix -eq '' -and $prints.Contains('departments') -and $prints['equipment'].rows -eq 11)

    # --- 3. Rehearsal: migration 002 and rollback to migration_001 -------------
    $rehearsal = & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $here 'restore_rehearsal.ps1') -Dump $dump -Role $Role -ReportDir (Join-Path $root 'report') 2>&1
    $text = $rehearsal -join ' | '
    Check '3. Rehearsal PASSED (002 applied, every row kept, features equal, back to migration_001)' ($LASTEXITCODE -eq 0 -and $text -match 'Rehearsal: PASSED' -and $text -match 'Structure back to migration_001: OK' -and $text -match 'Must have features show the same data') $text

    # --- 4. Guards and migration ----------------------------------------------
    $wrong = Invoke-Fake (Get-Migrate002Script '20000101T000000Z' $prefix $commit) -InputFile $package
    Check '4. Migrate refused with a backup older than the hiding' ($wrong.exit -eq 3 -and $wrong.info['error'] -like '*not taken after hiding*')
    $mig = Invoke-Fake (Get-Migrate002Script $ts $prefix $commit) -InputFile $package
    $ev = Test-Migration002Result $mig.info $m
    Check '   Migrate: release checked (51 files) and installed in medasset_app_d028' ($mig.exit -eq 0 -and $mig.info['release_private_files'] -eq '51' -and $mig.info['migrated'] -eq 'yes') (Show $mig)
    Check '   Checks after migration 002 (every row, structure, versions, none external, pumps, features equal, hidden)' $ev.ok ($ev.lines -join '; ')
    Check '   medasset_app_a3 untouched' (-not (Test-Path "$H\medasset_app_a3\.migrated-at") -and ((Get-Content "$H\public_html\medasset\app_root.php" -Raw) -match 'medasset_app_a3'))
    $ra = Invoke-Fake (Get-Restore002Script $ts $prefix $false)
    Check '   Restore-application refused after migration 002 without -DatabaseRestored' ($ra.exit -eq 3 -and $ra.info['error'] -like '*restore the database first*')

    # --- 5. Publish and verify -------------------------------------------------
    $pb = Invoke-Fake ((Get-Publish002Script $commit) + "`n" + (Get-VerifyScript))
    Check '5. Publish: app_root.php -> medasset_app_d028, keys present, new index.php' ($pb.exit -eq 0 -and $pb.info['active_folder'] -eq 'medasset_app_d028' -and (Test-Path "$H\public_html\medasset\index.php") -and $pb.info['config'] -like 'keys present*') (Show $pb)
    Check '   Verify: counts with the new code (users 5, equipment 11, departments 5)' ($pb.info['rows_users'] -eq '5' -and $pb.info['rows_equipment'] -eq '11' -and $pb.info['rows_departments'] -eq '5') (Show $pb)

    # Verdict of -Step publish / -Step verify, as the script computes it: the
    # route value must be read before the details are removed (2026-12-21).
    $newInfo = {
        param([string]$Route)
        $i = [ordered]@{ active_folder = 'medasset_app_d028'; config = 'keys present'; public_files = './index.php'
            web_sign_in_page = '200 (password field: 1)'; web_private_config_url = '403'; api_status_without_key = '401'
            api_status_with_key = '200'; api_status_path_info = '200'; api_equipment_icu = '200 total 2, available 2'
            api_unknown_department = '404'; api_fault_reports_get = $Route; rows_equipment = '11'; rows_departments = '5'
            dashboard_sign_in = '303'; dashboard_page = '200'; dashboard_simulated_notice = 'no'; dashboard_demand = 'reported'
            pharmaflow_equipment_demand = '200 type infusion_pump, departments 4' }
        foreach ($t in 'users', 'fault_reports', 'work_orders') { $i["rows_$t"] = "$($m.fingerprints.$t.rows)" }
        return $i
    }
    $info = & $newInfo '405'
    $ok = Test-Publish002Verify $info $m
    Remove-VerifyDetails $info
    Check '   Verify verdict: route 405 gives MedAsset PASSED and the line shows 405 (after the details are removed)' ($ok.medasset -and $ok.pharmaflow -and ($ok.lines -contains 'POST /api/v1/fault-reports routed (a GET answers 405): OK (405)') -and -not $info.Contains('api_fault_reports_get')) ($ok.lines -join ' | ')
    $info = & $newInfo '404'
    $bad = Test-Publish002Verify $info $m
    Check '   Verify verdict: route 404 gives MedAsset FAILED and shows 404' (-not $bad.medasset -and ($bad.lines -contains 'POST /api/v1/fault-reports routed (a GET answers 405): FAILED (404)')) ($bad.lines -join ' | ')

    # --- 6. Rollback: database, then application ---------------------------------
    $rb = & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $here 'production_db_rollback.ps1') -Dump $dump -TestPort $Port -TestRole $Role -TestDatabase $Db 2>&1
    Check '6. DB rollback to migration_001: data equal to the backup' ($LASTEXITCODE -eq 0 -and (($rb -join ' ') -match 'Structure: migration_001 \(as in the backup\)') -and (($rb -join ' ') -match 'Database rollback: PASSED')) ($rb -join ' | ')
    $ra = Invoke-Fake (Get-Restore002Script $ts $prefix $true)
    $appRoot = Get-Content "$H\public_html\medasset\app_root.php" -Raw
    Check '   Restore-application: app_root.php -> medasset_app_a3, published index.php and api.php back' ($ra.exit -eq 0 -and $appRoot -match "medasset_app_a3';" -and ((Get-FileHash "$H\public_html\medasset\index.php").Hash -eq (Get-FileHash "$pub\public\index.php").Hash) -and (Test-Path "$H\public_html\medasset\api.php")) (Show $ra)
    $after = Invoke-Fake ("set -e`n" + (Get-FeatureProbe '$HOME/medasset_app_a3' 'features_rollback'))
    Check '   Must have features with the published code show the same data as before' ($after.info['features_rollback_md5'] -eq $mig.info['features_before_md5'] -and [bool]$after.info['features_rollback_md5']) (Show $after)
    Check '   Production structure after the rollback: migration_001' ("$(Invoke-Psql $Port $Role $Db $StructureSql)" -eq 'migration_001')
} catch {
    Check 'Unexpected error' $false $_.Exception.Message
} finally {
    Invoke-PgCtl "-D `"$R`" -m fast -w stop"
    Remove-Item -Recurse -Force $root
}
$checks
'Fictional instance and folders removed: ' + $(if (Test-Path $root) { 'NO' } else { 'yes' })
'Migration 002 scripts test: ' + $(if ($failed) { "FAILED ($failed)" } else { 'PASSED' })
if ($failed) { exit 1 }
