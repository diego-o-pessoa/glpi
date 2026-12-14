<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use Config;
use GLPIKey;
use Session;
use Throwable;

/**
 * Configuracao do plugin (glpi_configs, contexto plugin:ativausuarios).
 * A senha do SQL Server do Protheus fica criptografada pelo GLPI (secure config).
 * O app do Microsoft Graph (tenant, client id e segredo) e o do Ativa Workspace.
 */
final class UsersConfig
{
    public const CONTEXT = 'plugin:ativausuarios';

    public const DEFAULTS = [
        'domain'        => 'ativalocacao.com.br',
        'company'       => 'Ativa Locação',
        // Business Basic (nomes que a Microsoft ja usou para a mesma licenca)
        'skus'          => 'O365_BUSINESS_ESSENTIALS,SPB,M365_BUSINESS_BASIC',
        'sql_host'      => '',
        'sql_port'      => '1433',
        'sql_db'        => '',
        'sql_user'      => '',
        'sql_password'  => '',
        'sp_site_id'    => '',
        'sp_drive_id'   => '',
        'sp_item_id'    => '',
        'sp_sheet'      => 'todos',
        // Filial do Protheus (RA_FILIAL, comeco) = filial da assinatura, uma por linha: 0101=1
        'branch_map'    => '',
        'force_change'  => '0',
    ];

    public static function get(string $key): string
    {
        $values = Config::getConfigurationValues(self::CONTEXT, [$key]);
        $value = $values[$key] ?? null;
        if ($value === null || $value === '') {
            return (string) (self::DEFAULTS[$key] ?? '');
        }
        if ($key === 'sql_password') {
            try {
                return (string) (new GLPIKey())->decrypt((string) $value);
            } catch (Throwable) {
                return '';
            }
        }
        return (string) $value;
    }

    /** @param array<string, string> $values */
    public static function set(array $values): void
    {
        $out = [];
        foreach ($values as $k => $v) {
            if (array_key_exists($k, self::DEFAULTS)) {
                $out[$k] = trim((string) $v);
            }
        }
        // Senha vazia no formulario = manter a atual
        if (($out['sql_password'] ?? '') === '') {
            unset($out['sql_password']);
        }
        if ($out !== []) {
            Config::setConfigurationValues(self::CONTEXT, $out);
        }
    }

    public static function domain(): string
    {
        return strtolower(trim(self::get('domain'), " @\t"));
    }

    /** @return list<string> */
    public static function skus(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtoupper(self::get('skus'))))));
    }

    public static function protheusConfigured(): bool
    {
        return self::get('sql_host') !== '' && self::get('sql_db') !== '' && self::get('sql_user') !== '';
    }

    public static function sheetConfigured(): bool
    {
        return self::get('sp_site_id') !== '' && self::get('sp_drive_id') !== '' && self::get('sp_item_id') !== '';
    }

    /** Filial da assinatura pela filial do Protheus (prefixo mais longo que bate). */
    public static function branchFromProtheus(string $filial): string
    {
        $best = '';
        $len = 0;
        foreach (preg_split('/\R/', self::get('branch_map')) ?: [] as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$prefix, $branch] = array_map('trim', explode('=', $line, 2));
            if ($prefix !== '' && str_starts_with(trim($filial), $prefix) && strlen($prefix) > $len) {
                $best = $branch;
                $len = strlen($prefix);
            }
        }
        return $best;
    }

    /** T.I. (setor das melhorias e gestores) ou quem configura o GLPI. */
    public static function canUse(): bool
    {
        if ((bool) Session::haveRight('config', UPDATE)) {
            return true;
        }
        return class_exists(\GlpiPlugin\Ativacentral\Vault::class) && \GlpiPlugin\Ativacentral\Vault::isTI();
    }

    public static function canConfigure(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    public static function url(string $page): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/ativausuarios/front/' . $page;
    }
}
