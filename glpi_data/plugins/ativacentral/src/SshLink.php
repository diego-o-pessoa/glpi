<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;

/**
 * Botao "Acesso SSH" da tela do computador: link ativa-ssh://IP:porta/?u=usuario
 * que abre o terminal ja conectado no OpenSSH instalado pelo pacote unificado
 * (Install-OpenSSH.ps1: so por chave, porta dedicada liberada so para a VPN).
 * O link e tratado no Windows do T.I. por um atalho instalado uma vez
 * (front/ssh.setup.php), que confere IP/porta/usuario antes de abrir o ssh.
 */
final class SshLink
{
    public static function canUse(): bool
    {
        return (bool) Session::haveRight('computer', UPDATE);
    }

    public static function port(): int
    {
        return Settings::int('ssh_port', 1, 65535);
    }

    /** Conta administradora das opcoes; vazio ou invalido = "Ativa". */
    public static function user(): string
    {
        $u = trim((string) (Settings::all()['ssh_user'] ?? ''));
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $u) === 1 ? $u : 'Ativa';
    }

    /**
     * Conta do botao principal: sempre administradora, porque a chave do T.I.
     * so vale para o grupo Administradores (a conta de quem usa o computador
     * da "Permission denied (publickey)"). Se o inventario do Workspace mostra
     * que a conta das opcoes nao existe na maquina, usa o primeiro administrador.
     *
     * @param list<array<string, mixed>> $accounts
     */
    public static function adminFor(array $accounts): string
    {
        $user = self::user();
        $admins = [];
        foreach ($accounts as $a) {
            $name = is_array($a) ? self::cleanUser((string) ($a['name'] ?? '')) : '';
            if ($name === '') {
                continue;
            }
            if (mb_strtolower($name) === mb_strtolower($user)) {
                return $user;
            }
            if (!empty($a['admin'])) {
                $admins[] = $name;
            }
        }
        return $admins[0] ?? $user;
    }

    /** Conta do Windows aceita no link (letras, inclusive acentos, numeros, espaco, ponto, hifen, _). */
    public static function cleanUser(string $u): string
    {
        $u = trim((string) preg_replace('/^.*\\\\/', '', trim($u)));
        return preg_match('/^[\p{L}0-9._ -]{1,64}$/u', $u) === 1 ? $u : '';
    }

    /**
     * @param list<array<string, mixed>> $accounts contas da maquina (inventario do Workspace)
     * @return array{url: string, command: string, host: string, user: string}|null
     */
    public static function forHost(string $host, array $accounts = []): ?array
    {
        $host = trim($host);
        if ($host === '' || preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) !== 1) {
            return null;
        }
        $port = self::port();
        $user = self::adminFor($accounts);
        // Nome com espaco vai entre aspas: "Lucas A"@10.0.0.1
        $target = $user !== '' ? (str_contains($user, ' ') ? '"' . $user . '"' : $user) . '@' . $host : $host;
        return [
            'host'    => $host,
            'url'     => 'ativa-ssh://' . $host . ':' . $port . '/' . ($user !== '' ? '?u=' . rawurlencode($user) : ''),
            'command' => 'ssh -p ' . $port . ' ' . $target,
            'user'    => $user,
        ];
    }

    /** Link entrando com a conta do Windows de quem usa o computador. */
    public static function forPerson(string $host, string $user): ?array
    {
        $u = self::cleanUser($user);
        if ($u === '' || preg_match('/^[A-Za-z0-9.-]{1,253}$/', trim($host)) !== 1) {
            return null;
        }
        $host = trim($host);
        $port = self::port();
        return [
            'host'    => $host,
            'user'    => $u,
            'url'     => 'ativa-ssh://' . $host . ':' . $port . '/?u=' . rawurlencode($u),
            'command' => 'ssh -p ' . $port . ' ' . (str_contains($u, ' ') ? '"' . $u . '"' : $u) . '@' . $host,
        ];
    }

    /**
     * Uma entrada por conta da maquina (inventario do Workspace) para o menu
     * do botao; sem inventario de contas, so a de quem usa o computador.
     *
     * @param list<array<string, mixed>> $accounts
     * @return list<array<string, mixed>>
     */
    public static function accounts(string $host, array $accounts, string $current): array
    {
        $out = [];
        $seen = [];
        $cur = mb_strtolower(self::cleanUser($current));
        if ($accounts === [] && $cur !== '') {
            $accounts = [['name' => $current, 'admin' => null]];
        }
        foreach ($accounts as $a) {
            $link = is_array($a) ? self::forPerson($host, (string) ($a['name'] ?? '')) : null;
            $key = $link ? mb_strtolower($link['user']) : '';
            if ($link === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $link + [
                'admin'   => isset($a['admin']) ? (bool) $a['admin'] : null,
                'current' => $key === $cur,
            ];
        }
        return $out;
    }

    public static function setupUrl(): string
    {
        return Shell::url('/front/ssh.setup.php');
    }

    /**
     * Arquivo .cmd que instala o atalho ativa-ssh:// so para quem roda (HKCU,
     * sem precisar de administrador).
     */
    public static function setupCmd(): string
    {
        $handler = <<<'PS'
param([string]$u)
# Registra o ultimo link recebido e mostra o motivo se nao der para abrir
$log = Join-Path $PSScriptRoot 'ultimo.log'
function Falha([string]$m) {
    "$(Get-Date -Format s) ERRO $m | $u" | Out-File -FilePath $log -Encoding UTF8
    Add-Type -AssemblyName System.Windows.Forms
    [void][System.Windows.Forms.MessageBox]::Show($m, 'Acesso SSH')
    exit 1
}
"$(Get-Date -Format s) $u" | Out-File -FilePath $log -Encoding UTF8
try { $uri = [Uri]$u } catch { Falha 'Link invalido.' }
$h = $uri.Host
$p = $uri.Port
$user = ''
if ($uri.Query -match '[?&]u=([^&]*)') { $user = [Uri]::UnescapeDataString($Matches[1]) }
# Confere tudo antes de montar o comando (o link vem do navegador)
if ($h -notmatch '^[A-Za-z0-9.\-]{1,253}$') { Falha "Endereco invalido: $h" }
if ($p -lt 1 -or $p -gt 65535) { $p = 2222 }
if ($user -ne '' -and $user -notmatch '^[\p{L}0-9._ \-]{1,64}$') { Falha "Usuario invalido: $user" }
if (-not (Get-Command ssh.exe -ErrorAction SilentlyContinue)) { Falha 'O cliente ssh do Windows nao esta instalado (Configuracoes > Recursos opcionais > Cliente OpenSSH).' }
# cmd /k: janela simples que fica aberta mesmo se o ssh falhar.
# Usuario com espaco vai entre aspas duplas: ssh -p 2222 "Lucas A"@IP
$target = if ($user) { '"' + $user + '"@' + $h } else { $h }
$line = "ssh -p $p $target"
"$(Get-Date -Format s) ABRINDO $line" | Out-File -FilePath $log -Encoding UTF8 -Append
Start-Process -FilePath "$env:ComSpec" -ArgumentList "/k title SSH $h & $line"
PS;
        $setup = '$dir = Join-Path $env:LOCALAPPDATA \'AtivaSSH\'' . "\n"
            . 'New-Item -ItemType Directory -Force -Path $dir | Out-Null' . "\n"
            . '$ps1 = Join-Path $dir \'ativa-ssh.ps1\'' . "\n"
            . "Set-Content -Path \$ps1 -Encoding UTF8 -Value @'\n" . $handler . "\n'@\n"
            . '$k = \'HKCU:\Software\Classes\ativa-ssh\'' . "\n"
            . 'New-Item -Path "$k\shell\open\command" -Force | Out-Null' . "\n"
            . 'Set-ItemProperty -Path $k -Name \'(default)\' -Value \'URL:Ativa SSH\'' . "\n"
            . 'Set-ItemProperty -Path $k -Name \'URL Protocol\' -Value \'\'' . "\n"
            . 'Set-ItemProperty -Path "$k\shell\open\command" -Name \'(default)\' -Value (\'powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "\' + $ps1 + \'" "%1"\')' . "\n"
            . 'if (-not (Get-Command ssh.exe -ErrorAction SilentlyContinue)) { Write-Host \'Aviso: o cliente ssh do Windows nao foi encontrado (Recursos opcionais > Cliente OpenSSH).\' }' . "\n"
            . 'Write-Host \'Atalho Ativa SSH instalado. Volte ao GLPI e clique em Acesso SSH.\'' . "\n";
        $encoded = base64_encode(mb_convert_encoding($setup, 'UTF-16LE', 'UTF-8'));
        return "@echo off\r\n"
            . "rem Instala o atalho do botao Acesso SSH do GLPI (so para este usuario)\r\n"
            . 'powershell.exe -NoProfile -ExecutionPolicy Bypass -EncodedCommand ' . $encoded . "\r\n"
            . "pause\r\n";
    }
}
