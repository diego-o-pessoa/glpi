[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$BootstrapConfig,
    [string]$UpdaterConfig = ".\ativaupdater-service-config.json",
    [string]$GuardianConfig = ".\ativaguardian-service-config.json",
    # Obrigatoria: config do Ativa Workspace (executor da etapa ENTRA_LOGIN).
    # Baixe em Ativa Workspace > Configuracoes > Baixar configuracao.
    [string]$WorkspaceConfig = ".\ativaworkspace-service-config.json",
    [string]$OutputDirectory = ".\dist",
    [string]$Python = "py",
    [string]$BundleVersion = "",
    [string]$AgentVersion = "1.19",
    [string]$AgentSha256 = "f3f933a54bc325ffe0d6063e177874e05138dd887fe690adef337640e8d6335c",
    [string]$AgentServerUrl = "https://chamados.ativalocacao.com.br:8443/marketplace/glpiinventory/",
    [switch]$AllComputers,
    [switch]$InstallInnoSetup,
    [switch]$InstallBuildTools,
    # Rebuild a bundle version that already exists in dist (only for packages never distributed).
    [switch]$AllowOverwrite,
    # Assinatura digital (Authenticode) dos executaveis e do instalador.
    # Antivirus como o Bitdefender confiam em codigo assinado; sem assinatura,
    # um exe PyInstaller que instala servico como SYSTEM costuma ser apagado.
    # Use o certificado instalado no Windows (impressao digital) OU um .pfx;
    # a senha do .pfx vem SO da variavel de ambiente ATIVA_SIGN_PFX_PASSWORD.
    [string]$SignCertThumbprint = $env:ATIVA_SIGN_THUMBPRINT,
    [string]$SignCertFile = $env:ATIVA_SIGN_PFX,
    [string]$TimestampUrl = "http://timestamp.digicert.com"
)

$ErrorActionPreference = "Stop"
$ScriptRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$PluginRoot = (Resolve-Path (Join-Path $ScriptRoot "..\..")).Path
$BootstrapPath = (Resolve-Path $BootstrapConfig).Path
if (-not (Test-Path -LiteralPath $UpdaterConfig -PathType Leaf)) {
    throw "Configuracao do Ativa Updater nao encontrada: $UpdaterConfig. Baixe-a em Ativa Updater > Configuracoes."
}
$UpdaterConfigPath = (Resolve-Path $UpdaterConfig).Path
if (-not (Test-Path -LiteralPath $GuardianConfig -PathType Leaf)) {
    throw "Configuracao do Ativa Guardian nao encontrada: $GuardianConfig. Baixe-a em Ativa Guardian > Configurar > Baixar configuracao do servico."
}
$GuardianConfigPath = (Resolve-Path $GuardianConfig).Path
$UpdaterPluginRoot = (Resolve-Path (Join-Path $ScriptRoot "..\..\..\ativaupdater")).Path
$GuardianPluginRoot = (Resolve-Path (Join-Path $ScriptRoot "..\..\..\ativaguardian")).Path
$WorkspacePluginRoot = (Resolve-Path (Join-Path $ScriptRoot "..\..\..\ativaworkspace")).Path
$OutputPath = if ([IO.Path]::IsPathRooted($OutputDirectory)) {
    [IO.Path]::GetFullPath($OutputDirectory)
} else {
    [IO.Path]::GetFullPath((Join-Path (Get-Location).Path $OutputDirectory))
}
$CacheDirectory = Join-Path $ScriptRoot ".cache"
$AgentMsi = Join-Path $CacheDirectory "GLPI-Agent-$AgentVersion-x64.msi"
$ClientBuildScript = Join-Path $PluginRoot "client\build-client.ps1"
$ClientExe = Join-Path $PluginRoot "client\dist\AtivaWallpaperClient.exe"
# Versao do RustDesk dos computadores. Ao trocar, atualize tambem o SHA-256
# abaixo e RUSTDESK_BUNDLED_VERSION no servico (unified_updater_service.py).
$RustDeskVersion = "1.5.0"
$RustDeskSha256 = "8555777215510d83d2d61c9dc984e4fcc838bd7e79f9d18a42585431f5e8bb47"
$RustDeskExe = Join-Path $CacheDirectory "rustdesk-$RustDeskVersion-x86_64.exe"
$UnifiedUpdaterBuildScript = Join-Path $UpdaterPluginRoot "client\build-service.ps1"
$UnifiedUpdaterExe = Join-Path $UpdaterPluginRoot "client\dist\AtivaUnifiedUpdater.exe"
$GuardianBuildScript = Join-Path $GuardianPluginRoot "client\build-guardian.ps1"
$GuardianExe = Join-Path $GuardianPluginRoot "client\dist\AtivaGuardian.exe"
$WorkspaceBuildScript = Join-Path $WorkspacePluginRoot "client\build-workspace.ps1"
$WorkspaceExe = Join-Path $WorkspacePluginRoot "client\dist\AtivaWorkspace.exe"
$ClientVersionFile = Join-Path $PluginRoot "client\dist\client-version.txt"
$BundleVersionFile = Join-Path $ScriptRoot "unified-version.txt"
$ClientIssFile = Join-Path $ScriptRoot "AtivaWallpaperClient.iss"
$UninstallerIssFile = Join-Path $ScriptRoot "AtivaUninstaller.iss"
$ExpectedWallpaperApi = "https://chamados.ativalocacao.com.br:8443/plugins/ativawallpaper/api/v1"
$ExpectedUpdaterApi = "https://chamados.ativalocacao.com.br:8443/plugins/ativaupdater/api/v1"
$ExpectedGuardianApi = "https://chamados.ativalocacao.com.br:8443/plugins/ativaguardian/api/v1"
$ExpectedWorkspaceApi = "https://chamados.ativalocacao.com.br:8443/plugins/ativaworkspace/api/v1"
$ExpectedAgentServer = "https://chamados.ativalocacao.com.br:8443/marketplace/glpiinventory/"

