<?php

declare(strict_types=1);

use GlpiPlugin\Ativaassinatura\Jobs;

/** Instalacao/atualizacao: tabela dos envios e direitos do perfil. Idempotente. */
function plugin_ativaassinatura_install(): bool
{
    require_once PLUGIN_ATIVAASSINATURA_DIR . '/inc/profile.class.php';
    require_once PLUGIN_ATIVAASSINATURA_DIR . '/src/Jobs.php';
    Jobs::ensureTable();
    PluginAtivaassinaturaProfile::installRights();
    return true;
}

function plugin_ativaassinatura_uninstall(): bool
{
    global $DB;
    require_once PLUGIN_ATIVAASSINATURA_DIR . '/inc/profile.class.php';
    PluginAtivaassinaturaProfile::uninstallRights();
    if ($DB->tableExists('glpi_plugin_ativaassinatura_jobs')) {
        $DB->doQuery('DROP TABLE `glpi_plugin_ativaassinatura_jobs`');
    }
    return true;
}
