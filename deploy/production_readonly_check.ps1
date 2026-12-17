# MedAsset - READ-ONLY connection check of the production database through
# an SSH tunnel via gnomo, with the local PostgreSQL 17 tools
# (DEPLOYMENT.md, phase 2, steps 2 and 3).
#
# What it does:
# 1. Checks the local tools, the VPN (gnomo resolves) and that local port
#    15432 is free.
# 2. Opens the SSH tunnel in a separate window: 127.0.0.1:15432 on this
#    computer -> <database host>:5432 as seen from gnomo. Type the FEUP
#    (SSH) password in THAT window.
# 3. Runs psql in a READ-ONLY session (default_transaction_read_only=on):
#    server version, read-only state, whether the connected user is the
#    configured one, and the row counts of the four MedAsset tables. Type
#    the DATABASE password in THIS window when psql asks for it.
# 4. Closes the tunnel.
#
# Nothing is written to the database. The connection details (FEUP user,
# database host, name and user) are asked once and kept only in
# %LOCALAPPDATA%\medasset-deploy\connection.json (outside OneDrive and Git);
# they are never printed. Passwords are typed only at the ssh and psql
# prompts and are never stored.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\production_readonly_check.ps1
#   powershell -ExecutionPolicy Bypass -File deploy\production_readonly_check.ps1 -PrerequisitesOnly

param([switch]$PrerequisitesOnly)

$ErrorActionPreference = 'Stop'
$P17 = Join-Path $env:LOCALAPPDATA 'pgsql17\pgsql\bin'
$SettingsDir = Join-Path $env:LOCALAPPDATA 'medasset-deploy'
$SettingsFile = Join-Path $SettingsDir 'connection.json'
$LocalPort = 15432
$Gnomo = 'gnomo.fe.up.pt'

function Test-PortListening([int]$Port) {
    return [bool](Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
}

# --- 1. Prerequisites ---------------------------------------------------
$checks = [ordered]@{}
$checks['psql 17'] = (Test-Path "$P17\psql.exe") -and ((& "$P17\psql.exe" --version) -match ' 17\.')
$checks['ssh client'] = [bool](Get-Command ssh -ErrorAction SilentlyContinue)
try { Resolve-DnsName $Gnomo -ErrorAction Stop | Out-Null; $checks['gnomo reachable by name (VPN)'] = $true } catch { $checks['gnomo reachable by name (VPN)'] = $false }
$checks["local port $LocalPort free"] = -not (Test-PortListening $LocalPort)
$checks.GetEnumerator() | ForEach-Object { '{0}: {1}' -f $_.Key, $(if ($_.Value) { 'yes' } else { 'NO' }) }
if ($checks.Values -contains $false) { 'Prerequisites not met. Nothing was done.'; exit 1 }
if ($PrerequisitesOnly) { 'Prerequisites OK. Nothing was done.'; exit 0 }

# --- Connection details (not secret, but private) -----------------------
if (Test-Path $SettingsFile) {
    $settings = Get-Content $SettingsFile -Raw | ConvertFrom-Json
} else {
    'Connection details (asked once, saved only in ' + $SettingsFile + '):'
    $settings = [pscustomobject]@{
        feup_user = Read-Host 'FEUP username (SSH login on gnomo)'
        db_host   = Read-Host "Database host ('host' in config/local.production.php)"
        db_name   = Read-Host "Database name ('name')"
        db_user   = Read-Host "Database user ('user')"
    }
    New-Item -ItemType Directory -Force $SettingsDir | Out-Null
    $settings | ConvertTo-Json | Set-Content -Encoding UTF8 $SettingsFile
}
foreach ($field in 'feup_user', 'db_host', 'db_name', 'db_user') {
    if (-not ($settings.$field -match '^[A-Za-z0-9._-]+$')) { throw "Invalid value for $field in $SettingsFile. Nothing was done." }
}

# --- 2. Tunnel ------------------------------------------------------------
'Opening the SSH tunnel in a new window. Type your FEUP password THERE.'
$tunnel = Start-Process -FilePath ssh -PassThru -ArgumentList @(
    '-N', '-o', 'ExitOnForwardFailure=yes', '-o', 'ServerAliveInterval=30',
    '-L', "127.0.0.1:${LocalPort}:$($settings.db_host):5432",
    "$($settings.feup_user)@$Gnomo")
try {
    $deadline = (Get-Date).AddMinutes(2)
    while (-not (Test-PortListening $LocalPort)) {
        if ($tunnel.HasExited) { throw 'The SSH tunnel closed (wrong password, VPN or host). Nothing was done.' }
        if ((Get-Date) -gt $deadline) { throw 'The SSH tunnel did not open within 2 minutes. Nothing was done.' }
        Start-Sleep -Seconds 1
    }
    'Tunnel open on 127.0.0.1:' + $LocalPort + ' (local only).'

    # --- 3. Read-only checks ---------------------------------------------
    'Type the DATABASE password below when psql asks for it.'
    $env:PGOPTIONS = '-c default_transaction_read_only=on'
    $env:PGCONNECT_TIMEOUT = '15'
    $env:PGAPPNAME = 'medasset-readonly-check'
    try {
        $sql = @"
SELECT 'PostgreSQL server: ' || current_setting('server_version');
SELECT 'Read-only session: ' || current_setting('transaction_read_only');
SELECT 'Connected as the configured user: ' || CASE WHEN current_user = '$($settings.db_user)' THEN 'yes' ELSE 'NO' END;
SELECT 'Rows: users ' || (SELECT count(*) FROM medasset.users)
    || ', equipment ' || (SELECT count(*) FROM medasset.equipment)
    || ', fault_reports ' || (SELECT count(*) FROM medasset.fault_reports)
    || ', work_orders ' || (SELECT count(*) FROM medasset.work_orders);
"@
        $sql | & "$P17\psql.exe" -h 127.0.0.1 -p $LocalPort -U $settings.db_user -d $settings.db_name -W -X -q -At -v ON_ERROR_STOP=1
        if ($LASTEXITCODE -ne 0) { throw 'psql failed (password, rights or connection). Nothing was changed.' }
    } finally {
        Remove-Item Env:PGOPTIONS, Env:PGCONNECT_TIMEOUT, Env:PGAPPNAME -ErrorAction SilentlyContinue
    }
} finally {
    # --- 4. Close the tunnel ---------------------------------------------
    if (-not $tunnel.HasExited) { Stop-Process -Id $tunnel.Id }
    Start-Sleep -Seconds 1
    'Tunnel closed: ' + $(if (Test-PortListening $LocalPort) { 'NO' } else { 'yes' })
}
'Read-only check finished. No changes made.'
