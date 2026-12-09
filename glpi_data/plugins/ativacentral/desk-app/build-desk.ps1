# Gera o Ativa Atendimento e o instalador (AtivaAtendimento-Setup-<versao>.exe).
# Precisa: .NET SDK 8 ou mais novo (https://dot.net) e Inno Setup 6.
# Uso: cd C:\Github\glpi\glpi_data\plugins\ativacentral\desk-app ; .\build-desk.ps1
# A versao vem do <Version> do AtivaAtendimento.csproj: suba ela a cada entrega,
# assim instalar o novo por cima atualiza o programa.
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
[xml]$proj = Get-Content AtivaAtendimento.csproj
$version = ($proj.Project.PropertyGroup | Where-Object { $_.Version } | Select-Object -First 1).Version
if (-not $version) { throw 'Versao nao encontrada no AtivaAtendimento.csproj.' }

if (Test-Path dist) { Remove-Item dist -Recurse -Force }
dotnet publish AtivaAtendimento.csproj -c Release -o dist
if ($LASTEXITCODE -ne 0) { throw 'Falha no build.' }
Get-ChildItem dist\*.pdb -ErrorAction SilentlyContinue | Remove-Item

$iscc = @(
    "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
    "$env:ProgramFiles\Inno Setup 6\ISCC.exe",
    "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
) | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $iscc) { throw 'Inno Setup 6 nao encontrado (instale em https://jrsoftware.org/isdl.php).' }
& $iscc "/DAppVersion=$version" installer\AtivaAtendimento.iss
if ($LASTEXITCODE -ne 0) { throw 'Falha ao gerar o instalador.' }
Write-Host ''
Write-Host "Pronto: output\AtivaAtendimento-Setup-$version.exe"
