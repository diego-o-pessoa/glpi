<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Barra lateral do Ativa Central.
 *
 * O GLPI desenha a barra a partir de um array de menus; cada plugin pode
 * devolver outro array pelo gancho "redefine_menus". Aqui entram, na frente,
 * as entradas novas (links diretos, sem lista suspensa) agrupadas em secoes.
 *
 * Os menus originais do GLPI continuam no array, sem mexer no conteudo: e
 * deles que saem a trilha de navegacao, os botoes "Adicionar/Pesquisar" do
 * topo e a busca "Encontrar menu". Na barra eles ficam escondidos pelo CSS.
 */
final class Nav
{
    /** Secoes nativas do GLPI (e chaves internas que nao viram item extra). */
    private const CORE = ['assets', 'helpdesk', 'management', 'tools', 'plugins', 'admin', 'config', 'preference', 'ac_project_native', 'ac_supplier_native', 'ac_contact_native', 'ac_contract_native', 'ac_document_native', 'ac_certificate_native'];

    /** Marcador (classe do icone) das linhas que sao titulo de secao. */
    public const SECTION_ICON = 'ac-section';

    /** Onde cada solucao Ativa entra no menu e com que nome (pela funcao). */
    private const SOLUTION_PLACES = [
        'ativaprint'     => ['assets', 'Impressoras'],
        'ativaremote'    => ['access', 'Acesso remoto'],
        'ativaguardian'  => ['monitor', 'Saúde das máquinas'],
        'ativarede'      => ['monitor', 'Mapa da rede'],
        'ativaramal'     => ['monitor', 'Ramais'],
        'ativaworkspace' => ['stations', 'Workspace'],
        'ativaupdater'   => ['stations', 'Atualizações'],
        'ativawallpaper' => ['stations', 'Papel de parede'],
    ];

    /** Icones das solucoes Ativa (pela chave do plugin). */
    private const SOLUTION_ICONS = [
        'ativaguardian'  => 'ti ti-shield-check',
        'ativaramal'     => 'ti ti-phone',
        'ativarede'      => 'ti ti-network',
        'ativaprint'     => 'ti ti-printer',
        'ativaremote'    => 'ti ti-screen-share',
        'ativaupdater'   => 'ti ti-refresh',
        'ativawallpaper' => 'ti ti-photo',
        'ativaworkspace' => 'ti ti-layout-grid',
    ];

    public static function homeUrl(): string
    {
        return '/plugins/ativacentral/front/home.php';
    }

    public static function projectsUrl(): string
    {
        return '/plugins/ativacentral/front/projects.php';
    }

    public static function hubUrl(string $key): string
    {
        return '/plugins/ativacentral/front/hub.php?s=' . rawurlencode($key);
    }

