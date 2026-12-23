<?php
require_once __DIR__ . '/inc/progress.php';
function plugin_painel_install() {
    return true;
}

function plugin_painel_uninstall() {
    return true;
}

function plugin_painel_pre_item_add_followup(CommonDBTM $fup) {
    if (isset($_SESSION['glpiactiveprofile']) && $_SESSION['glpiactiveprofile']['interface'] == 'central') {
        if (!isset($fup->input['content'])) return;
        if (strpos($fup->input['content'], '<!-- ATENDENTE_REPLY -->') === false) {
            $fup->input['content'] .= "\n<!-- ATENDENTE_REPLY -->";
        }
    } else {
        if (!isset($fup->input['content'])) return;
        if (strpos($fup->input['content'], '<!-- USER_REPLY -->') === false) {
            $fup->input['content'] .= "\n<!-- USER_REPLY -->";
        }
    }
}

function plugin_painel_post_init() {
    global $CFG_GLPI;
    plugin_painel_listen_errors();
    if (isset($_SESSION['glpiactiveprofile']) && $_SESSION['glpiactiveprofile']['interface'] == 'helpdesk') {
        $uri = $_SERVER['REQUEST_URI'];

        // Se estiver acessando telas padrão, joga para a raiz limpa do GLPI (/Helpdesk/)
        if (strpos($uri, 'front/central.php') !== false || 
            strpos($uri, 'front/helpdesk.php') !== false ||
            strpos($uri, '/Helpdesk') !== false ||
            strpos($uri, '/ServiceCatalog') !== false ||
            (strpos($uri, 'front/ticket.php') !== false && strpos($uri, 'id=') === false) ||
            (strpos($uri, 'front/helpdesk.public.php') !== false && strpos($uri, 'create_ticket') === false && strpos($uri, 'show_form') === false && strpos($uri, 'custom_profile') === false && strpos($uri, 'projects') === false && strpos($uri, 'project_id') === false)) {
            
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                // Lista nativa de chamados vai para a lista do portal; o resto, para a Visao Geral
                $toList = strpos($uri, 'front/ticket.php') !== false;
                header("Location: " . $CFG_GLPI['root_doc'] . ($toList ? "/?chamados=1" : "/"));
                exit();
            }
        }

        // Redireciona telas nativas de projeto no Self-Service para o portal simplificado
        $clean_uri = strtok($uri, '?'); // Remove query strings para a verificação
        if (preg_match('#/front/project\.php$#i', $clean_uri) === 1) {
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                header("Location: " . $CFG_GLPI['root_doc'] . "/front/helpdesk.public.php?projects=1");
                exit();
            }
        }
        if (preg_match('#/front/project\.form\.php$#i', $clean_uri) === 1 && isset($_GET['id'])) {
            include GLPI_ROOT . "/plugins/painel/front/project_view.php";
            exit();
        }
        
        if (strpos($clean_uri, 'front/ticket.form.php') !== false) {
            // Renderiza a visualização do chamado internamente mantendo a URL original
            if (strpos($uri, 'front/ticket.form.php') !== false && isset($_GET['id'])) {
                if (plugin_painel_already_sent()) {
                    header('Location: ' . $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . (int) $_GET['id']);
                    exit;
                }
                if (isset($_POST['add_reply'])) {
                    include GLPI_ROOT . '/plugins/painel/front/ticket_reply.php';
                    exit;
                }
                include GLPI_ROOT . "/plugins/painel/front/ticket.php";
                exit();
            }
        }
        
        if (strpos($uri, 'front/helpdesk.public.php') !== false && strpos($uri, 'create_ticket') !== false) {
            if (isset($_POST['add'])) {
                if (plugin_painel_already_sent()) {
                    header('Location: ' . $CFG_GLPI['root_doc'] . '/?chamados=1');
                    exit;
                }
                include GLPI_ROOT . '/plugins/painel/front/create_ticket_submit.php';
                exit;
            }
            // Chamado so pelos cards da Visao Geral: o formulario livre volta para ela
            header('Location: ' . $CFG_GLPI['root_doc'] . '/plugins/painel/front/overview.php');
            exit();
        }
        
        if (strpos($uri, 'front/helpdesk.public.php') !== false && strpos($uri, 'custom_profile') !== false) {
            if (isset($_POST['update_profile'])) {
                include GLPI_ROOT . '/plugins/painel/front/profile_submit.php';
                exit;
            }
            include GLPI_ROOT . "/plugins/painel/front/profile.php";
            exit();
        }

        if (strpos($uri, 'front/helpdesk.public.php') !== false && isset($_GET['projects'])) {
            include GLPI_ROOT . "/plugins/painel/front/projects.php";
            exit();
        }

        if (strpos($uri, 'front/helpdesk.public.php') !== false && isset($_GET['project_id'])) {
            include GLPI_ROOT . "/plugins/painel/front/project_view.php";
            exit();
        }
        
        if ($clean_uri === $CFG_GLPI['root_doc'] . '/' || 
            $clean_uri === $CFG_GLPI['root_doc'] || 
            strpos($clean_uri, '/index.php') !== false) {
            
            // Entrada do Self-Service = Visao Geral; a lista de chamados fica em /?chamados=1
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $_GET === []) {
                header('Location: ' . $CFG_GLPI['root_doc'] . '/plugins/painel/front/overview.php');
                exit();
            }
            // Renderiza o painel internamente mantendo a URL raiz bonita
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                include GLPI_ROOT . "/plugins/painel/front/painel.php";
                exit();
            }
        }
    }
}

