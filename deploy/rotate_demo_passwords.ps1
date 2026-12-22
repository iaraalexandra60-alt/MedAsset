# MedAsset - rotation of the demonstration passwords of demo.manager1,
# demo.manager2 (clinical_engineering_manager) and demo.technician2
# (maintenance_technician) in production, after their values were shown
# (in full or in part) in an agent session on 2026-12-21 (D031). Only an
# account with its expected role whose CURRENT password still equals the
# exposed value is changed. No application code changes.
#
# Secrets never appear in the output, in command lines, in logs or in Git:
#  - the exposed values are read in memory from the document given with
#    -ExposedDocument (a .docx with the demonstration accounts table) and
#    sent on stdin (never on a command line);
#  - the new passwords are generated ON GNOMO (16 random characters, the
#    generator of the demonstration accounts) and written only to the
#    private files config/local.production-demo-accounts.txt (mode 600);
#  - the output shows states and counts only.
#
#   -Step check     Read-only. Says, per account, whether the current
#                   password still equals the exposed value, whether the
#                   private files agree, whether a rotation is pending,
#                   and the PHP session settings.
#   -Step apply     Typed confirmation. 1) writes the new private files
#                   next to the current ones (*.rotation-new, 600) in every
#                   application folder; 2) changes the password hashes in
#                   ONE transaction (exactly one row per account, only if
#                   the hash is still the exposed one); 3) moves the new
#                   files into place; 4) checks every file against the
#                   database and signs in over HTTPS with each rotated
#                   account (sign-in 303, then the inventory page 200).
#   -Step recover   Typed confirmation. After an interrupted apply: a
#                   pending *.rotation-new file is moved into place if its
#                   passwords match the database (the database was
#                   changed), or deleted if not (the database was not).
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\rotate_demo_passwords.ps1 -Step check -ExposedDocument <path>

param(
    [ValidateSet('check', 'apply', 'recover')][string]$Step,
    [string]$ExposedDocument
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$RotatedAccounts = 'demo.manager1', 'demo.manager2', 'demo.technician2'

# Exposed values from the table "Username | Full name | Role | Password" of
# the document, read in memory. Returns the stdin text
# "username<TAB>value" per account; never printed.
function Get-ExposedPasswordsInput([string]$Path) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    if (-not (Test-Path -LiteralPath $Path)) { throw "Document not found: $Path. Nothing was sent." }
    $zip = [IO.Compression.ZipFile]::OpenRead($Path)
    try {
        $entry = $zip.GetEntry('word/document.xml')
        if (-not $entry) { throw 'The document has no word/document.xml. Nothing was sent.' }
        $reader = New-Object IO.StreamReader($entry.Open(), [Text.Encoding]::UTF8)
        try { $xml = $reader.ReadToEnd() } finally { $reader.Close() }
    } finally { $zip.Dispose() }
    # Cell by cell: the text of a cell may be split into several runs
    # (<w:t> elements), so the runs of each cell are joined.
    $table = @{}
    foreach ($row in [regex]::Matches($xml, '<w:tr[ >].*?</w:tr>', 'Singleline')) {
        $cells = @(foreach ($cell in [regex]::Matches($row.Value, '<w:tc[ >].*?</w:tc>', 'Singleline')) {
                [Net.WebUtility]::HtmlDecode((([regex]::Matches($cell.Value, '<w:t(?: [^>]*)?>([^<]*)</w:t>') | ForEach-Object { $_.Groups[1].Value }) -join '')).Trim()
            })
        if ($cells.Count -eq 4 -and $cells[0] -like 'demo.*') { $table[$cells[0]] = $cells[3] }
    }
    $lines = foreach ($account in $RotatedAccounts) {
        $value = $table[$account]
        if (-not $value -or $value -notmatch '^[!-~]{8,64}$') { throw "The password of $account was not found in the document table. Nothing was sent." }
        "$account`t$value"
    }
    return (($lines -join "`n") + "`n")
}