    /**
     * @param array<string, mixed> $menu menus do GLPI (ja com os dos plugins)
     * @return array<string, mixed>
     */
    public static function build(array $menu): array
    {
        $out = [];
        // Item principal, acima das secoes: quem so tem paineis (ex.: Ativa - Gestor) nao ve.
        if (!Shell::panelOnly()) {
            $out['ac_home'] = self::link('Visão geral', 'ti ti-layout-dashboard', self::homeUrl());
        }

        // Secoes pela funcao (Atendimento, Ativos, Acessos estrategicos, Parceiros,
        // Monitoramento, Estacoes, Administracao). Cada uma so aparece se o perfil
        // tiver algo nela; o JS deixa abrir/fechar pelo titulo.
        $attend = [];
        // Tudo o que esta pendente para a pessoa: tarefas de projeto, chamados e melhorias
        if (MyWork::canView()) {
            $attend['ac_my_tasks'] = self::link('Minhas tarefas', 'ti ti-checklist', '/plugins/ativacentral/front/my_tasks.php');
        }
        $assets = [];
        $access = [];
        $partners = [];
        $monitor = [];
        $stations = [];
        $system = [];

        // --- Atendimento
        if (self::hasOwnPages($menu['helpdesk'] ?? null)) {
            // Mesmo titulo na secao original: e por ele que o GLPI marca o
            // item ativo e monta a trilha de navegacao.
            $menu['helpdesk']['title'] = 'Chamados';
            $menu['helpdesk']['default'] = '/plugins/ativacentral/front/tickets.php';
            $attend['ac_helpdesk'] = self::link('Chamados', 'ti ti-ticket', '/plugins/ativacentral/front/tickets.php');
            // Melhorias: chamados do tipo Melhoria aprovados pelo gestor.
            $attend['ac_improvements'] = self::link('Melhorias', 'ti ti-bulb', '/plugins/ativacentral/front/improvements.php');
        }
        if (isset($menu['tools']['content']['project']['page'])) {
            $project = $menu['tools']['content']['project'];
            $attend['ac_project'] = self::link(
                'Projetos',
                (string) ($project['icon'] ?? '') ?: 'ti ti-layout-kanban',
                self::projectsUrl()
            );
            // Remove "Projetos" de "Ferramentas" na navegacao e na busca interna.
            unset($menu['tools']['content']['project']);
            $project['page'] = self::projectsUrl();
            $menu['ac_project_native'] = [
                'title'   => 'Projetos',
                'default' => self::projectsUrl(),
                'icon'    => (string) ($project['icon'] ?? '') ?: 'ti ti-layout-kanban',
                'content' => ['project' => $project],
            ];
        }
        if (self::hasOwnPages($menu['tools'] ?? null, ['project'])) {
            // Relatorios = tela com os cards Entregas no prazo e Pendencias
            // (Pendencias saiu do menu Atendimento e fica so dentro de Relatorios)
            if (DeliveryReport::canProjects() || DeliveryReport::canImprovements() || AgentLoad::canView() || Performance::canView()) {
                $menu['tools']['default'] = self::hubUrl('reports');
                $attend['ac_tools'] = self::link('Relatórios', 'ti ti-chart-bar', self::hubUrl('reports'));
            }
            if (isset($menu['tools']['content']['knowbaseitem']['page'])) {
                $attend['ac_kb'] = self::link('Base de conhecimento', 'ti ti-book', KnowledgeBase::url());
            }
        }
        // Janet IA (botoes; o chat so se ligado na configuracao dela) com o plugin ativo; sem ele, a Janet antiga, sem IA
        $janetIa = \Plugin::isPluginActive('janetia') && class_exists(\GlpiPlugin\Janetia\JanetConfig::class)
            && \GlpiPlugin\Janetia\JanetConfig::canUse();
        if ($janetIa) {
            $attend['ac_janetia_chat'] = self::link('Janet IA', 'ti ti-sparkles', '/plugins/janetia/front/' . (\GlpiPlugin\Janetia\JanetConfig::chat() ? 'chat.php' : 'report.php'));
        } elseif (Janet::canUse()) {
            $attend['ac_janet'] = self::link('Janet (teste)', 'ti ti-sparkles', Janet::url());
        }

        // --- Ativos
        $assetsHub = null;
        if (self::hasOwnPages($menu['assets'] ?? null)) {
            $menu['assets']['default'] = self::hubUrl('assets');
            if (isset($menu['assets']['content']['computer']['page'])) {
                $assets['ac_computers'] = self::link('Computadores', 'ti ti-device-desktop', ComputersList::url());
                // Nas telas de computador, o item ativo e "Computadores".
                if (self::onComputerPages()) {
                    $menu['assets']['title'] = 'Computadores';
                    $menu['assets']['default'] = ComputersList::url();
                }
            }
            $assetsHub = self::link('Todos os ativos', 'ti ti-package', self::hubUrl('assets'));
        }
        if (\Phone::canView() || \Line::canView()) {
            // Telefonia: telefones, chips e linhas numa tela so
            $assets['ac_telephony'] = self::link('Telefonia', 'ti ti-device-mobile', Telephony::url());
        }

        // --- Acessos estrategicos: cofre (senhas criptografadas) primeiro
        if (Vault::canView()) {
            $access['ac_vault'] = self::link('Cofre de acessos', 'ti ti-key', Vault::url());
        }
        // Ativa Assinatura: assinatura de e-mail aplicada pelo RH (permissao propria no Perfil)
        if (\Plugin::isPluginActive('ativaassinatura') && \Session::haveRight('plugin_ativaassinatura', READ)) {
            $access['ac_signatures'] = self::link('Assinaturas de e-mail', 'ti ti-signature', '/plugins/ativaassinatura/front/signatures.php');
        }

        // --- Parceiros: fornecedores (sai de "Gerencia" para nao duplicar).
        if (isset($menu['management']['content']['supplier']['page'])) {
            $supplier = $menu['management']['content']['supplier'];
            $partners['ac_supplier'] = self::link('Fornecedores', 'ti ti-building-store', SupplierPage::listUrl());
            unset($menu['management']['content']['supplier']);
            $supplier['page'] = SupplierPage::listUrl();
            $menu['ac_supplier_native'] = [
                'title'   => 'Fornecedores',
                'default' => SupplierPage::listUrl(),
                'icon'    => 'ti ti-building-store',
                'content' => ['supplier' => $supplier],
            ];
        }
        foreach (['contact' => ['ac_contact', 'Contatos', 'ti ti-address-book', PartnersLists::contactsUrl()], 'contract' => ['ac_contract', 'Contratos', 'ti ti-file-certificate', PartnersLists::contractsUrl()], 'certificate' => ['ac_certificate', 'Certificados', 'ti ti-certificate', Certificates::listUrl()], 'document' => ['ac_document', 'Documentos', 'ti ti-files', DocumentsLibrary::url()]] as $item => [$key, $title, $icon, $url]) {
            if (!isset($menu['management']['content'][$item]['page'])) {
                continue;
            }
            $native = $menu['management']['content'][$item];
            // Certificados vao para Acessos estrategicos
            if ($item === 'certificate') {
                $access[$key] = self::link($title, $icon, $url);
            } else {
                $partners[$key] = self::link($title, $icon, $url);
            }
            unset($menu['management']['content'][$item]);
            $native['page'] = $url;
            $menu[$key . '_native'] = ['title' => $title, 'default' => $url, 'icon' => $icon, 'content' => [$item => $native]];
        }

        // --- Solucoes Ativa: cada uma na secao da sua funcao, com nome pela funcao.
        $others = [];
        $solutions = [];
        foreach ($menu as $key => $sector) {
            if (!is_array($sector) || in_array($key, self::CORE, true) || !self::hasPages($sector)) {
                continue;
            }
            $pages = self::pages($sector);
            $url = count($pages) === 1 ? (string) reset($pages)['page'] : self::hubUrl((string) $key);
            $entry = [
                'title' => (string) ($sector['title'] ?? $key),
                'icon'  => self::SOLUTION_ICONS[$key] ?? (string) ($sector['icon'] ?? 'ti ti-apps'),
                'url'   => $url,
            ];
            $menu[$key]['default'] = $url;
            if (self::isAtiva((string) $key, $entry['title'])) {
                $solutions[(string) $key] = $entry;
            } else {
                $others['ac_plg_' . $key] = $entry;
            }
        }
        foreach (self::embeddedSolutions($menu) as $key => $entry) {
            $solutions[self::pluginOf((string) $key)] = $entry;
        }
        foreach ($solutions as $plugin => $entry) {
            [$where, $title] = self::SOLUTION_PLACES[$plugin] ?? ['system', $entry['title']];
            $link = self::link($title, $entry['icon'], $entry['url']);
            $id = 'ac_sol_' . $plugin;
            match ($where) {
                'assets'   => $assets[$id] = $link,
                'access'   => $access[$id] = $link,
                'monitor'  => $monitor[$id] = $link,
                'stations' => $stations[$id] = $link,
                default    => $system[$id] = $link,
            };
        }
        if ($assetsHub !== null) {
            $assets['ac_assets'] = $assetsHub;
        }

        // --- Administracao
        if (self::hasOwnPages($menu['admin'] ?? null)) {
            $menu['admin']['title'] = 'Usuários e equipes';
            $menu['admin']['default'] = self::hubUrl('admin');
            $system = ['ac_admin' => self::link('Usuários e equipes', 'ti ti-users', self::hubUrl('admin'))] + $system;
        }
        if (\Session::haveRightsOr('group', [READ, UPDATE])) {
            $system['ac_managers'] = self::link('Gestores', 'ti ti-user-star', Managers::url());
        }
        // Ativa Usuarios: contas Microsoft 365 e assinaturas (so o T.I.)
        if (\Plugin::isPluginActive('ativausuarios') && class_exists(\GlpiPlugin\Ativausuarios\UsersConfig::class) && \GlpiPlugin\Ativausuarios\UsersConfig::canUse()) {
            $system['ac_m365'] = self::link('Contas Microsoft', 'ti ti-brand-office', '/plugins/ativausuarios/front/accounts.php');
        }
        // Janet IA: CLI do Claude, conta, modelo e esforco (quem configura o GLPI)
        if (\Plugin::isPluginActive('janetia') && \Session::haveRight('config', UPDATE)) {
            $system['ac_janetia'] = self::link('Configurar Janet IA', 'ti ti-settings-automation', '/plugins/janetia/front/config.php');
        }
        if (\State::canView()) {
            $system['ac_registers'] = self::link('Cadastros', 'ti ti-clipboard-list', self::hubUrl('registers'));
        }
        if (self::hasOwnPages($menu['management'] ?? null)) {
            $menu['management']['default'] = self::hubUrl('management');
            $system['ac_management'] = self::link((string) ($menu['management']['title'] ?? 'Gerência'), 'ti ti-wallet', self::hubUrl('management'));
        }
        foreach ($others as $key => $entry) {
            $system[$key] = self::link($entry['title'], $entry['icon'], $entry['url']);
        }
        if (self::hasOwnPages($menu['plugins'] ?? null)) {
            $menu['plugins']['default'] = self::hubUrl('plugins');
            $system['ac_plugins'] = self::link((string) ($menu['plugins']['title'] ?? 'Plugins'), 'ti ti-puzzle', self::hubUrl('plugins'));
        }
        if (self::hasOwnPages($menu['config'] ?? null)) {
            $menu['config']['title'] = 'Configurações';
            $menu['config']['default'] = self::hubUrl('config');
            $system['ac_config'] = self::link('Configurações', 'ti ti-settings', self::hubUrl('config'));
        }

        foreach ([
            'attend'   => ['Atendimento', $attend],
            'assets'   => ['Ativos', $assets],
            'access'   => ['Acessos estratégicos', $access],
            'partners' => ['Parceiros', $partners],
            'monitor'  => ['Monitoramento', $monitor],
            'stations' => ['Estações', $stations],
            'system'   => ['Administração', $system],
        ] as $sec => [$label, $items]) {
            if ($items !== []) {
                $out['ac_sec_' . $sec] = self::label($label);
                $out += $items;
            }
        }

        // Entradas novas primeiro; os menus originais vem depois (escondidos).
        return $out + $menu;
    }

