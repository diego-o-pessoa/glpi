<#
    Install-OpenSSH.ps1 - habilita o OpenSSH Server para administracao do T.I.

    Roda no final da instalacao do agente Ativa (chamado pelo
    AtivaWallpaperClient.iss). Le do bootstrap-config.json:
      - ssh_authorized_keys: lista de CHAVES PUBLICAS do T.I. (uma por pessoa,
                             ssh-ed25519/ssh-rsa ...). Tambem aceita o campo
                             antigo ssh_authorized_key (texto ou lista).
                             As chaves privadas ficam so com o T.I., nunca aqui.
      - ssh_vpn_subnet     : sub-rede da VPN em CIDR (ex.: 10.100.0.0/16).
                             A porta do SSH so e liberada para essa faixa.
      - ssh_port           : porta do SSH (opcional, padrao 2222). NUNCA usa a
                             22 para nao disputar a porta com a VPN.

    Regras de seguranca:
      - Sem nenhuma chave: nao faz nada (recurso desligado).
      - Chave que saiu da lista e removida da maquina no proximo pacote (as
        chaves colocadas por este script ficam anotadas em ssh-managed-keys.txt;
        chaves adicionadas a mao por outra via nao sao tocadas).
      - Sem ssh_vpn_subnet valido: instala o servico e a chave, mas NAO abre o
        firewall (fail-safe fechado: ninguem conecta ate a sub-rede ser definida).
      - Login so por chave (senha e teclado-interativo desligados).
      - E idempotente: pode rodar a cada atualizacao do pacote.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$BootstrapConfig
)

$ErrorActionPreference = 'Stop'

function Write-Step($msg) { Write-Output ("[OpenSSH] " + $msg) }

if (-not (Test-Path -LiteralPath $BootstrapConfig)) {
    Write-Step "bootstrap-config.json nao encontrado; nada a fazer."
    exit 0
}

try {
    $cfg = Get-Content -Raw -LiteralPath $BootstrapConfig | ConvertFrom-Json
} catch {
    Write-Step "bootstrap-config.json invalido; nada a fazer."
    exit 0
}

# Junta as chaves dos dois campos (lista JSON ou texto com uma por linha).
$rawKeys = @()
foreach ($field in @('ssh_authorized_keys', 'ssh_authorized_key')) {
    if ($cfg.PSObject.Properties.Name -contains $field) {
        foreach ($v in @($cfg.$field)) {
            if ($null -ne $v) { $rawKeys += ([string]$v) -split "`r?`n" }
        }
    }
}
$pubKeys = @()
foreach ($k in $rawKeys) {
    $k = $k.Trim()
    if ($k -eq '') { continue }
    if ($k -match 'PRIVATE KEY') {
        Write-Step "uma das chaves e PRIVADA; abortando (so chaves publicas entram aqui)."
        exit 1
    }
    # Aceita so o formato de chave publica OpenSSH.
    if ($k -notmatch '^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521) ') {
        Write-Step ("chave ignorada (nao e chave publica OpenSSH): " + $k.Substring(0, [Math]::Min(20, $k.Length)) + "...")
        continue
    }
    if ($pubKeys -notcontains $k) { $pubKeys += $k }
}

# Chaves que este script colocou antes (para tirar as que sairam da lista).
$stateDir = Join-Path $env:ProgramData 'AtivaLocacao'
$stateFile = Join-Path $stateDir 'ssh-managed-keys.txt'
$managedBefore = @()
if (Test-Path -LiteralPath $stateFile) {
    $managedBefore = @(Get-Content -LiteralPath $stateFile -ErrorAction SilentlyContinue | Where-Object { $_ -and $_.Trim() -ne '' } | ForEach-Object { $_.Trim() })
}

if ($pubKeys.Count -eq 0) {
    $adminKeysOff = Join-Path $env:ProgramData 'ssh\administrators_authorized_keys'
    if ($managedBefore.Count -gt 0 -and (Test-Path -LiteralPath $adminKeysOff)) {
        # Lista vazia: tira as chaves do T.I. que tinham sido colocadas.
        $keep = @(Get-Content -LiteralPath $adminKeysOff | Where-Object { $_ -and $_.Trim() -ne '' -and ($managedBefore -notcontains $_.Trim()) })
        Set-Content -LiteralPath $adminKeysOff -Value $keep -Encoding ascii
        Remove-Item -LiteralPath $stateFile -Force -ErrorAction SilentlyContinue
        Write-Step "lista de chaves vazia: chaves do T.I. removidas."
    }
    Write-Step "sem chaves SSH no bootstrap; recurso desligado."
    exit 0
}

$subnet = ''
if ($cfg.PSObject.Properties.Name -contains 'ssh_vpn_subnet') {
    $subnet = ([string]$cfg.ssh_vpn_subnet).Trim()
}
$subnetOk = $subnet -match '^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$'

# Porta dedicada do SSH (padrao 2222), para NAO disputar a 22 com a VPN.
$port = 2222
if ($cfg.PSObject.Properties.Name -contains 'ssh_port') {
    $p = 0
    if ([int]::TryParse(([string]$cfg.ssh_port).Trim(), [ref]$p) -and $p -ge 1 -and $p -le 65535) {
        $port = $p
    } else {
        Write-Step "ssh_port invalido; usando 2222."
    }
}
if ($port -eq 22) {
    Write-Step "ssh_port 22 conflita com a VPN; usando 2222."
    $port = 2222
}

