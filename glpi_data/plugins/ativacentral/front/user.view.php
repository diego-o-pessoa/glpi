<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\UserPage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Usuarios e equipes > tela do usuario numa tela so.
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$user = new User();
if ($id <= 0 || !$user->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$user->can($id, READ)) {
    throw new AccessDeniedHttpException();
}
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'main');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['user_action'])) {
    if ((string) $_POST['user_action'] === 'delete') {
        if (!$user->can($id, DELETE)) {
            throw new AccessDeniedHttpException();
        }
        $user->delete(['id' => $id]);
        Session::addMessageAfterRedirect(htmlescape('Usuário movido para a lixeira.'));
        Html::redirect(UserPage::listUrl());
    }
    try {
        Session::addMessageAfterRedirect(htmlescape(UserPage::action($user, $_POST)));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(UserPage::url($id, $tab));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'admin';
Html::header('Usuários', '', 'admin', 'user');
try {
    TemplateRenderer::getInstance()->display('@ativacentral/user_view.html.twig', UserPage::viewData($user, $tab));
} catch (Throwable $e) {
    // Mostra o motivo e guarda no log, em vez do erro generico
    Toolbox::logInFile('ativacentral', 'Tela do usuario: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
    echo "<div class='alert alert-danger m-3'>Não foi possível abrir a tela do usuário: " . htmlescape($e->getMessage()) . '</div>';
}
Html::footer();
