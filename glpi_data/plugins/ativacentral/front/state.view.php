<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\StatesPage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Cadastros > Status de itens > status (novo ou existente), no estilo novo.
Session::checkCentralAccess();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$state = new State();
$isNew = $id <= 0;
if ($isNew) {
    if (!State::canCreate()) {
        throw new AccessDeniedHttpException();
    }
    $state->getEmpty();
} elseif (!$state->getFromDB($id)) {
    throw new NotFoundHttpException();
} elseif (!$state->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (isset($_POST['delete'])) {
            if ($isNew || !$state->can($id, PURGE)) {
                throw new AccessDeniedHttpException();
            }
            $state->delete(['id' => $id], true);
            Session::addMessageAfterRedirect(htmlescape('Status excluído.'));
            Html::redirect(StatesPage::listUrl());
        }
        $saved = StatesPage::save($state, $isNew, $_POST);
        Session::addMessageAfterRedirect(htmlescape($isNew ? 'Status criado.' : 'Status salvo.'));
        // Depois de criar ou salvar, volta para a lista de status.
        Html::redirect(StatesPage::listUrl());
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        Html::redirect(StatesPage::url($id));
    }
}

Html::header($isNew ? 'Novo status' : (string) $state->fields['name'], '', 'ac_registers');
TemplateRenderer::getInstance()->display('@ativacentral/state_view.html.twig', StatesPage::viewData($state, $isNew));
Html::footer();
