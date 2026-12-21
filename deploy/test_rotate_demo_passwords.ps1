# MedAsset - local test of deploy\rotate_demo_passwords.ps1 with FICTIONAL
# data only. Never connects to gnomo or to production:
#  - "gnomo" is a fictional home folder used by the local Git Bash (bash in
#    place of ssh), with the three application folders, a fake curl
#    function and blocked network tools;
#  - "production" is a temporary PostgreSQL 17 instance on 127.0.0.1:5441.
# Checks, for demo.manager1, demo.manager2 and demo.technician2: reading
# the exposed values from a document table, check, apply (only accounts
# with their expected role that still have the exposed value; distinct new
# passwords), failures before and after the database change with -Step
# recover, a pending rotation blocking apply, other users unchanged, the
# HTTPS sign-in verdict per account, and NO password in any output.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\test_rotate_demo_passwords.ps1

$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
. (Join-Path $here 'medasset_deploy_common.ps1')
$MEDASSET_ROTATION_LIBRARY_ONLY = $true; . (Join-Path $here 'rotate_demo_passwords.ps1')
$ProjectRoot = Split-Path $here -Parent
$Bash = 'C:\Program Files\Git\bin\bash.exe'
$Port = 5441; $Role = 'fictional_owner'; $Db = 'fake_production'

