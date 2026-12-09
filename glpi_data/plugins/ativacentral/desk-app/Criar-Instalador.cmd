@echo off
setlocal
cd /d "%~dp0"

rem Gera o instalador do Ativa Atendimento (programa do T.I.).
rem Instala o .NET SDK 8 e o Inno Setup 6 pelo winget se faltarem.
echo Gerando o instalador do Ativa Atendimento...
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass ^
  -File "%~dp0build-desk.ps1" -InstallBuildTools

if errorlevel 1 (
    echo.
    echo A criacao do instalador falhou. Revise a mensagem acima.
    echo.
    pause
    exit /b 1
)

echo.
echo Instalador criado em:
echo %~dp0output
echo.
echo Instale nos computadores do T.I. Para atualizar, rode o instalador novo por cima.
echo.
pause
exit /b 0
