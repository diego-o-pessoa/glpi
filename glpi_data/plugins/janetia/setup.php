<?php

declare(strict_types=1);

use Glpi\Plugin\HookManager;
use Glpi\Plugin\Hooks;

define('PLUGIN_JANETIA_VERSION', '0.1.0');
define('PLUGIN_JANETIA_MIN_GLPI', '11.0.0');
define('PLUGIN_JANETIA_MAX_GLPI', '12.0.0');
define('PLUGIN_JANETIA_DIR', __DIR__);

/**
 * Janet IA: instala a CLI do Claude (Claude Code) dentro do container do GLPI,
 * conecta a conta do Claude (token do "claude setup-token", chave da API ou
 * login feito no terminal) e guarda o modelo e o esforco usados pela Janet.
 * Tudo fica em files/_plugins/janetia (persistente, sem mexer no container).
 */
function plugin_janetia_register_secure_configs(): void
{
    (new HookManager('janetia'))->registerSecureConfigs(['oauth_token', 'api_key']);
}

function plugin_init_janetia(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['janetia'] = true;
    plugin_janetia_register_secure_configs();

    $plugin = new Plugin();
    if (!$plugin->isActivated('janetia')) {
        return;
    }
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['janetia'] = 'front/config.php';
    // Chamado finalizado: entra na fila para virar artigo da base de conhecimento
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['janetia'] = [
        'ITILSolution' => [\GlpiPlugin\Janetia\Article::class, 'onSolutionAdd'],
        // Chamado novo: a Janet sugere responsavel, categoria e prioridade (so para o T.I.)
        'Ticket'       => [\GlpiPlugin\Janetia\Triage::class, 'onTicketAdd'],
    ];
    // Etapa 4: acao automatica dos resumos da manha e do fim do dia (registrada 1x)
    try {
        \GlpiPlugin\Janetia\Digest::ensureCron();
    } catch (\Throwable $e) {
    }
}

function plugin_version_janetia(): array
{
    return [
        'name'         => 'Janet IA',
        'version'      => PLUGIN_JANETIA_VERSION,
        'author'       => 'Ativa',
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_JANETIA_MIN_GLPI,
                'max' => PLUGIN_JANETIA_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_janetia_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_JANETIA_MIN_GLPI, '<') || version_compare(GLPI_VERSION, PLUGIN_JANETIA_MAX_GLPI, '>=')) {
        echo 'Este plugin requer o GLPI >= ' . PLUGIN_JANETIA_MIN_GLPI . ' e < ' . PLUGIN_JANETIA_MAX_GLPI;
        return false;
    }
    if (!function_exists('proc_open')) {
        echo 'O PHP precisa da funcao proc_open para rodar a CLI do Claude.';
        return false;
    }
    return true;
}

function plugin_janetia_check_config(): bool
{
    return true;
}
