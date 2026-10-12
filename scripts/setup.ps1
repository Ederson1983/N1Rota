# Preparação inicial do ambiente local do N1Rota (idempotente).
# Uso: powershell -ExecutionPolicy Bypass -File scripts/setup.ps1
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$env:PHP_INI_SCAN_DIR = Join-Path $root 'infra\php'
$composer = 'C:\ProgramData\ComposerSetup\bin\composer.phar'

function Invoke-Step([string] $description, [scriptblock] $command) {
    & $command
    if ($LASTEXITCODE -ne 0) { throw "Falha: $description (código $LASTEXITCODE)." }
}

function New-Secret { -join ((48..57) + (97..102) | Get-Random -Count 32 | ForEach-Object { [char]$_ }) }

# 1. Segredos locais (nunca versionados)
$infraEnv = Join-Path $root 'infra\.env'
if (-not (Test-Path $infraEnv)) {
    (Get-Content (Join-Path $root 'infra\.env.example')) -replace '^N1ROTA_DB_PASSWORD=$', "N1ROTA_DB_PASSWORD=$(New-Secret)" |
        Set-Content -Encoding utf8 $infraEnv
    Write-Host 'infra/.env criado.'
}
$dbPassword = ((Get-Content $infraEnv) | Where-Object { $_ -like 'N1ROTA_DB_PASSWORD=*' }) -replace '^N1ROTA_DB_PASSWORD=', ''

# 2. PostgreSQL
Invoke-Step 'iniciar o PostgreSQL' {
    docker compose -f (Join-Path $root 'infra\docker-compose.yml') --env-file $infraEnv up -d --wait
}

# 3. Backend
Push-Location (Join-Path $root 'backend')
try {
    Invoke-Step 'composer install' { php $composer install --no-interaction }
    if (-not (Test-Path '.env')) {
        (Get-Content '.env.example') -replace '^DB_PASSWORD=$', "DB_PASSWORD=$dbPassword" | Set-Content -Encoding utf8 '.env'
        Invoke-Step 'gerar APP_KEY' { php artisan key:generate --no-interaction }
    }
    Invoke-Step 'aplicar migrations' { php artisan migrate --force --no-interaction }
} finally { Pop-Location }

# 4. Frontend
Push-Location (Join-Path $root 'frontend')
try { Invoke-Step 'npm install' { npm install } } finally { Pop-Location }

Write-Host 'Ambiente pronto. No VS Code: Terminal > Run Task > "N1Rota: iniciar tudo".'
