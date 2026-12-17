# MedAsset - mandatory restore and migration rehearsal in an isolated
# PostgreSQL 17 instance (DEPLOYMENT.md, phase 2 step 7). Local only, no
# password, never connects to production.
#
# Steps, all on a temporary instance at 127.0.0.1:5433, deleted at the end:
#  1. the dump's SHA-256 equals the one recorded at backup time;
#  2. full restore AS A NON-SUPERUSER ROLE with the production role's name
#     (as the production rollback would do), in one transaction;
#  3. data preserved: fingerprints (rows + md5 of all rows) of every table
#     equal those taken from production at backup time;
#  4. pre-check: Assignment 2 structure, migration 001 compatible;
#  5. migration dry run: nothing kept, data unchanged;
#  6. migration: applied, structure current, users, fault reports, work
#     orders, equipment identity and department of every item unchanged;
#  7. rollback rehearsal: rename the migrated schema, restore the dump
#     again in one transaction, data equal to production again, migrated
#     schema kept aside.
# The report (no data, no names) is printed and saved.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\restore_rehearsal.ps1 [-Dump <file>] [-Role <name>] [-ReportDir <folder>]

param([string]$Dump, [string]$Role, [string]$ReportDir)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$ProjectRoot = Split-Path $PSScriptRoot -Parent
$Php = (Get-Command php -ErrorAction Stop).Source
$Database = 'medasset_restore_check'
$R = Join-Path $env:LOCALAPPDATA 'medasset-pg17-rehearsal'

if (-not $Dump) {
    $latest = Get-LatestManifest
    if (-not $latest) { throw "No backup in $BackupDir. Run deploy\production_backup.ps1 first." }
    $Dump = [IO.Path]::ChangeExtension($latest.manifest_path, '.dump')
}
$Manifest = [IO.Path]::ChangeExtension($Dump, '.json')
if (-not (Test-Path $Manifest)) { throw 'The manifest of the dump is missing. Nothing was done.' }
$m = Get-Content $Manifest -Raw | ConvertFrom-Json
if (-not $Role) { $Role = (Get-SavedSettings).db_user }
if (-not ($Role -match '^[A-Za-z0-9._-]+$')) { throw 'Invalid role name.' }
if (-not $ReportDir) {
    $ReportDir = Join-Path (Split-Path $ProjectRoot -Parent) ("MedAsset_entrega\test-evidence\{0}_assignment3-restore-rehearsal" -f (Get-Date -Format 'yyyy-MM-dd'))
}
if (Test-Path $R) { throw "Folder $R exists (an earlier rehearsal did not finish). Remove it first." }
if (Test-PortListening $RehearsalPort) { throw "Port $RehearsalPort is in use. Nothing was done." }

$report = [System.Collections.Generic.List[string]]::new()
$failed = $false
function Add-Result([string]$Name, [bool]$Ok, [string]$Detail = '') {
    $script:report.Add(('{0}: {1}{2}' -f $Name, $(if ($Ok) { 'OK' } else { 'FAILED' }), $(if ($Detail) { " ($Detail)" } else { '' })))
    if (-not $Ok) { $script:failed = $true }
}
# Structure of the backup (manifests before D028 have none: Assignment 2).
$Structure = if ($m.structure) { "$($m.structure)" } else { 'assignment2' }
$Sets = Get-StructureSets $Structure
# After the migration: for Assignment 2 backups the equipment and
# department sets are compared in the migrated form; for Assignment 3
# backups (migration_001) every row of every old table must be identical.
$KeptSets = if ($Structure -eq 'assignment2') { @('users', 'fault_reports', 'work_orders', 'equipment_core', 'equipment_departments') } else { $Assignment3Tables }
function Get-Prints([string]$As = $Structure) {
    $sql = if ($As -eq 'migrated' -and $Structure -eq 'assignment2') { Get-FingerprintSql -Migrated } elseif ($As -eq 'migrated') { Get-StructureFingerprintSql 'migration_001' } else { Get-StructureFingerprintSql $As }
    ConvertTo-Fingerprints (Invoke-Psql $RehearsalPort 'postgres' $Database $sql)
}
function Invoke-Rehearsal([string]$Mode) {
    $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & $Php (Join-Path $PSScriptRoot 'rehearsal_migrate.php') $Mode $Role 2>&1
    $code = $LASTEXITCODE; $ErrorActionPreference = $eap
    if ($code -ne 0) { throw "Rehearsal helper failed ($Mode): $($out -join ' ')" }
    $values = @{}
    foreach ($line in $out) { $k, $v = "$line" -split '=', 2; if ($v) { $values[$k] = $v } }
    return $values
}
function Restore-Dump {
    $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & "$P17\pg_restore.exe" -h 127.0.0.1 -p $RehearsalPort -U $Role -d $Database -w --exit-on-error --single-transaction $Dump 2>&1
    $code = $LASTEXITCODE; $ErrorActionPreference = $eap
    return @{ ok = ($code -eq 0); errors = @($out).Count }
}