function Find-SignTool {
    $Command = Get-Command signtool.exe -ErrorAction SilentlyContinue
    if ($Command) {
        return $Command.Source
    }
    $Kits = Join-Path ${env:ProgramFiles(x86)} "Windows Kits\10\bin"
    if (Test-Path -LiteralPath $Kits) {
        $Found = Get-ChildItem -LiteralPath $Kits -Recurse -Filter signtool.exe -ErrorAction SilentlyContinue |
            Where-Object { $_.FullName -match '\\x64\\' } |
            Sort-Object FullName -Descending |
            Select-Object -First 1
        if ($Found) {
            return $Found.FullName
        }
    }
    return $null
}

$script:SignTool = $null

# Sem certificado informado: usa o salvo no Windows (variavel de usuario, que
# terminais ja abertos nao enxergam) ou, na falta, o certificado de assinatura
# de codigo da Ativa instalado neste usuario. Assim o duplo clique em
# Criar-Instalador-Para-Todos.cmd ja sai assinado.
if (-not $SignCertThumbprint -and -not $SignCertFile) {
    $SignCertThumbprint = [Environment]::GetEnvironmentVariable("ATIVA_SIGN_THUMBPRINT", "User")
}
if (-not $SignCertThumbprint -and -not $SignCertFile) {
    $AtivaCert = Get-ChildItem Cert:\CurrentUser\My -CodeSigningCert -ErrorAction SilentlyContinue |
        Where-Object { $_.HasPrivateKey -and $_.NotAfter -gt (Get-Date) -and $_.Subject -like "CN=Ativa Locacao - TI*" } |
        Sort-Object NotAfter -Descending |
        Select-Object -First 1
    if ($AtivaCert) {
        $SignCertThumbprint = $AtivaCert.Thumbprint
    }
}
if ($SignCertThumbprint) {
    Write-Host "Assinatura digital: certificado $SignCertThumbprint"
}
$script:SigningEnabled = [bool]($SignCertThumbprint -or $SignCertFile)

function Invoke-CodeSign([string]$Path) {
    if (-not $script:SigningEnabled) {
        return
    }
    if (-not $script:SignTool) {
        $script:SignTool = Find-SignTool
        if (-not $script:SignTool) {
            throw "signtool.exe nao encontrado. Instale o Windows SDK (componente 'Signing Tools') ou rode sem certificado."
        }
    }
    $Arguments = @("sign", "/fd", "sha256", "/tr", $TimestampUrl, "/td", "sha256")
    if ($SignCertThumbprint) {
        $Arguments += @("/sha1", ($SignCertThumbprint -replace '\s', ''))
    } else {
        if (-not (Test-Path -LiteralPath $SignCertFile -PathType Leaf)) {
            throw "Certificado nao encontrado: $SignCertFile"
        }
        $Arguments += @("/f", $SignCertFile)
        if ($env:ATIVA_SIGN_PFX_PASSWORD) {
            $Arguments += @("/p", $env:ATIVA_SIGN_PFX_PASSWORD)
        }
    }
    Write-Host "Assinando $(Split-Path -Leaf $Path)..."
    # Saida do signtool nao e exibida: em erro, nao vaza argumentos (senha).
    # Com ErrorActionPreference=Stop, o PowerShell 5.1 transforma qualquer
    # linha no stderr de um .exe em erro fatal; o resultado vem do exit code.
    $PreviousPreference = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    try {
        $null = & $script:SignTool @Arguments $Path 2>&1
        $SignExit = $LASTEXITCODE
    }
    finally {
        $ErrorActionPreference = $PreviousPreference
    }
    if ($SignExit -ne 0) {
        throw "Falha ao assinar $(Split-Path -Leaf $Path) (signtool codigo $SignExit). Confira o certificado e o servidor de carimbo de tempo."
    }

    # Conferencia: o arquivo tem que estar assinado e integro. Com o
    # certificado interno da Ativa (autoassinado) o Windows nao reconhece a
    # cadeia - status "UnknownError"/"NotTrusted" - entao vale a impressao
    # digital do assinante. HashMismatch/NotSigned sempre reprovam.
    $Signature = Get-AuthenticodeSignature -LiteralPath $Path
    if ($Signature.Status -ne "Valid") {
        $Actual = if ($Signature.SignerCertificate) { $Signature.SignerCertificate.Thumbprint.ToUpperInvariant() } else { "" }
        $Expected = if ($SignCertThumbprint) { ($SignCertThumbprint -replace '\s', '').ToUpperInvariant() } else { "" }
        if ($Signature.Status -in @("HashMismatch", "NotSigned") -or -not $Expected -or $Actual -ne $Expected) {
            throw "A assinatura de $(Split-Path -Leaf $Path) nao foi validada (status $($Signature.Status))."
        }
    }
}

