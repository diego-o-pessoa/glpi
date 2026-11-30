<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativawallpaper;

use Symfony\Component\HttpFoundation\Request;

/**
 * IP real do computador. Pelo Cloudflare Tunnel (api.ativalocacao.com.br) a
 * conexao chega do proprio servidor (localhost ou o gateway do Docker) e o IP
 * de verdade vem no cabecalho CF-Connecting-IP. Esse cabecalho so e aceito
 * quando a conexao vem do tunel: de qualquer outro lugar ele e ignorado,
 * para ninguem falsificar o IP.
 */
final class ClientIp
{
    public static function of(Request $request): ?string
    {
        $remote = (string) ($request->server->get('REMOTE_ADDR') ?? '');
        $forwarded = trim((string) $request->headers->get('CF-Connecting-IP', ''));
        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) !== false && self::fromTunnel($remote)) {
            return $forwarded;
        }
        return $request->getClientIp();
    }

    /** A requisicao veio pela Cloudflare (tunel), e nao pela rede interna/VPN. */
    public static function isTunnel(Request $request): bool
    {
        return $request->headers->has('CF-Connecting-IP')
            && self::fromTunnel((string) ($request->server->get('REMOTE_ADDR') ?? ''));
    }

    private static function fromTunnel(string $remote): bool
    {
        if ($remote === '127.0.0.1' || $remote === '::1') {
            return true;
        }
        return $remote !== '' && $remote === self::dockerGateway();
    }

    /** Gateway padrao do conteiner (por onde chega o que vem do proprio servidor). */
    private static function dockerGateway(): string
    {
        static $gateway = null;
        if ($gateway !== null) {
            return $gateway;
        }
        $gateway = '';
        $lines = @file('/proc/net/route', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach (array_slice($lines, 1) as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (($cols[1] ?? '') === '00000000' && isset($cols[2]) && preg_match('/^[0-9A-Fa-f]{8}$/', $cols[2]) === 1) {
                // Hexadecimal em ordem little-endian: 0100A8C0 -> 192.168.0.1
                $gateway = implode('.', array_reverse(array_map('hexdec', str_split($cols[2], 2))));
                break;
            }
        }
        return $gateway;
    }
}
