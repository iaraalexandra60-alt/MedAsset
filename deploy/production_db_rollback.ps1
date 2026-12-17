# MedAsset - database rollback of the Assignment 3 migration
# (DEPLOYMENT.md, phase 7). The same method was rehearsed by
# restore_rehearsal.ps1 (step 7). Only with the developer's decision and
# with the application hidden (publish_a3.ps1 -Step hide).
#
# Through the tunnel, with the PostgreSQL 17 tools, as the configured user:
#  1. checks the dump (SHA-256 of the manifest);
#  2. renames the schema medasset to medasset_failed_a3_<UTC time> (kept
#     for analysis, nothing deleted);
#  3. restores the dump in one transaction (schema medasset again, owned
#     by the configured user, with its rights);
#  4. checks that every table equals the backup (rows and md5), and that
#     the structure is the Assignment 2 one.
# Then: publish_a3.ps1 -Step restore-application -DatabaseRestored.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\production_db_rollback.ps1 [-Dump <file>]
# -TestPort/-TestRole: tests of this script only, on a LOCAL instance with
# fictional data (no tunnel, no password); production ports are refused.

param([string]$Dump, [int]$TestPort = 0, [string]$TestRole, [string]$TestDatabase)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')

if ($TestPort) {
    if ($TestPort -in 5432, $TunnelPort) { throw 'Test mode refuses the production and tunnel ports.' }
    $port = $TestPort; $user = $TestRole; $database = $TestDatabase
} else {
    $settings = Get-SavedSettings
    $port = $TunnelPort; $user = $settings.db_user; $database = $settings.db_name
}
if (-not $Dump) { $Dump = Join-Path $BackupDir ((Get-LatestManifest).dump_file) }
$manifest = [IO.Path]::ChangeExtension($Dump, '.json')
if (-not (Test-Path $Dump) -or -not (Test-Path $manifest)) { throw 'Dump or manifest not found. Nothing was done.' }
$m = Get-Content $manifest -Raw | ConvertFrom-Json
if ((Get-Sha256 $Dump) -ne $m.dump_sha256) { throw 'The dump does not match its manifest (SHA-256). Nothing was done.' }
"Dump: $($m.taken_utc) (SHA-256 OK)."

if (-not $TestPort) {
    'RESTORES THE PRODUCTION DATABASE from this backup. The application must be hidden.'
    $typed = Read-Host "Type exactly 'RESTORE PRODUCTION DATABASE' to continue (anything else cancels)"
    if ($typed -cne 'RESTORE PRODUCTION DATABASE') { 'Cancelled. Nothing was done.'; exit 1 }
    $secure = Read-Host 'Database password (hidden, only in memory)' -AsSecureString
    $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    $env:PGPASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
}

$tunnel = $null; $tunnelLog = Join-Path $DeployDir 'tunnel.log'
$failed = $false
try {
    if (-not $TestPort) { $tunnel = Start-MedAssetTunnel $settings $tunnelLog }
    $aside = 'medasset_failed_a3_' + (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ').ToLower()
    $exists = Invoke-Psql $port $user $database "SELECT count(*) FROM pg_namespace WHERE nspname = 'medasset'"
    if ($exists -eq '1') {
        Invoke-Psql $port $user $database "ALTER SCHEMA medasset RENAME TO $aside;" | Out-Null
        "Schema medasset renamed to $aside (kept)."
    } else {
        'No schema medasset to set aside.'
    }

    $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & "$P17\pg_restore.exe" -h 127.0.0.1 -p $port -U $user -d $database -w --exit-on-error --single-transaction $Dump 2>&1
    $code = $LASTEXITCODE; $ErrorActionPreference = $eap
    if ($code -ne 0) {
        $failed = $true
        'Restore FAILED (one transaction: nothing restored): ' + (($out | Select-Object -First 1) -replace '"[^"]*"', '"..."')
        if ($exists -eq '1') {
            Invoke-Psql $port $user $database "ALTER SCHEMA $aside RENAME TO medasset;" | Out-Null
            'The migrated schema was renamed back to medasset: the database is as before this script.'
        }
    } else {
        'Restore: OK (one transaction).'
        $prints = ConvertTo-Fingerprints (Invoke-Psql $port $user $database (Get-FingerprintSql) -ReadOnly)
        $differ = Compare-Fingerprints $m.fingerprints $prints @('users', 'fault_reports', 'work_orders', 'equipment_core', 'equipment_departments', 'equipment')
        if ($differ.Count -eq 0) { 'Data equal to the backup: yes (' + (($prints.Keys | ForEach-Object { "$_ $($prints[$_].rows)" }) -join ', ') + ')' }
        else { $failed = $true; 'Data equal to the backup: NO (' + ($differ -join ', ') + ')' }
        $columns = Invoke-Psql $port $user $database "SELECT count(*) FROM information_schema.columns WHERE table_schema = 'medasset' AND table_name = 'equipment' AND column_name = 'department'"
        $migrated = Invoke-Psql $port $user $database "SELECT count(*) FROM pg_tables WHERE schemaname = 'medasset' AND tablename IN ('departments', 'schema_migrations')"
        if ($columns -eq '1' -and $migrated -eq '0') { 'Structure: Assignment 2.' } else { $failed = $true; 'Structure: NOT the Assignment 2 one.' }
    }
} finally {
    Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    if ($tunnel) { Stop-MedAssetTunnel $tunnel $tunnelLog }
}
if ($failed) { 'Database rollback: FAILED.'; exit 1 }
'Database rollback: PASSED. Next: publish_a3.ps1 -Step restore-application -DatabaseRestored'
