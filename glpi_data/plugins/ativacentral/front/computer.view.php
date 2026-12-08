<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ComputerPage;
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
    throw new AccessDeniedHttpException();
}
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'main');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['pc_action'])) {
    $action = (string) $_POST['pc_action'];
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
TemplateRenderer::getInstance()->display('@ativacentral/computer_view.html.twig', ComputerPage::viewData($pc, $tab));
Html::footer();
