# MedAsset - migration 002 of the LOCAL development database (D028), with
# backup, restore proof and checks. Never touches gnomo or production.
#
#  1. Snapshot before (deploy/feature_snapshot.php) and fingerprints of
#     every row of departments, users, equipment, fault_reports and
#     work_orders (rows + md5; no data shown).
#  2. Backup with the local PostgreSQL 18 tools (the development server is
#     PostgreSQL 18): pg_dump -Fc to %LOCALAPPDATA%\medasset-backups\dev-*.dump.
#  3. Restore proof: the dump is restored into a temporary PostgreSQL 18
#     instance (127.0.0.1:5438, deleted afterwards); its fingerprints must
#     equal step 1.
#  4. Migration: dry run, then real (database/setup/migrate_database.php).
#  5. After: state current, fingerprints and features equal to step 1.
# Rollback (only if needed): restore the dump into the development
# database (see DEPLOYMENT.md, "Development database").
#
# The connection details come from config/local.php and stay in memory;
# the password is passed to the PostgreSQL tools in PGPASSWORD only.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\migrate_development.ps1

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$ProjectRoot = Split-Path $PSScriptRoot -Parent
# The development server is PostgreSQL 18: use its own tools here.
$P17 = 'C:\Program Files\PostgreSQL\18\bin'
$TempPort = 5438
$R = Join-Path $env:LOCALAPPDATA 'medasset-pg18-devcheck'
$report = [System.Collections.Generic.List[string]]::new(); $failed = $false
function Add-Result([string]$Name, [bool]$Ok, [string]$Detail = '') {
    $script:report.Add(('{0}: {1}{2}' -f $Name, $(if ($Ok) { 'OK' } else { 'FAILED' }), $(if ($Detail) { " ($Detail)" } else { '' })))
    if (-not $Ok) { $script:failed = $true }
}
function Get-Snapshot {
    $json = & php (Join-Path $PSScriptRoot 'feature_snapshot.php') development
    if ($LASTEXITCODE -ne 0) { throw 'feature_snapshot.php failed.' }
    return ($json -join "`n") | ConvertFrom-Json
}
# Reads the db section of config/local.php through a temporary PHP file
# (PowerShell 5.1 would strip the quotes of an inline php -r argument).
function Get-DevDatabaseSettings {
    $tmp = Join-Path $env:TEMP ('medasset-devdb-' + [guid]::NewGuid().ToString('N') + '.php')
    [IO.File]::WriteAllText($tmp, '<?php $c = require $argv[1]; echo json_encode($c["db"] ?? []);')
    try { return ((& php $tmp (Join-Path $ProjectRoot 'config\local.php')) -join '') | ConvertFrom-Json } finally { Remove-Item $tmp -ErrorAction SilentlyContinue }
}
function Invoke-PgCtl18([string]$Arguments, [string]$Output = 'NUL') {
    cmd /c "`"$P17\pg_ctl.exe`" $Arguments < NUL > `"$Output`" 2>&1"
    if ($LASTEXITCODE -ne 0) { throw "pg_ctl failed: $Arguments" }
}