$report.Add("Restore and migration rehearsal - $(Get-Date -Format s)")
$report.Add("Dump taken (UTC): $($m.taken_utc); structure $Structure; production server $($m.server_version); tools $((& "$P17\pg_restore.exe" --version) -replace '^pg_restore \(PostgreSQL\) ', '')")

# 1. Integrity
Add-Result '1. Dump SHA-256 equals the backup record' ((Get-Sha256 $Dump) -eq $m.dump_sha256)

& "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
if ($LASTEXITCODE -ne 0) { throw 'initdb failed' }
Invoke-PgCtl "-D `"$R`" -o `"-p $RehearsalPort -c listen_addresses=127.0.0.1`" -l `"$R\server.log`" -w start" "$R\pg_ctl_start.out"
try {
    $report.Add('Isolated instance: PostgreSQL ' + (Invoke-Psql $RehearsalPort 'postgres' 'postgres' 'SHOW server_version') + ' on 127.0.0.1 only, temporary')
    # Non-superuser role with the production role's name; it owns the
    # database objects and may create schemas, as in production.
    Invoke-Psql $RehearsalPort 'postgres' 'postgres' "CREATE ROLE `"$Role`" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; CREATE DATABASE $Database;" | Out-Null
    Invoke-Psql $RehearsalPort 'postgres' $Database "REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT CONNECT, CREATE ON DATABASE $Database TO `"$Role`";" | Out-Null

    # 2-3. Full restore and data preservation
    $restore = Restore-Dump
    Add-Result '2. Full restore by the non-superuser role, one transaction' $restore.ok
    $prints = Get-Prints
    $differ = Compare-Fingerprints $m.fingerprints $prints $Sets
    Add-Result '3. Data preserved (rows and md5 of every table)' ($differ.Count -eq 0) $(if ($differ) { 'differ: ' + ($differ -join ', ') } else { ($Sets | ForEach-Object { "$_ $($prints[$_].rows)" }) -join ', ' })
    $owner = Invoke-Psql $RehearsalPort 'postgres' $Database "SELECT pg_get_userbyid(nspowner) = '$Role' FROM pg_namespace WHERE nspname = 'medasset'"
    Add-Result '   Schema owned by the restoring role' ($owner -eq 't')

    # 4. Pre-check
    if ($Structure -eq 'assignment2') {
        $pre = Invoke-Rehearsal 'precheck'
        Add-Result '4. Pre-check: Assignment 2 structure, migration compatible' ($pre['structure'] -eq 'assignment2' -and $pre['migration_compatible'] -eq 'yes')
    } else {
        $state = Invoke-Rehearsal 'state'
        Add-Result "4. Structure of the restored backup: $Structure" ($state['schema_state'] -eq $Structure) $state['schema_state']
    }
    $featuresBefore = if ($Structure -ne 'assignment2') { (Invoke-Rehearsal 'features')['features'] } else { $null }

    # 5. Dry run
    $dry = Invoke-Rehearsal 'dry-run'
    $afterDry = Get-Prints
    $expectedState = if ($Structure -eq 'assignment2') { 'assignment2' } else { $Structure }
    Add-Result '5. Migration dry run: checked and rolled back, data unchanged' ($dry['migration'] -in 'would_apply', 'already_current' -and $dry['schema_state'] -eq $expectedState -and (Compare-Fingerprints $m.fingerprints $afterDry $Sets).Count -eq 0)

    # 6. Migration
    $mig = Invoke-Rehearsal 'migrate'
    $afterMig = Get-Prints 'migrated'
    $differ = Compare-Fingerprints $m.fingerprints $afterMig $KeptSets
    Add-Result '6. Migration applied, structure equal to database/schema.sql' ($mig['schema_state'] -eq 'current' -and ($mig['migration'] -eq 'applied' -or $Structure -eq 'current'))
    $detail = if ($Structure -eq 'assignment2') { 'Users, fault reports, work orders, equipment identity and departments unchanged' } else { 'Every row of every table of the backup unchanged' }
    Add-Result "   $detail" ($differ.Count -eq 0) $(if ($differ) { 'differ: ' + ($differ -join ', ') } else { '' })
    if ($featuresBefore) {
        $featuresAfter = (Invoke-Rehearsal 'features')['features']
        Add-Result '   Must have features show the same data (equipment API, pumps per department, dashboard)' ($featuresAfter -eq $featuresBefore)
    }
    $again = Invoke-Rehearsal 'migrate'
    Add-Result '   Second run changes nothing' ($again['migration'] -eq 'already_current')

    # 7. Rollback rehearsal (DEPLOYMENT.md phase 7)
    Invoke-Psql $RehearsalPort $Role $Database 'ALTER SCHEMA medasset RENAME TO medasset_failed_a3;' | Out-Null
    $restore = Restore-Dump
    $afterRollback = Get-Prints
    $differ = Compare-Fingerprints $m.fingerprints $afterRollback $Sets
    Add-Result '7. Rollback: rename migrated schema and restore the dump (by the role, one transaction)' $restore.ok
    Add-Result '   Data equal to production at backup time' ($differ.Count -eq 0) $(if ($differ) { 'differ: ' + ($differ -join ', ') } else { '' })
    if ($Structure -eq 'assignment2') {
        $pre = Invoke-Rehearsal 'precheck'
        Add-Result '   Structure back to Assignment 2' ($pre['structure'] -eq 'assignment2')
    } else {
        $state = Invoke-Rehearsal 'state'
        Add-Result "   Structure back to $Structure" ($state['schema_state'] -eq $Structure) $state['schema_state']
        Add-Result '   Must have features show the same data as before the migration' ((Invoke-Rehearsal 'features')['features'] -eq $featuresBefore)
    }
    $kept = Invoke-Psql $RehearsalPort 'postgres' $Database "SELECT count(*) FROM pg_tables WHERE schemaname = 'medasset_failed_a3'"
    Add-Result '   Migrated schema kept aside for analysis' ([int]$kept -ge 6) "$kept tables"
} catch {
    Add-Result 'Unexpected error' $false ($_.Exception.Message)
} finally {
    Invoke-PgCtl "-D `"$R`" -m fast -w stop"
    Remove-Item -Recurse -Force $R
    Add-Result 'Temporary instance stopped and deleted' (-not (Test-Path $R))
}

$report.Add('Rehearsal: ' + $(if ($failed) { 'FAILED' } else { 'PASSED' }))
New-Item -ItemType Directory -Force $ReportDir | Out-Null
$reportFile = Join-Path $ReportDir ('rehearsal-' + [IO.Path]::GetFileNameWithoutExtension($Dump) + '.txt')
$report | Set-Content -Encoding UTF8 $reportFile
$report
"Report saved: $reportFile"
if ($failed) { exit 1 }
