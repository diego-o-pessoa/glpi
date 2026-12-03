<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Toolbox;

/**
 * Categorias dos chamados (categoria > subcategoria, arvore nativa do GLPI)
 * e Modulo do Protheus guardado por chamado.
 *
 * Na primeira vez (marcador em Config) apaga as categorias antigas
 * ("Departamento - Tipo") e cria a lista abaixo.
 */
final class TicketCategories
{
    public const MODULE_TABLE = 'glpi_plugin_ativacentral_ticketmodules';
    public const PROTHEUS = 'Protheus';
    private const MARK = 'ticket_categories_v1';

    /** Categoria => [icone Font Awesome, icone Tabler, subcategorias] */
    public const CATEGORIES = [
        'Protheus'          => ['fa-cubes', 'ti-box', ['Acessos e Senhas', 'Dúvidas', 'Erro Operacional', 'Erro Sistema', 'Nova Funcionalidade']],
        'Dados / BI'        => ['fa-chart-pie', 'ti-chart-pie', ['Acessos e Senhas', 'Novo']],
        'Software Diversos' => ['fa-laptop-code', 'ti-device-laptop', ['E-mail', 'Microsoft 365', 'VPN', 'GLPI', 'Outros']],
        'Infraestrutura'    => ['fa-server', 'ti-server', ['Computador e Notebook', 'Impressoras', 'Internet e Wifi', 'Periféricos (Fone, Mouse, etc)', 'Redes e Servidores', 'Telefonia']],
        'Administrativo'    => ['fa-briefcase', 'ti-briefcase', ['Compras', 'Onboarding de Colaborador']],
    ];

    /** Tipo de chamado definido pela subcategoria: categoria => [subcategoria => tipo]. */
    public const KIND_BY_SUB = [
        'Protheus'       => ['Acessos e Senhas' => 'service', 'Dúvidas' => 'service', 'Erro Operacional' => 'service', 'Erro Sistema' => 'incident', 'Nova Funcionalidade' => 'improvement'],
        'Dados / BI'     => ['Acessos e Senhas' => 'service', 'Novo' => 'improvement'],
        'Administrativo' => ['Onboarding de Colaborador' => 'service', 'Compras' => 'service'],
    ];

    /** Tipo fixo da subcategoria ('' = livre). */
    public static function kindFor(int $categoryId): string
    {
        [$cat, $sub] = self::split($categoryId);
        foreach (self::KIND_BY_SUB[$cat] ?? [] as $name => $kind) {
            if (mb_strtolower($name) === mb_strtolower($sub)) {
                return $kind;
            }
        }
        return '';
    }

    /** id da subcategoria => tipo, para as telas trocarem o tipo sozinhas. */
    public static function kindMap(): array
    {
        $out = [];
        foreach (self::tree() as $items) {
            foreach ($items as $it) {
                $k = self::kindFor($it['id']);
                if ($k !== '') {
                    $out[$it['id']] = $k;
                }
            }
        }
        return $out;
    }

    /** Tipos que aparecem para escolher (sem Projeto). */
    public static function kindOptions(): array
    {
        $out = [];
        foreach (Statuses::KINDS as $key => [$label]) {
            if ($key !== 'project') {
                $out[$key] = $label;
            }
        }
        return $out;
    }

    public const MODULES = [
        'Outros', 'Ativo Fixo', 'Compras', 'Estoque / Custos', 'Faturamento', 'Financeiro',
        'Gestão de Pessoal', 'Fiscal', 'Plan. Contr. Produção', 'Call Center',
        'Contabilidade Gerencial', 'PCO', 'Rental', 'Manutenção de Ativos',
    ];

    /** Nome do modulo sem o numero do Protheus na frente ("05-Faturamento" -> "Faturamento"). */
    public static function moduleName(string $module): string
    {
        return trim((string) preg_replace('/^\s*\d+\s*-\s*/u', '', $module));
    }