function Find-InnoSetupCompiler {
    $Command = Get-Command ISCC.exe -ErrorAction SilentlyContinue
    if ($Command) {
        return $Command.Source
    }

    $Candidates = @()
    if (${env:ProgramFiles(x86)}) {
        $Candidates += Join-Path ${env:ProgramFiles(x86)} "Inno Setup 6\ISCC.exe"
    }
    if ($env:ProgramFiles) {
        $Candidates += Join-Path $env:ProgramFiles "Inno Setup 6\ISCC.exe"
    }
    if ($env:LOCALAPPDATA) {
        $Candidates += Join-Path $env:LOCALAPPDATA "Programs\Inno Setup 6\ISCC.exe"
        $Candidates += Join-Path $env:LOCALAPPDATA "Inno Setup 6\ISCC.exe"
    }

    $UninstallRegistryKeys = @(
        "HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\Inno Setup 6_is1",
        "HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\Inno Setup 6_is1",
        "HKLM:\Software\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\Inno Setup 6_is1"
    )
    foreach ($RegistryKey in $UninstallRegistryKeys) {
        $InstallLocation = (Get-ItemProperty -LiteralPath $RegistryKey -Name InstallLocation -ErrorAction SilentlyContinue).InstallLocation
        if ($InstallLocation) {
            $Candidates += Join-Path $InstallLocation "ISCC.exe"
        }
    }

    return $Candidates |
        Select-Object -Unique |
        Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } |
        Select-Object -First 1
}

function Find-PythonExecutable([string]$Requested) {
    $Candidates = @()
    $Command = Get-Command $Requested -ErrorAction SilentlyContinue
    if ($Command) {
        $Candidates += $Command.Source
    }
    if ($env:LOCALAPPDATA) {
        $LocalPythonRoot = Join-Path $env:LOCALAPPDATA "Programs\Python"
        $Candidates += Get-ChildItem -LiteralPath $LocalPythonRoot -Directory -Filter "Python*" -ErrorAction SilentlyContinue |
            Sort-Object Name -Descending |
            ForEach-Object { Join-Path $_.FullName "python.exe" }
        $Candidates += Join-Path $env:LOCALAPPDATA "Programs\Python\Launcher\py.exe"
    }
    if ($env:ProgramFiles) {
        $Candidates += Get-ChildItem -LiteralPath $env:ProgramFiles -Directory -Filter "Python*" -ErrorAction SilentlyContinue |
            Sort-Object Name -Descending |
            ForEach-Object { Join-Path $_.FullName "python.exe" }
    }
    if ($env:SystemRoot) {
        $Candidates += Join-Path $env:SystemRoot "py.exe"
    }

    foreach ($Candidate in ($Candidates | Select-Object -Unique)) {
        if (-not $Candidate -or -not (Test-Path -LiteralPath $Candidate)) {
            continue
        }
        try {
            & $Candidate -c "import sys; assert sys.version_info >= (3, 11)" 2>$null
            if ($LASTEXITCODE -eq 0) {
                return $Candidate
            }
        } catch {
            continue
        }
    }
    return $null
}

function Get-WingetExecutable {
    $Command = Get-Command winget.exe -ErrorAction SilentlyContinue
    if (-not $Command) {
        throw "winget nao foi encontrado. Instale o App Installer da Microsoft Store."
    }
    return $Command.Source
}

