<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\MyWork;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// "Minhas tarefas": tudo o que esta pendente para a pessoa (projetos, chamados e melhorias).
Session::checkCentralAccess();
if (!MyWork::canView()) {
    throw new AccessDeniedHttpException();
}

// Botoes do painel (iniciar, finalizar, aprovar...): resposta em JSON
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        $msg = MyWork::act((string) ($_POST['type'] ?? ''), (int) ($_POST['id'] ?? 0), (string) ($_POST['do'] ?? ''), $_POST);
        $out = ['ok' => true, 'message' => $msg];
    } catch (InvalidArgumentException $e) {
        $out = ['ok' => false, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        Toolbox::logInFile('ativacentral', 'Minhas tarefas (acao): ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
        $out = ['ok' => false, 'message' => 'Não foi possível salvar. Tente de novo.'];
    }
    // Os avisos do GLPI ja aparecem na propria tela
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    return;
}

$twig = TemplateRenderer::getInstance();

// Painel da direita
if (isset($_GET['type'], $_GET['id'])) {
    $d = MyWork::detail((string) $_GET['type'], (int) $_GET['id']);
    header('Content-Type: text/html; charset=UTF-8');
    if ($d === null) {
        http_response_code(404);
        echo 'Não encontrado.';
        return;
    }
    $twig->display('@ativacentral/_my_task_detail.html.twig', ['d' => $d]);
    return;
}

// So a lista (atualizacao sem recarregar)
if (isset($_GET['list'])) {
    header('Content-Type: text/html; charset=UTF-8');
    $twig->display('@ativacentral/_my_tasks_list.html.twig', MyWork::data());
    return;
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'my_tasks';
Html::header('Minhas tarefas', '', 'ac_my_tasks');
$twig->display('@ativacentral/my_tasks.html.twig', MyWork::data() + [
    'css_url' => Shell::assetUrl('css/app.css'),
    'css_own' => Shell::assetUrl('css/mytasks.css'),
    'js_url'  => Shell::assetUrl('js/mytasks.js'),
]);
Html::footer();
