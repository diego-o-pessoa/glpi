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

    /** Guardados criptografados pelo GLPI (secure config). */
    public const SECRETS = ['sql_password', 'client_secret'];

    public const DEFAULTS = [
        'domain'        => 'ativalocacao.com.br',
        'company'       => 'Ativa Locação',
        // Business Basic (a Microsoft devolve O365_BUSINESS_ESSENTIALS; os dois nomes valem)
        'skus'          => 'M365_BUSINESS_BASIC',
        // App proprio do Microsoft Graph (Entra); vazio = usa o do Ativa Workspace
        'tenant_id'     => '',
        'client_id'     => '',
        'client_secret' => '',
        // Banco do Protheus, como no .env do AutomateRegisterMS
        'sql_server'    => '',
        'sql_user'      => '',
        'sql_password'  => '',
        'sql_db'        => '',
        'sql_db_hml'    => '',
        // prod = DB_NAME, hml = DB_NAME_HML
        'sql_env'       => 'prod',
        'sp_site_id'    => '',
        'sp_drive_id'   => '',
        'sp_item_id'    => '',
        'sp_sheet'      => 'todos',
        // Filial do Protheus (RA_FILIAL, comeco) = filial da assinatura, uma por linha: 0101=1
        'branch_map'    => '',
        'force_change'  => '0',
        'no_account_roles' => 'Aux Operacional',
    ];

    public static function get(string $key): string
    {
        $values = Config::getConfigurationValues(self::CONTEXT, [$key]);
        $value = $values[$key] ?? null;
        if ($value === null || $value === '') {
            return (string) (self::DEFAULTS[$key] ?? '');
        }
        if (in_array($key, self::SECRETS, true)) {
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
        // Senha/segredo vazio no formulario = manter o atual
        foreach (self::SECRETS as $k) {
            if (($out[$k] ?? '') === '') {
                unset($out[$k]);
            }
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
        return self::get('sql_server') !== '' && self::database() !== '' && self::get('sql_user') !== '';
    }

    /** Banco em uso: DB_NAME (producao) ou DB_NAME_HML (homologacao). */
    public static function database(): string
    {
        return self::get('sql_env') === 'hml' ? self::get('sql_db_hml') : self::get('sql_db');
    }

    /**
     * DB_SERVER no formato do .env ("IP,PORTA\INSTANCIA", "IP\INSTANCIA,PORTA",
     * "IP,PORTA" ou "IP") para o Server= do driver: host\instancia,porta.
     */
    public static function sqlServer(): string
    {
        $raw = trim(self::get('sql_server'));
        if (preg_match('/^([^,\\\\]+)(?:,(\d+))?(?:\\\\([^,]+))?(?:,(\d+))?$/', $raw, $m)) {
            $port = ($m[2] ?? '') !== '' ? $m[2] : ($m[4] ?? '');
            $inst = $m[3] ?? '';
            return trim($m[1]) . ($inst !== '' ? '\\' . trim($inst) : '') . ($port !== '' ? ',' . $port : '');
        }
        return $raw;
    }

    /**
     * Linhas DB_SERVER=..., DB_USER=... coladas do .env viram os campos.
     *
     * @return array<string, string>
     */
    public static function parseEnv(string $text): array
    {
        $map = ['DB_SERVER' => 'sql_server', 'DB_USER' => 'sql_user', 'DB_PASSWORD' => 'sql_password', 'DB_NAME' => 'sql_db', 'DB_NAME_HML' => 'sql_db_hml',
            'TENANT_ID' => 'tenant_id', 'CLIENT_ID' => 'client_id', 'CLIENT_SECRET' => 'client_secret',
            'SP_SITE_ID' => 'sp_site_id', 'SP_DRIVE_ID' => 'sp_drive_id', 'SP_ITEM_ID' => 'sp_item_id', 'SP_SHEET_NAME' => 'sp_sheet'];
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m) && isset($map[$m[1]])) {
                $out[$map[$m[1]]] = trim($m[2], "\"'");
            }
        }
        return $out;
    }

    /** App do Graph: o proprio (se preenchido) senao o do Ativa Workspace. @return array{0: string, 1: string, 2: string, 3: string} tenant, client, segredo, origem */
    public static function graphApp(): array
    {
        if (self::get('tenant_id') !== '' && self::get('client_id') !== '' && self::get('client_secret') !== '') {
            return [self::get('tenant_id'), self::get('client_id'), self::get('client_secret'), 'own'];
        }
        $ws = \GlpiPlugin\Ativaworkspace\WorkspaceConfig::class;
        if (class_exists($ws) && $ws::graphConfigured()) {
            return [$ws::entraTenantId(), $ws::graphClientId(), $ws::graphClientSecret(), 'workspace'];
        }
        return ['', '', '', ''];
    }

    public static function sheetConfigured(): bool
    {
        return self::get('sp_site_id') !== '' && self::get('sp_drive_id') !== '' && self::get('sp_item_id') !== '';
    }

    /** Filial da assinatura pela filial do Protheus (prefixo mais longo que bate). */
    /** Cargos que nao recebem conta Microsoft (um por linha, parte do nome do cargo). @return list<string> */
    public static function noAccountRoles(): array
    {
        $out = [];
        foreach (preg_split('/\R/', self::get('no_account_roles')) ?: [] as $line) {
            $line = strtolower(Names::ascii(trim($line)));
            if ($line !== '') {
                $out[] = (string) preg_replace('/\s+/', ' ', $line);
            }
        }
        return $out;
    }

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
