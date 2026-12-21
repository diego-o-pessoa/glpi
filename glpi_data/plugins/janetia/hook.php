<?php

declare(strict_types=1);

/** Instalacao: segredos e tabelas (conversas, memoria); a pasta da CLI e criada na hora. */
function plugin_janetia_install(): bool
{
    plugin_janetia_register_secure_configs();
    require_once PLUGIN_JANETIA_DIR . '/src/Schema.php';
    \GlpiPlugin\Janetia\Schema::ensure();
    return true;
}

/** Desinstalar nao apaga a CLI, a conta conectada, as conversas nem a memoria. */
function plugin_janetia_uninstall(): bool
{
    return true;
}
