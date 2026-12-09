# Gera o Ativa Atendimento (programa do T.I. para atender chamados).
# Precisa do .NET SDK 8 (ou mais novo) no Windows: https://dot.net
# Uso: cd C:\Github\glpi\glpi_data\plugins\ativacentral\desk-app ; .\build-desk.ps1
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
dotnet publish AtivaAtendimento.csproj -c Release -o dist
if ($LASTEXITCODE -ne 0) { throw 'Falha no build.' }
Get-ChildItem dist\*.pdb -ErrorAction SilentlyContinue | Remove-Item
Compress-Archive -Path dist\* -DestinationPath AtivaAtendimento.zip -Force
Write-Host ''
Write-Host 'Pronto: pasta dist\ (abrir AtivaAtendimento.exe) e AtivaAtendimento.zip para copiar para outra maquina.'