function Get-RotationScript([string]$Mode) {
    $script = @'
set -e
umask 077
H="$HOME"; U="https://gnomo.fe.up.pt/~$(whoami)/medasset"
N="$(php -r 'echo require getenv("HOME")."/public_html/medasset/app_root.php";')"
[ -f "$N/config/local.production.php" ] || { echo "error=active application folder not found" >&2; exit 3; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
cat > "$T/exposed"
cat > "$T/rotate.php" <<'PHPEOF'
<?php
declare(strict_types=1);
// Runs in the active application folder. Prints key=value lines on STDERR,
// never a password. Argument 1: file "username<TAB>exposed value" (may be
// empty for recover); 2: home folder; 3: output file for the rotated names.
require 'src/bootstrap.php';
require 'database/setup/demo_data.php';
use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;

// Each affected account with the role it must have.
const ACCOUNTS = [
    'demo.manager1' => 'clinical_engineering_manager',
    'demo.manager2' => 'clinical_engineering_manager',
    'demo.technician2' => 'maintenance_technician',
];
const FILE = 'config/local.production-demo-accounts.txt';
const STAGE = '.rotation-new';

$mode = (string) getenv('ROTATION_MODE');
// Keys use letters, digits and "_" only (demo.manager1 -> demo_manager1).
$say = function (string $k, string $v): void { fwrite(STDERR, str_replace('.', '_', $k) . "=$v\n"); };
$exposed = [];
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $p = explode("\t", $line, 2);
    if (count($p) === 2 && array_key_exists($p[0], ACCOUNTS) && $p[1] !== '') { $exposed[$p[0]] = $p[1]; }
}
$folders = [];
foreach (['medasset_app', 'medasset_app_a3', 'medasset_app_d028'] as $f) {
    if (is_file("{$argv[2]}/$f/" . FILE)) { $folders[$f] = "{$argv[2]}/$f/" . FILE; }
}
function password_in(array $lines, string $user): ?string {
    foreach ($lines as $l) { $p = array_map('trim', explode('|', $l)); if (count($p) === 3 && $p[1] === $user) { return $p[2]; } }
    return null;
}
function lines_of(string $path): array { return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : []; }
function write_private(string $path, array $lines): void {
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, implode("\n", $lines) . "\n", LOCK_EX) === false || !chmod($tmp, 0600) || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('a private file could not be written');
    }
}
$pdo = connect_database(load_database_config('config/local.production.php'));
$hashOf = function (string $u) use ($pdo): ?string {
    $s = $pdo->prepare('SELECT password_hash FROM users WHERE username = :u AND role = :r');
    $s->execute(['u' => $u, 'r' => ACCOUNTS[$u]]);
    $h = $s->fetchColumn();
    return is_string($h) ? $h : null;
};
$othersMd5 = function () use ($pdo): string {
    $s = $pdo->prepare("SELECT md5(coalesce(string_agg(u::text, '|' ORDER BY id), '')) FROM users u WHERE NOT (username = ANY (string_to_array(:a, ',')))");
    $s->execute(['a' => implode(',', array_keys(ACCOUNTS))]);
    return (string) $s->fetchColumn();
};
$pending = array_filter($folders, fn ($p) => is_file($p . STAGE));
$say('folders_with_private_file', implode(',', array_keys($folders)) ?: 'none');