/**
 * O mesmo formulario enviado de novo (clicar em Enviar outra vez com a rede
 * lenta, recarregar a pagina)? Estas telas gravam no post_init, antes de o
 * GLPI conferir o token de uso unico, entao a repeticao era gravada 2 vezes.
 * So conta como repetido se tudo for igual: outro texto na mesma pagina passa.
 * A sessao fica travada durante o envio, entao o segundo espera o primeiro.
 */
function plugin_painel_already_sent(): bool {
    $token = $_POST['_glpi_csrf_token'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !is_string($token) || $token === '') {
        return false;
    }
    $files = array_map(static fn ($f) => [$f['name'] ?? '', $f['size'] ?? 0], $_FILES);
    $key = sha1((string) json_encode([strtok((string) $_SERVER['REQUEST_URI'], '#'), $_POST, $files], JSON_PARTIAL_OUTPUT_ON_ERROR));
    $sent = (array) ($_SESSION['painel_sent'] ?? []);
    if (isset($sent[$key])) {
        return true;
    }
    $sent[$key] = time();
    $_SESSION['painel_sent'] = array_slice($sent, -30, null, true);
    return false;
}

function plugin_painel_projecttask_changed(CommonDBTM $task) {
    $projectId = (int) ($task->fields['projects_id'] ?? 0);
    if ($projectId <= 0) {
        return;
    }
    try {
        // Principal antiga e nova (quando a tarefa muda de principal).
        $parents = [(int) ($task->fields['projecttasks_id'] ?? 0)];
        if (isset($task->oldvalues['projecttasks_id'])) {
            $parents[] = (int) $task->oldvalues['projecttasks_id'];
        }
        foreach (array_unique($parents) as $parentId) {
            painel_task_extend_parents($parentId);
        }
        painel_project_recalc($projectId);
    } catch (Throwable $e) {
        Toolbox::logInFile('painel', 'Falha ao recalcular projeto ' . $projectId . ': ' . $e->getMessage() . "\n");
    }
}

/**
 * Troca a tela de erro padrao do GLPI (logo e menu antigos) pela tela do
 * Self-Service quando quem esta logado usa o perfil Self-Service.
 */
function plugin_painel_listen_errors(): void {
    global $kernel;
    static $done = false;
    if ($done || !($kernel instanceof \Glpi\Kernel\Kernel)) {
        return;
    }
    $done = true;
    try {
        // Prioridade 0: depois do GLPI tratar sessao expirada (1) e antes da pagina de erro (-128)
        $kernel->getContainer()->get('event_dispatcher')->addListener(
            \Symfony\Component\HttpKernel\KernelEvents::EXCEPTION,
            'plugin_painel_on_exception',
            0
        );
    } catch (Throwable $e) {
        Toolbox::logInFile('painel', 'Tela de erro: ' . $e->getMessage() . "\n");
    }
}

function plugin_painel_on_exception(\Symfony\Component\HttpKernel\Event\ExceptionEvent $event): void {
    if (!$event->isMainRequest() || $event->hasResponse()) {
        return;
    }
    $request = $event->getRequest();
    if ($request->isXmlHttpRequest() || $request->getPreferredFormat() !== 'html') {
        return;
    }
    if (Session::getCurrentInterface() !== 'helpdesk' || !Session::getLoginUserID()) {
        return;
    }
    $e = $event->getThrowable();
    if (!$e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
        return;
    }
    $code = $e->getStatusCode();
    if ($code < 400 || $code >= 500 || $code === 401) {
        return;
    }
    $custom = $e instanceof \Glpi\Exception\Http\HttpExceptionInterface ? (string) ($e->getMessageToDisplay() ?? '') : '';
    $kind = match (true) {
        // Token de seguranca ja usado: clique duplo ou pagina antiga
        $code === 403 && $custom === __('The action you have requested is not allowed.') => 'csrf',
        $code === 403 => 'denied',
        $code === 404 => 'notfound',
        default       => 'invalid',
    };
    if ($kind === 'csrf') {
        // Clique duplo: o primeiro envio ja foi feito (a sessao espera ele
        // terminar), entao so volta para a pagina, sem repetir a acao.
        if (empty($_SESSION['MESSAGE_AFTER_REDIRECT'])) {
            Session::addMessageAfterRedirect('A página estava desatualizada. Confira e tente de novo.', false, WARNING);
        }
        $event->setResponse(new \Symfony\Component\HttpFoundation\RedirectResponse(plugin_painel_back_url()));
        return;
    }
    $level = ob_get_level();
    try {
        require_once __DIR__ . '/front/_error_page.php';
        $html = painel_error_page($kind, $kind === 'invalid' ? $custom : '');
        $event->setResponse(new \Symfony\Component\HttpFoundation\Response($html, $code));
    } catch (Throwable $t) {
        // Se a tela nova falhar, fica a do GLPI
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        Toolbox::logInFile('painel', 'Tela de erro: ' . $t->getMessage() . "\n");
    }
}

/** Pagina anterior (so se for deste GLPI); senao a Visao Geral. */
function plugin_painel_back_url(): string {
    global $CFG_GLPI;
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($ref !== '' && $host !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . $host, PHP_URL_HOST)) {
        return $ref;
    }
    return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/painel/front/overview.php';
}
