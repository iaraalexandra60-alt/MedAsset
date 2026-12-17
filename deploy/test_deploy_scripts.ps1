# MedAsset - local test of the publication scripts with FICTIONAL data only.
# Never connects to gnomo or to production:
#  - "gnomo" is a fictional home folder used by the local Git Bash (bash in
#    place of ssh) with a fake curl;
#  - "production" is a temporary PostgreSQL 17 instance on 127.0.0.1:5437
#    with the Assignment 2 structure and fictional rows.
# Covers: production_keys.ps1, publish_a3.ps1 (hide, guards, migrate with
# the real release package and migration scripts, publish incl. the .htaccess
# fallback, verify, restore-application) and production_db_rollback.ps1.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\test_deploy_scripts.ps1
# Needs a release package of HEAD (deploy\build_release.ps1).

$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
. (Join-Path $here 'medasset_deploy_common.ps1')
$MEDASSET_KEYS_LIBRARY_ONLY = $true; . (Join-Path $here 'production_keys.ps1')
$MEDASSET_PUBLISH_LIBRARY_ONLY = $true; . (Join-Path $here 'publish_a3.ps1')
$ProjectRoot = Split-Path $here -Parent
$Bash = 'C:\Program Files\Git\bin\bash.exe'
$Port = 5437; $Role = 'fictional_owner'; $Db = 'fake_production'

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
# Fake curl as a bash FUNCTION: it takes precedence over any curl program
# (Git Bash puts its own folders first in PATH), so the test never makes a
# network request. It answers FAKE_CURL_CODE and writes an empty body.
$FakeCurl = @'
curl() {
  local out=''
  while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift;; esac; shift; done
  if [ -n "$out" ]; then : > "$out"; fi
  printf '%s' "${FAKE_CURL_CODE:-200}"
}
export -f curl
# Any other network tool is blocked inside the test.
for tool in ssh scp sftp wget nc; do eval "$tool() { echo 'error=$tool blocked in the test' >&2; return 97; }"; export -f "$tool"; done
for tool in curl ssh scp sftp wget nc; do [ "$(type -t "$tool")" = function ] || { echo "error=$tool not blocked" >&2; exit 98; }; done
'@
function Invoke-Fake([string]$Script, [string]$InputFile, [string]$InputText, [string]$CurlCode = '200') {
    # HOME is set INSIDE the script, and the script stops at once if it is
    # not the fictional home of this test (never the real profile).
    $guard = "export HOME='$(ConvertTo-Posix $H)'`ncase `"`$HOME`" in */medasset-deploy-test-*/home) ;; *) echo 'error=not the test home' >&2; exit 99;; esac`ncd `"`$HOME`"`n"
    return Invoke-GnomoScript $null ($guard + ($FakeCurl -replace "`r", '') + "`n" + $Script) -InputFile $InputFile -InputText $InputText -Program $Bash -Environment @{ FAKE_CURL_CODE = $CurlCode }
}