# 1) Instala o recurso OpenSSH Server (idempotente).
try {
    $cap = Get-WindowsCapability -Online -Name 'OpenSSH.Server*' | Select-Object -First 1
    if ($cap -and $cap.State -ne 'Installed') {
        Write-Step "instalando o recurso OpenSSH Server..."
        Add-WindowsCapability -Online -Name $cap.Name | Out-Null
    } else {
        Write-Step "OpenSSH Server ja instalado."
    }
} catch {
    Write-Step ("falha ao instalar o recurso OpenSSH Server: " + $_.Exception.Message)
    exit 1
}

# 2) Servico sshd: automatico e iniciado.
try {
    Set-Service -Name sshd -StartupType Automatic
    Start-Service -Name sshd
    Write-Step "servico sshd ligado (inicio automatico)."
} catch {
    Write-Step ("falha ao iniciar o sshd: " + $_.Exception.Message)
    exit 1
}

# 3) Chave publica do T.I. no arquivo de administradores do Windows.
$adminKeys = Join-Path $env:ProgramData 'ssh\administrators_authorized_keys'
try {
    $dir = Split-Path -Parent $adminKeys
    if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    $existing = @()
    if (Test-Path -LiteralPath $adminKeys) {
        $existing = @(Get-Content -LiteralPath $adminKeys -ErrorAction SilentlyContinue | Where-Object { $_ -and $_.Trim() -ne '' } | ForEach-Object { $_.Trim() })
    }
    # Mantem chaves de fora (nao colocadas por este script), tira as do T.I.
    # que sairam da lista e poe as da lista atual.
    $removed = @($existing | Where-Object { ($managedBefore -contains $_) -and ($pubKeys -notcontains $_) })
    $all = @($existing | Where-Object { -not (($managedBefore -contains $_) -and ($pubKeys -notcontains $_)) })
    $added = 0
    foreach ($k in $pubKeys) {
        if ($all -notcontains $k) { $all += $k; $added++ }
    }
    Set-Content -LiteralPath $adminKeys -Value $all -Encoding ascii
    if (-not (Test-Path -LiteralPath $stateDir)) { New-Item -ItemType Directory -Path $stateDir -Force | Out-Null }
    Set-Content -LiteralPath $stateFile -Value $pubKeys -Encoding ascii
    icacls $stateFile /inheritance:r /grant 'Administrators:F' /grant 'SYSTEM:F' | Out-Null
    Write-Step ("chaves do T.I.: " + $pubKeys.Count + " na lista, " + $added + " nova(s), " + $removed.Count + " removida(s).")
    # ACL obrigatoria do OpenSSH: so Administrators e SYSTEM, sem heranca.
    icacls $adminKeys /inheritance:r /grant 'Administrators:F' /grant 'SYSTEM:F' | Out-Null
} catch {
    Write-Step ("falha ao gravar a chave: " + $_.Exception.Message)
    exit 1
}

# 4) sshd_config: so autenticacao por chave (sem senha).
$sshdConfig = Join-Path $env:ProgramData 'ssh\sshd_config'
try {
    if (Test-Path -LiteralPath $sshdConfig) {
        $cfgText = Get-Content -Raw -LiteralPath $sshdConfig
        $set = {
            param($text, $key, $value)
            $line = "$key $value"
            if ($text -match "(?im)^\s*#?\s*$key\b.*$") {
                return [regex]::Replace($text, "(?im)^\s*#?\s*$key\b.*$", $line)
            }
            return $text.TrimEnd() + "`r`n" + $line + "`r`n"
        }
        $cfgText = & $set $cfgText 'Port' "$port"
        $cfgText = & $set $cfgText 'PubkeyAuthentication' 'yes'
        $cfgText = & $set $cfgText 'PasswordAuthentication' 'no'
        $cfgText = & $set $cfgText 'KbdInteractiveAuthentication' 'no'
        Set-Content -LiteralPath $sshdConfig -Value $cfgText -Encoding ascii
        Restart-Service -Name sshd
        Write-Step ("sshd_config: login so por chave, porta " + $port + ".")
    }
} catch {
    Write-Step ("aviso: nao foi possivel ajustar o sshd_config: " + $_.Exception.Message)
}

# 5) Firewall: libera a porta dedicada so para a VPN. Sem sub-rede valida, fecha tudo.
$ruleName = 'Ativa-OpenSSH-VPN'
try {
    Get-NetFirewallRule -Name $ruleName -ErrorAction SilentlyContinue | Remove-NetFirewallRule -ErrorAction SilentlyContinue
    # Deixa DESLIGADA a regra que o recurso cria por padrao (abre a 22 para qualquer origem).
    Get-NetFirewallRule -Name 'OpenSSH-Server-In-TCP' -ErrorAction SilentlyContinue | Disable-NetFirewallRule -ErrorAction SilentlyContinue
    if ($subnetOk) {
        New-NetFirewallRule -Name $ruleName -DisplayName 'Ativa OpenSSH (somente VPN)' `
            -Direction Inbound -Protocol TCP -LocalPort $port -Action Allow `
            -RemoteAddress $subnet -Profile Any | Out-Null
        Write-Step ("porta " + $port + " liberada apenas para a VPN " + $subnet + ".")
    } else {
        Write-Step ("sem ssh_vpn_subnet valido: porta " + $port + " NAO foi aberta (defina a sub-rede para liberar).")
    }
} catch {
    Write-Step ("aviso: nao foi possivel ajustar o firewall: " + $_.Exception.Message)
}

Write-Step "concluido."
exit 0