try {
    if ($mode === 'check') {
        foreach (array_keys(ACCOUNTS) as $u) {
            $h = $hashOf($u);
            $say("$u.account", $h === null ? 'not found with role ' . ACCOUNTS[$u] : 'found with role ' . ACCOUNTS[$u]);
            $say("$u.current_password_is_exposed_value", $h === null || !isset($exposed[$u]) ? 'unknown' : (password_verify($exposed[$u], $h) ? 'yes' : 'no'));
            foreach ($folders as $f => $path) {
                $pw = password_in(lines_of($path), $u);
                $say("$u.file_$f", $pw === null ? 'no line' : ($h !== null && password_verify($pw, $h) ? 'matches database' : 'differs from database'));
            }
        }
        $say('pending_rotation_files', (string) count($pending));
        $say('session_save_path', (string) ini_get('session.save_path') ?: '(default)');
        $say('session_gc_maxlifetime_seconds', (string) ini_get('session.gc_maxlifetime'));
        exit(0);
    }

    if ($mode === 'recover') {
        foreach ($pending as $f => $path) {
            $staged = lines_of($path . STAGE); $current = lines_of($path);
            $changed = 0; $consistent = true;
            foreach (array_keys(ACCOUNTS) as $u) {
                $new = password_in($staged, $u);
                if ($new === null || $new === password_in($current, $u)) { continue; }
                $changed++;
                $h = $hashOf($u);
                $consistent = $consistent && $h !== null && password_verify($new, $h);
            }
            if ($changed > 0 && $consistent) {
                if (!rename($path . STAGE, $path)) { throw new RuntimeException("could not install the pending file in $f"); }
                $say("recover_$f", 'installed (the database already has these passwords)');
            } else {
                unlink($path . STAGE);
                $say("recover_$f", 'discarded (the database was not changed)');
            }
        }
        $say('pending_rotation_files', (string) count(array_filter($folders, fn ($p) => is_file($p . STAGE))));
        exit(0);
    }

    if ($mode !== 'apply') { throw new RuntimeException('unknown mode'); }
    if ($pending !== []) { throw new RuntimeException('a previous rotation is pending: run -Step recover first'); }
    if ($folders === []) { throw new RuntimeException('no private credentials file found'); }
    $old = []; $new = [];
    foreach (array_keys(ACCOUNTS) as $u) {
        $h = $hashOf($u);
        if ($h !== null && isset($exposed[$u]) && password_verify($exposed[$u], $h)) { $old[$u] = $h; }
        else { $say("$u.rotation", $h === null ? 'skipped (no account with role ' . ACCOUNTS[$u] . ')' : 'skipped (current password is not the exposed value)'); }
    }
    if ($old === []) { $say('rotated', 'none'); $say('result', 'nothing to change'); exit(0); }
    // Distinct new passwords, none equal to an exposed value.
    foreach (array_keys($old) as $u) {
        do { $pw = generate_demo_password(); } while (in_array($pw, $exposed, true) || in_array($pw, $new, true));
        $new[$u] = $pw;
    }
    $othersBefore = $othersMd5();

    // 1. New private files next to the current ones (nothing replaced yet).
    foreach ($folders as $f => $path) {
        $lines = lines_of($path);
        foreach ($lines as $i => $l) {
            $p = array_map('trim', explode('|', $l));
            if (count($p) === 3 && isset($new[$p[1]])) { $lines[$i] = "{$p[0]} | {$p[1]} | {$new[$p[1]]}"; }
        }
        write_private($path . STAGE, $lines);
    }
    if (getenv('MEDASSET_ROTATION_TEST_FAIL') === 'before_commit') { throw new RuntimeException('test failure before the database change'); }

    // 2. Database: one transaction, exactly one row per account, only if
    //    the hash is still the one that matched the exposed value.
    $pdo->beginTransaction();
    $update = $pdo->prepare('UPDATE users SET password_hash = :new WHERE username = :u AND role = :r AND password_hash = :old');
    foreach ($new as $u => $pw) {
        $update->execute(['new' => password_hash($pw, PASSWORD_DEFAULT), 'u' => $u, 'r' => ACCOUNTS[$u], 'old' => $old[$u]]);
        if ($update->rowCount() !== 1) { throw new RuntimeException("the row of $u was not updated exactly once"); }
        if (!password_verify($pw, (string) $hashOf($u))) { throw new RuntimeException("the new hash of $u does not verify"); }
    }
    $pdo->commit();
    if (getenv('MEDASSET_ROTATION_TEST_FAIL') === 'after_commit') { throw new RuntimeException('test failure after the database change'); }

    // 3. Move the new files into place (atomic rename in the same folder).
    foreach ($folders as $f => $path) {
        if (!rename($path . STAGE, $path)) { throw new RuntimeException("could not install the new file in $f"); }
    }

    // 4. Checks: every file agrees with the database; other users unchanged.
    $ok = true;
    foreach ($new as $u => $pw) {
        $h = (string) $hashOf($u);
        foreach ($folders as $f => $path) { $ok = $ok && ($fp = password_in(lines_of($path), $u)) !== null && password_verify($fp, $h); }
        $ok = $ok && !password_verify($exposed[$u], $h);
    }
    file_put_contents($argv[3], implode("\n", array_keys($new)) . "\n");
    $say('rotated', implode(',', array_keys($new)));
    $say('database_rows_updated', (string) count($new));
    $say('private_files_updated', (string) count($folders));
    $say('files_agree_with_database_and_exposed_values_rejected', $ok ? 'yes' : 'NO');
    $say('other_users_unchanged', $othersMd5() === $othersBefore ? 'yes' : 'NO');
    $say('pending_rotation_files', (string) count(array_filter($folders, fn ($p) => is_file($p . STAGE))));
    exit($ok ? 0 : 1);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    $say('error', $e->getMessage());
    $left = count(array_filter($folders, fn ($p) => is_file($p . STAGE)));
    $say('pending_rotation_files', (string) $left);
    if ($left > 0) { $say('next', 'run -Step recover'); }
    exit(1);
}
PHPEOF
cd "$N"
ROTATION_MODE=@@MODE@@ php "$T/rotate.php" "$T/exposed" "$H" "$T/rotated"
# HTTPS sign-in with each rotated account (password read from the private
# file into a temporary 600 file; never printed, never on a command line).
if [ -s "$T/rotated" ]; then
  c() { curl -s -o "$T/body" -w '%{http_code}' --max-time 10 "$@" || echo 000; }
  while read -r acct; do
    [ -n "$acct" ] || continue
    awk -F' [|] ' -v a="$acct" '$2==a{printf "%s", $3}' "$N/config/local.production-demo-accounts.txt" > "$T/pw"
    J="$T/cookies-$acct"; rm -f "$J"
    c -c "$J" -b "$J" "$U/index.php?page=login" >/dev/null
    TOKEN="$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$T/body" | head -1)"
    s="$(c -c "$J" -b "$J" --data-urlencode "csrf_token=$TOKEN" --data-urlencode "username=$acct" --data-urlencode "password@$T/pw" "$U/index.php?page=login")"
    # Every role is sent to the inventory after signing in (all roles may see it).
    d="$(c -c "$J" -b "$J" "$U/index.php?page=inventory")"
    echo "${acct//./_}_https_sign_in=$s inventory=$d" >&2
    rm -f "$T/pw"
  done < "$T/rotated"