Push-Location $ProjectRoot
try {
    $before = Get-Snapshot
    $report.Add("Development database migration 002 - $(Get-Date -Format s)")
    if ($before.schema_state -eq 'current') { 'Already in the current structure. Nothing to do.'; exit 0 }
    if ($before.schema_state -ne 'migration_001') { throw "Unexpected structure: $($before.schema_state). Nothing was done." }
    Add-Result '1. State before: migration_001' $true

    $db = Get-DevDatabaseSettings
    if ($db.host -notin '127.0.0.1', 'localhost' -or $db.name -ne 'medasset_dev') { throw 'config/local.php does not point to the local medasset_dev database. Nothing was done.' }
    $schema = if ($db.schema) { $db.schema } else { 'public' }
    $port = if ($db.port) { [int]$db.port } else { 5432 }
    $env:PGPASSWORD = $db.password
    $db.password = $null
    try {
        $fpBefore = ConvertTo-Fingerprints (Invoke-Psql $port $db.user $db.name (Get-TableFingerprintSql $schema) -ReadOnly)
        $report.Add('   Rows before: ' + (($fpBefore.Keys | ForEach-Object { "$_ $($fpBefore[$_].rows)" }) -join ', '))

        # 2. Backup
        Assert-PrivateFolder $BackupDir
        New-Item -ItemType Directory -Force $BackupDir | Out-Null
        $dump = Join-Path $BackupDir ("dev-" + (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ') + '.dump')
        & "$P17\pg_dump.exe" -h 127.0.0.1 -p $port -U $db.user -d $db.name -w -Fc -f $dump
        Add-Result '2. Backup (pg_dump 18, custom format)' ($LASTEXITCODE -eq 0 -and (Test-Path $dump)) ((Split-Path $dump -Leaf) + ', SHA-256 ' + (Get-Sha256 $dump).Substring(0, 16) + '...')
    } finally {
        Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    }

    # 3. Restore proof in a temporary PostgreSQL 18 instance
    if (Test-Path $R) { throw "$R exists. Remove it first." }
    & "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
    Invoke-PgCtl18 "-D `"$R`" -o `"-p $TempPort -c listen_addresses=127.0.0.1`" -l `"$R\server.log`" -w start" "$R\start.out"
    try {
        Invoke-Psql $TempPort 'postgres' 'postgres' 'CREATE DATABASE restore_check;' | Out-Null
        $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & "$P17\pg_restore.exe" -h 127.0.0.1 -p $TempPort -U postgres -d restore_check -w --no-owner --no-privileges --exit-on-error --single-transaction $dump 2>&1 | Out-Null
        $restored = $LASTEXITCODE -eq 0; $ErrorActionPreference = $eap
        $fpRestored = if ($restored) { ConvertTo-Fingerprints (Invoke-Psql $TempPort 'postgres' 'restore_check' (Get-TableFingerprintSql $schema)) } else { @{} }
        Add-Result '3. Backup restored in an isolated PostgreSQL 18, data equal' ($restored -and (Compare-Fingerprints $fpBefore $fpRestored $Assignment3Tables).Count -eq 0)
    } finally {
        Invoke-PgCtl18 "-D `"$R`" -m fast -w stop"
        Remove-Item -Recurse -Force $R
    }
    if ($failed) { throw 'The backup could not be proven restorable. The migration was NOT run.' }

    # 4. Migration
    $dry = & php database/setup/migrate_database.php --environment=development --dry-run
    Add-Result '4. Dry run' ($LASTEXITCODE -eq 0 -and ($dry -join ' ') -match 'would apply') (($dry | Select-Object -Last 2) -join ' ')
    $run = & php database/setup/migrate_database.php --environment=development
    Add-Result '   Migration' ($LASTEXITCODE -eq 0 -and ($run -join ' ') -match 'Structure after: current') (($run | Select-Object -Last 2) -join ' ')

    # 5. After
    $after = Get-Snapshot
    $env:PGPASSWORD = (Get-DevDatabaseSettings).password
    try {
        $fpAfter = ConvertTo-Fingerprints (Invoke-Psql $port $db.user $db.name (Get-TableFingerprintSql $schema) -ReadOnly)
        $external = Invoke-Psql $port $db.user $db.name "SELECT (SELECT count(*) FROM `"$schema`".external_fault_reports), (SELECT count(*) FROM `"$schema`".users WHERE role = 'external_system')" -ReadOnly
    } finally {
        Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    }
    $differ = Compare-Fingerprints $fpBefore $fpAfter $Assignment3Tables
    Add-Result '5. State after: current' ($after.schema_state -eq 'current')
    Add-Result '   Every row of departments, users, equipment, fault reports, work orders unchanged' ($differ.Count -eq 0) $(if ($differ) { 'differ: ' + ($differ -join ', ') } else { '' })
    Add-Result '   External reports and technical accounts: none' ($external -eq '0|0') $external
    foreach ($feature in 'api_equipment_infusion_pumps', 'demand_section_pumps_by_department', 'dashboard_figures') {
        Add-Result "   Must have feature data unchanged: $feature" (($before.$feature | ConvertTo-Json -Depth 5 -Compress) -eq ($after.$feature | ConvertTo-Json -Depth 5 -Compress))
    }
    $report.Add("Backup kept for rollback: $dump")
} catch {
    Add-Result 'Stopped' $false $_.Exception.Message
} finally {
    Pop-Location
}
$report.Add('Development migration: ' + $(if ($failed) { 'FAILED' } else { 'PASSED' }))
$report
if ($failed) { exit 1 }