New-Item -ItemType Directory -Force "$H\medasset_app\config", "$H\medasset_app\logs", "$H\medasset_app\src", "$H\public_html\medasset\assets" | Out-Null
# Fictional Assignment 2 installation.
$log = (Join-Path $H 'medasset_app\logs\php-errors.log').Replace('\', '/')
[IO.File]::WriteAllText("$H\medasset_app\config\local.environment.php", "<?php`n`nreturn 'production';`n")
[IO.File]::WriteAllText("$H\medasset_app\config\local.production.php", "<?php`n`nreturn [`n    'environment' => 'production',`n    'db' => ['host' => '127.0.0.1', 'port' => $Port, 'name' => '$Db', 'user' => '$Role', 'password' => 'fictional-unused', 'schema' => 'medasset'],`n    'app' => ['error_log' => '$log'],`n];`n")
[IO.File]::WriteAllText("$H\medasset_app\src\a2.php", "<?php // fictional Assignment 2 code`n")
[IO.File]::WriteAllText("$H\public_html\medasset\index.php", "<?php // FICTIONAL A2 INDEX`n")
[IO.File]::WriteAllText("$H\public_html\medasset\app_root.php", "<?php`n`nreturn '$((ConvertTo-Posix $H))/medasset_app';`n")
[IO.File]::WriteAllText("$H\public_html\medasset\assets\app.css", "/* A2 */`n")

& "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
Invoke-PgCtl "-D `"$R`" -o `"-p $Port -c listen_addresses=127.0.0.1`" -l `"$R\server.log`" -w start" "$R\start.out"
try {
    Invoke-Psql $Port 'postgres' 'postgres' "CREATE ROLE $Role LOGIN; CREATE DATABASE $Db;" | Out-Null
    Invoke-Psql $Port 'postgres' $Db "REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT CREATE, CONNECT ON DATABASE $Db TO $Role;" | Out-Null
    Invoke-Psql $Port $Role $Db ("CREATE SCHEMA medasset; REVOKE ALL ON SCHEMA medasset FROM PUBLIC; SET search_path TO medasset;`n" + (Get-Content (Join-Path $ProjectRoot 'tests\Fixtures\assignment2_schema.sql') -Raw)) | Out-Null
    Invoke-Psql $Port $Role $Db @"
SET search_path TO medasset;
INSERT INTO users (username, full_name, role, password_hash) VALUES ('demo.nurse','Fictional Nurse','healthcare_professional','fictional-hash-1'), ('demo.manager1','Fictional Manager','clinical_engineering_manager','fictional-hash-2'), ('demo.technician1','Fictional Technician','maintenance_technician','fictional-hash-3');
INSERT INTO equipment (code, name, department, location) VALUES ('EQ-0001','Infusion Pump','Intensive Care Unit','ICU Room 3'), ('EQ-0003','Defibrillator',' Emergency Department ','Resuscitation Bay 1');
INSERT INTO fault_reports (equipment_id, reported_by_user_id, description, submitted_at) VALUES (1, 1, 'Fictional fault.', '2026-11-20 08:00:00+00');
INSERT INTO work_orders (fault_report_id, state) VALUES (1, 'open');
"@ | Out-Null

    # --- Keys --------------------------------------------------------------
    Check 'Key format: 64 hex accepted' (Test-KeyFormat ('a' * 64))
    Check 'Key format: short, placeholder and spaces refused' (-not (Test-KeyFormat 'short') -and -not (Test-KeyFormat ('replace-with-' + 'x' * 40)) -and -not (Test-KeyFormat ('x' * 20 + ' ' + 'y' * 20)))
    $pfKey = 'fictional-pharmaflow-key-for-medasset-0123456789'
    $r1 = Invoke-Fake (Get-KeysScript $false) -InputText $pfKey
    Check 'Keys: MedAsset key generated, PharmaFlow key stored' ($r1.exit -eq 0 -and $r1.info['incoming_key'] -eq 'generated' -and $r1.info['pharmaflow_key'] -eq 'stored') ($r1.messages -join ' ')
    Check 'Keys: MedAsset key returned to memory (64 hex), never in stderr' ("$($r1.stdout)".Trim() -match '^[0-9a-f]{64}$' -and -not (($r1.info.Values -join ' ') -match '[0-9a-f]{64}'))
    $r2 = Invoke-Fake (Get-KeysScript $false)
    Check 'Keys: second run keeps the same MedAsset key' ($r2.exit -eq 0 -and $r2.info['incoming_key'] -like 'kept*' -and "$($r2.stdout)".Trim() -eq "$($r1.stdout)".Trim() -and $r2.info['medasset_key_fingerprint'] -eq $r1.info['medasset_key_fingerprint'])
    $r3 = Invoke-Fake (Get-KeysScript $false) -InputText 'another-fictional-pharmaflow-key-9876543210xyz'
    Check 'Keys: a different PharmaFlow key is refused without -ReplacePharmaFlowKey' ($r3.exit -eq 3 -and $r3.info['error'] -like '*already stored*')
    $r4 = Invoke-Fake (Get-KeysScript $false) -InputText "$($r1.stdout)".Trim()
    Check 'Keys: PharmaFlow key equal to the MedAsset key is refused' ($r4.exit -eq 3 -and $r4.info['error'] -like '*must differ*')
    $r5 = Invoke-Fake (Get-KeysScript $true) -InputText $pfKey
    Check 'Keys: replacement with -ReplacePharmaFlowKey works' ($r5.exit -eq 0 -and $r5.info['pharmaflow_key'] -eq 'stored')

    # --- Hide and guards ---------------------------------------------------
    $mg = Invoke-Fake (Get-MigrateScript '20990101T000000Z' $commit 2) -InputFile $package
    Check 'Migrate refused while the application is online' ($mg.exit -eq 3 -and $mg.info['error'] -like '*not hidden*')
    $h1 = Invoke-Fake (Get-HideScript)
    Check 'Hide: index.php moved away' ($h1.exit -eq 0 -and $h1.info['state'] -eq 'hidden' -and -not (Test-Path "$H\public_html\medasset\index.php") -and (Test-Path "$H\medasset_backups\index.php.a2"))
    $h2 = Invoke-Fake (Get-HideScript)
    Check 'Hide: second run changes nothing' ($h2.exit -eq 0 -and $h2.info['state'] -eq 'already hidden')
    $mg = Invoke-Fake (Get-MigrateScript '20000101T000000Z' $commit 2) -InputFile $package
    Check 'Migrate refused with a backup older than the hiding' ($mg.exit -eq 3 -and $mg.info['error'] -like '*not taken after hiding*')

    # Backup taken while hidden (as production_backup.ps1 does).
    Start-Sleep -Seconds 1
    $ts = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
    $dump = Join-Path $root "a2-db-$ts.dump"
    & "$P17\pg_dump.exe" -h 127.0.0.1 -p $Port -U $Role -d $Db -w -n medasset -Fc -f $dump
    $prints = ConvertTo-Fingerprints (Invoke-Psql $Port $Role $Db (Get-FingerprintSql) -ReadOnly)
    [ordered]@{ taken_utc = $ts; dump_sha256 = (Get-Sha256 $dump); fingerprints = $prints } | ConvertTo-Json -Depth 5 | Set-Content -Encoding UTF8 ([IO.Path]::ChangeExtension($dump, '.json'))
    Copy-Item $dump "$H\medasset_backups\a2-db-$ts.dump"
    & "$env:SystemRoot\System32\tar.exe" -czf "$H\medasset_backups\a2-code-$ts.tar.gz" -C $H medasset_app public_html/medasset

    # --- Migrate (real release package and migration scripts) --------------
    $mg = Invoke-Fake (Get-MigrateScript $ts $commit 2) -InputFile $package
    Check 'Migrate: release checked (47 files, checksums, PHP syntax) and installed' ($mg.exit -eq 0 -and $mg.info['release_private_files'] -eq '47' -and $mg.info['php_syntax'] -eq 'ok' -and $mg.info['release_sha256'] -eq (Get-Sha256 $package)) (($mg.messages + ($mg.info.Keys | ForEach-Object { "$_=$($mg.info[$_])" })) -join ' | ')
    Check 'Migrate: migration and demonstration equipment applied' ($mg.info['migrated'] -eq 'yes' -and (($mg.messages -join ' ') -match 'Structure after: current'))
    $after = ConvertTo-Fingerprints (Invoke-Psql $Port $Role $Db (Get-FingerprintSql -Migrated) -ReadOnly)
    $origDepartments = Invoke-Psql $Port $Role $Db "SELECT md5(string_agg(concat_ws('|', e.id, e.code, d.name), E'
' ORDER BY e.id)) FROM medasset.equipment e JOIN medasset.departments d ON d.code = e.department_code WHERE e.code IN ('EQ-0001', 'EQ-0003')" -ReadOnly
    $expectedDepartments = Invoke-Psql $Port 'postgres' 'postgres' "SELECT md5('1|EQ-0001|Intensive Care Unit' || E'
' || '2|EQ-0003|Emergency Department')"
    Check 'Migrate: users, reports and work orders preserved; original equipment keeps id, code and department; 9 demonstration items added' ((Compare-Fingerprints $prints $after @('users', 'fault_reports', 'work_orders')).Count -eq 0 -and $origDepartments -eq $expectedDepartments -and $after['equipment_core'].rows -eq 11)
    $fakeManifest = Get-Content ([IO.Path]::ChangeExtension($dump, '.json')) -Raw | ConvertFrom-Json
    $ev = Test-MigrationResult $mg.info $fakeManifest
    Check 'Migrate: checks after the migration pass (data of the backup, structure, 5 new pumps, still hidden)' $ev.ok ($ev.lines -join '; ')
    Invoke-Psql $Port $Role $Db "UPDATE medasset.users SET full_name = 'Changed by the negative control' WHERE username = 'demo.nurse';" | Out-Null
    $neg = Invoke-Fake ("set -e`n" + (Get-MigrationCheckScript 2))
    $evNeg = Test-MigrationResult $neg.info $fakeManifest
    Check 'Migration checks detect a changed row (negative control)' (-not $evNeg.ok -and (($evNeg.lines -join ' ') -match 'Data preserved: users: FAILED'))
    Invoke-Psql $Port $Role $Db "UPDATE medasset.users SET full_name = 'Fictional Nurse' WHERE username = 'demo.nurse';" | Out-Null
    Check 'Migrate: configuration and logs copied, old folder untouched' ((Test-Path "$H\medasset_app_a3\config\local.production.php") -and (Test-Path "$H\medasset_app\src\a2.php") -and -not (Test-Path "$H\medasset_app_a3\SHA256SUMS"))
    $mg2 = Invoke-Fake (Get-MigrateScript $ts $commit 2) -InputFile $package
    Check 'Migrate: second run refused (folder exists)' ($mg2.exit -eq 3 -and $mg2.info['error'] -like '*already exists*')
    $ra = Invoke-Fake (Get-RestoreApplicationScript $ts $false)
    Check 'Restore-application refused after migration without -DatabaseRestored' ($ra.exit -eq 3 -and $ra.info['error'] -like '*was migrated*')

    # --- Publish -------------------------------------------------------------
    $pb = Invoke-Fake (Get-PublishScript $commit 'fictional-pf') -CurlCode '500'
    Check 'Publish: .htaccess removed when the site answers 500' ($pb.exit -eq 0 -and $pb.info['htaccess'] -like 'removed*' -and -not (Test-Path "$H\public_html\medasset\.htaccess")) (($pb.messages + ($pb.info.Keys | ForEach-Object { "$_=$($pb.info[$_])" })) -join ' | ')
    $pb = Invoke-Fake (Get-PublishScript $commit 'fictional-pf')
    Check 'Publish: keys written, database section unchanged, files in place' ($pb.exit -eq 0 -and $pb.info['config'] -like 'keys written*' -and $pb.info['htaccess'] -eq 'installed' -and $pb.info['web_status'] -eq '200') (($pb.messages + ($pb.info.Keys | ForEach-Object { "$_=$($pb.info[$_])" })) -join ' | ')
    $checkPhp = Join-Path $root 'check_config.php'
    [IO.File]::WriteAllText($checkPhp, '<?php $c = require $argv[1]; $in = trim(file_get_contents($argv[2])); $out = trim(file_get_contents($argv[3])); echo ($c["api"]["keys"]["pharmaflow"] === $in && $c["pharmaflow"]["api_key"] === $out && $c["db"]["name"] === $argv[4] && str_contains($c["pharmaflow"]["base_url"], "/~fictional-pf/pharmaflow/public/api/v1")) ? "ok" : "bad";')
    $cfgCheck = & php $checkPhp "$H\medasset_app_a3\config\local.production.php" "$H\.medasset-keys\incoming.key" "$H\.medasset-keys\outgoing.key" $Db
    Check 'Publish: new configuration has both keys and the PharmaFlow URL; old configuration untouched' ($cfgCheck -eq 'ok' -and -not ((Get-Content "$H\medasset_app\config\local.production.php" -Raw) -match 'pharmaflow'))
    $appRoot = Get-Content "$H\public_html\medasset\app_root.php" -Raw
    Check 'Publish: app_root.php points to medasset_app_a3; index.php is the new one' ($appRoot -match 'medasset_app_a3' -and -not ((Get-Content "$H\public_html\medasset\index.php" -Raw) -match 'FICTIONAL A2'))
    Check 'Publish: htaccess rewrite rule' ((Get-Content "$H\public_html\medasset\.htaccess" -Raw) -match 'RewriteRule \^api/v1/\(\.\*\)\$ api\.php/v1/\$1')

    # --- Verify --------------------------------------------------------------
    $vf = Invoke-Fake (Get-VerifyScript)
    Check 'Verify: runs, counts rows with the new code (departments 5)' ($vf.exit -eq 0 -and $vf.info['rows_departments'] -eq '5' -and $vf.info['rows_users'] -eq '3') (($vf.messages + ($vf.info.Keys | ForEach-Object { "$_=$($vf.info[$_])" })) -join ' | ')
    Check 'Verify: no key value in the output' (-not ((($vf.info.Values + $vf.messages) -join ' ') -match [regex]::Escape("$($r1.stdout)".Trim())) -and -not ((($vf.info.Values + $vf.messages) -join ' ') -match $pfKey))

    $good = [ordered]@{ web_sign_in_page = '200 (password field: 1)'; web_private_config_url = '404'; api_status_without_key = '401'; api_status_with_key = '200'; api_status_path_info = '200'
        api_equipment_icu = '200 total 2, available 2'; api_unknown_department = '404'; rows_users = '3'; rows_fault_reports = '1'; rows_work_orders = '1'; rows_equipment = '11'; rows_departments = '5'
        dashboard_sign_in = '303'; dashboard_page = '200'; dashboard_simulated_notice = 'no'; pharmaflow_equipment_demand = '200 type infusion_pump, departments 2 , total_open_orders 3'; dashboard_demand = 'reported' }
    $evGood = Test-VerifyResult $good $fakeManifest
    Check 'Verify evaluation: all expected answers give two PASSED verdicts' ($evGood.medasset -and $evGood.pharmaflow) ($evGood.lines -join '; ')
    $pf401 = [ordered]@{}; foreach ($k in $good.Keys) { $pf401[$k] = $good[$k] }; $pf401['pharmaflow_equipment_demand'] = '401 not the expected JSON'; $pf401['dashboard_demand'] = 'failure unauthorized'
    $ev401 = Test-VerifyResult $pf401 $fakeManifest
    $hint = (Write-VerifyVerdict $ev401 $pf401['pharmaflow_equipment_demand']) -join ' '
    Check 'Verify evaluation: a PharmaFlow 401 fails only the PharmaFlow verdict, with the key hint' ($ev401.medasset -and -not $ev401.pharmaflow -and $hint -match 'compare the fingerprints')
    $bad = [ordered]@{}; foreach ($k in $good.Keys) { $bad[$k] = $good[$k] }; $bad['api_status_without_key'] = '200'
    Check 'Verify evaluation: an API open without key fails the MedAsset verdict' (-not (Test-VerifyResult $bad $fakeManifest).medasset)

    # --- Database rollback, then application rollback -----------------------
    $rb = & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $here 'production_db_rollback.ps1') -Dump $dump -TestPort $Port -TestRole $Role -TestDatabase $Db 2>&1
    Check 'DB rollback: restored, data equal to the backup, Assignment 2 structure' ($LASTEXITCODE -eq 0 -and (($rb -join ' ') -match 'Database rollback: PASSED')) ($rb -join ' | ')
    $aside = Invoke-Psql $Port 'postgres' $Db "SELECT count(*) FROM pg_namespace WHERE nspname LIKE 'medasset_failed_a3_%'"
    Check 'DB rollback: migrated schema kept aside' ($aside -eq '1')
    $ErrorActionPreference = 'Continue'   # the refusal message is the expected result
    $refused = & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $here 'production_db_rollback.ps1') -Dump $dump -TestPort $TunnelPort -TestRole $Role -TestDatabase $Db 2>&1
    $ErrorActionPreference = 'Stop'
    Check 'DB rollback test mode refuses the tunnel port' ($LASTEXITCODE -ne 0 -and (($refused -join ' ') -match 'refuses'))
    $ra = Invoke-Fake (Get-RestoreApplicationScript $ts $true)
    Check 'Restore-application: Assignment 2 files back (index.php from index.php.a2), api.php and .htaccess removed' ($ra.exit -eq 0 -and ((Get-Content "$H\public_html\medasset\index.php" -Raw) -match 'FICTIONAL A2') -and ((Get-Content "$H\public_html\medasset\app_root.php" -Raw) -match "medasset_app';") -and -not (Test-Path "$H\public_html\medasset\api.php") -and -not (Test-Path "$H\public_html\medasset\.htaccess")) (($ra.messages + ($ra.info.Keys | ForEach-Object { "$_=$($ra.info[$_])" })) -join ' | ')
} catch {
    Check 'Unexpected error' $false $_.Exception.Message
} finally {
    Invoke-PgCtl "-D `"$R`" -m fast -w stop"
    Remove-Item -Recurse -Force $root
}
$checks
'Fictional instance and folders removed: ' + $(if (Test-Path $root) { 'NO' } else { 'yes' })
'Deployment scripts test: ' + $(if ($failed) { "FAILED ($failed)" } else { 'PASSED' })
if ($failed) { exit 1 }
