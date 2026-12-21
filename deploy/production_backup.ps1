# MedAsset - backup of the production database and code before the
# Assignment 3 publication (DEPLOYMENT.md, phase 2 steps 4 to 6).
# READ-ONLY towards the production database; it only adds files to
# ~/medasset_backups on gnomo. It does not migrate or publish anything.
#
# Passwords (never stored, never printed):
#  - the DATABASE password, once, hidden, at the start;
#  - the FEUP password in the tunnel window;
#  - the FEUP password again in this window (transfer session).
#
# Steps:
#  1. Tunnel via gnomo; read-only session: server version, configured user.
#  2. Fingerprints of every table (rows + md5 of all rows, no data shown).
#  3. pg_dump 17, custom format, schema medasset only.
#  4. Fingerprints again: must be equal (nothing changed during the dump).
#  5. Archive check: schema and the four tables with their data.
#  6. One SSH session: uploads a second copy of the dump to
#     ~/medasset_backups (700/600) and checks its SHA-256 there; makes the
#     full code backup there (medasset_app and public_html/medasset); and
#     downloads a local code copy WITHOUT medasset_app/config (no
#     credentials on this computer).
#  7. Manifest (no data): hashes, counts and fingerprints, used by
#     deploy\restore_rehearsal.ps1.
#
# Local files: %LOCALAPPDATA%\medasset-backups (outside OneDrive and Git).
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\production_backup.ps1

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')

$settings = Get-SavedSettings
foreach ($check in @(
        @{ ok = (Test-Path "$P17\pg_dump.exe") -and ((& "$P17\pg_dump.exe" --version) -match ' 17\.'); name = 'pg_dump 17' },
        @{ ok = [bool](Get-Command ssh -ErrorAction SilentlyContinue); name = 'ssh client' },
        @{ ok = [bool](Resolve-DnsName $Gnomo -ErrorAction SilentlyContinue); name = 'gnomo reachable by name (VPN)' },
        @{ ok = -not (Test-PortListening $TunnelPort); name = "local port $TunnelPort free" })) {
    '{0}: {1}' -f $check.name, $(if ($check.ok) { 'yes' } else { 'NO' })
    if (-not $check.ok) { 'Prerequisites not met. Nothing was done.'; exit 1 }
}
Assert-PrivateFolder $BackupDir
New-Item -ItemType Directory -Force $BackupDir | Out-Null

$ts = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$tunnelLog = Join-Path $DeployDir 'tunnel.log'

$secure = Read-Host 'Database password (hidden, kept only in memory while this script runs)' -AsSecureString
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
$env:PGPASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)

$tunnel = $null
try {
    # --- 1-4. Database -----------------------------------------------------
    $tunnel = Start-MedAssetTunnel $settings $tunnelLog
    try {
        $info = Invoke-Psql $TunnelPort $settings.db_user $settings.db_name "SELECT current_setting('server_version'); SELECT current_setting('transaction_read_only'); SELECT current_user = '$($settings.db_user)';" -ReadOnly
    } catch {
        $problem = Get-TunnelProblem $tunnelLog
        throw "Could not connect through the tunnel. $(if ($problem) { $problem } else { $_.Exception.Message })"
    }
    "PostgreSQL server: $($info[0]); read-only session: $($info[1]); configured user: $(if ($info[2] -eq 't') { 'yes' } else { 'NO' })"
    if ($info[1] -ne 'on' -or $info[2] -ne 't') { throw 'Unexpected session. Nothing was done.' }

    # Structure first: it decides the fingerprints and the file names.
    $structure = "$(Invoke-Psql $TunnelPort $settings.db_user $settings.db_name $StructureSql -ReadOnly)"
    "Structure: $structure"
    $prefix = Get-BackupPrefix $structure
    $dump = Join-Path $BackupDir "${prefix}db-$ts.dump"
    $manifestFile = Join-Path $BackupDir "${prefix}db-$ts.json"
    $localCode = Join-Path $BackupDir "${prefix}code-$ts-without-config.tar.gz"
    $before = ConvertTo-Fingerprints (Invoke-Psql $TunnelPort $settings.db_user $settings.db_name (Get-StructureFingerprintSql $structure) -ReadOnly)
    'Rows: ' + (($before.Keys | ForEach-Object { "$_ $($before[$_].rows)" }) -join ', ')

    'Creating the database dump (read-only)...'
    $env:PGOPTIONS = '-c default_transaction_read_only=on'
    $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & "$P17\pg_dump.exe" -h 127.0.0.1 -p $TunnelPort -U $settings.db_user -d $settings.db_name -w -n medasset -Fc -f $dump 2>&1
    $code = $LASTEXITCODE; $ErrorActionPreference = $eap
    Remove-Item Env:PGOPTIONS
    if ($code -ne 0) { throw ('pg_dump failed: ' + (($out | Select-Object -First 1) -replace '"[^"]*"', '"..."')) }

    $after = ConvertTo-Fingerprints (Invoke-Psql $TunnelPort $settings.db_user $settings.db_name (Get-StructureFingerprintSql $structure) -ReadOnly)
    $changed = Compare-Fingerprints $before $after @($before.Keys)
    if ($changed.Count -gt 0) { throw ('Data changed during the dump (' + ($changed -join ', ') + '). Run the backup again.') }
    'Data unchanged during the dump: yes'
} finally {
    Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    if ($tunnel) { Stop-MedAssetTunnel $tunnel $tunnelLog }
}

