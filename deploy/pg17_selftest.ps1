# MedAsset - self-test of the local PostgreSQL 17 tools (DEPLOYMENT.md, phase 2).
#
# Uses ONLY a temporary local instance with fictional data; never connects
# to production. Checks: the tools start a PostgreSQL 17 server, pg_dump
# makes a custom-format dump of one schema, the rollback method works
# (rename the changed schema, restore the dump in one transaction), and a
# session with default_transaction_read_only refuses writes.
# The instance listens only on 127.0.0.1:5434 and is deleted at the end.
#
# Usage (PowerShell): powershell -ExecutionPolicy Bypass -File deploy\pg17_selftest.ps1

$ErrorActionPreference = 'Stop'
$P17 = Join-Path $env:LOCALAPPDATA 'pgsql17\pgsql\bin'
$R = Join-Path $env:LOCALAPPDATA 'medasset-pg17-selftest'
$Port = '5434'
if (Test-Path $R) { throw "Folder $R already exists. Stop." }

function Invoke-Sql([string]$Database, [string]$Sql) {
    $out = & "$P17\psql.exe" -h 127.0.0.1 -p $Port -U postgres -d $Database -X -q -At -v ON_ERROR_STOP=1 -c $Sql
    if ($LASTEXITCODE -ne 0) { throw "psql failed: $Sql" }
    return ($out -join ' ')
}

$results = [ordered]@{}
& "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
if ($LASTEXITCODE -ne 0) { throw 'initdb failed' }
# Started through cmd with every handle redirected: otherwise the server
# inherits this console's handles and PowerShell waits for it forever.
# The start output goes to a file in the instance folder (the server keeps
# it open until it stops); the stop output is discarded.
function Invoke-PgCtl([string]$Arguments, [string]$Output = 'NUL') {
    cmd /c "`"$P17\pg_ctl.exe`" $Arguments < NUL > `"$Output`" 2>&1"
    if ($LASTEXITCODE -ne 0) { throw "pg_ctl failed: $Arguments" }
}
Invoke-PgCtl "-D `"$R`" -o `"-p $Port -c listen_addresses=127.0.0.1`" -l `"$R\server.log`" -w start" "$R\pg_ctl_start.out"
try {
    & "$P17\createdb.exe" -h 127.0.0.1 -p $Port -U postgres selftest
    $results['server version'] = Invoke-Sql 'selftest' 'SHOW server_version'
    Invoke-Sql 'selftest' "CREATE SCHEMA medasset; CREATE TABLE medasset.equipment (id serial PRIMARY KEY, code text NOT NULL, department text); INSERT INTO medasset.equipment (code, department) SELECT 'EQ-' || g, 'Fictional' FROM generate_series(1, 6) g; REVOKE ALL ON SCHEMA medasset FROM PUBLIC;" | Out-Null

    $dump = Join-Path $R 'selftest.dump'
    & "$P17\pg_dump.exe" -h 127.0.0.1 -p $Port -U postgres -d selftest -n medasset -Fc -f $dump
    if ($LASTEXITCODE -ne 0) { throw 'pg_dump failed' }
    $results['archive entries'] = ((& "$P17\pg_restore.exe" -l $dump | Select-String 'SCHEMA|TABLE ') | ForEach-Object { ($_ -split ' ', 4)[3] }) -join ' | '

    # Simulated migration, then the rollback method of DEPLOYMENT.md phase 7.
    Invoke-Sql 'selftest' 'ALTER TABLE medasset.equipment ADD COLUMN department_code text; ALTER SCHEMA medasset RENAME TO medasset_failed_a3;' | Out-Null
    & "$P17\pg_restore.exe" -h 127.0.0.1 -p $Port -U postgres -d selftest --exit-on-error --single-transaction $dump
    if ($LASTEXITCODE -ne 0) { throw 'pg_restore failed' }
    $results['rows after rollback restore'] = Invoke-Sql 'selftest' 'SELECT count(*) FROM medasset.equipment'
    $results['migrated column after restore'] = Invoke-Sql 'selftest' "SELECT count(*) FROM information_schema.columns WHERE table_schema = 'medasset' AND column_name = 'department_code'"
    $results['renamed schema kept'] = Invoke-Sql 'selftest' 'SELECT count(*) FROM medasset_failed_a3.equipment'

    # Read-only session, as used for the production connection check.
    $env:PGOPTIONS = '-c default_transaction_read_only=on'
    try {
        $results['read-only session'] = Invoke-Sql 'selftest' 'SHOW transaction_read_only'
        # The refusal is the expected result: its error text must not stop the script.
        $ErrorActionPreference = 'Continue'
        $refusal = & "$P17\psql.exe" -h 127.0.0.1 -p $Port -U postgres -d selftest -X -q -At -v ON_ERROR_STOP=1 -c 'CREATE TABLE medasset.write_test (i int)' 2>&1
        $results['write refused in read-only session'] = ($LASTEXITCODE -ne 0) -and (($refusal | Out-String) -match 'read-only transaction')
        $ErrorActionPreference = 'Stop'
    } finally {
        Remove-Item Env:PGOPTIONS
    }
} finally {
    Invoke-PgCtl "-D `"$R`" -m fast -w stop"
    Remove-Item -Recurse -Force $R
    $results['temporary instance removed'] = -not (Test-Path $R)
}

$results.GetEnumerator() | ForEach-Object { '{0}: {1}' -f $_.Key, $_.Value }
$ok = $results['server version'] -like '17.*' -and $results['rows after rollback restore'] -eq '6' `
    -and $results['migrated column after restore'] -eq '0' -and $results['renamed schema kept'] -eq '6' `
    -and $results['read-only session'] -eq 'on' -and $results['write refused in read-only session'] -and $results['temporary instance removed']
'Self-test: ' + $(if ($ok) { 'PASSED' } else { 'FAILED' })
if (-not $ok) { exit 1 }
