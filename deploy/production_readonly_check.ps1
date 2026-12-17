# MedAsset - READ-ONLY connection check of the production database through
# an SSH tunnel via gnomo, with the local PostgreSQL 17 tools
# (DEPLOYMENT.md, phase 2, steps 2 and 3).
#
# What it does:
# 1. Checks the local tools, the VPN (gnomo resolves) and that local port
#    15432 is free.
# 2. Reads the database host, port, name and user from
#    ~/medasset_app/config/local.production.php ON GNOMO (never the
#    password), over SSH. Type the FEUP password in THIS window. Compares
#    them with the values saved locally before (prints only match/differ)
#    and saves them in %LOCALAPPDATA%\medasset-deploy\connection.json.
# 3. Opens the SSH tunnel in a separate window: 127.0.0.1:15432 on this
#    computer -> <database host>:<port> as seen from gnomo. Type the FEUP
#    password again in THAT window. Tunnel errors are written to a private
#    log and explained in plain words (forwarding not allowed, connection
#    refused, unknown host...).
# 4. Runs psql in a READ-ONLY session (default_transaction_read_only=on).
#    Type the DATABASE password in this window when psql asks for it.
# 5. Closes the tunnel and deletes its log.
#
# Nothing is written to the database. Host, database name and user names
# are never printed. Passwords are typed only at the ssh and psql prompts
# and are never stored.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\production_readonly_check.ps1
#   powershell -ExecutionPolicy Bypass -File deploy\production_readonly_check.ps1 -PrerequisitesOnly

param([switch]$PrerequisitesOnly)

$ErrorActionPreference = 'Stop'
$P17 = Join-Path $env:LOCALAPPDATA 'pgsql17\pgsql\bin'
$SettingsDir = Join-Path $env:LOCALAPPDATA 'medasset-deploy'
$SettingsFile = Join-Path $SettingsDir 'connection.json'
$TunnelLog = Join-Path $SettingsDir 'tunnel.log'
$LocalPort = 15432
$Gnomo = 'gnomo.fe.up.pt'
$Fields = 'db_host', 'db_port', 'db_name', 'db_user'