    /**
     * Solucoes Ativa registradas DENTRO de uma secao do GLPI (a chave do item
     * e o nome da classe do menu do plugin, em minusculas).
     *
     * @param array<string, mixed> $menu
     * @return array<string, array{title: string, icon: string, url: string}>
     */
    public static function embeddedSolutions(array $menu): array
    {
        $found = [];
        foreach (['admin', 'tools', 'management', 'config', 'plugins', 'assets', 'helpdesk'] as $core) {
            foreach ((array) ($menu[$core]['content'] ?? []) as $itemKey => $entry) {
                if (!is_array($entry) || !isset($entry['page']) || !self::isEmbeddedSolution((string) $itemKey)) {
                    continue;
                }
                $plugin = self::pluginOf((string) $itemKey);
                $found[(string) $itemKey] = [
                    'title' => (string) ($entry['title'] ?? $plugin),
                    'icon'  => self::SOLUTION_ICONS[$plugin] ?? (string) ($entry['icon'] ?? 'ti ti-apps'),
                    'url'   => (string) $entry['page'],
                ];
            }
        }
        return $found;
    }

    public static function isEmbeddedSolution(string $itemKey): bool
    {
        return str_starts_with($itemKey, 'pluginativa');
    }

    /** "pluginativaguardianmenu" -> "ativaguardian". */
    private static function pluginOf(string $itemKey): string
    {
        foreach (array_keys(self::SOLUTION_ICONS) as $plugin) {
            if (str_starts_with($itemKey, 'plugin' . $plugin)) {
                return $plugin;
            }
        }
        return preg_replace('/^plugin/', '', $itemKey) ?? $itemKey;
    }

