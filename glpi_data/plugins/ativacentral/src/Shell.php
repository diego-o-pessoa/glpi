<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Glpi\Plugin\Hooks;
use Session;
use Throwable;
use Toolbox;

/**
 * Liga o visual novo em cada pagina: CSS, JS, barra lateral e os dados que o
 * JS precisa (enviados numa tag <meta>, sem requisicao extra).
 *
 * Tres estados:
 *  - plugin desligado nas opcoes  -> GLPI original, nada e carregado;
 *  - "visual classico" na sessao  -> GLPI original + atalho para voltar;
 *  - ligado                       -> visual novo.
 */
final class Shell
{
    /** Sessao em que a pessoa pediu o visual classico do GLPI. */
    public const SESSION_CLASSIC = 'ativacentral_classic';

    /** A animacao de entrada da marca ja foi mostrada nesta sessao. */
    private const SESSION_BRAND = 'ativacentral_brand_intro';

    /** Layout que a pessoa usava antes (o visual novo exige o menu lateral). */
    private const SESSION_LAYOUT = 'ativacentral_previous_layout';

    public static function boot(): void
    {
        global $PLUGIN_HOOKS;

        // So a interface de administracao; o autoatendimento nao muda.
        if (Session::getLoginUserID() === false || Session::getCurrentInterface() !== 'central') {
            return;
        }

        if (!self::active()) {
            self::restoreLayout();
            if (Settings::enabled() && self::isFullPageRequest()) {
                // Visual classico so nesta sessao: atalho no menu do usuario para voltar.
                $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['ativacentral'] = [self::asset('js/classic.js')];
                $tags = [self::meta(['toggle' => self::url('/front/toggle.php?mode=new')])];
                if (self::nativeTicketUrl() !== '') {
                    // Chamados: nem no visual classico abre a tela antiga.
                    $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::nativeTicketUrl()]];
                    $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
                }
                if (self::isNativeProjects()) {
                    // Mesmo no visual classico, bloqueia acesso direto a lista antiga de projetos.
                    $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::url('/front/projects.php')]];
                    $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
                }
                $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['ativacentral'] = $tags;
            }
            return;
        }

        self::forceVerticalLayout();

        $PLUGIN_HOOKS[Hooks::ADD_CSS]['ativacentral'] = [self::asset('css/shell.css'), self::asset('css/native.css')];
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['ativacentral'] = [self::asset('js/shell.js')];
        // Formulario de item de Lista Suspensa: Sim/Nao viram caixas de marcar, layout compacto.
        if (self::dropdownForm() !== null) {
            $PLUGIN_HOOKS[Hooks::ADD_CSS]['ativacentral'][] = self::asset('css/dropdown-form.css');
            $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['ativacentral'][] = self::asset('js/dropdown-form.js');
        }
        $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['ativacentral'] = [self::class, 'redefineMenus'];
        // Aba "Documentos" no estilo novo em qualquer tela (as abas vem por ajax).
        $PLUGIN_HOOKS[Hooks::PRE_SHOW_TAB]['ativacentral'] = [DocumentsPanel::class, 'preTab'];
        $PLUGIN_HOOKS[Hooks::POST_SHOW_TAB]['ativacentral'] = [DocumentsPanel::class, 'postTab'];

        if (!self::isFullPageRequest()) {
            return;
        }
        $tags = [self::meta(self::clientData())];
        if (!self::isNativeHome() && !self::isNativeProjects() && empty($_SESSION[self::SESSION_BRAND])) {
            // Animacao de entrada da marca: so na primeira pagina da sessao.
            $_SESSION[self::SESSION_BRAND] = 1;
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::assetUrl('css/brand-intro.css')]];
        }
        if (self::isNativeHome() && !self::panelOnly()) {
            // A pagina inicial do GLPI vira a "Visao geral". O plugin nao
            // consegue redirecionar no servidor nesta fase, entao a propria
            // pagina manda o navegador para la antes de desenhar qualquer coisa.
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::url('/front/home.php')]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        } elseif (self::nativeTicketUrl() !== '') {
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::nativeTicketUrl()]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        } elseif (self::nativeSupplierUrl() !== '') {
            // Fornecedores nativos (lista e formulario): telas novas.
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::nativeSupplierUrl()]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        } elseif (self::nativeTaskUrl() !== '') {
            // Formulario nativo da tarefa: vai para a tela simplificada.
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::nativeTaskUrl()]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        } elseif (self::nativeProjectId() > 0) {
            // Formulario nativo do projeto: vai para a tela nova (classic=1 mantem o GLPI).
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . ProjectPage::url(self::nativeProjectId())]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        } elseif (self::isNativeProjects()) {
            $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . self::url('/front/projects.php')]];
            $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => self::url('/css/redirect.css')]];
        }
        $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['ativacentral'] = $tags;
    }

    /**
     * Sem chamados, ativos nem configuracao: a pessoa so usa paineis de
     * plugins (ex.: "Ativa - Gestor" com o Ativa Ramal ou o Ativa Wallpaper).
     * A "Visao geral" da T.I. nao e para ela: a pagina inicial fica com o GLPI,
     * que leva cada um ao seu painel.
     */
    public static function panelOnly(): bool
    {
        return !Session::haveRightsOr('ticket', [CREATE, \Ticket::READMY, \Ticket::READALL, \Ticket::READGROUP])
            && !Session::haveRight('computer', READ)
            && !Session::haveRight('config', READ);
    }

    /** Visual novo valendo para esta sessao. */
    public static function active(): bool
    {
        return Session::getLoginUserID() !== false
            && Session::getCurrentInterface() === 'central'
            && Settings::enabled()
            && empty($_SESSION[self::SESSION_CLASSIC]);
    }

    /**
     * Gancho "redefine_menus": nunca pode quebrar a pagina; em caso de falha
     * devolve o menu original do GLPI.
     *
     * @param mixed $menu
     * @return mixed
     */
    public static function redefineMenus($menu)
    {
        if (!is_array($menu)) {
            return $menu;
        }
        try {
            return Nav::build($menu);
        } catch (Throwable $exception) {
            Toolbox::logInFile('ativacentral', 'Falha ao montar a barra lateral: ' . $exception->getMessage() . "\n");
            return $menu;
        }
    }

    /** Caminho publico (com a raiz do GLPI) de uma pagina/arquivo do plugin. */
    public static function url(string $path): string
    {
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/ativacentral' . $path;
    }

    /** Caminho publico de uma pagina do GLPI. */
    public static function glpiUrl(string $path): string
    {
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . $path;
    }

    /**
     * Arquivo de public/ com a data de modificacao: o navegador pega a versao
     * nova assim que o arquivo muda, sem precisar subir a versao do plugin.
     */
    public static function asset(string $file): string
    {
        $mtime = @filemtime(PLUGIN_ATIVACENTRAL_DIR . '/public/' . $file);
        return $file . '?m=' . (int) $mtime;
    }

    public static function assetUrl(string $file): string
    {
        return self::url('/' . self::asset($file));
    }

    public static function canConfigure(): bool
    {
        return (bool) Session::haveRight(Config::$rightname, UPDATE);
    }

    /**
     * Dados para o JS de todas as paginas (barra lateral e topo).
     *
     * @return array<string, mixed>
     */
    private static function clientData(): array
    {
        $new = 0;
        try {
            $new = Metrics::newTickets();
        } catch (Throwable $exception) {
            // Selo do menu e so um enfeite: sem ele a pagina segue normal.
        }

        return [
            // Quem so tem paineis nao tem "Visao geral": o shell.js leva ao painel dele.
            'home'      => self::panelOnly() ? '' : self::url('/front/home.php'),
            'projects'  => (\Project::canView() || \ProjectTask::canView()) ? self::url('/front/projects.php') : '',
            'panelOnly' => self::panelOnly(),
            'helpdesk'  => self::glpiUrl(Nav::hubUrl('helpdesk')),
            'classic'   => self::url('/front/toggle.php?mode=classic'),
            'finish'    => self::url('/front/ticket.finish.php'),
            'branch'    => self::url('/front/branch.php'),
            'config'    => self::canConfigure() ? self::url('/front/config.php') : '',
            'section'   => Nav::SECTION_ICON,
            'badges'    => ['helpdesk' => $new],
            'newUrl'    => self::glpiUrl(Hubs::ticketSearchUrl(['status' => \Ticket::INCOMING])),
            'notifUrl'  => NotificationsMenu::url(),
            'dropdownForm' => self::dropdownForm(),
            'selfService' => self::selfServiceProfileId() > 0 ? self::url('/front/selfservice.php') : '',
        ];
    }

    /** Perfil Self-Service (interface helpdesk) do usuario logado, 0 se nao tiver. */
    public static function selfServiceProfileId(): int
    {
        global $DB;
        $ids = array_map('intval', array_keys($_SESSION['glpiprofiles'] ?? []));
        if ($ids === []) {
            return 0;
        }
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_profiles',
            'WHERE'  => ['id' => $ids, 'interface' => 'helpdesk'],
            'ORDER'  => 'id ASC',
            'LIMIT'  => 1,
        ])->current();
        return $row ? (int) $row['id'] : 0;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{tag: string, properties: array<string, string>}
     */
    private static function meta(array $data): array
    {
        return [
            'tag'        => 'meta',
            'properties' => [
                'name'    => 'ativacentral',
                'content' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        ];
    }

    /** Pagina inteira (nao chamada AJAX, nao envio de formulario). */
    private static function isFullPageRequest(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && !str_contains($uri, '/ajax/');
    }

    /**
     * Formulario de um item de Lista Suspensa (front/<tipo>.form.php de uma
     * classe CommonDropdown, ex.: state.form.php). Null fora dele.
     *
     * @return array{itemtype: string, is_new: bool}|null
     */
    private static function dropdownForm(): ?array
    {
        static $cache = false;
        if ($cache !== false) {
            return $cache;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $cache = null;
        if (!isset($_GET['classic']) && preg_match('#/front/([a-z0-9_]+)\.form\.php$#i', $path, $m) === 1
            && !str_contains($path, '/plugins/') && !str_contains($path, '/marketplace/')) {
            // O autoload do GLPI diferencia maiusculas ("state" nao acha State):
            // acha o nome certo pelo arquivo da classe em src/.
            $class = '';
            foreach (glob(GLPI_ROOT . '/src/*.php') ?: [] as $file) {
                $base = basename($file, '.php');
                if (strcasecmp($base, $m[1]) === 0) {
                    $class = $base;
                    break;
                }
            }
            try {
                if ($class !== '' && class_exists($class) && is_subclass_of($class, \CommonDropdown::class)) {
                    $cache = ['itemtype' => (new \ReflectionClass($class))->getName(), 'is_new' => (int) ($_GET['id'] ?? 0) <= 0];
                }
            } catch (Throwable $exception) {
                $cache = null;
            }
        }
        return $cache;
    }

    /** Pagina inicial nativa do GLPI, sem pedido especial na URL. */
    private static function isNativeHome(): bool
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/(front/central\.php|Central)$#', $path) !== 1) {
            return false;
        }
        // embed: painel incorporado; redirect: link direto apos o login;
        // ac_native: a pessoa pediu os paineis nativos do GLPI.
        return !isset($_GET['embed']) && !isset($_GET['redirect']) && !isset($_GET['ac_native']);
    }

    /** Lista nativa de projetos do GLPI, bloqueada e redirecionada para a nova tela do Ativa Central. */
    private static function isNativeProjects(): bool
    {
        if (!\Project::canView() && !\ProjectTask::canView()) {
            return false;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/front/project\.php$#i', $path) !== 1) {
            return false;
        }
        return !isset($_GET['embed']);
    }

    /** id do projeto quando a pagina e o formulario nativo (project.form.php?id=N). */
    private static function nativeProjectId(): int
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/front/project\.form\.php$#i', $path) !== 1 || isset($_GET['classic']) || isset($_GET['embed'])) {
            return 0;
        }
        return max(0, (int) ($_GET['id'] ?? 0));
    }

    /**
     * post_init: links de chamado do GLPI (busca front/ticket.php, ticket.form.php)
     * vao direto para as telas novas pelo servidor, antes de o GLPI montar a tela
     * antiga. Com o desvio so pelo navegador, um erro na busca nativa (visao
     * pessoal da lista, por exemplo) aparecia antes como "erro inesperado".
     */
    public static function postInit(): void
    {
        UsersList::touch();
        try {
            if (!Session::getLoginUserID()) {
                return;
            }
            self::allEntitiesOnce();
            $url = self::nativeTicketUrl();
            if ($url !== '' && !headers_sent()) {
                header('Location: ' . $url);
                exit();
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Desvio de chamados: ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Perfil central entra vendo todas as unidades dele, nao so a entidade
     * padrao (quem tinha a Matriz como padrao nao via nem abria os itens das
     * outras unidades). Uma vez por perfil na sessao: quem trocar a entidade
     * depois pelo seletor do GLPI continua com a escolha.
     */
    private static function allEntitiesOnce(): void
    {
        if (Session::getCurrentInterface() !== 'central') {
            return;
        }
        $profile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($profile <= 0 || (int) ($_SESSION['ac_all_entities'] ?? 0) === $profile) {
            return;
        }
        $_SESSION['ac_all_entities'] = $profile;
        Session::changeActiveEntities('all');
    }

    /** Chamados: sempre as telas novas, sem volta para a tela antiga do GLPI. */
    private static function nativeTicketUrl(): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (Session::getCurrentInterface() !== 'central') {
            return '';
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !isset($_GET['embed'])) {
            if (preg_match('#/front/ticket\.form\.php$#i', $path) === 1) {
                // Qualquer link de chamado (notificacoes, e-mails, buscas trazem
                // forcetab, _highlight...): tela nova do atendente.
                $id = (int) ($_GET['id'] ?? 0);
                if ($id > 0) {
                    return TicketView::url($id);
                }
                if (\Session::haveRight('ticket', CREATE)) {
                    return TicketForm::newUrl();
                }
            }
            if (preg_match('#/front/ticket\.php$#i', $path) === 1) {
                return TicketsList::url();
            }
        }
        return '';
    }

    /** Tela nova para front/supplier.php e supplier.form.php (classic=1 mantem o GLPI). */
    private static function nativeSupplierUrl(): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (isset($_GET['classic']) || isset($_GET['embed'])) {
            return '';
        }
        if (preg_match('#/front/document\.php$#i', $path) === 1 && \Document::canView()) {
            return DocumentsLibrary::url();
        }
        if (preg_match('#/front/document\.form\.php$#i', $path) === 1 && \Document::canView()) {
            $id = (int) ($_GET['id'] ?? 0);
            return DocumentsLibrary::url() . ($id > 0 ? '?edit=' . $id : '?new=1');
        }
        // Contatos: lista nova (formulario abre a gaveta).
        if (\Contact::canView()) {
            if (preg_match('#/front/contact\.php$#i', $path) === 1) {
                return PartnersLists::contactsUrl();
            }
            if (preg_match('#/front/contact\.form\.php$#i', $path) === 1) {
                $id = (int) ($_GET['id'] ?? 0);
                return PartnersLists::contactsUrl() . ($id > 0 ? '?edit=' . $id : '?new=1');
            }
        }
        // Base de conhecimento: lista e artigo novos (so no Super-Admin; links
        // vindos de chamado, revisao ou janela continuam no GLPI).
        if (\KnowbaseItem::canView() && Session::getCurrentInterface() === 'central'
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            if (preg_match('#/front/knowbaseitem\.php$#i', $path) === 1 && array_diff(array_keys($_GET), ['reset']) === []) {
                return KnowledgeBase::url();
            }
            if (preg_match('#/front/knowbaseitem\.form\.php$#i', $path) === 1
                && array_diff(array_keys($_GET), ['id', 'forcetab', '_highlight']) === []) {
                return KnowledgeBase::viewUrl((int) ($_GET['id'] ?? 0));
            }
        }
        // Status de itens (Cadastros): lista e tela novas.
        if (\State::canView()) {
            if (preg_match('#/front/state\.php$#i', $path) === 1) {
                return StatesPage::listUrl();
            }
            if (preg_match('#/front/state\.form\.php$#i', $path) === 1) {
                return StatesPage::url((int) ($_GET['id'] ?? 0));
            }
        }
        // Certificados: lista e ficha novas (com aprovacao e aba Usuarios).
        if (\Certificate::canView()) {
            if (preg_match('#/front/certificate\.php$#i', $path) === 1) {
                return Certificates::listUrl();
            }
            if (preg_match('#/front/certificate\.form\.php$#i', $path) === 1 && (int) ($_GET['id'] ?? 0) > 0) {
                return Certificates::url((int) $_GET['id']);
            }
        }
        // Computadores: lista nova (usuario pela VPN). Busca com criterios ou
        // lista salva continua no GLPI; classic=1 tambem.
        if (\Computer::canView() && preg_match('#/front/computer\.php$#i', $path) === 1
            && array_diff(array_keys($_GET), ['reset']) === []) {
            return ComputersList::url();
        }
        // Usuarios: lista nova. Busca com criterios ou classic=1 continua no GLPI.
        if (\User::canView() && preg_match('#/front/user\.php$#i', $path) === 1
            && Session::getCurrentInterface() === 'central' && array_diff(array_keys($_GET), ['reset']) === []) {
            return UsersList::url();
        }
        // Usuario: tela nova numa tela so (novo usuario e classic=1 ficam no GLPI).
        if (\User::canView() && preg_match('#/front/user\.form\.php$#i', $path) === 1
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && Session::getCurrentInterface() === 'central'
            && (int) ($_GET['id'] ?? 0) > 0) {
            return UserPage::url((int) $_GET['id']);
        }
        // Computador: tela nova numa tela so (novo computador e classic=1 ficam no GLPI).
        if (\Computer::canView() && preg_match('#/front/computer\.form\.php$#i', $path) === 1
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && Session::getCurrentInterface() === 'central'
            && (int) ($_GET['id'] ?? 0) > 0 && !isset($_GET['withtemplate'])) {
            return ComputerPage::url((int) $_GET['id']);
        }
        // Contratos: lista e ficha completa com abas (como Fornecedores).
        if (\Contract::canView()) {
            if (preg_match('#/front/contract\.php$#i', $path) === 1) {
                return ContractPage::listUrl();
            }
            if (preg_match('#/front/contract\.form\.php$#i', $path) === 1) {
                $id = (int) ($_GET['id'] ?? 0);
                return $id > 0 ? ContractPage::url($id) : ContractPage::newUrl();
            }
        }
        if (!\Supplier::canView()) {
            return '';
        }
        if (preg_match('#/front/supplier\.php$#i', $path) === 1) {
            return SupplierPage::listUrl();
        }
        if (preg_match('#/front/supplier\.form\.php$#i', $path) === 1) {
            $id = (int) ($_GET['id'] ?? 0);
            return $id > 0 ? SupplierPage::url($id) : SupplierPage::newUrl();
        }
        return '';
    }

    /** Tela nova para project task.form.php?id=N ou ?projects_id=N (classic=1 mantem o GLPI). */
    private static function nativeTaskUrl(): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (isset($_GET['classic']) || isset($_GET['embed'])) {
            return '';
        }
        // Lista/busca nativa de tarefas de projeto ("Minhas tarefas"): tela nova.
        if (preg_match('#/front/projecttask\.php$#i', $path) === 1 && \ProjectTask::canView()) {
            return MyTasks::url();
        }
        if (preg_match('#/front/projecttask\.form\.php$#i', $path) !== 1) {
            return '';
        }
        if ((int) ($_GET['id'] ?? 0) > 0) {
            return TaskForm::editUrl((int) $_GET['id']);
        }
        if ((int) ($_GET['projects_id'] ?? 0) > 0) {
            return TaskForm::newUrl((int) $_GET['projects_id']);
        }
        return '';
    }

    private static function forceVerticalLayout(): void
    {
        $current = $_SESSION['glpipage_layout'] ?? null;
        if ($current === 'vertical') {
            return;
        }
        if (!array_key_exists(self::SESSION_LAYOUT, $_SESSION)) {
            $_SESSION[self::SESSION_LAYOUT] = (string) ($current ?? '');
        }
        $_SESSION['glpipage_layout'] = 'vertical';
    }

    private static function restoreLayout(): void
    {
        if (!array_key_exists(self::SESSION_LAYOUT, $_SESSION)) {
            return;
        }
        $previous = (string) $_SESSION[self::SESSION_LAYOUT];
        if ($previous === '') {
            unset($_SESSION['glpipage_layout']);
        } else {
            $_SESSION['glpipage_layout'] = $previous;
        }
        unset($_SESSION[self::SESSION_LAYOUT]);
    }
}