    /** Uma vez: tira o numero dos modulos ja gravados (chamados e melhorias). */
    public static function stripModuleNumbers(): void
    {
        global $DB;
        $mark = 'module_names_v1';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark])) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        foreach ([self::MODULE_TABLE, 'glpi_plugin_ativacentral_improvements'] as $table) {
            try {
                if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'module')) {
                    continue;
                }
                $key = $table === self::MODULE_TABLE ? 'tickets_id' : 'id';
                foreach ($DB->request(['SELECT' => [$key, 'module'], 'FROM' => $table, 'WHERE' => ['module' => ['<>', '']]]) as $r) {
                    $name = self::moduleName((string) $r['module']);
                    if ($name !== (string) $r['module']) {
                        $DB->update($table, ['module' => $name], [$key => (int) $r[$key]]);
                    }
                }
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Modulos sem numero (' . $table . '): ' . $e->getMessage() . "\n");
            }
        }
    }

    /** Troca as categorias antigas pelas novas (uma vez so). */
    public static function ensure(): void
    {
        global $DB;
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        self::ensureModuleTable();
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [self::MARK]);
        if (!empty($cfg[self::MARK])) {
            return;
        }
        try {
            // Marca antes: duas paginas ao mesmo tempo nao recriam a lista.
            \Config::setConfigurationValues('plugin:ativacentral', [self::MARK => date('Y-m-d H:i:s')]);
            $DB->doQuery('DELETE FROM `glpi_itilcategories`');
            foreach (['glpi_tickets', 'glpi_problems', 'glpi_changes'] as $table) {
                if ($DB->tableExists($table)) {
                    $DB->update($table, ['itilcategories_id' => 0], ['itilcategories_id' => ['>', 0]]);
                }
            }
            foreach (self::CATEGORIES as $name => [, , $subs]) {
                $cat = new \ITILCategory();
                $parent = (int) $cat->add(self::fields($name, 0));
                if ($parent <= 0) {
                    continue;
                }
                foreach ($subs as $sub) {
                    (new \ITILCategory())->add(self::fields($sub, $parent));
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Categorias de chamado: ' . $e->getMessage() . "\n");
        }
    }

    private static function fields(string $name, int $parent): array
    {
        return [
            'name'               => $name,
            'itilcategories_id'  => $parent,
            'entities_id'        => 0,
            'is_recursive'       => 1,
            'is_helpdeskvisible' => 1,
            'is_incident'        => 1,
            'is_request'         => 1,
            'is_problem'         => 1,
            'is_change'          => 1,
        ];
    }

    private static function ensureModuleTable(): void
    {
        global $DB;
        if (!$DB->tableExists(self::MODULE_TABLE)) {
            $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::MODULE_TABLE . "` (
                `tickets_id` int unsigned NOT NULL,
                `module` varchar(100) NOT NULL DEFAULT '',
                PRIMARY KEY (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    /**
     * Categoria => subcategorias, na ordem da lista.
     *
     * @return array<string, list<array{id: int, name: string}>>
     */
    public static function tree(): array
    {
        global $DB;
        self::ensure();
        $parents = [];
        $tree = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'itilcategories_id'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['is_helpdeskvisible' => 1], 'ORDER' => 'id ASC']) as $r) {
            if ((int) $r['itilcategories_id'] === 0) {
                $parents[(int) $r['id']] = (string) $r['name'];
                $tree[(string) $r['name']] ??= [];
            }
        }
        foreach ($DB->request(['SELECT' => ['id', 'name', 'itilcategories_id'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['is_helpdeskvisible' => 1, 'itilcategories_id' => ['>', 0]], 'ORDER' => 'id ASC']) as $r) {
            $p = $parents[(int) $r['itilcategories_id']] ?? null;
            if ($p !== null) {
                $tree[$p][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
            }
        }
        // Categoria sem subcategoria nao da para escolher
        return array_filter($tree, static fn (array $items): bool => $items !== []);
    }

    /** Lista para os blocos: nome, icones e subcategorias. */
    public static function tiles(): array
    {
        $out = [];
        foreach (self::tree() as $name => $items) {
            $meta = self::CATEGORIES[$name] ?? ['fa-folder', 'ti-folder', []];
            $out[] = ['name' => $name, 'fa' => $meta[0], 'ti' => $meta[1], 'items' => $items, 'protheus' => $name === self::PROTHEUS];
        }
        return $out;
    }

    /** [categoria, subcategoria] de uma subcategoria escolhida. */
    public static function split(int $categoryId): array
    {
        foreach (self::tree() as $name => $items) {
            foreach ($items as $it) {
                if ($it['id'] === $categoryId) {
                    return [$name, $it['name']];
                }
            }
        }
        if ($categoryId > 0) {
            $name = (string) \Dropdown::getDropdownName('glpi_itilcategories', $categoryId);
            return ['', $name !== '&nbsp;' ? $name : ''];
        }
        return ['', ''];
    }

    /** id da subcategoria pelo nome (0 se nao existir). */
    public static function idOf(string $category, string $sub): int
    {
        foreach (self::tree()[$category] ?? [] as $it) {
            if (mb_strtolower($it['name']) === mb_strtolower($sub)) {
                return $it['id'];
            }
        }
        return 0;
    }

    public static function isProtheus(int $categoryId): bool
    {
        return self::split($categoryId)[0] === self::PROTHEUS;
    }

    public static function module(int $ticketId): string
    {
        global $DB;
        self::ensureModuleTable();
        $row = $DB->request(['FROM' => self::MODULE_TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current();
        return $row ? (string) $row['module'] : '';
    }

    /**
     * Grava o modulo (so vale para Protheus; nas outras categorias apaga).
     *
     * @throws \InvalidArgumentException modulo faltando no Protheus
     */
    public static function saveModule(int $ticketId, int $categoryId, string $module, bool $required = true): void
    {
        global $DB;
        self::ensureModuleTable();
        $module = trim($module);
        if (!self::isProtheus($categoryId) || !in_array($module, self::MODULES, true)) {
            if ($required && self::isProtheus($categoryId)) {
                throw new \InvalidArgumentException('Escolha o módulo do Protheus.');
            }
            $DB->delete(self::MODULE_TABLE, ['tickets_id' => $ticketId]);
            return;
        }
        $DB->updateOrInsert(self::MODULE_TABLE, ['module' => $module], ['tickets_id' => $ticketId]);
    }

    /** Valida antes de abrir o chamado. */
    public static function check(int $categoryId, string $module): void
    {
        if (self::split($categoryId)[1] === '') {
            throw new \InvalidArgumentException('Escolha a categoria e a subcategoria.');
        }
    }
}
