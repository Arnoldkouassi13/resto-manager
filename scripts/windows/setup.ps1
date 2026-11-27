[CmdletBinding()]
param(
    [int] $Port = 8100,
    [int] $DbPort = 3307,
    [string] $DbName = 'resto_manager',
    [string] $DbUser = 'resto',
    [string] $DbPassword = 'resto_dev_secret',
    [switch] $SkipInstall,
    [switch] $SkipMigrate
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Les outils installés via winget ne sont pas toujours visibles dans un shell déjà ouvert.
$env:Path = [System.Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [System.Environment]::GetEnvironmentVariable('Path', 'User')

$Root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $Root

function Write-Step {
    param([string] $Message)
    Write-Host "`n==> $Message" -ForegroundColor Cyan
}

function Assert-Command {
    param([string] $Name)
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
        throw "La commande [$Name] est introuvable. Installez-la puis rechargez le PATH."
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

Write-Step 'Vérification des prérequis'
foreach ($command in @('php', 'composer', 'npm.cmd')) {
    Assert-Command $command
}

Write-Step 'Préparation du fichier .env'
$envPath = Join-Path $Root '.env'
if (-not (Test-Path $envPath)) {
    Copy-Item (Join-Path $Root '.env.example') $envPath -Force
    Write-Host '.env créé depuis .env.example' -ForegroundColor Green
}

$envValues = [ordered]@{
    APP_ENV                    = 'local'
    APP_DEBUG                  = 'true'
    APP_URL                    = "http://127.0.0.1:$Port"
    DB_CONNECTION              = 'mysql'
    DB_HOST                    = '127.0.0.1'
    DB_PORT                    = "$DbPort"
    DB_DATABASE                = $DbName
    DB_USERNAME                = $DbUser
    DB_PASSWORD                = $DbPassword
    SESSION_DRIVER             = 'database'
    SESSION_ENCRYPT            = 'false'
    SESSION_SECURE_COOKIE      = 'false'
    CACHE_STORE                = 'database'
    QUEUE_CONNECTION           = 'database'
    FILESYSTEM_DISK            = 'local'
    MAIL_MAILER                = 'log'
    RESTO_DEMO_SEED            = 'true'
    SANCTUM_STATEFUL_DOMAINS   = "127.0.0.1:$Port,localhost:$Port"
}

foreach ($key in $envValues.Keys) {
    Set-EnvValue -Key $key -Value $envValues[$key]
}

if (-not (Select-String -Path $envPath -Pattern '^APP_KEY=base64:.+')) {
    Write-Step 'Génération de APP_KEY'
    Invoke-Native 'php' @('artisan', 'key:generate', '--force', '--no-interaction')
}

if (-not $SkipInstall) {
    Write-Step 'Installation des dépendances Composer'
    Invoke-Native 'composer' @('install', '--no-interaction', '--prefer-dist')

    Write-Step 'Installation des dépendances npm'
    Invoke-Native 'npm.cmd' @('install', '--no-audit', '--no-fund')
}

if (-not $SkipMigrate) {
    Write-Step 'Migrations et seeders locaux'
    Invoke-Native 'php' @('artisan', 'migrate', '--seed', '--force', '--no-interaction')
}

Write-Step 'Build des assets'
Invoke-Native 'npm.cmd' @('run', 'build')

Write-Host "`nInstallation terminée." -ForegroundColor Green
Write-Host "Application : http://127.0.0.1:$Port/login" -ForegroundColor Green
Write-Host "Lancement   : .\\scripts\\windows\\dev.ps1 -Port $Port" -ForegroundColor Green
Write-Host "Comptes démo : owner@resto.test / manager@resto.test / cashier@resto.test (Demo1234!)" -ForegroundColor Green
