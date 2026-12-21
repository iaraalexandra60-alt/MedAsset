# MedAsset - shared functions of the deployment scripts (DEPLOYMENT.md,
# phase 2). Dot-sourced by production_backup.ps1 and restore_rehearsal.ps1.
# No credentials here: passwords are typed only at the ssh prompts and
# once (hidden) for the database; connection details stay in
# %LOCALAPPDATA%\medasset-deploy\connection.json and are never printed.

$P17 = Join-Path $env:LOCALAPPDATA 'pgsql17\pgsql\bin'
$DeployDir = Join-Path $env:LOCALAPPDATA 'medasset-deploy'
$SettingsFile = Join-Path $DeployDir 'connection.json'
$BackupDir = Join-Path $env:LOCALAPPDATA 'medasset-backups'
$Gnomo = 'gnomo.fe.up.pt'
$TunnelPort = 15432
$RehearsalPort = 5433

function Test-PortListening([int]$Port) {
    return [bool](Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
}

function Assert-PrivateFolder([string]$Path) {
    if ($Path -match 'OneDrive' -or $Path -like "$((Get-Location).Path)*") { throw "Folder $Path is inside OneDrive or the repository. Stop." }
}

function Get-SavedSettings {
    if (-not (Test-Path $SettingsFile)) { throw 'No saved connection details: run deploy\production_readonly_check.ps1 first. Nothing was done.' }
    $s = Get-Content $SettingsFile -Raw | ConvertFrom-Json
    foreach ($field in 'feup_user', 'db_host', 'db_name', 'db_user') {
        if (-not ("$($s.$field)" -match '^[A-Za-z0-9._-]+$')) { throw "Saved connection details incomplete ($field). Run deploy\production_readonly_check.ps1 again. Nothing was done." }
    }
    if (-not $s.db_port) { $s | Add-Member -NotePropertyName db_port -NotePropertyValue 5432 }
    return $s
}

# Plain-words reason from a private ssh log (the log is never printed).
function Get-TunnelProblem([string]$Log) {
    if (-not (Test-Path $Log)) { return $null }
    $text = Get-Content $Log -Raw
    if (-not $text) { return $null }
    switch -Regex ($text) {
        'administratively prohibited' { return 'gnomo does not allow SSH port forwarding for this account.' }
        'Connection refused' { return 'From gnomo, the database host refused the connection on the configured port.' }
        'Name or service not known|Temporary failure in name resolution|Could not resolve' { return 'gnomo could not resolve the database host name.' }
        'timed out' { return 'From gnomo, the connection to the database host timed out.' }
        'Permission denied' { return 'The SSH login was refused (FEUP password).' }
        'open failed' { return 'gnomo could not open the forwarded connection.' }
    }
    return 'The SSH tunnel reported an error of another kind.'
}

# Opens the tunnel in its own window (FEUP password typed there) and waits
# until the local port listens.
function Start-MedAssetTunnel($Settings, [string]$Log) {
    if (Test-PortListening $TunnelPort) { throw "Local port $TunnelPort is already in use. Nothing was done." }
    Remove-Item $Log -ErrorAction SilentlyContinue
    'Opening the SSH tunnel in a new window. Type your FEUP password THERE.'
    $tunnel = Start-Process -FilePath ssh -PassThru -ArgumentList @(
        '-N', '-o', 'ExitOnForwardFailure=yes', '-o', 'ServerAliveInterval=30', '-o', 'ConnectTimeout=15',
        '-E', "`"$Log`"",
        '-L', "127.0.0.1:${TunnelPort}:$($Settings.db_host):$($Settings.db_port)",
        "$($Settings.feup_user)@$Gnomo")
    $deadline = (Get-Date).AddMinutes(2)
    while (-not (Test-PortListening $TunnelPort)) {
        if ($tunnel.HasExited) { throw ('The SSH tunnel closed. ' + (Get-TunnelProblem $Log)) }
        if ((Get-Date) -gt $deadline) { Stop-Process -Id $tunnel.Id -ErrorAction SilentlyContinue; throw 'The SSH tunnel did not open within 2 minutes.' }
        Start-Sleep -Seconds 1
    }
    'Tunnel open on 127.0.0.1:' + $TunnelPort + ' (local only).'
    return $tunnel
}

function Stop-MedAssetTunnel($Tunnel, [string]$Log) {
    if ($Tunnel -and -not $Tunnel.HasExited) { Stop-Process -Id $Tunnel.Id -ErrorAction SilentlyContinue }
    Start-Sleep -Seconds 1
    Remove-Item $Log -ErrorAction SilentlyContinue
    'Tunnel closed: ' + $(if (Test-PortListening $TunnelPort) { 'NO' } else { 'yes' })
}

# Runs SQL with psql 17 and returns the output lines (fields separated by
# "|"). -ReadOnly makes the whole session read-only on the server side.
function Invoke-Psql([int]$Port, [string]$User, [string]$Database, [string]$Sql, [switch]$ReadOnly) {
    $previous = $env:PGOPTIONS
    if ($ReadOnly) { $env:PGOPTIONS = '-c default_transaction_read_only=on' }
    $env:PGCONNECT_TIMEOUT = '15'
    try {
        $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        $out = $Sql | & "$P17\psql.exe" -h 127.0.0.1 -p $Port -U $User -d $Database -w -X -q -At -F '|' -v ON_ERROR_STOP=1 2>&1
        $code = $LASTEXITCODE
        $ErrorActionPreference = $eap
        if ($code -ne 0) {
            # The message may contain the user or database name: show only
            # the PostgreSQL error class.
            $first = ($out | Select-Object -First 1) -replace '"[^"]*"', '"..."'
            throw "psql failed: $first"
        }
        return @($out | ForEach-Object { "$_" })
    } finally {
        $env:PGOPTIONS = $previous
        Remove-Item Env:PGCONNECT_TIMEOUT -ErrorAction SilentlyContinue
    }
}

# SQL giving "name|rows|md5" per data set: a fingerprint of all rows,
# without showing them. Assignment 2 structure (department text) or, with
# -Migrated, the migrated structure (department code + departments). The
# sets users, fault_reports, work_orders, equipment_core and
# equipment_departments must be equal before and after the migration.
# -FirstEquipment N limits the equipment sets to the N oldest items (by
# id): after the migration they are the items of the backup, and the
# demonstration items added later have higher ids.
function Get-FingerprintSql([string]$Schema = 'medasset', [switch]$Migrated, [int]$FirstEquipment = 0) {
    $q = '"' + $Schema + '"'
    $equipment = if ($FirstEquipment -gt 0) { "(SELECT * FROM $q.equipment ORDER BY id LIMIT $FirstEquipment)" } else { "$q.equipment" }
    $full = { param($t) "SELECT '$t', count(*), md5(coalesce(string_agg(t::text, E'\n' ORDER BY t.id), '')) FROM $q.$t t" }
    $parts = @(
        (& $full 'users'), (& $full 'fault_reports'), (& $full 'work_orders'),
        "SELECT 'equipment_core', count(*), md5(coalesce(string_agg(concat_ws('|', t.id, t.code, t.name, t.location), E'\n' ORDER BY t.id), '')) FROM $equipment t"
    )
    if ($Migrated) {
        $parts += "SELECT 'equipment_departments', count(*), md5(coalesce(string_agg(concat_ws('|', e.id, d.name), E'\n' ORDER BY e.id), '')) FROM $equipment e JOIN $q.departments d ON d.code = e.department_code"
    } else {
        $parts += "SELECT 'equipment_departments', count(*), md5(coalesce(string_agg(concat_ws('|', t.id, btrim(t.department)), E'\n' ORDER BY t.id), '')) FROM $equipment t"
        $parts += (& $full 'equipment')
    }
    return ($parts -join "`nUNION ALL ") + ';'
}

function ConvertTo-Fingerprints([string[]]$Lines) {
    $result = [ordered]@{}
    foreach ($line in $Lines) {
        $name, $rows, $md5 = $line -split '\|'
        $result[$name] = [ordered]@{ rows = [int]$rows; md5 = $md5 }
    }
    return $result
}

# Compares the data sets present in both; returns the names that differ.
function Compare-Fingerprints($Expected, $Actual, [string[]]$Names) {
    $differ = @()
    foreach ($n in $Names) {
        $e = $Expected.$n; $a = $Actual[$n]
        if (-not $e -or -not $a -or [int]$e.rows -ne [int]$a.rows -or "$($e.md5)" -ne "$($a.md5)") { $differ += $n }
    }
    return $differ
}

function Get-Sha256([string]$Path) { return (Get-FileHash $Path -Algorithm SHA256).Hash.ToLowerInvariant() }

# Starts/stops a local PostgreSQL 17 instance (127.0.0.1 only). Through
# cmd with every handle redirected, so PowerShell does not wait for it.
function Invoke-PgCtl([string]$Arguments, [string]$Output = 'NUL') {
    cmd /c "`"$P17\pg_ctl.exe`" $Arguments < NUL > `"$Output`" 2>&1"
    if ($LASTEXITCODE -ne 0) { throw "pg_ctl failed: $Arguments" }
}

# Windows PowerShell writes the console input encoding's preamble to a
# redirected stdin. With a UTF-8 console (code page 65001) that is a BOM
# (3 bytes) in front of the data sent (release package, dump, key), which
# corrupts it. Starts the process with UTF-8 without BOM, then restores.
function Start-ProcessWithoutBom([Diagnostics.ProcessStartInfo]$StartInfo) {
    $savedInputEncoding = [Console]::InputEncoding
    try { [Console]::InputEncoding = New-Object Text.UTF8Encoding($false) } catch { }
    try {
        if ([Console]::InputEncoding.GetPreamble().Length -gt 0) { throw 'The console input encoding adds a BOM to the data sent. Nothing was sent.' }
        return [Diagnostics.Process]::Start($StartInfo)
    } finally { try { [Console]::InputEncoding = $savedInputEncoding } catch { } }
}

# Runs a bash script on gnomo in ONE ssh session (FEUP password typed in
# this window). The script travels base64-encoded inside the command, so
# its stdin stays free: -InputFile or -InputText is sent there (never on a
# command line). Its stdout goes to -OutputFile, or is returned as text.
# Lines "key=value" written to stderr are returned in .info; other stderr
# lines in .messages. -Program bash and -Environment run it locally
# instead (only used by the tests of these scripts, with fictional data).
function Invoke-GnomoScript($Settings, [string]$Script, [string]$InputFile, [string]$InputText,
        [string]$OutputFile, [string]$Program = 'ssh', [hashtable]$Environment = @{}) {
    # gzip, then base64: the command line of Windows is limited to about
    # 32 000 characters, and the longer scripts would be cut.
    $bytes = [Text.Encoding]::UTF8.GetBytes(($Script -replace "`r", ''))
    $buffer = New-Object IO.MemoryStream
    $gzip = New-Object IO.Compression.GZipStream($buffer, [IO.Compression.CompressionMode]::Compress)
    $gzip.Write($bytes, 0, $bytes.Length); $gzip.Close()
    $encoded = [Convert]::ToBase64String($buffer.ToArray())
    if ($encoded.Length -gt 28000) { throw "The remote script is too long for one command line ($($encoded.Length) characters)." }
    $remote = "bash <(echo $encoded | base64 -d | gunzip)"
    $psi = New-Object Diagnostics.ProcessStartInfo $Program
    $psi.Arguments = if ($Program -eq 'ssh') { "-o ConnectTimeout=15 $($Settings.feup_user)@$Gnomo `"$remote`"" } else { "-c `"$remote`"" }
    foreach ($k in $Environment.Keys) { $psi.EnvironmentVariables[$k] = $Environment[$k] }
    $psi.UseShellExecute = $false
    $psi.RedirectStandardInput = $true; $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true
    $process = Start-ProcessWithoutBom $psi
    $errTask = $process.StandardError.ReadToEndAsync()
    $outFile = $null
    if ($OutputFile) { $outFile = [IO.File]::Create($OutputFile); $outTask = $process.StandardOutput.BaseStream.CopyToAsync($outFile) }
    else { $outTask = $process.StandardOutput.ReadToEndAsync() }
    try {
        if ($InputFile) { $in = [IO.File]::OpenRead($InputFile); try { $in.CopyTo($process.StandardInput.BaseStream) } finally { $in.Close() } }
        elseif ($InputText) { $bytes = [Text.Encoding]::ASCII.GetBytes($InputText); $process.StandardInput.BaseStream.Write($bytes, 0, $bytes.Length) }
    } catch [IO.IOException] { } # the remote side stopped reading: its exit code tells why
    finally { try { $process.StandardInput.Close() } catch [IO.IOException] { } }
    $outTask.Wait()
    if ($outFile) { $outFile.Close() }
    $process.WaitForExit()
    $info = [ordered]@{}; $messages = @()
    foreach ($line in ($errTask.Result -split "`n")) {
        $line = $line.TrimEnd("`r")
        if ($line -match '^([a-z0-9_]+)=(.*)$') { $info[$Matches[1]] = $Matches[2].Trim() } elseif ($line.Trim()) { $messages += $line }
    }
    return @{ exit = $process.ExitCode; info = $info; messages = $messages; stdout = $(if ($OutputFile) { $null } else { $outTask.Result }) }
}

# Latest backup manifest: a2-db-<time>.json (Assignment 2 structure) or
# db-<time>.json (later structures), by the time of the backup.
function Get-LatestManifest {
    $files = Get-ChildItem $BackupDir -Filter '*.json' -ErrorAction SilentlyContinue |
        Where-Object { $_.Name -match '^(a2-)?db-\d{8}T\d{6}Z\.json$' }
    $latest = $null
    foreach ($file in $files) {
        $m = Get-Content $file.FullName -Raw | ConvertFrom-Json
        if (-not $latest -or "$($m.taken_utc)" -gt "$($latest.taken_utc)") {
            $m | Add-Member -NotePropertyName manifest_path -NotePropertyValue $file.FullName -Force
            $latest = $m
        }
    }
    return $latest
}

# Asks a value once and keeps it in connection.json (not secret).
function Get-SavedValue($Settings, [string]$Name, [string]$Question) {
    if (-not $Settings.$Name) {
        $value = Read-Host $Question
        if (-not ($value -match '^[A-Za-z0-9._-]+$')) { throw "Invalid value for $Name." }
        $Settings | Add-Member -NotePropertyName $Name -NotePropertyValue $value -Force
        $Settings | ConvertTo-Json | Set-Content -Encoding UTF8 $SettingsFile
    }
    return $Settings.$Name
}

function Write-RemoteResult($Result) {
    foreach ($line in $Result.messages) { "  server: $line" }
    foreach ($k in $Result.info.Keys) { "  $k = $($Result.info[$k])" }
}

# Fingerprints of WHOLE rows ("name|rows|md5") of the listed tables, for
# migrations that do not change those tables (migration 002, D028).
$Assignment3Tables = 'departments', 'users', 'equipment', 'fault_reports', 'work_orders'
function Get-TableFingerprintSql([string]$Schema = 'medasset', [string[]]$Tables = $Assignment3Tables) {
    $q = '"' + $Schema + '"'
    $parts = foreach ($t in $Tables) {
        $key = if ($t -eq 'departments') { 'code' } else { 'id' }
        "SELECT '$t', count(*), md5(coalesce(string_agg(t::text, E'\n' ORDER BY t.$key), '')) FROM $q.$t t"
    }
    return ($parts -join "`nUNION ALL ") + ';'
}

# Structure of the MedAsset schema, read-only: assignment2, migration_001
# (published Assignment 3) or current (migration 002, D028).
$StructureSql = "SELECT CASE WHEN to_regclass('medasset.external_fault_reports') IS NOT NULL THEN 'current' WHEN to_regclass('medasset.departments') IS NOT NULL THEN 'migration_001' ELSE 'assignment2' END;"

# Fingerprint SQL and the data sets compared, by structure. For the
# Assignment 3 structures every row of every table is compared.
function Get-StructureFingerprintSql([string]$Structure, [string]$Schema = 'medasset') {
    switch ($Structure) {
        'assignment2' { return Get-FingerprintSql -Schema $Schema }
        'migration_001' { return Get-TableFingerprintSql $Schema }
        'current' { return (Get-TableFingerprintSql $Schema).TrimEnd(';') + "`nUNION ALL SELECT 'external_fault_reports', count(*), md5(coalesce(string_agg(t::text, E'\n' ORDER BY t.fault_report_id), '')) FROM `"$Schema`".external_fault_reports t;" }
        default { throw "Unknown structure $Structure" }
    }
}
function Get-StructureSets([string]$Structure) {
    switch ($Structure) {
        'assignment2' { return @('users', 'fault_reports', 'work_orders', 'equipment_core', 'equipment_departments', 'equipment') }
        'migration_001' { return $Assignment3Tables }
        'current' { return $Assignment3Tables + 'external_fault_reports' }
    }
}
# File names: a2-db-/a2-code- for the Assignment 2 structure (as before),
# db-/code- for later structures.
function Get-BackupPrefix([string]$Structure) { if ($Structure -eq 'assignment2') { return 'a2-' } return '' }
