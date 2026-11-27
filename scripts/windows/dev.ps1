[CmdletBinding()]
param(
    [int] $Port = 8100
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$env:Path = [System.Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [System.Environment]::GetEnvironmentVariable('Path', 'User')

$Root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $Root

function Assert-Command {
    param([string] $Name)
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
        throw "La commande [$Name] est introuvable. Lancez d'abord setup.ps1."
    }
}

function Invoke-Native {
    param(
        [string] $File,
        [string[]] $Arguments
    )

    & $File @Arguments

    if ($LASTEXITCODE -ne 0) {
        throw "Échec de [$File $($Arguments -join ' ')] (code $LASTEXITCODE)."
    }
}

function Set-EnvValue {
    param(
        [string] $Key,
        [string] $Value
    )

    $envPath = Join-Path $Root '.env'
    $lines = [System.IO.File]::ReadAllLines($envPath)
    $pattern = '^\s*' + [regex]::Escape($Key) + '\s*='
    $found = $false

    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match $pattern) {
            $lines[$i] = "$Key=$Value"
            $found = $true
        }
    }

    if (-not $found) {
        $lines += "$Key=$Value"
    }

    [System.IO.File]::WriteAllLines($envPath, $lines, [System.Text.UTF8Encoding]::new($false))
}

Assert-Command 'php'
Assert-Command 'npm.cmd'

if (-not (Test-Path (Join-Path $Root '.env'))) {
    throw "Le fichier .env est absent. Lancez .\\scripts\\windows\\setup.ps1."
}

if (-not (Test-Path (Join-Path $Root 'vendor\\autoload.php'))) {
    throw "Les dépendances Composer sont absentes. Lancez .\\scripts\\windows\\setup.ps1."
}

$concurrently = Join-Path $Root 'node_modules\\.bin\\concurrently.cmd'
if (-not (Test-Path $concurrently)) {
    throw "concurrently est absent. Lancez .\\scripts\\windows\\setup.ps1."
}

Set-EnvValue -Key 'APP_URL' -Value "http://127.0.0.1:$Port"
Set-EnvValue -Key 'SANCTUM_STATEFUL_DOMAINS' -Value "127.0.0.1:$Port,localhost:$Port"

Write-Host "Démarrage sur http://127.0.0.1:$Port (Ctrl+C pour arrêter)." -ForegroundColor Cyan

$phpCommand = "php artisan serve --host=127.0.0.1 --port=$Port --no-interaction"
$npmCommand = 'npm.cmd run dev'

Invoke-Native $concurrently @($phpCommand, $npmCommand)
