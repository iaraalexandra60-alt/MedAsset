# MedAsset - preparation of the real migration, in one command
# (DEPLOYMENT.md, "Order with the scripts", steps 3 to 5). It NEVER
# migrates: it stops after the rehearsal and prints what to send.
#
#  1. publish_a3.ps1 -Step hide   (FEUP password; typed confirmation)
#  2. HTTPS check from this computer: the sign-in page is no longer served
#  3. production_backup.ps1       (database password; FEUP password twice)
#  4. restore_rehearsal.ps1       (local only) on that new backup
# Stops at the first failure. The application then stays hidden: run the
# failed step again, or bring the published version back by moving back the
# index.php that -Step hide kept (the only file it moves; no database or
# code change). Not publish_a3.ps1 -Step restore-application: that restores
# the Assignment 2 files.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\prepare_migration.ps1

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$settings = Get-SavedSettings

function Invoke-Child([string]$Title, [string]$Script, [string[]]$Arguments = @()) {
    ''
    "=== $Title ==="
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot $Script) @Arguments
    if ($LASTEXITCODE -ne 0) {
        ''
        "STOPPED: '$Title' did not pass. Nothing else was run; the migration was not started."
        'The application may be hidden. Run this script again, or bring the published version back'
        '(moves back the index.php kept by the hide step; nothing else changes):'
        ("  ssh {0}@gnomo.fe.up.pt 'f=`$(ls -t ~/medasset_backups/index.php.hidden-* | head -1); test -f `${{f:-none}} && test ! -e ~/public_html/medasset/index.php && mv `$f ~/public_html/medasset/index.php && chmod 644 ~/public_html/medasset/index.php && echo state=restored'" -f $settings.feup_user)
        exit 1
    }
}

Invoke-Child '1/4 Hide the application' 'publish_a3.ps1' @('-Step', 'hide')

''
'=== 2/4 Check that the application is hidden (HTTPS, from this computer) ==='
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$url = "https://gnomo.fe.up.pt/~$($settings.feup_user)/medasset/"
try {
    $response = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 15 -MaximumRedirection 0
    $status = [int]$response.StatusCode; $body = $response.Content
} catch {
    $status = if ($_.Exception.Response) { [int]$_.Exception.Response.StatusCode } else { 0 }; $body = ''
}
$signIn = $body -match 'name="password"'
"Address answers: $status; sign-in page served: $(if ($signIn) { 'YES' } else { 'no' })"
if ($signIn -or $status -eq 0) {
    'STOPPED: the application does not look hidden (or the address could not be reached). Nothing else was run.'
    exit 1
}

Invoke-Child '3/4 Backup (read-only on the database)' 'production_backup.ps1'
Invoke-Child '4/4 Restore, migration and rollback rehearsal (local)' 'restore_rehearsal.ps1'

''
'Preparation PASSED. The application stays hidden. The migration was NOT started.'
'Send the lines above (they contain no data, names or keys) to confirm the next step.'
