
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $dir
$Host.UI.RawUI.WindowTitle = "Rota Livre - Instalacao"

Write-Host ""
Write-Host "=== ROTA LIVRE ===" -ForegroundColor Cyan

# Find npm
$npm = $null
try { $npm = (Get-Command npm -ErrorAction Stop).Source } catch {}

if (-not $npm) {
    Write-Host ""
    Write-Host "ERRO: Node.js nao encontrado." -ForegroundColor Red
    Write-Host "Instale em: https://nodejs.org (versao LTS)" -ForegroundColor Yellow
    Write-Host "Reinicie o Windows e tente novamente." -ForegroundColor Yellow
    Read-Host "Enter para sair"
    exit 1
}

Write-Host "npm: $npm" -ForegroundColor Green
Write-Host ""
Write-Host "Instalando... aguarde." -ForegroundColor White

& $npm install 2>&1 | Out-Host

$exe = Join-Path $dir "node_modules\electron\dist\electron.exe"

if (-not (Test-Path $exe)) {
    Write-Host ""
    Write-Host "ERRO: electron.exe nao encontrado." -ForegroundColor Red
    Write-Host "Tente rodar como Administrador." -ForegroundColor Yellow
    Read-Host "Enter para sair"
    exit 1
}

Write-Host ""
Write-Host "Instalado com sucesso!" -ForegroundColor Green

# Create shortcut pointing DIRECTLY to electron.exe
$ico  = Join-Path $dir "build\icon.ico"
$dest = Join-Path ([Environment]::GetFolderPath("Desktop")) "Rota Livre.lnk"

$sh  = New-Object -ComObject WScript.Shell
$lnk = $sh.CreateShortcut($dest)
$lnk.TargetPath       = $exe
$lnk.Arguments        = "`"$dir`""
$lnk.WorkingDirectory = $dir
$lnk.IconLocation     = $ico
$lnk.Description      = "Rota Livre"
$lnk.Save()

Write-Host "Atalho criado na Area de Trabalho!" -ForegroundColor Green
Write-Host ""
Write-Host "Clique duas vezes no icone 'Rota Livre' para abrir." -ForegroundColor Cyan
Write-Host ""
Write-Host "Abrindo agora..." -ForegroundColor White

Start-Process -FilePath $exe -ArgumentList "`"$dir`""