fi
'@
    return $script.Replace('@@MODE@@', $Mode)
}

# Verdict of the HTTPS sign-in of each rotated account: sign-in 303 and
# the inventory page 200 (open to every role), account by account.
function Test-RotationSignIn($Info) {
    $lines = [System.Collections.Generic.List[string]]::new(); $ok = $true
    $rotated = @("$($Info['rotated'])" -split ',' | Where-Object { $_ -and $_ -ne 'none' })
    foreach ($u in $rotated) {
        $value = "$($Info[$u.Replace('.', '_') + '_https_sign_in'])"
        $pass = $value -eq '303 inventory=200'
        $lines.Add(('HTTPS sign-in of {0} with the new password: {1} ({2})' -f $u, $(if ($pass) { 'OK' } else { 'FAILED' }), $(if ($value) { $value } else { 'not run' })))
        $ok = $ok -and $pass
    }
    return @{ lines = $lines; ok = $ok; count = $rotated.Count }
}

# The tests dot-source this file with $MEDASSET_ROTATION_LIBRARY_ONLY set.
if ($MEDASSET_ROTATION_LIBRARY_ONLY) { return }
if (-not $Step) { throw 'Choose a step: -Step check | apply | recover' }
# publish_a3.ps1 (for Confirm-Phrase) is loaded as a library; its param()
# block would reset -Step in this scope, so the parameters are restored.
$requestedStep = $Step; $requestedDocument = $ExposedDocument
$MEDASSET_PUBLISH_LIBRARY_ONLY = $true; . (Join-Path $PSScriptRoot 'publish_a3.ps1')
$Step = $requestedStep; $ExposedDocument = $requestedDocument
if ($Step -in 'check', 'apply' -and -not $ExposedDocument) { throw 'Give -ExposedDocument <path of the .docx with the demonstration accounts table>. Nothing was sent.' }
$settings = Get-SavedSettings

$inputText = ''
if ($Step -in 'check', 'apply') { $inputText = Get-ExposedPasswordsInput $ExposedDocument }
if ($Step -eq 'apply') {
    'Changes the password of demo.manager1, demo.manager2 and/or demo.technician2 in production, only where it still equals the exposed value.'
    'New passwords are generated on gnomo and written only to the private files. Nothing secret is shown.'
    Confirm-Phrase 'ROTATE DEMO PASSWORDS'
} elseif ($Step -eq 'recover') {
    'Completes or discards an interrupted rotation (pending *.rotation-new files).'
    Confirm-Phrase 'RECOVER ROTATION'
}
$result = Invoke-GnomoScript $settings (Get-RotationScript $Step) -InputText $inputText
$inputText = $null
Write-RemoteResult $result
''
if ($Step -eq 'apply' -and $result.exit -eq 0) {
    $signIn = Test-RotationSignIn $result.info
    $signIn.lines
    if (-not $signIn.ok) {
        ''
        'The passwords were changed and the private files agree with the database, but an HTTPS sign-in did not pass.'
        'Send the lines above. Do not run apply again; check the sign-in page in a browser.'
        exit 1
    }
}
if ($result.exit -ne 0) {
    "Step '$Step' FAILED (exit $($result.exit)). Send the lines above (they contain no secret)."
    if ($result.info['pending_rotation_files'] -and $result.info['pending_rotation_files'] -ne '0') {
        'A rotation is pending. Run: powershell -ExecutionPolicy Bypass -File deploy\rotate_demo_passwords.ps1 -Step recover'
    }
    exit 1
}
"Step '$Step' finished."
if ($Step -eq 'apply' -and $result.info['rotated'] -and $result.info['rotated'] -ne 'none') {
    'Next: deploy\publish_002.ps1 -Step verify (read-only), then a new backup with deploy\production_backup.ps1.'
    'To read the new passwords, in YOUR own SSH session only:'
    "  ssh $($settings.feup_user)@$Gnomo 'grep -e demo.manager -e demo.technician2 ~/medasset_app_d028/config/local.production-demo-accounts.txt'"
}
