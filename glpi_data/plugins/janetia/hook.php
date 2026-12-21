<?php

declare(strict_types=1);

/** Instalacao: so registra os segredos; a pasta da CLI e criada na hora. */
function plugin_janetia_install(): bool
{
    plugin_janetia_register_secure_configs();
    return true;
}

/** Desinstalar nao apaga a CLI nem a conta conectada (files/_plugins/janetia). */
function plugin_janetia_uninstall(): bool
{
    return true;
}
