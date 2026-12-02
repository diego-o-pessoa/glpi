<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\StatesPage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cadastros > Status de itens (lista com filtro por tipo de item).
Session::checkCentralAccess();
if (!State::canView()) {
    throw new AccessDeniedHttpException();
}
// Excluir em massa (selecao da lista).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['bulk_delete'])) {
    $state = new State();
    $done = 0;
    foreach ((array) ($_POST['ids'] ?? []) as $sid) {
        $sid = (int) $sid;
        if ($sid > 0 && $state->getFromDB($sid) && $state->can($sid, PURGE) && $state->delete(['id' => $sid], true)) {
            $done++;
        }
    }
    Session::addMessageAfterRedirect(htmlescape($done . ($done === 1 ? ' status excluído.' : ' status excluídos.')));
    Html::redirect(StatesPage::listUrl((string) ($_GET['type'] ?? '')));
}

Html::header('Status de itens', '', 'ac_registers');
TemplateRenderer::getInstance()->display('@ativacentral/states.html.twig', StatesPage::listData((string) ($_GET['type'] ?? '')));
Html::footer();
