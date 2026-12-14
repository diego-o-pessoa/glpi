<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\Requests;
use GlpiPlugin\Ativausuarios\Signature;

/** Instalacao/atualizacao: tabelas proprias (tambem criadas na hora pelas classes). Idempotente. */
function plugin_ativausuarios_install(): bool
{
    require_once PLUGIN_ATIVAUSUARIOS_DIR . '/src/Requests.php';
    require_once PLUGIN_ATIVAUSUARIOS_DIR . '/src/Signature.php';
    plugin_ativausuarios_register_secure_configs();
    Requests::ensureTable();
    Signature::ensureTable();
    return true;
}

/** Desinstalar nao apaga os pedidos nem as assinaturas (historico das contas). */
function plugin_ativausuarios_uninstall(): bool
{
    return true;
}
