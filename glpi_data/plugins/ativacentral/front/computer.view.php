<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ComputerPage;
use GlpiPlugin\Ativacentral\UseTerms;
use GlpiPlugin\Ativacentral\ComputersList;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Ativos > tela do computador numa tela so.
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$pc = new Computer();
if ($id <= 0 || !$pc->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$pc->can($id, READ)) {
    // Computador de outra unidade: com o perfil vendo todas as unidades, abre
    if (Session::haveAccessToEntity((int) $pc->fields['entities_id'], (bool) $pc->fields['is_recursive']) || !Session::haveRight('computer', READ)) {
        throw new AccessDeniedHttpException();
    }
    Session::changeActiveEntities('all');
    if (!$pc->can($id, READ)) {
        throw new AccessDeniedHttpException();
    }
}
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'main');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['term_action'])) {
    // Termo de responsabilidade de quem usa o computador
    if (!$pc->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        Session::addMessageAfterRedirect(htmlescape(UseTerms::handle($pc, $_POST, (array) ($_FILES['file'] ?? []))));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(ComputerPage::url($id, 'users'));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['pc_action'])) {
    $action = (string) $_POST['pc_action'];
    if ($action === 'give') {
        if (!$pc->can($id, UPDATE)) {
            throw new AccessDeniedHttpException();
        }
        Session::addMessageAfterRedirect(htmlescape(ComputerPage::give($pc, $_POST)));
        Html::redirect(ComputerPage::url($id, 'users'));
    }
    if ($action === 'delete') {
        if (!$pc->can($id, DELETE)) {
            throw new AccessDeniedHttpException();
        }
        $pc->delete(['id' => $id]);
        Session::addMessageAfterRedirect(htmlescape('Computador movido para a lixeira.'));
        Html::redirect(ComputersList::url());
    }
    if ($action !== 'save' || !$pc->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        Session::addMessageAfterRedirect(htmlescape(ComputerPage::save($pc, $_POST)));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(ComputerPage::url($id, $tab));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'computers';
Html::header('Computadores', '', 'assets', 'computer');
// Erro ao montar a tela: mostra o motivo e grava no log (em vez do "erro inesperado")
try {
    echo TemplateRenderer::getInstance()->render('@ativacentral/computer_view.html.twig', ComputerPage::viewData($pc, $tab));
} catch (Throwable $e) {
    Toolbox::logInFile('ativacentral', sprintf(
        "Tela do computador %d (usuario %d, perfil %d): %s em %s:%d\n%s\n",
        $id,
        (int) Session::getLoginUserID(),
        (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    ));
    echo '<div class="alert alert-danger m-3"><b>Não foi possível abrir o computador.</b><br>'
        . htmlescape($e->getMessage()) . '<br><small>' . htmlescape(basename($e->getFile()) . ':' . $e->getLine()) . '</small></div>';
}
Html::footer();