$root = Join-Path $env:TEMP ('medasset-rotation-test-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
$H = Join-Path $root 'home'; $R = Join-Path $root 'pg'
function ConvertTo-Posix([string]$p) { return '/' + $p.Substring(0, 1).ToLower() + $p.Substring(2).Replace('\', '/') }
$checks = [System.Collections.Generic.List[string]]::new(); $failed = 0
function Check([string]$Name, [bool]$Ok, [string]$Detail = '') {
    $script:checks.Add(('{0}: {1}{2}' -f $(if ($Ok) { 'OK  ' } else { 'FAIL' }), $Name, $(if ($Detail -and -not $Ok) { " ($Detail)" } else { '' })))
    if (-not $Ok) { $script:failed++ }
}
$outputs = [System.Collections.Generic.List[string]]::new()
$seen = [System.Collections.Generic.List[string]]::new()   # every password read from the files, for check 6
function Show($r) { return (($r.messages + ($r.info.Keys | ForEach-Object { "$_=$($r.info[$_])" })) -join ' | ') }
$FakeCurl = @'
curl() {
  local out=''
  while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift;; esac; shift; done
  if [ -n "$out" ]; then : > "$out"; fi
  printf '%s' "${FAKE_CURL_CODE:-200}"
}
export -f curl
for tool in ssh scp sftp wget nc; do eval "$tool() { echo 'error=$tool blocked in the test' >&2; return 97; }"; export -f "$tool"; done
for tool in curl ssh scp sftp wget nc; do [ "$(type -t "$tool")" = function ] || { echo "error=$tool not blocked" >&2; exit 98; }; done
'@
function Invoke-Rotation([string]$Mode, [string]$InputText, [hashtable]$Environment = @{}) {
    $guard = "export HOME='$(ConvertTo-Posix $H)'`ncase `"`$HOME`" in */medasset-rotation-test-*/home) ;; *) echo 'error=not the test home' >&2; exit 99;; esac`ncd `"`$HOME`"`n"
    $variables = @{ FAKE_CURL_CODE = '303' } + $Environment
    $r = Invoke-GnomoScript $null ($guard + ($FakeCurl -replace "`r", '') + "`n" + (Get-RotationScript $Mode)) -InputText $InputText -Program $Bash -Environment $variables
    $script:outputs.Add("$($r.stdout)`n" + (Show $r))
    return $r
}
function New-FictionalPassword { return 'Fict' + [guid]::NewGuid().ToString('N').Substring(0, 12) }
$credFile = 'config\local.production-demo-accounts.txt'
$folders = 'medasset_app', 'medasset_app_a3', 'medasset_app_d028'
function Read-FilePassword([string]$Folder, [string]$User) {
    foreach ($l in Get-Content (Join-Path $H "$Folder\$credFile")) { $p = $l -split ' \| '; if ($p.Count -eq 3 -and $p[1] -eq $User) { $script:seen.Add($p[2]); return $p[2] } }
    return $null
}

# --- Fictional accounts and the "exposed" document -------------------------
$users = [ordered]@{ 'demo.nurse' = 'healthcare_professional'; 'demo.manager1' = 'clinical_engineering_manager'; 'demo.manager2' = 'clinical_engineering_manager'; 'demo.technician1' = 'maintenance_technician'; 'demo.technician2' = 'maintenance_technician' }
$initial = @{}; foreach ($u in $users.Keys) { $initial[$u] = New-FictionalPassword }
$affected = 'demo.manager1', 'demo.manager2', 'demo.technician2'
$exposedText = (($affected | ForEach-Object { "$_`t$($initial[$_])" }) -join "`n") + "`n"

New-Item -ItemType Directory -Force $root, "$H\public_html\medasset" | Out-Null
foreach ($f in $folders) { New-Item -ItemType Directory -Force "$H\$f\config" | Out-Null }
$tar = Join-Path $root 'app.tar'
Push-Location $ProjectRoot
try { git -c core.autocrlf=false archive --format=tar -o $tar HEAD src database } finally { Pop-Location }
& "$env:SystemRoot\System32\tar.exe" -xf $tar -C "$H\medasset_app_d028"; Remove-Item $tar
$config = "<?php`n`nreturn [`n    'environment' => 'production',`n    'db' => ['host' => '127.0.0.1', 'port' => $Port, 'name' => '$Db', 'user' => '$Role', 'password' => 'fictional-unused', 'schema' => 'medasset'],`n    'api' => ['keys' => ['pharmaflow' => 'fictional-incoming-key-0123456789abcdef0123']],`n];`n"
[IO.File]::WriteAllText("$H\public_html\medasset\app_root.php", "<?php`n`nreturn '$((ConvertTo-Posix $H))/medasset_app_d028';`n")
function Reset-Files {
    $text = "# MedAsset production demonstration accounts (fictional).`n# Private file, excluded from Git. Do not commit or share.`n# role | username | password`n"
    foreach ($u in $users.Keys) { $text += "$($users[$u]) | $u | $($initial[$u])`n" }
    foreach ($f in $folders) {
        [IO.File]::WriteAllText("$H\$f\config\local.production.php", $config)
        [IO.File]::WriteAllText("$H\$f\$credFile", $text)
        Remove-Item "$H\$f\$credFile.rotation-new" -ErrorAction SilentlyContinue
    }
}

# Hashes made with PHP (file input, so no password is on a command line).
$hashScript = Join-Path $root 'hash.php'
[IO.File]::WriteAllText($hashScript, '<?php foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) { [$u, $p] = explode("|", $l, 2); echo $u, "|", password_hash($p, PASSWORD_DEFAULT), "\n"; }')
$pwList = Join-Path $root 'pw.txt'
[IO.File]::WriteAllText($pwList, (($users.Keys | ForEach-Object { "$_|$($initial[$_])" }) -join "`n") + "`n")
$hashes = @{}; foreach ($l in (& php $hashScript $pwList)) { $p = $l -split '\|', 2; $hashes[$p[0]] = $p[1] }
Remove-Item $pwList

& "$P17\initdb.exe" -D $R -U postgres -A trust -E UTF8 --no-locale *> $null
Invoke-PgCtl "-D `"$R`" -o `"-p $Port -c listen_addresses=127.0.0.1`" -l `"$root\server.log`" -w start" "$root\start.out"
try {
    Invoke-Psql $Port 'postgres' 'postgres' "CREATE ROLE $Role LOGIN; CREATE DATABASE $Db;" | Out-Null
    Invoke-Psql $Port 'postgres' $Db "REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT CREATE, CONNECT ON DATABASE $Db TO $Role;" | Out-Null
    Invoke-Psql $Port $Role $Db ("CREATE SCHEMA medasset; SET search_path TO medasset;`n" + (Get-Content (Join-Path $ProjectRoot 'tests\Fixtures\assignment3_schema.sql') -Raw)) | Out-Null
    function Reset-Database {
        $values = ($users.Keys | ForEach-Object { "('{0}', 'Fictional {0}', '{1}', '{2}')" -f $_, $users[$_], $hashes[$_] }) -join ', '
        Invoke-Psql $Port $Role $Db ("SET search_path TO medasset; DELETE FROM users; INSERT INTO users (username, full_name, role, password_hash) VALUES $values;") | Out-Null
    }
    function Get-UsersMd5([string]$Where = 'true') { return "$(Invoke-Psql $Port $Role $Db "SELECT md5(string_agg(u::text, '|' ORDER BY username)) FROM medasset.users u WHERE $Where" -ReadOnly)".Trim() }
    $others = "username NOT IN ('demo.manager1', 'demo.manager2', 'demo.technician2')"
    Reset-Database; Reset-Files

    # --- 0. Exposed values read from a document (in memory) ---------------------
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    $docx = Join-Path $root 'delivery.docx'
    $zip = [IO.Compression.ZipFile]::Open($docx, 'Create')
    try {
        $w = New-Object IO.StreamWriter(($zip.CreateEntry('word/document.xml')).Open())
        $tc = { param($t) "<w:tc><w:p><w:r>$t</w:r></w:p></w:tc>" }
        $rows = ($users.Keys | ForEach-Object {
                $roleLabel = @{ healthcare_professional = 'Healthcare Professional'; clinical_engineering_manager = 'Clinical Engineering Manager'; maintenance_technician = 'Maintenance Technician' }[$users[$_]]
                $pw = $initial[$_]
                # As in the real document, a password may be split into two runs.
                $pwRuns = if ($_ -eq 'demo.technician2') { "<w:t>$($pw.Substring(0, 1))</w:t></w:r><w:r><w:t xml:space=`"preserve`">$($pw.Substring(1))</w:t>" } else { "<w:t>$pw</w:t>" }
                "<w:tr>$(& $tc "<w:t>$_</w:t>")$(& $tc '<w:t>Fictional Name</w:t>')$(& $tc "<w:t>$roleLabel</w:t>")$(& $tc $pwRuns)</w:tr>"
            }) -join ''
        $header = "<w:tr>$(& $tc '<w:t>Username</w:t>')$(& $tc '<w:t>Full name</w:t>')$(& $tc '<w:t>Role</w:t>')$(& $tc '<w:t>Password</w:t>')</w:tr>"
        $w.Write("<w:document><w:body><w:tbl>$header$rows</w:tbl><w:p><w:r><w:t>Workflow</w:t></w:r></w:p></w:body></w:document>"); $w.Close()
    } finally { $zip.Dispose() }
    Check '0. Exposed values of the 3 accounts read from the document table (demo.technician2 split into two runs, as in the real one)' ((Get-ExposedPasswordsInput $docx) -eq $exposedText)
    $key = { param($u, $k) "$($u.Replace('.', '_'))_$k" }
    $allOf = { param($r, $k, $v) $ok = $true; foreach ($u in $affected) { $ok = $ok -and $r.info[(& $key $u $k)] -eq $v }; $ok }

    # --- 1. Check (read-only) ----------------------------------------------------
    $before = Get-UsersMd5
    $c = Invoke-Rotation 'check' $exposedText
    $filesMatch = $true; foreach ($f in $folders) { $filesMatch = $filesMatch -and (& $allOf $c "file_$f" 'matches database') }
    Check '1. Check: the 3 accounts found with their role and still exposed; the 3 files match the database; nothing pending' ($c.exit -eq 0 -and (& $allOf $c 'current_password_is_exposed_value' 'yes') -and $c.info['demo_technician2_account'] -eq 'found with role maintenance_technician' -and $c.info['demo_manager1_account'] -eq 'found with role clinical_engineering_manager' -and $filesMatch -and $c.info['folders_with_private_file'] -eq 'medasset_app,medasset_app_a3,medasset_app_d028' -and $c.info['pending_rotation_files'] -eq '0') (Show $c)
    Check '   Check changed nothing' ((Get-UsersMd5) -eq $before)

    # --- 2. Failure BEFORE the database change, then recover --------------------
    $fileBefore = Get-Content -Raw "$H\medasset_app_d028\$credFile"
    $a = Invoke-Rotation 'apply' $exposedText @{ MEDASSET_ROTATION_TEST_FAIL = 'before_commit' }
    Check '2. Apply failing before the database change: database and files unchanged, 3 pending files' ($a.exit -ne 0 -and (Get-UsersMd5) -eq $before -and (Get-Content -Raw "$H\medasset_app_d028\$credFile") -eq $fileBefore -and $a.info['pending_rotation_files'] -eq '3') (Show $a)
    $blocked = Invoke-Rotation 'apply' $exposedText
    Check '   Apply refused while a rotation is pending' ($blocked.exit -ne 0 -and $blocked.info['error'] -like '*pending*' -and (Get-UsersMd5) -eq $before) (Show $blocked)
    foreach ($f in $folders) { foreach ($l in Get-Content (Join-Path $H "$f\$credFile.rotation-new")) { $x = $l -split ' \| '; if ($x.Count -eq 3 -and -not $l.StartsWith('#')) { $seen.Add($x[2]) } } }
    $rc = Invoke-Rotation 'recover' ''
    Check '   Recover discards the pending files; database and files unchanged' ($rc.exit -eq 0 -and $rc.info['recover_medasset_app_d028'] -like 'discarded*' -and $rc.info['pending_rotation_files'] -eq '0' -and (Get-UsersMd5) -eq $before -and (Get-Content -Raw "$H\medasset_app_d028\$credFile") -eq $fileBefore) (Show $rc)

    # --- 3. Failure AFTER the database change, then recover ---------------------
    $a = Invoke-Rotation 'apply' $exposedText @{ MEDASSET_ROTATION_TEST_FAIL = 'after_commit' }
    Check '3. Apply failing after the database change: hashes changed, files still old, 3 pending files' ($a.exit -ne 0 -and (Get-UsersMd5) -ne $before -and (Get-Content -Raw "$H\medasset_app_d028\$credFile") -eq $fileBefore -and $a.info['pending_rotation_files'] -eq '3') (Show $a)
    $rc = Invoke-Rotation 'recover' ''
    foreach ($f in $folders) { foreach ($u in $affected) { [void](Read-FilePassword $f $u) } }
    $c = Invoke-Rotation 'check' $exposedText
    $agree = $true; foreach ($f in $folders) { $agree = $agree -and (& $allOf $c "file_$f" 'matches database') }
    Check '   Recover installs the pending files: for the 3 accounts every file matches the database, exposed values rejected' ($rc.exit -eq 0 -and $rc.info['recover_medasset_app_d028'] -like 'installed*' -and $agree -and (& $allOf $c 'current_password_is_exposed_value' 'no') -and $c.info['pending_rotation_files'] -eq '0') (Show $c)

    # --- 4. Normal apply ---------------------------------------------------------
    Reset-Database; Reset-Files
    $othersBefore = Get-UsersMd5 $others
    $a = Invoke-Rotation 'apply' $exposedText
    $changedLines = $true; $sameOthers = $true
    foreach ($f in $folders) {
        foreach ($u in $users.Keys) {
            $pw = Read-FilePassword $f $u
            if ($u -in $affected) { $changedLines = $changedLines -and $pw -and $pw -ne $initial[$u] -and $pw.Length -eq 16 -and $pw -eq (Read-FilePassword 'medasset_app_d028' $u) }
            else { $sameOthers = $sameOthers -and $pw -eq $initial[$u] }
        }
    }
    $newValues = @($affected | ForEach-Object { Read-FilePassword 'medasset_app_d028' $_ })
    $distinct = @($newValues | Sort-Object -Unique).Count -eq 3 -and -not ($newValues | Where-Object { $_ -in $initial.Values })
    Check '4. Apply: the 3 accounts rotated, 3 rows, 3 files, files agree with the database, other users unchanged' ($a.exit -eq 0 -and $a.info['rotated'] -eq 'demo.manager1,demo.manager2,demo.technician2' -and $a.info['database_rows_updated'] -eq '3' -and $a.info['private_files_updated'] -eq '3' -and $a.info['files_agree_with_database_and_exposed_values_rejected'] -eq 'yes' -and $a.info['other_users_unchanged'] -eq 'yes' -and (Get-UsersMd5 $others) -eq $othersBefore) (Show $a)
    Check '   Files: new 16-character passwords for the 3 accounts, same in the 3 folders; other lines unchanged' ($changedLines -and $sameOthers)
    Check '   The 3 new passwords are distinct from each other and from every earlier password' $distinct
    Check '   HTTPS sign-in run separately for each of the 3 rotated accounts (fake curl)' ((& $allOf $a 'https_sign_in' '303 inventory=303')) (Show $a)
    $again = Invoke-Rotation 'apply' $exposedText
    Check '   A second apply changes nothing (the exposed values no longer match)' ($again.exit -eq 0 -and $again.info['result'] -eq 'nothing to change') (Show $again)

    # --- 5. Only the accounts that still have the exposed value -----------------
    Reset-Database; Reset-Files
    Invoke-Psql $Port $Role $Db ("SET search_path TO medasset; UPDATE users SET password_hash = '{0}' WHERE username = 'demo.manager2';" -f $hashes['demo.nurse']) | Out-Null
    $m2Before = Get-UsersMd5 "username = 'demo.manager2'"
    $a = Invoke-Rotation 'apply' $exposedText
    Check '5. demo.manager2 no longer has the exposed value: only demo.manager1 and demo.technician2 rotated' ($a.exit -eq 0 -and $a.info['rotated'] -eq 'demo.manager1,demo.technician2' -and $a.info['demo_manager2_rotation'] -like 'skipped (current password*' -and (Get-UsersMd5 "username = 'demo.manager2'") -eq $m2Before -and (Read-FilePassword 'medasset_app_d028' 'demo.manager2') -eq $initial['demo.manager2']) (Show $a)

    # --- 6. Role validation --------------------------------------------------------
    Reset-Database; Reset-Files
    Invoke-Psql $Port $Role $Db "SET search_path TO medasset; UPDATE users SET role = 'healthcare_professional' WHERE username = 'demo.technician2';" | Out-Null
    $t2Before = Get-UsersMd5 "username = 'demo.technician2'"
    $a = Invoke-Rotation 'apply' $exposedText
    Check '6. demo.technician2 without the role maintenance_technician is not changed (same password, same row)' ($a.exit -eq 0 -and $a.info['rotated'] -eq 'demo.manager1,demo.manager2' -and $a.info['demo_technician2_rotation'] -eq 'skipped (no account with role maintenance_technician)' -and (Get-UsersMd5 "username = 'demo.technician2'") -eq $t2Before -and (Read-FilePassword 'medasset_app_d028' 'demo.technician2') -eq $initial['demo.technician2']) (Show $a)

    # --- 7. Verdict of the HTTPS sign-in, account by account --------------------
    $good = @{ rotated = 'demo.manager1,demo.manager2,demo.technician2'; demo_manager1_https_sign_in = '303 inventory=200'; demo_manager2_https_sign_in = '303 inventory=200'; demo_technician2_https_sign_in = '303 inventory=200' }
    $one = $good.Clone(); $one['demo_technician2_https_sign_in'] = '200 inventory=303'
    $missing = $good.Clone(); $missing.Remove('demo_manager2_https_sign_in')
    $g = Test-RotationSignIn $good; $o = Test-RotationSignIn $one; $m = Test-RotationSignIn $missing
    Check '7. Sign-in verdict: 3 accounts OK; one failed account or one missing result makes it FAILED, naming the account' ($g.ok -and $g['count'] -eq 3 -and -not $o.ok -and ($o.lines -contains 'HTTPS sign-in of demo.technician2 with the new password: FAILED (200 inventory=303)') -and ($o.lines -contains 'HTTPS sign-in of demo.manager1 with the new password: OK (303 inventory=200)') -and -not $m.ok -and ($m.lines -contains 'HTTPS sign-in of demo.manager2 with the new password: FAILED (not run)'))

    # --- 8. No password in any output -------------------------------------------
    foreach ($f in $folders) { foreach ($u in $affected) { [void](Read-FilePassword $f $u) } }
    $secrets = @(@($initial.Values) + @($seen) | Sort-Object -Unique)
    $all = $outputs -join "`n"
    $leaks = @($secrets | Where-Object { $_ -and $all.Contains($_) }).Count
    $runs = @(for ($i = 0; $i -lt $outputs.Count; $i++) { foreach ($x in $secrets) { if ($x -and $outputs[$i].Contains($x)) { $i + 1; break } } }) -join ','
    $scriptText = (Get-RotationScript 'apply') + (Get-RotationScript 'check')
    $inScript = @($secrets | Where-Object { $_ -and $scriptText.Contains($_) }).Count
    Check "8. No password (old or new, $($secrets.Count) values) in any output of the $($outputs.Count) runs, nor in the remote script" ($leaks -eq 0 -and $inScript -eq 0) "values found in outputs: $leaks (runs $runs); in the script: $inScript"
} catch {
    Check 'Unexpected error' $false $_.Exception.Message
} finally {
    try { Invoke-PgCtl "-D `"$R`" -m fast -w stop" "$root\stop.out" } catch { }
    Start-Sleep -Seconds 1
    Remove-Item -Recurse -Force $root -ErrorAction SilentlyContinue
    $checks
    "Fictional instance and folders removed: $(if (Test-Path $root) { 'NO' } else { 'yes' })"
    "Demonstration password rotation test: $(if ($failed -eq 0) { 'PASSED' } else { "FAILED ($failed)" })"
}
if ($failed -ne 0) { exit 1 }
