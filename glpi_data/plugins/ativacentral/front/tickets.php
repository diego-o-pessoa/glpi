<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\TicketsList;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Tela "Chamados" do Super-Admin no estilo do Ativa Central.
Session::checkCentralAccess();
if (!Session::haveRightsOr('ticket', [Ticket::READALL, Ticket::READMY, Ticket::READGROUP, Ticket::READASSIGN])) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['bulk_status'])) {
    // Status em lote: o texto do cancelamento ou da solucao vale para todos os marcados
    if (!Session::haveRight('ticket', UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    GlpiPlugin\Ativacentral\BulkStatus::handlePost($_POST, false);
    Html::redirect(TicketsList::url());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'tickets';
Html::header('Chamados', '', 'helpdesk', 'ticket');
// Erro ao montar a lista: mostra o motivo na tela e grava no log, em vez do
// "erro inesperado" do GLPI (que nao diz o que houve).
try {
    $html = TemplateRenderer::getInstance()->render('@ativacentral/tickets.html.twig', TicketsList::data(TicketsList::PAGE_LIMIT));
    echo $html;
} catch (Throwable $e) {
    Toolbox::logInFile('ativacentral', sprintf(
        "Lista de chamados (usuario %d, perfil %d): %s em %s:%d\n%s\n",
        (int) Session::getLoginUserID(),
        (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    ));
    echo '<div class="alert alert-danger m-3"><b>Não foi possível montar a lista de chamados.</b><br>'
        . htmlescape($e->getMessage()) . '<br><small>' . htmlescape(basename($e->getFile()) . ':' . $e->getLine()) . '</small></div>';
}
Html::footer();