# --- 5. Archive check ------------------------------------------------------
$toc = & "$P17\pg_restore.exe" -l $dump
$tables = 'users', 'equipment', 'fault_reports', 'work_orders'
$tocOk = ($toc -match ' SCHEMA - medasset ').Count -eq 1
foreach ($t in $tables) { $tocOk = $tocOk -and ($toc -match " TABLE medasset $t ").Count -eq 1 -and ($toc -match " TABLE DATA medasset $t ").Count -eq 1 }
'Archive contains the schema and the four tables with data: ' + $(if ($tocOk) { 'yes' } else { 'NO' })
if (-not $tocOk) { throw 'The dump is incomplete.' }
$dumpSha = Get-Sha256 $dump

# --- 6. Server copies and local code copy (one SSH session) ----------------
$remote = @"
set -e
umask 077
B="`$HOME/medasset_backups"
mkdir -p "`$B" && chmod 700 "`$B"
d="`$B/${prefix}db-$ts.dump"; c="`$B/${prefix}code-$ts.tar.gz"
# Every application folder that exists (medasset_app_a3 since the
# Assignment 3 publication, medasset_app_d028 since migration 002) and the
# public folder.
dirs="medasset_app"; for f in medasset_app_a3 medasset_app_d028; do [ -d "`$HOME/`$f" ] && dirs="`$dirs `$f"; done; dirs="`$dirs public_html/medasset"
if [ -e "`$d" ] || [ -e "`$c" ]; then echo "error=backup files already exist" >&2; exit 3; fi
cat > "`$d"
echo "server_dump_sha256=`$(sha256sum "`$d" | cut -d' ' -f1)" >&2
tar -C "`$HOME" -czf "`$c" `$dirs
echo "server_code_sha256=`$(sha256sum "`$c" | cut -d' ' -f1)" >&2
echo "server_code_entries=`$(tar -tzf "`$c" | wc -l)" >&2
echo "server_folder_mode=`$(stat -c %a "`$B")" >&2
echo "server_file_modes=`$(stat -c %a "`$d" "`$c" | sort -u | tr '\n' ' ')" >&2
tar -C "`$HOME" -czf - --exclude=medasset_app/config --exclude=medasset_app_a3/config --exclude=medasset_app_d028/config `$dirs
"@
$encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($remote -replace "`r", '')))
'Copying the dump to gnomo and backing up the code. Type your FEUP password below if ssh asks for it.'
$psi = New-Object Diagnostics.ProcessStartInfo 'ssh'
$psi.Arguments = "-o ConnectTimeout=15 $($settings.feup_user)@$Gnomo `"bash <(echo $encoded | base64 -d)`""
$psi.UseShellExecute = $false
$psi.RedirectStandardInput = $true; $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true
$process = Start-ProcessWithoutBom $psi
$errTask = $process.StandardError.ReadToEndAsync()
$outFile = [IO.File]::Create($localCode)
$copyTask = $process.StandardOutput.BaseStream.CopyToAsync($outFile)
$inFile = [IO.File]::OpenRead($dump)
try { $inFile.CopyTo($process.StandardInput.BaseStream); $process.StandardInput.Close() } finally { $inFile.Close() }
$copyTask.Wait(); $outFile.Close(); $process.WaitForExit()
$remoteInfo = @{}
foreach ($line in ($errTask.Result -split "`n")) { $k, $v = $line.Trim() -split '=', 2; if ($v) { $remoteInfo[$k] = $v.Trim() } }
if ($process.ExitCode -ne 0) {
    throw ('The SSH session failed' + $(if ($remoteInfo['error']) { ': ' + $remoteInfo['error'] } else { ' (FEUP password or connection).' }) + ' The local dump is kept.')
}
$localEntries = (& "$env:SystemRoot\System32\tar.exe" -tzf $localCode | Measure-Object).Count
$configInLocal = (& "$env:SystemRoot\System32\tar.exe" -tzf $localCode | Where-Object { $_ -match '^medasset_app(_a3|_d028)?/config/' } | Measure-Object).Count

$results = [ordered]@{
    'Server copy of the dump equals the local dump (SHA-256)' = ($remoteInfo['server_dump_sha256'] -eq $dumpSha)
    'Server code backup created' = [bool]$remoteInfo['server_code_sha256'] -and [int]$remoteInfo['server_code_entries'] -gt 0
    'Server backup folder mode 700, files 600' = ($remoteInfo['server_folder_mode'] -eq '700' -and $remoteInfo['server_file_modes'].Trim() -eq '600')
    'Local code copy readable, without the configuration folder' = ($localEntries -gt 0 -and $configInLocal -eq 0)
}
$results.GetEnumerator() | ForEach-Object { '{0}: {1}' -f $_.Key, $(if ($_.Value) { 'yes' } else { 'NO' }) }
"Server code backup entries: $($remoteInfo['server_code_entries']); local copy entries: $localEntries"

# --- 7. Manifest -----------------------------------------------------------
[ordered]@{
    taken_utc = $ts
    server_version = $info[0]
    dump_file = Split-Path $dump -Leaf
    dump_sha256 = $dumpSha
    server_dump_sha256 = $remoteInfo['server_dump_sha256']
    fingerprints = $before
    structure = $structure
    server_code_file = "~/medasset_backups/${prefix}code-$ts.tar.gz"
    server_code_sha256 = $remoteInfo['server_code_sha256']
    server_code_entries = [int]$remoteInfo['server_code_entries']
    local_code_file = Split-Path $localCode -Leaf
    local_code_sha256 = Get-Sha256 $localCode
    local_code_entries = $localEntries
    local_code_excludes = 'medasset_app/config, medasset_app_a3/config, medasset_app_d028/config'
} | ConvertTo-Json -Depth 5 | Set-Content -Encoding UTF8 $manifestFile
if ($results.Values -contains $false) { 'Backup: FAILED (see the lines above).'; exit 1 }
'Backup: PASSED. Files in ' + $BackupDir + ' and ~/medasset_backups on gnomo. Next: deploy\restore_rehearsal.ps1'
