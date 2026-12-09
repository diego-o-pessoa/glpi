<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Managers;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// "Usuarios e equipes" > Gestores: gestor de cada setor (matriz) e de cada unidade.
Session::checkCentralAccess();
if (!Session::haveRight('user', READ) && !Session::haveRight('group', READ)) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Managers::canEdit()) {
        throw new AccessDeniedHttpException();
    }
    try {
        $action = (string) ($_POST['manager_action'] ?? '');
        if ($action === 'add') {
            Managers::add((int) ($_POST['users_id'] ?? 0), (int) ($_POST['entities_id'] ?? 0), (int) ($_POST['groups_id'] ?? 0));
            Session::addMessageAfterRedirect('Gestor adicionado.');
        } elseif ($action === 'remove') {
            Managers::remove((int) ($_POST['id'] ?? 0));
            Session::addMessageAfterRedirect('Gestor removido.');
        } elseif ($action === 'module_add') {
            Managers::addModuleApprover((string) ($_POST['module'] ?? ''), (int) ($_POST['mod_users_id'] ?? 0));
            Session::addMessageAfterRedirect('Aprovador do módulo adicionado.');
        } elseif ($action === 'module_remove') {
            Managers::removeModuleApprover((int) ($_POST['id'] ?? 0));
            Session::addMessageAfterRedirect('Aprovador do módulo removido.');
        } elseif ($action === 'improvement_group') {
            Managers::setImprovementGroup((int) ($_POST['improvement_group'] ?? 0));
            Session::addMessageAfterRedirect('Setor das melhorias salvo.');
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Managers::url());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'admin';
Html::header('Gestores', '', 'admin', 'group');
TemplateRenderer::getInstance()->display('@ativacentral/managers.html.twig', Managers::viewData());
Html::footer();