function Assert-Sha256([string]$Path, [string]$Expected) {
    $Actual = (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($Actual -ne $Expected.ToLowerInvariant()) {
        throw "SHA-256 invalido para $Path. Esperado: $Expected; recebido: $Actual"
    }
}

if (-not [Environment]::Is64BitOperatingSystem) {
    throw "O instalador unificado suporta somente Windows x64."
}
if ($AgentVersion -notmatch '^\d+\.\d+(?:\.\d+)?$') {
    throw "Versao do GLPI Agent invalida: $AgentVersion"
}
if ($AgentSha256 -notmatch '^[a-fA-F0-9]{64}$') {
    throw "SHA-256 esperado do GLPI Agent e invalido."
}
if ($AgentServerUrl -ne $ExpectedAgentServer) {
    throw "O endpoint do GLPI Agent deve ser $ExpectedAgentServer"
}
if (-not (Test-Path -LiteralPath $ClientBuildScript)) {
    throw "Script de build do cliente nao encontrado: $ClientBuildScript"
}
if (-not (Test-Path -LiteralPath $UnifiedUpdaterBuildScript)) {
    throw "Script de build do servico de atualizacao nao encontrado: $UnifiedUpdaterBuildScript"
}

$Bootstrap = Get-Content -Raw -LiteralPath $BootstrapPath | ConvertFrom-Json
if ($Bootstrap.verify_tls -ne $true) {
    throw "bootstrap-config.json deve conter verify_tls=true."
}
if ([string]$Bootstrap.server -ne $ExpectedWallpaperApi) {
    throw "A API do wallpaper deve ser $ExpectedWallpaperApi"
}
if (-not $Bootstrap.registration_secret -or ([string]$Bootstrap.registration_secret).Length -lt 32) {
    throw "bootstrap-config.json nao contem um segredo de registro valido."
}
if ($AllComputers) {
    $Bootstrap.pilot_hostname = ""
} elseif (-not $Bootstrap.pilot_hostname) {
    throw "Informe -AllComputers para gerar um instalador sem restricao de hostname."
}
New-Item -ItemType Directory -Force -Path $CacheDirectory, $OutputPath | Out-Null

$UpdaterBootstrap = Get-Content -Raw -LiteralPath $UpdaterConfigPath | ConvertFrom-Json
if ($UpdaterBootstrap.verify_tls -ne $true) {
    throw "ativaupdater-service-config.json deve conter verify_tls=true."
}
if ([string]$UpdaterBootstrap.api_url -ne $ExpectedUpdaterApi) {
    throw "A API do Ativa Updater deve ser $ExpectedUpdaterApi"
}
if ([string]$UpdaterBootstrap.api_token -notmatch '^[a-fA-F0-9]{64}$') {
    throw "ativaupdater-service-config.json nao contem um token valido."
}
$UpdaterInterval = [int]$UpdaterBootstrap.check_interval_seconds
if ($UpdaterInterval -lt 300 -or $UpdaterInterval -gt 86400) {
    throw "O intervalo do Ativa Updater deve estar entre 300 e 86400 segundos."
}

# Segredo do acesso externo (api.ativalocacao.com.br, Cloudflare Tunnel): opcional,
# vem do bootstrap-config.json (campo api_gate_key) e vai para o Wallpaper e o Updater.
$GateKey = [string]$Bootstrap.api_gate_key
if ($GateKey) {
    if ($GateKey -notmatch '^[a-fA-F0-9]{32,128}$') {
        throw "api_gate_key do bootstrap-config.json deve ter de 32 a 128 caracteres hexadecimais."
    }
    $GateKey = $GateKey.ToLowerInvariant()
    $Bootstrap.api_gate_key = $GateKey
    $UpdaterBootstrap | Add-Member -NotePropertyName api_gate_key -NotePropertyValue $GateKey -Force
} else {
    Write-Warning "bootstrap-config.json sem api_gate_key: fora da VPN os computadores so funcionam enquanto o segredo nao for exigido."
}

# Acesso de administracao por SSH (OpenSSH Server): opcional. A CHAVE PUBLICA do
# T.I. (nunca a privada) e a sub-rede da VPN vem do bootstrap-config.json e vao
# para o pacote como estao (o Install-OpenSSH.ps1 as le na maquina). Aqui so
# validamos para nao gerar um pacote com valor errado.
# Varias chaves: ssh_authorized_keys (lista, uma por pessoa do T.I.); o campo
# antigo ssh_authorized_key (texto ou lista) continua valendo.
$SshKeys = @()
foreach ($field in @('ssh_authorized_keys', 'ssh_authorized_key')) {
    if ($Bootstrap.PSObject.Properties.Name -contains $field) {
        foreach ($v in @($Bootstrap.$field)) {
            if ($null -ne $v) { $SshKeys += @(([string]$v) -split "`r?`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ }) }
        }
    }
}
if ($SshKeys.Count -gt 0) {
    foreach ($SshKey in $SshKeys) {
        if ($SshKey -match 'PRIVATE KEY') {
            throw "Uma chave SSH do bootstrap-config.json e PRIVADA. Use apenas as chaves PUBLICAS (.pub) do T.I."
        }
        if ($SshKey -notmatch '^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521) ') {
            throw ("Chave SSH do bootstrap-config.json nao parece uma chave publica OpenSSH (ssh-ed25519 AAAA...): " + $SshKey.Substring(0, [Math]::Min(30, $SshKey.Length)))
        }
    }
    Write-Host ("OpenSSH: " + $SshKeys.Count + " chave(s) publica(s) do T.I. no pacote.")
    $SshSubnet = [string]$Bootstrap.ssh_vpn_subnet
    if (-not $SshSubnet) {
        Write-Warning "chaves SSH definidas, mas sem ssh_vpn_subnet: as maquinas instalam o OpenSSH mas NAO abrem a porta do SSH ate a sub-rede da VPN ser definida."
    } elseif ($SshSubnet -notmatch '^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$') {
        throw "ssh_vpn_subnet do bootstrap-config.json deve ser uma sub-rede CIDR, ex.: 10.100.0.0/16."
    }
    $SshPort = [string]$Bootstrap.ssh_port
    if ($SshPort) {
        if ($SshPort -notmatch '^\d{1,5}$' -or [int]$SshPort -lt 1 -or [int]$SshPort -gt 65535) {
            throw "ssh_port do bootstrap-config.json deve ser uma porta entre 1 e 65535 (padrao 2222)."
        }
        if ([int]$SshPort -eq 22) {
            throw "ssh_port nao pode ser 22 (conflita com a VPN). Use 2222 ou outra porta dedicada."
        }
    } else {
        Write-Host "OpenSSH sem ssh_port definido: sera usada a porta padrao 2222."
    }
} else {
    Write-Host "bootstrap-config.json sem ssh_authorized_keys: o OpenSSH Server nao sera habilitado (recurso desligado)."
}

# A configuracao do Guardian e validada aqui, no build, pelas mesmas regras que o
# --configure aplica na maquina. Assim um token errado falha no seu computador e
# nao numa instalacao silenciosa em producao.
$GuardianBootstrap = Get-Content -Raw -LiteralPath $GuardianConfigPath | ConvertFrom-Json
if ([string]$GuardianBootstrap.maintenance_password_hash -notmatch '^pbkdf2_sha256\$600000\$[a-f0-9]{32}\$[a-f0-9]{64}$') {
    throw "Defina a senha de manutencao em Ativa Guardian > Configuracoes e baixe novamente a configuracao do servico antes de gerar o pacote protegido."
}
if ($GuardianBootstrap.verify_tls -ne $true) {
    throw "ativaguardian-service-config.json deve conter verify_tls=true."
}
if ([string]$GuardianBootstrap.api_url -ne $ExpectedGuardianApi) {
    throw "A API do Ativa Guardian deve ser $ExpectedGuardianApi"
}
if ([string]$GuardianBootstrap.api_token -notmatch '^[a-fA-F0-9]{64}$') {
    throw "ativaguardian-service-config.json nao contem um token valido."
}
$GuardianInterval = [int]$GuardianBootstrap.heartbeat_interval_seconds
if ($GuardianInterval -lt 30 -or $GuardianInterval -gt 86400) {
    throw "O intervalo de heartbeat do Guardian deve estar entre 30 e 86400 segundos."
}
# Sem estas credenciais o Guardian nao consegue baixar o pacote para reparar o
# Updater quando a pasta dele for apagada - que e justamente quando o reparo
# importa. Falhar aqui, no build, e melhor que descobrir na maquina.
if ([string]$GuardianBootstrap.updater_api_url -ne $ExpectedUpdaterApi) {
    throw "ativaguardian-service-config.json deve trazer updater_api_url = $ExpectedUpdaterApi. Baixe a configuracao novamente em Ativa Guardian > Configurar."
}
if ([string]$GuardianBootstrap.updater_api_token -notmatch '^[a-fA-F0-9]{64}$') {
    throw "ativaguardian-service-config.json deve trazer updater_api_token valido. Baixe a configuracao novamente em Ativa Guardian > Configurar."
}
# O pacote unificado nunca pode nascer sem o executor do Workspace: isso faria
# os provisionamentos ficarem indefinidamente em "Aguardando o executor".
if (-not (Test-Path -LiteralPath $WorkspaceConfig -PathType Leaf)) {
    throw "Configuracao do Ativa Workspace nao encontrada: $WorkspaceConfig. Baixe-a em Ativa Workspace > Configuracoes."
}
$WorkspaceConfigPath = (Resolve-Path $WorkspaceConfig).Path
$WorkspaceBootstrap = Get-Content -Raw -LiteralPath $WorkspaceConfigPath | ConvertFrom-Json
if ($WorkspaceBootstrap.verify_tls -ne $true) {
    throw "ativaworkspace-service-config.json deve conter verify_tls=true."
}
if ([string]$WorkspaceBootstrap.api_url -ne $ExpectedWorkspaceApi) {
    throw "A API do Ativa Workspace deve ser $ExpectedWorkspaceApi. Baixe a configuracao novamente em Ativa Workspace > Configuracoes."
}
if ([string]$WorkspaceBootstrap.api_token -notmatch '^[a-fA-F0-9]{64}$') {
    throw "ativaworkspace-service-config.json nao contem um token valido."
}

if (-not (Test-Path -LiteralPath $AgentMsi)) {
    $AgentDownloadUrl = "https://github.com/glpi-project/glpi-agent/releases/download/$AgentVersion/GLPI-Agent-$AgentVersion-x64.msi"
    Write-Host "Baixando GLPI Agent $AgentVersion da release oficial..."
    Invoke-WebRequest -UseBasicParsing -Uri $AgentDownloadUrl -OutFile $AgentMsi
}
Assert-Sha256 -Path $AgentMsi -Expected $AgentSha256

if (-not (Test-Path -LiteralPath $RustDeskExe)) {
    $RustDeskUrl = "https://github.com/rustdesk/rustdesk/releases/download/$RustDeskVersion/rustdesk-$RustDeskVersion-x86_64.exe"
    Write-Host "Baixando RustDesk portable ($RustDeskVersion)..."
    Invoke-WebRequest -UseBasicParsing -Uri $RustDeskUrl -OutFile $RustDeskExe
}
# O servico Ativa Updater instala este executavel como SYSTEM: so aceita a release oficial conferida.
Assert-Sha256 -Path $RustDeskExe -Expected $RustDeskSha256

$AgentSignature = Get-AuthenticodeSignature -LiteralPath $AgentMsi
if ($AgentSignature.Status -eq 'NotSigned') {
    throw "O MSI oficial do GLPI Agent nao possui assinatura Authenticode."
}
if ($AgentSignature.Status -ne 'Valid') {
    Write-Warning "A assinatura do MSI retornou $($AgentSignature.Status). O SHA-256 oficial foi validado."
}

$PythonExecutable = Find-PythonExecutable -Requested $Python
if (-not $PythonExecutable -and $InstallBuildTools) {
    $Winget = Get-WingetExecutable
    Write-Host "Instalando Python 3.12 para compilar o cliente..."
    & $Winget install --id Python.Python.3.12 --exact --source winget --silent --scope user --disable-interactivity --accept-package-agreements --accept-source-agreements
    if ($LASTEXITCODE -ne 0) {
        throw "Falha ao instalar Python 3.12 pelo winget."
    }
    $PythonExecutable = Find-PythonExecutable -Requested $Python
}
if (-not $PythonExecutable) {
    throw "Python 3.11+ nao encontrado. Execute novamente com -InstallBuildTools."
}

Write-Host "Compilando AtivaWallpaperClient.exe..."
& $ClientBuildScript -Python $PythonExecutable
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $ClientExe)) {
    throw "Falha ao compilar o cliente de wallpaper."
}
if (-not (Test-Path -LiteralPath $ClientVersionFile)) {
    throw "O build nao gerou client-version.txt."
}
$ClientVersion = (Get-Content -Raw -LiteralPath $ClientVersionFile).Trim()
if ($ClientVersion -notmatch '^\d+\.\d+\.\d+$') {
    throw "Nao foi possivel identificar a versao incorporada no Wallpaper Client."
}
if ([string]::IsNullOrWhiteSpace($BundleVersion)) {
    if (-not (Test-Path -LiteralPath $BundleVersionFile -PathType Leaf)) {
        throw "Arquivo de versao unificada nao encontrado: $BundleVersionFile"
    }
    $BundleVersion = (Get-Content -Raw -LiteralPath $BundleVersionFile).Trim()
}
if ($BundleVersion -notmatch '^\d+\.\d+\.\d+$') {
    throw "Versao do instalador unificado invalida: $BundleVersion"
}
$UnifiedInstaller = Join-Path $OutputPath "Ativa-Unified-Agent-Setup-$BundleVersion.exe"
if ((Test-Path -LiteralPath $UnifiedInstaller) -and -not $AllowOverwrite) {
    # Two different files named 1.6.1 existed: one of them carried Wallpaper Client
    # 1.6.0, and computers installed with it kept the older client.
    throw "Ativa-Unified-Agent-Setup-$BundleVersion.exe ja existe em $OutputPath. Aumente unified-version.txt para gerar um pacote novo (use -AllowOverwrite somente se esta versao nunca foi distribuida)."
}
$Bootstrap.client_version = $ClientVersion

# Versao escrita no codigo-fonte (constante *_VERSION) para conferir o exe compilado.
function Get-SourceVersion([string]$SourceFile, [string]$Constant) {
    $Match = Select-String -LiteralPath $SourceFile -Pattern ('^' + $Constant + ' = "(\d+\.\d+\.\d+)"') | Select-Object -First 1
    if (-not $Match) { throw "Versao ($Constant) nao encontrada em $SourceFile." }
    return $Match.Matches[0].Groups[1].Value
}

# Exe compilado diferente do codigo = pacote com componente velho (visto em campo:
# Workspace 1.8.17 dentro do 1.9.13). Para o build em vez de distribuir.
function Assert-CompiledVersion([string]$Name, [string]$Compiled, [string]$SourceFile, [string]$Constant) {
    $Expected = Get-SourceVersion $SourceFile $Constant
    if ($Compiled -ne $Expected) {
        throw "$Name compilado e $Compiled, mas o codigo em $SourceFile e $Expected. Rode 'git pull origin main' em C:\Github\glpi, apague a pasta client\dist do componente e gere de novo."
    }
}

Write-Host "Compilando o servico AtivaUnifiedUpdater.exe..."
Remove-Item -LiteralPath $UnifiedUpdaterExe -Force -ErrorAction SilentlyContinue
& $UnifiedUpdaterBuildScript -Python $PythonExecutable
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $UnifiedUpdaterExe)) {
    throw "Falha ao compilar o servico Ativa Unified Updater."
}
$UnifiedUpdaterVersion = ((& $UnifiedUpdaterExe --version) | Select-Object -First 1)
$UnifiedUpdaterVersion = if ($UnifiedUpdaterVersion) { $UnifiedUpdaterVersion.ToString().Trim() } else { "" }
if ($UnifiedUpdaterVersion -notmatch '^\d+\.\d+\.\d+$') {
    throw "Nao foi possivel identificar a versao do servico Ativa Unified Updater compilado."
}
Assert-CompiledVersion "Ativa Unified Updater" $UnifiedUpdaterVersion (Join-Path $UpdaterPluginRoot "client\unified_updater_service.py") "UPDATER_VERSION"

