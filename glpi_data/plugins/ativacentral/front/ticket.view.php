<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\TicketView;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Tela do chamado para os atendentes (conversa, situacao, aprovacao).
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$ticket = new Ticket();
if ($id <= 0 || !$ticket->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$ticket->canViewItem()) {
    throw new AccessDeniedHttpException();
}
$tab = (string) ($_GET['tab'] ?? 'chat');
if (!isset(TicketView::TABS[$tab])) {
    $tab = 'chat';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        GlpiPlugin\Ativacentral\Perf::mark('handle');
        Session::addMessageAfterRedirect(htmlescape(TicketView::handle($ticket, $_POST)));
        GlpiPlugin\Ativacentral\Perf::mark('handled');
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(TicketView::url($id, $tab));
}

// Melhoria: mesma tela (conversa, resposta, documentos), mas no menu Melhorias.
$improvementNumber = GlpiPlugin\Ativacentral\Improvements::number($id);
if ($improvementNumber > 0) {
    $GLOBALS['ATIVACENTRAL_SECTION'] = 'improvements';
    Html::header('Melhoria #' . $improvementNumber, '', 'ac_improvements');
} else {
    $GLOBALS['ATIVACENTRAL_SECTION'] = 'tickets';
    Html::header('Chamado #' . GlpiPlugin\Ativacentral\TicketNumbers::of($id), '', 'helpdesk', 'ticket');
}
GlpiPlugin\Ativacentral\Perf::mark('header');
$acViewData = TicketView::viewData($ticket, $tab);
GlpiPlugin\Ativacentral\Perf::mark('data');
TemplateRenderer::getInstance()->display('@ativacentral/ticket_view.html.twig', $acViewData);
GlpiPlugin\Ativacentral\Perf::mark('render');
Html::footer();
