# Gera o Ativa Atendimento e o instalador (output\AtivaAtendimento-Setup-<versao>.exe).
# Normalmente chamado pelo Criar-Instalador.cmd (duplo clique).
# Precisa: .NET SDK 8 ou mais novo e Inno Setup 6. Com -InstallBuildTools,
# instala os dois pelo winget se faltarem.
# A versao vem do <Version> do AtivaAtendimento.csproj: suba ela a cada entrega,
# assim instalar o novo por cima atualiza o programa.
param([switch]$InstallBuildTools)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

function Refresh-Path {
    $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
}

function Find-Iscc {
    @(
        "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
        "$env:ProgramFiles\Inno Setup 6\ISCC.exe",
        "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
    ) | Where-Object { Test-Path $_ } | Select-Object -First 1
}

function Has-DotnetSdk {
    $cmd = Get-Command dotnet -ErrorAction SilentlyContinue
    if (-not $cmd) { return $false }
    $sdks = & dotnet --list-sdks 2>$null
    return [bool]($sdks | Where-Object { $_ -match '^(\d+)\.' -and [int]$Matches[1] -ge 8 })
}

function Install-Tool($id, $name) {
    if (-not (Get-Command winget -ErrorAction SilentlyContinue)) {
        throw "$name nao encontrado e o winget nao esta disponivel. Instale manualmente e rode de novo."
    }
    Write-Host "Instalando $name pelo winget..."
    winget install --id $id -e --silent --accept-package-agreements --accept-source-agreements
    Refresh-Path
}

if (-not (Has-DotnetSdk)) {
    if ($InstallBuildTools) { Install-Tool 'Microsoft.DotNet.SDK.8' '.NET SDK 8' }
    if (-not (Has-DotnetSdk)) { throw '.NET SDK 8 nao encontrado (https://dot.net).' }
}
if (-not (Find-Iscc)) {
    if ($InstallBuildTools) { Install-Tool 'JRSoftware.InnoSetup' 'Inno Setup 6' }
    if (-not (Find-Iscc)) { throw 'Inno Setup 6 nao encontrado (https://jrsoftware.org/isdl.php).' }
}

[xml]$proj = Get-Content AtivaAtendimento.csproj
$version = ($proj.Project.PropertyGroup | Where-Object { $_.Version } | Select-Object -First 1).Version
if (-not $version) { throw 'Versao nao encontrada no AtivaAtendimento.csproj.' }
Write-Host "Ativa Atendimento $version"

if (Test-Path dist) { Remove-Item dist -Recurse -Force }
dotnet publish AtivaAtendimento.csproj -c Release -o dist --configfile nuget.config
if ($LASTEXITCODE -ne 0) { throw 'Falha no build do programa.' }
Get-ChildItem dist\*.pdb -ErrorAction SilentlyContinue | Remove-Item

& (Find-Iscc) "/DAppVersion=$version" installer\AtivaAtendimento.iss
if ($LASTEXITCODE -ne 0) { throw 'Falha ao gerar o instalador.' }
Write-Host ''
Write-Host "Pronto: output\AtivaAtendimento-Setup-$version.exe"