    private static function isAtiva(string $key, string $title): bool
    {
        return str_starts_with(strtolower($key), 'ativa') || str_starts_with(mb_strtolower($title), 'ativa ');
    }

    /** @param mixed $sector */
    public static function hasPages($sector): bool
    {
        return is_array($sector) && self::pages($sector) !== [];
    }

    /**
     * Secao nativa com alguma funcao propria. Uma secao em que o perfil so
     * enxerga uma solucao Ativa (ou item movido para outra secao) nao vira
     * item da barra: a tela do modulo ficaria vazia.
     *
     * @param mixed $sector
     * @param list<string> $exclude
     */
    public static function hasOwnPages($sector, array $exclude = []): bool
    {
        if (!is_array($sector)) {
            return false;
        }
        foreach (array_keys(self::pages($sector)) as $itemKey) {
            $key = (string) $itemKey;
            if (!self::isEmbeddedSolution($key) && !in_array($key, $exclude, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Itens da secao que tem pagina (os unicos que o GLPI mostra).
     *
     * @param array<string, mixed> $sector
     * @return array<string, array<string, mixed>>
     */
    public static function pages(array $sector): array
    {
        $pages = [];
        foreach ((array) ($sector['content'] ?? []) as $key => $entry) {
            if (is_array($entry) && isset($entry['page'])) {
                $pages[(string) $key] = $entry;
            }
        }
        return $pages;
    }

    /** Telas nativas de computador (lista e ficha). */
    private static function onComputerPages(): bool
    {
        if (!empty($GLOBALS['ATIVACENTRAL_SECTION'])) {
            return $GLOBALS['ATIVACENTRAL_SECTION'] === 'computers';
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return preg_match('#/front/computers?(\.form)?\.php$#i', $path) === 1;
    }

    /** @return array<string, string> */
    private static function link(string $title, string $icon, string $url): array
    {
        return ['title' => $title, 'icon' => $icon, 'default' => $url];
    }

    /**
     * Titulo de secao: o GLPI so sabe desenhar links, entao vai como um link
     * marcado pelo icone; o CSS/JS do Ativa Central o transforma em rotulo.
     *
     * @return array<string, string>
     */
    private static function label(string $title): array
    {
        return ['title' => $title, 'icon' => self::SECTION_ICON, 'default' => '/front/central.php#ac-section'];
    }
}
