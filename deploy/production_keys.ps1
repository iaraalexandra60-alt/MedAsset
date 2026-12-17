# MedAsset - production API keys (DEPLOYMENT.md, phase 1). Changes only
# ~/.medasset-keys on gnomo (folder 700, files 600); not the application,
# not the database.
#
# In ONE ssh session (FEUP password typed in this window):
#  - generates the MedAsset key (incoming: PharmaFlow -> MedAsset) on
#    gnomo with random_bytes(32), only if it does not exist yet;
#  - stores PharmaFlow's key for MedAsset (outgoing), typed hidden here
#    and sent through the ssh input, never on a command line;
#  - returns the MedAsset key into memory: it is copied to the clipboard
#    (never printed) so it can be pasted into a PRIVATE message to
#    PharmaFlow, then the clipboard is cleared.
# Prints only lengths, modes and fingerprints (first 8 hex digits of the
# SHA-256), which both sides can compare without revealing the keys.
#
# Usage (PowerShell, VPN connected):
#   powershell -ExecutionPolicy Bypass -File deploy\production_keys.ps1
#   ... -NoClipboard              (do not copy the MedAsset key)
#   ... -ReplacePharmaFlowKey     (replace a different stored PharmaFlow key)

param([switch]$NoClipboard, [switch]$ReplacePharmaFlowKey)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')

# Same rule as is_valid_pharmaflow_key() in src/integration/pharmaflow.php.
function Test-KeyFormat([string]$Key) {
    return $Key.Length -ge 32 -and -not $Key.StartsWith('replace-with') -and $Key -match '^[\x21-\x7E]+$'
}

function Get-KeysScript([bool]$Replace) {
    $script = @'
set -e
umask 077
K="$HOME/.medasset-keys"; IN="$K/incoming.key"; OUT="$K/outgoing.key"
mkdir -p "$K"; chmod 700 "$K"
if [ ! -s "$IN" ]; then
  php -r 'echo bin2hex(random_bytes(32));' > "$IN.tmp" && mv "$IN.tmp" "$IN"
  echo "incoming_key=generated" >&2
else
  echo "incoming_key=kept (already existed)" >&2
fi
chmod 600 "$IN"
new="$(cat)"
if [ -n "$new" ]; then
  if [ "$new" = "$(cat "$IN")" ]; then echo "error=the PharmaFlow key must differ from the MedAsset key" >&2; exit 3; fi
  if [ -s "$OUT" ] && [ "$new" != "$(cat "$OUT")" ] && [ "@@REPLACE@@" != 1 ]; then
    echo "error=a different PharmaFlow key is already stored (use -ReplacePharmaFlowKey)" >&2; exit 3
  fi
  printf '%s' "$new" > "$OUT.tmp" && mv "$OUT.tmp" "$OUT"; chmod 600 "$OUT"
  echo "pharmaflow_key=stored" >&2
fi
echo "medasset_key_length=$(wc -c < "$IN" | tr -d ' ')" >&2
echo "medasset_key_fingerprint=$(sha256sum "$IN" | cut -c1-8)" >&2
if [ -s "$OUT" ]; then
  echo "pharmaflow_key_length=$(wc -c < "$OUT" | tr -d ' ')" >&2
  echo "pharmaflow_key_fingerprint=$(sha256sum "$OUT" | cut -c1-8)" >&2
else
  echo "pharmaflow_key=not stored yet" >&2
fi
echo "modes=folder $(stat -c %a "$K"), files $(stat -c %a "$K"/*.key | sort -u | tr '\n' ' ')" >&2
cat "$IN"
'@
    return $script.Replace('@@REPLACE@@', $(if ($Replace) { '1' } else { '0' }))
}

# The tests dot-source this file with $MEDASSET_KEYS_LIBRARY_ONLY set.
if ($MEDASSET_KEYS_LIBRARY_ONLY) { return }

$settings = Get-SavedSettings
'PharmaFlow key for MedAsset: paste it below (hidden), or press Enter to skip if you do not have it yet.'
$secure = Read-Host 'PharmaFlow key' -AsSecureString
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
$outgoing = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr).Trim()
[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
if ($outgoing -and -not (Test-KeyFormat $outgoing)) {
    throw 'The PharmaFlow key must have at least 32 visible characters without spaces. Nothing was sent.'
}

'Connecting to gnomo. Type your FEUP password below if ssh asks for it.'
$result = Invoke-GnomoScript $settings (Get-KeysScript $ReplacePharmaFlowKey.IsPresent) -InputText $outgoing
$outgoing = $null
if ($result.exit -ne 0) {
    throw ('Keys not changed: ' + $(if ($result.info['error']) { $result.info['error'] } else { 'SSH login or connection failed.' }))
}
foreach ($k in $result.info.Keys) { '{0}: {1}' -f $k, $result.info[$k] }

$medassetKey = "$($result.stdout)".Trim()
if ($medassetKey -notmatch '^[0-9a-f]{64}$') { throw 'The MedAsset key read back from gnomo has an unexpected format.' }
if (-not $NoClipboard) {
    $history = (Get-ItemProperty 'HKCU:\Software\Microsoft\Clipboard' -Name EnableClipboardHistory -ErrorAction SilentlyContinue).EnableClipboardHistory
    if ($history -eq 1) { 'Note: Windows clipboard history (Win+V) is on; delete the key from it after pasting.' }
    Set-Clipboard -Value $medassetKey
    'The MedAsset key is now in the clipboard. Paste it into your PRIVATE message to PharmaFlow.'
    Read-Host 'Press Enter after pasting it, to clear the clipboard' | Out-Null
    Set-Clipboard -Value ' '
    'Clipboard cleared.'
}
$medassetKey = $null
'Tell PharmaFlow the fingerprint above (first 8 hex digits of SHA-256) to confirm the key arrived unchanged.'
'Keys ready on gnomo. They are written into the production configuration only at publication (publish_a3.ps1 -Step publish).'
