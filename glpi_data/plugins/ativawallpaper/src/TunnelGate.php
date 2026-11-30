<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativawallpaper;

use Symfony\Component\HttpFoundation\Request;

/**
 * Portao das APIs publicadas pelo Cloudflare Tunnel (api.ativalocacao.com.br).
 * Requisicoes que chegam pelo tunel precisam trazer o cabecalho X-Ativa-Key
 * com o segredo configurado em Ativa Wallpaper > Configuracoes (guardado so o
 * hash). Pela rede interna/VPN nada muda. Sem segredo configurado, o portao
 * fica aberto (permite publicar os clientes antes de ligar a exigencia).
 * Usado tambem pelo Ativa Updater.
 */
final class TunnelGate
{
    public const HEADER = 'X-Ativa-Key';

    public static function allows(Request $request): bool
    {
        if (!ClientIp::isTunnel($request)) {
            return true;
        }
        $hash = ConfigService::get('api_gate_key_hash');
        if (strlen($hash) !== 64) {
            return true;
        }
        $key = trim((string) $request->headers->get(self::HEADER, ''));
        return $key !== '' && hash_equals($hash, hash('sha256', strtolower($key)));
    }

    /** Segredo aceito: 32 a 128 caracteres hexadecimais (ex.: openssl rand -hex 32). */
    public static function isValidKey(string $key): bool
    {
        return preg_match('/^[a-fA-F0-9]{32,128}$/D', $key) === 1;
    }
}
