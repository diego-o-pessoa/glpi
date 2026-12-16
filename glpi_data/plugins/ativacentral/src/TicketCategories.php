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
        'Protheus'          => ['fa-cubes', 'ti-box', ['Acessos e Senhas', 'Dúvidas', 'Erro Operacional', 'Erro Sistema', 'Melhorias']],
        'Infraestrutura'    => ['fa-server', 'ti-server', ['Computador e Notebook', 'Impressoras', 'Internet e Wifi', 'Periféricos', 'Telefonia']],
        'Dados / BI'        => ['fa-chart-pie', 'ti-chart-pie', ['Acessos e Senhas', 'Melhorias', 'Novo']],
        'Software Diversos' => ['fa-laptop-code', 'ti-device-laptop', ['E-mail', 'Microsoft 365', 'VPN', 'Outros']],
        'Administrativo'    => ['fa-briefcase', 'ti-briefcase', ['Onboarding de Colaborador', 'Solicitar certificado', 'Compras', 'Assinatura de e-mail']],
    ];

    /** Visao Geral do Self-Service: cor da categoria e [icone, descricao] de cada subcategoria. */
    public const CATEGORY_COLORS = [
        'Protheus' => '#1e3a8a', 'Infraestrutura' => '#c2410c', 'Dados / BI' => '#7c3aed',
        'Software Diversos' => '#0f766e', 'Administrativo' => '#15803d',
    ];
    public const SUB_INFO = [
        'Protheus' => [
            'Acessos e Senhas' => ['fa-solid fa-key', 'Senha, liberar rotina ou filial, copiar perfil.'],
            'Dúvidas'          => ['fa-solid fa-circle-question', 'Como fazer algo no sistema.'],
            'Erro Operacional' => ['fa-solid fa-triangle-exclamation', 'Erro de digitação, fez o processo incorreto e outros.'],
            'Erro Sistema'     => ['fa-solid fa-bug', 'Travou, lento ou erro em tela.'],
            'Melhorias'        => ['fa-solid fa-wand-magic-sparkles', 'Relatório, campo ou automação nova.'],
        ],
        'Infraestrutura' => [
            'Computador e Notebook' => ['fa-solid fa-laptop', 'Não liga, lento ou tela azul.'],
            'Impressoras'           => ['fa-solid fa-print', 'Não imprime, toner, atolamento ou scanner.'],
            'Internet e Wifi'       => ['fa-solid fa-wifi', 'Sem conexão, lenta ou caindo.'],
            'Periféricos'           => ['fa-solid fa-keyboard', 'Fone, mouse, teclado, monitor com defeito.'],
            'Redes e Servidores'    => ['fa-solid fa-network-wired', 'Pasta de rede, recuperar arquivo, servidor fora.'],
            'Telefonia'             => ['fa-solid fa-phone', 'Ramal, celular corporativo, perda ou roubo.'],
        ],
        'Dados / BI' => [
            'Acessos e Senhas' => ['fa-solid fa-user-lock', 'Acesso a um painel existente.'],
            'Melhorias'        => ['fa-solid fa-sliders', 'Ajustar indicador, filtro ou número de um painel.'],
            'Novo'             => ['fa-solid fa-chart-column', 'Painel novo.'],
        ],
        'Software Diversos' => [
            'E-mail'        => ['fa-solid fa-envelope', 'Caixa compartilhada, grupo, assinatura ou e-mail suspeito.'],
            'Microsoft 365' => ['fa-brands fa-microsoft', 'Teams, OneDrive, SharePoint, Ferramentas Office.'],
            'VPN'           => ['fa-solid fa-shield-halved', 'Não conecta ou liberar acesso.'],
            'Outros'        => ['fa-solid fa-puzzle-piece', 'Instalar ou corrigir um software fora da lista.'],
        ],
        'Administrativo' => [
            'Onboarding de Colaborador' => ['fa-solid fa-user-plus', 'Acessos e equipamentos para quem está chegando.'],
            'Solicitar certificado'     => ['fa-solid fa-certificate', 'Certificado digital na sua máquina.'],
            'Compras'                   => ['fa-solid fa-cart-shopping', 'Equipamento ou licença.'],
            'Assinatura de e-mail'      => ['fa-solid fa-signature', 'Novo cargo na assinatura de uma ou mais pessoas.'],
        ],
    ];

    /** v3: Infraestrutura > Redes e Servidores sai das telas (continua nos chamados antigos). */
    private static function hideV3(): void
    {
        global $DB;
        \Config::setConfigurationValues('plugin:ativacentral', ['ticket_categories_v3' => date('Y-m-d H:i:s')]);
        try {
            $parent = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['name' => 'Infraestrutura', 'itilcategories_id' => 0], 'LIMIT' => 1])->current();
            if ($parent) {
                foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['name' => 'Redes e Servidores', 'itilcategories_id' => (int) $parent['id']]]) as $r) {
                    (new \ITILCategory())->update(['id' => (int) $r['id'], 'is_helpdeskvisible' => 0]);
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Categorias de chamado v3: ' . $e->getMessage() . "\n");
        }
    }

    /** Lista v2: subcategorias renomeadas e as que saem das telas (continuam nos chamados antigos). */
    private const MARK_V2 = 'ticket_categories_v2';
    private const RENAMES = [
        'Protheus'       => ['Nova Funcionalidade' => 'Melhorias'],
        'Infraestrutura' => ['Periféricos (Fone, Mouse, etc)' => 'Periféricos'],
    ];
    private const HIDDEN = ['Software Diversos' => ['GLPI']];

    /** Tipo de chamado definido pela subcategoria: categoria => [subcategoria => tipo]. */
    public const KIND_BY_SUB = [
        'Protheus'       => ['Acessos e Senhas' => 'service', 'Dúvidas' => 'service', 'Erro Operacional' => 'service', 'Erro Sistema' => 'incident', 'Melhorias' => 'improvement'],
        'Dados / BI'     => ['Acessos e Senhas' => 'service', 'Melhorias' => 'improvement', 'Novo' => 'project'],
        'Administrativo' => ['Onboarding de Colaborador' => 'service', 'Solicitar certificado' => 'service', 'Compras' => 'service', 'Assinatura de e-mail' => 'service'],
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
        '00-Outros', '01-Ativo Fixo', '02-Compras', '04-Estoque / Custos', '05-Faturamento', '06-Financeiro',
        '07-Gestão de Pessoal', '09-Fiscal', '10-Plan. Contr. Produção', '13-Call Center', '16-Ponto Eletrônico',
        '34-Contabilidade Gerencial', '57-PCO', '94-Rental', '95-Manutenção de Ativos',
    ];

    /**
     * Nome do modulo com o numero do Protheus na frente, como na lista
     * ("Faturamento" ou "5 - faturamento" -> "05-Faturamento"). Fora da lista
     * volta o texto como veio.
     */
    public static function moduleName(string $module): string
    {
        $plain = static fn (string $v): string => mb_strtolower(trim((string) preg_replace('/^\s*\d+\s*-\s*/u', '', $v)));
        $want = $plain($module);
        if ($want === '') {
            return trim($module);
        }
        foreach (self::MODULES as $m) {
            if ($plain($m) === $want) {
                return $m;
            }
        }
        return trim($module);
    }

    /** Uma vez: poe o numero nos modulos ja gravados (chamados, melhorias e aprovadores). */
    public static function numberModules(): void
    {
        global $DB;
        $mark = 'module_names_v2';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark])) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        $tables = [self::MODULE_TABLE => 'tickets_id', 'glpi_plugin_ativacentral_improvements' => 'id', Managers::MODULE_TABLE => 'id'];
        foreach ($tables as $table => $key) {
            try {
                if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'module')) {
                    continue;
                }
                foreach ($DB->request(['SELECT' => [$key, 'module'], 'FROM' => $table, 'WHERE' => ['module' => ['<>', '']]]) as $r) {
                    $name = self::moduleName((string) $r['module']);
                    if ($name === (string) $r['module']) {
                        continue;
                    }
                    try {
                        $DB->update($table, ['module' => $name], [$key => (int) $r[$key]]);
                    } catch (\Throwable $e) {
                        // aprovador ja cadastrado no modulo com numero: a linha antiga sobra
                        if ($table === Managers::MODULE_TABLE) {
                            $DB->delete($table, [$key => (int) $r[$key]]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Modulos com numero (' . $table . '): ' . $e->getMessage() . "\n");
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
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [self::MARK, self::MARK_V2, 'cert_ticket_category_v1', 'ticket_categories_v3', 'ticket_categories_v4']);
        if (!empty($cfg[self::MARK])) {
            // v4: Administrativo > Assinatura de e-mail (o upgradeV2 cria as que faltam)
            if (!empty($cfg[self::MARK_V2]) && empty($cfg['ticket_categories_v4'])) {
                \Config::setConfigurationValues('plugin:ativacentral', ['ticket_categories_v4' => date('Y-m-d H:i:s')]);
                self::upgradeV2();
            }
            if (empty($cfg[self::MARK_V2])) {
                self::upgradeV2();
            }
            if (empty($cfg['cert_ticket_category_v1'])) {
                self::fixCertTickets();
            }
            if (empty($cfg['ticket_categories_v3'])) {
                self::hideV3();
            }
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [self::MARK_V2 => date('Y-m-d H:i:s'), 'ticket_categories_v4' => date('Y-m-d H:i:s')]);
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

    /** Uma vez: chamados de instalacao de certificado ja abertos sem categoria. */
    private static function fixCertTickets(): void
    {
        global $DB;
        $mark = 'cert_ticket_category_v1';
        $id = self::idOf('Administrativo', 'Solicitar certificado');
        if ($id <= 0) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            $DB->update('glpi_tickets', ['itilcategories_id' => $id], ['itilcategories_id' => 0, 'name' => ['LIKE', 'Instalar certificado digital:%']]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Categoria dos chamados de certificado: ' . $e->getMessage() . "\n");
        }
    }

    /** Uma vez: renomeia, cria as que faltam e esconde as que sairam da lista. */
    private static function upgradeV2(): void
    {
        global $DB;
        \Config::setConfigurationValues('plugin:ativacentral', [self::MARK_V2 => date('Y-m-d H:i:s')]);
        try {
            foreach (self::CATEGORIES as $name => [, , $subs]) {
                $parent = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['name' => $name, 'itilcategories_id' => 0], 'LIMIT' => 1])->current();
                $parentId = $parent ? (int) $parent['id'] : (int) (new \ITILCategory())->add(self::fields($name, 0));
                if ($parentId <= 0) {
                    continue;
                }
                $have = [];
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['itilcategories_id' => $parentId]]) as $r) {
                    $have[(string) $r['name']] = (int) $r['id'];
                }
                foreach (self::RENAMES[$name] ?? [] as $old => $new) {
                    if (isset($have[$old]) && !isset($have[$new])) {
                        (new \ITILCategory())->update(['id' => $have[$old], 'name' => $new]);
                        $have[$new] = $have[$old];
                        unset($have[$old]);
                    }
                }
                foreach ($subs as $sub) {
                    if (!isset($have[$sub])) {
                        (new \ITILCategory())->add(self::fields($sub, $parentId));
                    }
                }
                foreach (self::HIDDEN[$name] ?? [] as $sub) {
                    if (isset($have[$sub])) {
                        (new \ITILCategory())->update(['id' => $have[$sub], 'is_helpdeskvisible' => 0]);
                    }
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Categorias de chamado v2: ' . $e->getMessage() . "\n");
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