function Test-PortListening([int]$Port) {
    return [bool](Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
}

# Plain-words reason from the ssh log (the log itself is never printed).
function Get-TunnelProblem {
    if (-not (Test-Path $TunnelLog)) { return $null }
    $log = Get-Content $TunnelLog -Raw
    if (-not $log) { return $null }
    switch -Regex ($log) {
        'administratively prohibited' { return 'gnomo does not allow SSH port forwarding for this account.' }
        'Connection refused' { return 'From gnomo, the database host refused the connection on the configured port.' }
        'Name or service not known|Temporary failure in name resolution|Could not resolve' { return 'gnomo could not resolve the database host name.' }
        'timed out' { return 'From gnomo, the connection to the database host timed out.' }
        'Permission denied' { return 'The SSH login was refused (FEUP password).' }
        'open failed' { return 'gnomo could not open the forwarded connection.' }
    }
    return 'The SSH tunnel reported an error of another kind.'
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

New-Item -ItemType Directory -Force $SettingsDir | Out-Null
$saved = if (Test-Path $SettingsFile) { Get-Content $SettingsFile -Raw | ConvertFrom-Json } else { $null }
$feupUser = if ($saved -and $saved.feup_user) { $saved.feup_user } else { Read-Host 'FEUP username (SSH login on gnomo)' }
if (-not ($feupUser -match '^[A-Za-z0-9._-]+$')) { throw 'Invalid FEUP username. Nothing was done.' }

# --- 2. Connection details from the production configuration on gnomo ----
# The PHP code is sent base64-encoded as part of the remote command (no
# quoting problems, stdin stays free for the password prompt). It prints a
# JSON object with host, port, name and user only - never the password.
$php = @'
<?php
$file = getenv('HOME') . '/medasset_app/config/local.production.php';
if (!is_file($file)) { fwrite(STDERR, "configuration not found\n"); exit(2); }
$c = require $file;
$d = is_array($c['db'] ?? null) ? $c['db'] : [];
echo json_encode(['db_host' => (string) ($d['host'] ?? ''), 'db_port' => (int) ($d['port'] ?? 5432), 'db_name' => (string) ($d['name'] ?? ''), 'db_user' => (string) ($d['user'] ?? '')]), "\n";
'@
$encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($php))
'Reading the database host, port, name and user from the configuration on gnomo.'
'Type your FEUP password below if ssh asks for it.'
$remote = & ssh -o ConnectTimeout=15 "$feupUser@$Gnomo" "echo $encoded | base64 -d | php"
if ($LASTEXITCODE -ne 0) { throw 'Could not read the configuration on gnomo (SSH login or file). Nothing was done.' }
$server = ($remote | Select-Object -Last 1) | ConvertFrom-Json
foreach ($field in 'db_host', 'db_name', 'db_user') {
    if (-not ("$($server.$field)" -match '^[A-Za-z0-9._-]+$')) { throw "The server configuration has an unexpected value for $field. Nothing was done." }
}
if ($server.db_port -lt 1 -or $server.db_port -gt 65535) { throw 'The server configuration has an unexpected port. Nothing was done.' }
if ($saved) {
    foreach ($field in $Fields) {
        $before = if ($field -eq 'db_port' -and -not $saved.$field) { 5432 } else { $saved.$field }
        '{0} saved before vs server configuration: {1}' -f $field, $(if ("$before" -ceq "$($server.$field)") { 'match' } else { 'DIFFER (server value used now)' })
    }
}
$settings = [pscustomobject]@{ feup_user = $feupUser; db_host = $server.db_host; db_port = [int]$server.db_port; db_name = $server.db_name; db_user = $server.db_user }
$settings | ConvertTo-Json | Set-Content -Encoding UTF8 $SettingsFile
'Database host is gnomo itself: ' + $(if ($settings.db_host -match '^(localhost|127\.0\.0\.1|gnomo(\.fe\.up\.pt)?)$') { 'yes' } else { 'no' })

# --- 3. Tunnel ------------------------------------------------------------
Remove-Item $TunnelLog -ErrorAction SilentlyContinue
'Opening the SSH tunnel in a new window. Type your FEUP password THERE.'
$tunnel = Start-Process -FilePath ssh -PassThru -ArgumentList @(
    '-N', '-o', 'ExitOnForwardFailure=yes', '-o', 'ServerAliveInterval=30', '-o', 'ConnectTimeout=15',
    '-E', "`"$TunnelLog`"",
    '-L', "127.0.0.1:${LocalPort}:$($settings.db_host):$($settings.db_port)",
    "$feupUser@$Gnomo")
try {
    $deadline = (Get-Date).AddMinutes(2)
    while (-not (Test-PortListening $LocalPort)) {
        if ($tunnel.HasExited) { throw ('The SSH tunnel closed. ' + (Get-TunnelProblem) + ' Nothing was done.') }
        if ((Get-Date) -gt $deadline) { throw 'The SSH tunnel did not open within 2 minutes. Nothing was done.' }
        Start-Sleep -Seconds 1
    }
    'Tunnel open on 127.0.0.1:' + $LocalPort + ' (local only).'

    # --- 4. Read-only checks ---------------------------------------------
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
        $ErrorActionPreference = 'Continue'
        $sql | & "$P17\psql.exe" -h 127.0.0.1 -p $LocalPort -U $settings.db_user -d $settings.db_name -W -X -q -At -v ON_ERROR_STOP=1
        $psqlExit = $LASTEXITCODE
        $ErrorActionPreference = 'Stop'
        if ($psqlExit -ne 0) {
            Start-Sleep -Seconds 1
            $problem = Get-TunnelProblem
            if ($problem) { throw "psql could not use the tunnel. $problem Nothing was changed." }
            throw 'psql failed (database password, rights or connection). Nothing was changed.'
        }
    } finally {
        Remove-Item Env:PGOPTIONS, Env:PGCONNECT_TIMEOUT, Env:PGAPPNAME -ErrorAction SilentlyContinue
    }
} finally {
    # --- 5. Close the tunnel ---------------------------------------------
    if (-not $tunnel.HasExited) { Stop-Process -Id $tunnel.Id }
    Start-Sleep -Seconds 1
    'Tunnel closed: ' + $(if (Test-PortListening $LocalPort) { 'NO' } else { 'yes' })
    Remove-Item $TunnelLog -ErrorAction SilentlyContinue
}
'Read-only check finished. No changes made.'
