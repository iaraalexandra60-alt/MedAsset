# MedAsset - release package for the Assignment 3 publication
# (DEPLOYMENT.md, phase 0). Local only.
#
# Takes the files from the current Git commit (not the working folder),
# with LF line endings, and writes to %LOCALAPPDATA%\medasset-deploy:
#   release-<commit>.tar.gz  private/ (the 49 private files + SHA256SUMS)
#                            public/  (index.php, api.php, assets/app.css)
#   release-<commit>.json    commit, file counts, SHA-256 of the package
# The working tree must be clean, so the package equals a pushed commit.
#
# Usage: powershell -ExecutionPolicy Bypass -File deploy\build_release.ps1

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'medasset_deploy_common.ps1')
$ProjectRoot = Split-Path $PSScriptRoot -Parent
Push-Location $ProjectRoot
try {
    if (git status --porcelain) { throw 'The working tree has uncommitted changes. Commit first. Nothing was built.' }
    $commit = (git rev-parse --short HEAD).Trim()

    $privateFiles = @(git ls-files src views database/schema.sql database/migrations `
        database/setup/schema_setup.php database/setup/demo_data.php database/setup/setup_production_database.php `
        database/setup/migrations.php database/setup/migrate_database.php database/setup/add_demo_equipment.php `
        database/setup/demo_activity.php database/setup/reset_production_demo_activity.php)
    $publicFiles = 'public/index.php', 'public/api.php', 'public/assets/app.css'
    if ($privateFiles.Count -ne 49) { throw "Expected 49 private files, found $($privateFiles.Count). Check the list in DEPLOYMENT.md phase 0." }

    New-Item -ItemType Directory -Force $DeployDir | Out-Null
    $stage = Join-Path $DeployDir "release-$commit"
    if (Test-Path $stage) { Remove-Item -Recurse -Force $stage }
    New-Item -ItemType Directory "$stage\private", "$stage\public" | Out-Null

    # Blob contents of HEAD, without line-ending conversion.
    foreach ($f in $privateFiles + $publicFiles) {
        $target = if ($f.StartsWith('public/')) { Join-Path "$stage\public" $f.Substring(7) } else { Join-Path "$stage\private" $f }
        New-Item -ItemType Directory -Force (Split-Path $target -Parent) | Out-Null
        $psi = New-Object Diagnostics.ProcessStartInfo 'git', "-c core.autocrlf=false show HEAD:$f"
        $psi.UseShellExecute = $false; $psi.RedirectStandardOutput = $true; $psi.WorkingDirectory = $ProjectRoot
        $p = [Diagnostics.Process]::Start($psi)
        $out = [IO.File]::Create($target); $p.StandardOutput.BaseStream.CopyTo($out); $out.Close(); $p.WaitForExit()
        if ($p.ExitCode -ne 0) { throw "git show failed for $f" }
    }

    # SHA256SUMS in the format of sha256sum (checked on gnomo with sha256sum -c).
    $sums = foreach ($f in $privateFiles) { '{0}  {1}' -f (Get-Sha256 (Join-Path "$stage\private" $f)), $f }
    [IO.File]::WriteAllText("$stage\private\SHA256SUMS", (($sums -join "`n") + "`n"))

    $package = Join-Path $DeployDir "release-$commit.tar.gz"
    Remove-Item $package -ErrorAction SilentlyContinue
    & "$env:SystemRoot\System32\tar.exe" -czf $package -C $stage private public
    if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
    $entries = @(& "$env:SystemRoot\System32\tar.exe" -tzf $package | Where-Object { -not $_.EndsWith('/') })
    Remove-Item -Recurse -Force $stage

    $info = [ordered]@{
        commit = $commit
        package = Split-Path $package -Leaf
        package_sha256 = Get-Sha256 $package
        private_files = $privateFiles.Count
        public_files = $publicFiles.Count
        entries = $entries.Count
    }
    $info | ConvertTo-Json | Set-Content -Encoding UTF8 (Join-Path $DeployDir "release-$commit.json")
    "Release ${commit}: $($privateFiles.Count) private files + SHA256SUMS, $($publicFiles.Count) public files ($($entries.Count) files in the package)."
    "Package: $package"
    "SHA-256: $($info.package_sha256)"
} finally {
    Pop-Location
}