Write-Host "Compilando o servico AtivaGuardian.exe..."
Remove-Item -LiteralPath $GuardianExe -Force -ErrorAction SilentlyContinue
& $GuardianBuildScript -Python $PythonExecutable
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $GuardianExe)) {
    throw "Falha ao compilar o servico Ativa Guardian."
}
$GuardianVersion = ((& $GuardianExe --version) | Select-Object -First 1)
$GuardianVersion = if ($GuardianVersion) { $GuardianVersion.ToString().Trim() } else { "" }
if ($GuardianVersion -notmatch '^\d+\.\d+\.\d+$') {
    throw "Nao foi possivel identificar a versao do servico Ativa Guardian compilado."
}
Assert-CompiledVersion "Ativa Guardian" $GuardianVersion (Join-Path $GuardianPluginRoot "client\ativa_guardian_service.py") "GUARDIAN_VERSION"

# Ativa Workspace e parte obrigatoria do instalador unificado.
Write-Host "Compilando o servico AtivaWorkspace.exe..."
Remove-Item -LiteralPath $WorkspaceExe -Force -ErrorAction SilentlyContinue
& $WorkspaceBuildScript -Python $PythonExecutable
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $WorkspaceExe)) {
    throw "Falha ao compilar o servico Ativa Workspace."
}
$WorkspaceVersion = ((& $WorkspaceExe --version) | Select-Object -First 1)
$WorkspaceVersion = if ($WorkspaceVersion) { $WorkspaceVersion.ToString().Trim() } else { "" }
if ($WorkspaceVersion -notmatch '^\d+\.\d+\.\d+$') {
    throw "Nao foi possivel identificar a versao do servico Ativa Workspace compilado."
}
Assert-CompiledVersion "Ativa Workspace" $WorkspaceVersion (Join-Path $WorkspacePluginRoot "client\ativa_workspace_service.py") "WORKSPACE_AGENT_VERSION"

