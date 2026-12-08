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

    public static function user(): string
    {
        $u = trim((string) (Settings::all()['ssh_user'] ?? ''));
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $u) === 1 ? $u : '';
    }

    /** @return array{url: string, command: string, host: string}|null */
    public static function forHost(string $host): ?array
    {
        $host = trim($host);
        if ($host === '' || preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) !== 1) {
            return null;
        }
        $port = self::port();
        $user = self::user();
        $target = $user !== '' ? $user . '@' . $host : $host;
        return [
            'host'    => $host,
            'url'     => 'ativa-ssh://' . $host . ':' . $port . '/' . ($user !== '' ? '?u=' . rawurlencode($user) : ''),
            'command' => 'ssh -p ' . $port . ' ' . $target,
        ];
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
try { $uri = [Uri]$u } catch { exit 1 }
$h = $uri.Host
$p = $uri.Port
$user = ''
if ($uri.Query -match '[?&]u=([^&]*)') { $user = [Uri]::UnescapeDataString($Matches[1]) }
# Confere tudo antes de montar o comando (o link vem do navegador)
if ($h -notmatch '^[A-Za-z0-9.\-]{1,253}$') { exit 1 }
if ($p -lt 1 -or $p -gt 65535) { $p = 2222 }
if ($user -ne '' -and $user -notmatch '^[A-Za-z0-9._\-]{1,64}$') { exit 1 }
$target = if ($user) { "$user@$h" } else { $h }
if (Get-Command wt.exe -ErrorAction SilentlyContinue) {
    Start-Process wt.exe -ArgumentList @('new-tab', '--title', "SSH-$h", 'ssh', '-p', "$p", $target)
} else {
    Start-Process powershell.exe -ArgumentList @('-NoExit', '-Command', "ssh -p $p $target")
}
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
