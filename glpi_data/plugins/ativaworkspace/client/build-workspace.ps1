[CmdletBinding()]
param(
    [string]$Python = "py"
)

$ErrorActionPreference = "Stop"
$ClientDirectory = Split-Path -Parent $MyInvocation.MyCommand.Path
$VenvDirectory = Join-Path $ClientDirectory ".venv-build"
$BuildDirectory = Join-Path $ClientDirectory "build"
$DistDirectory = Join-Path $ClientDirectory "dist"

& $Python -m venv $VenvDirectory
$VenvPython = Join-Path $VenvDirectory "Scripts\python.exe"
New-Item -ItemType Directory -Force -Path $BuildDirectory, $DistDirectory | Out-Null

& $VenvPython -c "import importlib.util; raise SystemExit(0 if importlib.util.find_spec('PyInstaller') else 1)"
if ($LASTEXITCODE -ne 0) {
    & $VenvPython -m pip install pyinstaller
    if ($LASTEXITCODE -ne 0) {
        throw "Nao foi possivel instalar o PyInstaller para compilar o Ativa Workspace."
    }
}

# uiautomation: automacao da tela (clicar Conectar -> Ingressar no Entra), na
# sessao do usuario. Depende de comtypes.
& $VenvPython -m pip install uiautomation
if ($LASTEXITCODE -ne 0) {
    throw "Nao foi possivel instalar uiautomation (automacao da tela do Entra)."
}

# msal com o gerenciador de contas do Windows (WAM): teste da assinatura de
# e-mail automatica pega o token da pessoa sem janela (prompt=none).
& $VenvPython -m pip install "msal[broker]>=1.31,<2"
if ($LASTEXITCODE -ne 0) {
    throw "Nao foi possivel instalar msal[broker] (assinatura de e-mail automatica)."
}

# Console subsystem de proposito, pelo mesmo motivo do Guardian/Updater: em build
# --noconsole o bootloader do PyInstaller abre MessageBox de aviso e, como SYSTEM
# na sessao 0, ninguem consegue fechar - o processo travaria.
# ativa_workspace_entra.py entra como modulo importado (import normal).
& $VenvPython -m PyInstaller `
    --noconfirm `
    --clean `
    --onefile `
    --console `
    --name "AtivaWorkspace" `
    --distpath $DistDirectory `
    --workpath $BuildDirectory `
    --specpath $BuildDirectory `
    --paths $ClientDirectory `
    --hidden-import ativa_workspace_entra --hidden-import ativa_workspace_logon --hidden-import ativa_workspace_install --hidden-import ativa_workspace_inventory --hidden-import ativa_workspace_uninstall --hidden-import ativa_workspace_outlook --hidden-import ativa_workspace_openvpn --hidden-import ativa_workspace_remote --hidden-import ativa_workspace_network --hidden-import ativa_workspace_certificates --hidden-import ativa_workspace_accounts --hidden-import ativa_workspace_anydesk --hidden-import ativa_workspace_printers --hidden-import ativa_workspace_m365 --hidden-import ativa_workspace_sigprobe --hidden-import ativa_workspace_sigapply --hidden-import ativa_workspace_cdp --hidden-import ativa_workspace_sigdesktop --hidden-import ativa_workspace_ocr --hidden-import msal --collect-all pymsalruntime --hidden-import ativa_workspace_certinstall `
    --collect-all uiautomation `
    --collect-all comtypes `
    (Join-Path $ClientDirectory "ativa_workspace_service.py")

$Executable = Join-Path $DistDirectory "AtivaWorkspace.exe"
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $Executable -PathType Leaf)) {
    throw "PyInstaller nao gerou AtivaWorkspace.exe."
}

$Version = ((& $Executable --version) | Select-Object -First 1).Trim()
if ($LASTEXITCODE -ne 0 -or $Version -notmatch '^\d+\.\d+\.\d+$') {
    throw "Nao foi possivel identificar a versao do Ativa Workspace compilado."
}

Write-Host "Ativa Workspace gerado: $Executable"
Write-Host "Versao: $Version"
Write-Host "SHA-256: $((Get-FileHash -LiteralPath $Executable -Algorithm SHA256).Hash)"