# Assinatura dos executaveis que vao dentro do instalador (antes de empacotar).
if ($script:SigningEnabled) {
    foreach ($Executable in @($ClientExe, $UnifiedUpdaterExe, $GuardianExe, $WorkspaceExe)) {
        Invoke-CodeSign $Executable
    }
} else {
    Write-Warning ("Executaveis e instalador SEM assinatura digital. Antivirus como o Bitdefender podem " +
        "bloquear ou apagar o instalador. Informe -SignCertThumbprint (ou -SignCertFile) para assinar.")
}

$Iscc = Find-InnoSetupCompiler
if (-not $Iscc -and ($InstallInnoSetup -or $InstallBuildTools)) {
    $Winget = Get-WingetExecutable
    Write-Host "Instalando Inno Setup 6..."
    & $Winget install --id JRSoftware.InnoSetup --exact --source winget --silent --disable-interactivity --accept-package-agreements --accept-source-agreements
    if ($LASTEXITCODE -ne 0) {
        throw "Falha ao instalar Inno Setup. Execute 'winget install --id JRSoftware.InnoSetup --exact --source winget' e rode o builder novamente."
    }
    $Iscc = Find-InnoSetupCompiler
}
if (-not $Iscc) {
    throw "Inno Setup 6 nao encontrado. Execute novamente com -InstallBuildTools."
}

$TemporaryRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$WorkingDirectory = Join-Path $TemporaryRoot ("AtivaUnifiedInstaller-" + [Guid]::NewGuid().ToString("N"))
New-Item -ItemType Directory -Path $WorkingDirectory | Out-Null

try {
    $PreparedBootstrap = Join-Path $WorkingDirectory "bootstrap-config.json"
    $PreparedUpdaterConfig = Join-Path $WorkingDirectory "ativaupdater-service-config.json"
    $PreparedGuardianConfig = Join-Path $WorkingDirectory "ativaguardian-service-config.json"
    $PreparedWorkspaceConfig = Join-Path $WorkingDirectory "ativaworkspace-service-config.json"
    $CompilerOutput = Join-Path $WorkingDirectory "output"
    New-Item -ItemType Directory -Path $CompilerOutput | Out-Null
    $Utf8WithoutBom = New-Object Text.UTF8Encoding($false)
    [IO.File]::WriteAllText(
        $PreparedBootstrap,
        ($Bootstrap | ConvertTo-Json -Depth 8),
        $Utf8WithoutBom
    )
    [IO.File]::WriteAllText(
        $PreparedUpdaterConfig,
        ($UpdaterBootstrap | ConvertTo-Json -Depth 8),
        $Utf8WithoutBom
    )
    [IO.File]::WriteAllText(
        $PreparedWorkspaceConfig,
        ($WorkspaceBootstrap | ConvertTo-Json -Depth 8),
        $Utf8WithoutBom
    )
    [IO.File]::WriteAllText(
        $PreparedGuardianConfig,
        ($GuardianBootstrap | ConvertTo-Json -Depth 8),
        $Utf8WithoutBom
    )

    # Desinstalador: leva so o Guardian (confere a senha) e o verificador da
    # senha do Ativa Manutencao - nunca os tokens de API.
    $PreparedVerifier = Join-Path $WorkingDirectory "verifier.json"
    [IO.File]::WriteAllText(
        $PreparedVerifier,
        (@{ maintenance_password_hash = [string]$GuardianBootstrap.maintenance_password_hash } | ConvertTo-Json),
        $Utf8WithoutBom
    )
    $UninstallerOutput = Join-Path $WorkingDirectory "uninstaller"
    New-Item -ItemType Directory -Path $UninstallerOutput | Out-Null
    Write-Host "Gerando o desinstalador..."
    & $Iscc `
        "/DGuardianPath=$GuardianExe" `
        "/DVerifierPath=$PreparedVerifier" `
        "/DBuildOutputDir=$UninstallerOutput" `
        "/DBundleVersion=$BundleVersion" `
        $UninstallerIssFile
    if ($LASTEXITCODE -ne 0) {
        throw "O compilador do Inno Setup retornou codigo $LASTEXITCODE ao compilar o desinstalador."
    }
    $CompiledUninstaller = Join-Path $UninstallerOutput "Ativa-Unified-Agent-Uninstall.exe"
    if (-not (Test-Path -LiteralPath $CompiledUninstaller)) {
        throw "O Inno Setup nao gerou o desinstalador esperado: $CompiledUninstaller"
    }
    Invoke-CodeSign $CompiledUninstaller
    # Copia avulsa, para usar em maquinas antigas (sem a entrada em Aplicativos).
    Copy-Item -LiteralPath $CompiledUninstaller -Destination (Join-Path $OutputPath "Ativa-Unified-Agent-Uninstall-$BundleVersion.exe") -Force

    Write-Host "Gerando um unico instalador com GLPI Agent, Wallpaper Client, Ativa Updater, Ativa Guardian e Ativa Workspace..."
    $WorkspaceDefines = @("/DWorkspaceConfigPath=$PreparedWorkspaceConfig", "/DWorkspacePath=$WorkspaceExe", "/DWorkspaceVersion=$WorkspaceVersion")
    & $Iscc `
        @WorkspaceDefines `
        "/DUninstallerPath=$CompiledUninstaller" `
        "/DWallpaperClientPath=$ClientExe" `
        "/DUnifiedUpdaterPath=$UnifiedUpdaterExe" `
        "/DGuardianPath=$GuardianExe" `
        "/DGuardianConfigPath=$PreparedGuardianConfig" `
        "/DGuardianVersion=$GuardianVersion" `
        "/DRustDeskPath=$RustDeskExe" `
        "/DAgentMsiPath=$AgentMsi" `
        "/DAgentVersion=$AgentVersion" `
        "/DAgentServerUrl=$AgentServerUrl" `
        "/DUpdaterConfigPath=$PreparedUpdaterConfig" `
        "/DBootstrapConfigPath=$PreparedBootstrap" `
        "/DBuildOutputDir=$CompilerOutput" `
        "/DBundleVersion=$BundleVersion" `
        "/DClientVersion=$ClientVersion" `
        "/DUpdaterVersion=$UnifiedUpdaterVersion" `
        $ClientIssFile
    if ($LASTEXITCODE -ne 0) {
        throw "O compilador do Inno Setup retornou codigo $LASTEXITCODE ao compilar o instalador unificado."
    }

    $CompiledUnifiedInstaller = Join-Path $CompilerOutput "Ativa-Unified-Agent-Setup.exe"
    if (-not (Test-Path -LiteralPath $CompiledUnifiedInstaller)) {
        throw "O Inno Setup nao gerou o instalador esperado: $CompiledUnifiedInstaller"
    }
    Invoke-CodeSign $CompiledUnifiedInstaller
    # Alguns antivirus abrem o novo .exe exatamente durante a copia e o
    # Copy-Item termina com AccessDenied mesmo quando a pasta esta gravavel.
    # Primeiro copia com extensao neutra e depois faz uma renomeacao atomica,
    # repetindo por poucos segundos caso o scanner ainda esteja com o handle.
    $StagedUnifiedInstaller = "$UnifiedInstaller.partial"
    Copy-Item -LiteralPath $CompiledUnifiedInstaller -Destination $StagedUnifiedInstaller -Force
    $Moved = $false
    for ($Attempt = 1; $Attempt -le 10; $Attempt++) {
        try {
            Move-Item -LiteralPath $StagedUnifiedInstaller -Destination $UnifiedInstaller -Force -ErrorAction Stop
            $Moved = $true
            break
        } catch {
            if ($Attempt -eq 10) {
                throw
            }
            Start-Sleep -Seconds 2
        }
    }
    if (-not $Moved) {
        throw "Nao foi possivel mover o instalador compilado para $UnifiedInstaller."
    }

} finally {
    $ResolvedWorkingDirectory = [IO.Path]::GetFullPath($WorkingDirectory)
    if ($ResolvedWorkingDirectory.StartsWith($TemporaryRoot, [StringComparison]::OrdinalIgnoreCase)) {
        Remove-Item -LiteralPath $ResolvedWorkingDirectory -Recurse -Force -ErrorAction SilentlyContinue
    }
}

if (-not (Test-Path -LiteralPath $UnifiedInstaller)) {
    throw "O instalador unificado nao foi gerado corretamente."
}
$Manifest = [ordered]@{
    bundle_version = $BundleVersion
    wallpaper_client_version = $ClientVersion
    unified_updater_version = $UnifiedUpdaterVersion
    guardian_version = $GuardianVersion
    workspace_version = $WorkspaceVersion
    glpi_agent_version = $AgentVersion
    glpi_agent_server = $AgentServerUrl
    glpi_agent_sha256 = (Get-FileHash -LiteralPath $AgentMsi -Algorithm SHA256).Hash
    wallpaper_client_sha256 = (Get-FileHash -LiteralPath $ClientExe -Algorithm SHA256).Hash
    unified_updater_sha256 = (Get-FileHash -LiteralPath $UnifiedUpdaterExe -Algorithm SHA256).Hash
    guardian_sha256 = (Get-FileHash -LiteralPath $GuardianExe -Algorithm SHA256).Hash
    workspace_sha256 = (Get-FileHash -LiteralPath $WorkspaceExe -Algorithm SHA256).Hash
    updater_api = $ExpectedUpdaterApi
    updater_interval_seconds = $UpdaterInterval
    unified_installer_filename = [IO.Path]::GetFileName($UnifiedInstaller)
    unified_installer_sha256 = (Get-FileHash -LiteralPath $UnifiedInstaller -Algorithm SHA256).Hash
    all_computers = [bool]$AllComputers
    generated_at = (Get-Date).ToString("o")
}
$ManifestPath = Join-Path $OutputPath "Ativa-Unified-Agent-Setup-$BundleVersion.manifest.json"
[IO.File]::WriteAllText($ManifestPath, ($Manifest | ConvertTo-Json), (New-Object Text.UTF8Encoding($false)))

Write-Host "Instalador unificado: $UnifiedInstaller"
Write-Host "Conteudo do pacote $BundleVersion`: Wallpaper Client $ClientVersion | Ativa Unified Updater $UnifiedUpdaterVersion | Ativa Guardian $GuardianVersion | Ativa Workspace $WorkspaceVersion | GLPI Agent $AgentVersion"
Write-Host "Manifesto e hashes: $ManifestPath"
Write-Warning "O instalador contem o segredo de bootstrap. Distribua-o somente por canal protegido e rotacione o segredo apos o rollout."
