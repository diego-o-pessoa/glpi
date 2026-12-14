<?php

declare(strict_types=1);

use Glpi\Plugin\HookManager;
use Glpi\Plugin\Hooks;

define('PLUGIN_ATIVAUSUARIOS_VERSION', '0.1.0');
define('PLUGIN_ATIVAUSUARIOS_MIN_GLPI', '11.0.0');
define('PLUGIN_ATIVAUSUARIOS_MAX_GLPI', '12.0.0');
define('PLUGIN_ATIVAUSUARIOS_DIR', __DIR__);

/**
 * Ativa Usuarios: contas Microsoft 365 dos colaboradores (criar com licenca a
 * partir da matricula do Protheus, aprovacao do T.I. no onboarding, registro
 * na planilha do SharePoint, senha no Cofre de acessos) e assinatura de e-mail.
 * As credenciais do Microsoft Graph sao as do Ativa Workspace.
 */
function plugin_ativausuarios_register_secure_configs(): void
{
    (new HookManager('ativausuarios'))->registerSecureConfigs(['sql_password', 'client_secret']);
}

function plugin_init_ativausuarios(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['ativausuarios'] = true;
    plugin_ativausuarios_register_secure_configs();

    $plugin = new Plugin();
    if (!$plugin->isActivated('ativausuarios')) {
        return;
    }
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['ativausuarios'] = 'front/config.php';
}

function plugin_version_ativausuarios(): array
{
    return [
        'name'         => 'Ativa Usuários',
        'version'      => PLUGIN_ATIVAUSUARIOS_VERSION,
        'author'       => 'Ativa',
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ATIVAUSUARIOS_MIN_GLPI,
                'max' => PLUGIN_ATIVAUSUARIOS_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_ativausuarios_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_ATIVAUSUARIOS_MIN_GLPI, '<') || version_compare(GLPI_VERSION, PLUGIN_ATIVAUSUARIOS_MAX_GLPI, '>=')) {
        echo 'Este plugin requer o GLPI >= ' . PLUGIN_ATIVAUSUARIOS_MIN_GLPI . ' e < ' . PLUGIN_ATIVAUSUARIOS_MAX_GLPI;
        return false;
    }
    return true;
}

function plugin_ativausuarios_check_config(): bool
{
    return true;
}
