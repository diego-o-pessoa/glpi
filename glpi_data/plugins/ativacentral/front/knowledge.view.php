<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\KnowledgeBase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Base de conhecimento > artigo: ler, criar e editar numa tela so.
Session::checkCentralAccess();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$kb = new KnowbaseItem();
$isNew = $id <= 0;
if ($isNew) {
    if (!KnowbaseItem::canCreate()) {
        throw new AccessDeniedHttpException();
    }
    $kb->getEmpty();
} elseif (!$kb->getFromDB($id)) {
    throw new NotFoundHttpException();
} elseif (!$kb->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!empty($_POST['kb_delete'])) {
            if ($isNew || !$kb->can($id, PURGE)) {
                throw new AccessDeniedHttpException();
            }
            $kb->delete(['id' => $id], true);
            Session::addMessageAfterRedirect(htmlescape('Artigo excluído.'));
            Html::redirect(KnowledgeBase::url());
        }
        $saved = KnowledgeBase::save($kb, $isNew, $_POST);
        $stay = false;
        if (!$isNew) {
            // Quem pode ver: o que foi escolhido entra junto com o salvar
            if ((string) ($_POST['vis_type'] ?? '') !== '') {
                try {
                    KnowledgeBase::addTarget($kb, $_POST);
                } catch (InvalidArgumentException $e) {
                    // Sem pessoa/grupo escolhido: so avisa quando apertou Adicionar
                    if (!empty($_POST['target_add'])) {
                        throw $e;
                    }
                }
                $stay = !empty($_POST['target_add']);
            }
            if (preg_match('/^(Entity|Group|Profile|User):(\d+)$/', (string) ($_POST['target_remove'] ?? ''), $m) === 1) {
                KnowledgeBase::removeTarget($kb, $m[1], (int) $m[2]);
                $stay = true;
            }
        }
        if ($stay) {
            Html::redirect(KnowledgeBase::viewUrl($saved, true) . '#ac-kb-vis');
        }
        Session::addMessageAfterRedirect(htmlescape($isNew ? 'Artigo criado.' : 'Artigo salvo.'));
        Html::redirect(KnowledgeBase::viewUrl($saved));
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        Html::redirect($isNew ? KnowledgeBase::viewUrl() : KnowledgeBase::viewUrl($id, true));
    }
}

$edit = isset($_GET['edit']);
if (!$isNew && !$edit) {
    // Conta a visita como a tela nativa
    $kb->updateCounter();
    $kb->getFromDB($id);
}
Html::header($isNew ? 'Novo artigo' : (string) $kb->fields['name'], '', 'ac_kb');
TemplateRenderer::getInstance()->display('@ativacentral/knowledge_view.html.twig', KnowledgeBase::viewData($kb, $isNew, $edit));
Html::footer();
