<?php

declare(strict_types=1);

use Glpi\Plugin\Hooks;

define('PLUGIN_ATIVAASSINATURA_VERSION', '1.0.0');
define('PLUGIN_ATIVAASSINATURA_MIN_GLPI', '11.0.0');
define('PLUGIN_ATIVAASSINATURA_MAX_GLPI', '12.0.0');
define('PLUGIN_ATIVAASSINATURA_DIR', __DIR__);

/**
 * Ativa Assinatura: o RH escolhe a pessoa, confere/edita a assinatura de
 * e-mail e aplica. O Ativa Workspace grava a assinatura no Outlook da pessoa
 * em silencio (sessao dela, app da empresa) e a pessoa e avisada no sino e no
 * Windows. Desenho da assinatura = o mesmo do Ativa Usuarios (Signature).
 * Permissao propria no Perfil (aba "Ativa Assinatura") para liberar ao RH.
 */
function plugin_init_ativaassinatura(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['ativaassinatura'] = true;

    $plugin = new Plugin();
    if (!$plugin->isActivated('ativaassinatura')) {
        return;
    }
    Plugin::registerClass(PluginAtivaassinaturaProfile::class, ['addtabon' => [Profile::class]]);
}

function plugin_version_ativaassinatura(): array
{
    return [
        'name'         => 'Ativa Assinatura',
        'version'      => PLUGIN_ATIVAASSINATURA_VERSION,
        'author'       => 'Ativa',
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ATIVAASSINATURA_MIN_GLPI,
                'max' => PLUGIN_ATIVAASSINATURA_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_ativaassinatura_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_ATIVAASSINATURA_MIN_GLPI, '<') || version_compare(GLPI_VERSION, PLUGIN_ATIVAASSINATURA_MAX_GLPI, '>=')) {
        echo 'Este plugin requer o GLPI >= ' . PLUGIN_ATIVAASSINATURA_MIN_GLPI . ' e < ' . PLUGIN_ATIVAASSINATURA_MAX_GLPI;
        return false;
    }
    return true;
}

function plugin_ativaassinatura_check_config(): bool
{
    return true;
}
