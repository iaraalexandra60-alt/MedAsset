<#
.SYNOPSIS
    Creates the MedAsset local roles, databases and private configuration.

.DESCRIPTION
    - Asks for the PostgreSQL superuser password (hidden input). It is kept
      only in this process and removed at the end.
    - Reports which MedAsset roles and databases already exist.
    - For each missing role, reuses the password in the existing private
      configuration file, or generates a random password and writes
      config/local.php or config/local.test.php from the example file.
    - Runs create_local_databases.sql, which creates only what is missing.

    Existing roles, databases and configuration files are never changed.
    No password is printed.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File database\setup\setup_local_databases.ps1
#>

param(
    [string]$PsqlPath = 'C:\Program Files\PostgreSQL\18\bin\psql.exe',
    [string]$SuperUser = 'postgres',
    [string]$DbHost = 'localhost',
    [int]$Port = 5432
)

$ErrorActionPreference = 'Stop'

$setupDir = $PSScriptRoot
$projectRoot = (Resolve-Path (Join-Path $setupDir '..\..')).Path

$environments = @(
    @{ Label = 'development'; Role = 'medasset_app'; Database = 'medasset_dev';
       Config = 'config\local.php'; Example = 'config\local.example.php';
       PasswordVar = 'MEDASSET_DEV_PASSWORD' },
    @{ Label = 'test'; Role = 'medasset_test_app'; Database = 'medasset_test';
       Config = 'config\local.test.php'; Example = 'config\local.test.example.php';
       PasswordVar = 'MEDASSET_TEST_PASSWORD' }
)

$placeholder = 'replace-with-local-password'

function New-RandomPassword {
    param([int]$Length = 32)
    # Letters and digits only, so the value needs no escaping in PHP or SQL.
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'.ToCharArray()
    $limit = 256 - (256 % $chars.Length)   # rejection sampling avoids bias
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $buffer = New-Object byte[] 1
    $result = New-Object System.Text.StringBuilder
    while ($result.Length -lt $Length) {
        $rng.GetBytes($buffer)
        if ($buffer[0] -lt $limit) {
            [void]$result.Append($chars[$buffer[0] % $chars.Length])
        }
    }
    $rng.Dispose()
    return $result.ToString()
}

function Write-Utf8NoBom {
    param([string]$Path, [string]$Content)
    # PHP files must not start with a byte order mark.
    $encoding = New-Object System.Text.UTF8Encoding $false
    [System.IO.File]::WriteAllText($Path, $Content, $encoding)
}

function Get-ConfigPassword {
    param([string]$RelativePath)
    # Reads the password from an existing private configuration file
    # without displaying it.
    Push-Location $projectRoot
    try {
        $value = & php -r "`$c = require '$($RelativePath -replace '\\','/')'; echo `$c['db']['password'] ?? '';"
        if ($LASTEXITCODE -ne 0) { throw "Could not read $RelativePath." }
        return [string]$value
    } finally {
        Pop-Location
    }
}

function Invoke-Psql {
    param([string[]]$Arguments)
    & $PsqlPath -h $DbHost -p $Port -U $SuperUser -d postgres -X -v ON_ERROR_STOP=1 @Arguments
    if ($LASTEXITCODE -ne 0) { throw "psql failed with exit code $LASTEXITCODE." }
}

if (-not (Test-Path $PsqlPath)) { throw "psql not found at $PsqlPath." }
foreach ($envInfo in $environments) {
    if (-not (Test-Path (Join-Path $projectRoot $envInfo.Example))) {
        throw "Missing example file $($envInfo.Example)."
    }
}

$secure = Read-Host "PostgreSQL password for superuser '$SuperUser'" -AsSecureString
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try {
    $env:PGPASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
}

try {
    # 1. Report the current state.
    Write-Host ''
    Write-Host 'Current state:'
    foreach ($envInfo in $environments) {
        $state = Invoke-Psql @('-tA', '-c',
            "SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$($envInfo.Role)') || '|' || EXISTS (SELECT 1 FROM pg_database WHERE datname = '$($envInfo.Database)')")
        $parts = ([string]$state).Trim().Split('|')
        $envInfo.RoleExists = ($parts[0] -eq 'true')
        $envInfo.DatabaseExists = ($parts[1] -eq 'true')
        $envInfo.ConfigExists = Test-Path (Join-Path $projectRoot $envInfo.Config)
        Write-Host ("  {0}: role {1} exists={2}; database {3} exists={4}; {5} exists={6}" -f `
            $envInfo.Label, $envInfo.Role, $envInfo.RoleExists, $envInfo.Database,
            $envInfo.DatabaseExists, $envInfo.Config, $envInfo.ConfigExists)
    }

    # 2. Prepare passwords for missing roles only.
    foreach ($envInfo in $environments) {
        if ($envInfo.RoleExists) {
            if (-not $envInfo.ConfigExists) {
                Write-Warning ("Role $($envInfo.Role) already exists and was preserved. " +
                    "Create $($envInfo.Config) manually from $($envInfo.Example) with its existing password.")
            }
            continue
        }

        if ($envInfo.ConfigExists) {
            $password = Get-ConfigPassword $envInfo.Config
            if ([string]::IsNullOrEmpty($password) -or $password -eq $placeholder) {
                throw "$($envInfo.Config) exists but has no usable password. Fix it or remove it, then run again."
            }
            Write-Host "  Using the existing password in $($envInfo.Config) for new role $($envInfo.Role)."
        } else {
            $password = New-RandomPassword
            $template = [System.IO.File]::ReadAllText((Join-Path $projectRoot $envInfo.Example))
            if (-not $template.Contains("'$placeholder'")) {
                throw "Placeholder not found in $($envInfo.Example)."
            }
            $content = $template.Replace("'$placeholder'", "'$password'")
            Write-Utf8NoBom (Join-Path $projectRoot $envInfo.Config) $content
            Write-Host "  Created $($envInfo.Config) with a generated password (not displayed)."
        }
        Set-Item -Path "Env:$($envInfo.PasswordVar)" -Value $password
    }

    # 3. Create what is missing. The relative path avoids passing the
    #    project folder (which contains non-ASCII characters) to psql.
    Write-Host ''
    Push-Location $setupDir
    try {
        Invoke-Psql @('-f', 'create_local_databases.sql')
    } finally {
        Pop-Location
    }

    Write-Host ''
    Write-Host 'Setup finished. Verify with: php database/setup/check_connection.php'
} finally {
    Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    foreach ($envInfo in $environments) {
        Remove-Item "Env:$($envInfo.PasswordVar)" -ErrorAction SilentlyContinue
    }
}
