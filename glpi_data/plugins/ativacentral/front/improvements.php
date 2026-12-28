<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Improvements;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Tela "Melhorias" (abaixo de Chamados): chamados do tipo Melhoria aprovados
// pelo gestor, com ferramenta, modulo, horas e datas; abas para aguardando e reprovadas.
Session::checkCentralAccess();
if (!Session::haveRightsOr('ticket', [Ticket::READALL, Ticket::READMY, Ticket::READGROUP, Ticket::READASSIGN])) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['improvement_save'])) {
    // Edicao pelo T.I.: horas, prioridade, ferramenta, modulo e previsao.
    if (!Session::haveRight('ticket', UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        Improvements::update((int) ($_POST['tickets_id'] ?? 0), $_POST);
        Session::addMessageAfterRedirect('Melhoria atualizada.');
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Improvements::url());
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['improvement_to_ticket'])) {
    // Melhoria recusada vira chamado normal (assunto, subcategoria, modulo e tipo da janela), reaberto para o T.I.
    $tid = (int) ($_POST['tickets_id'] ?? 0);
    try {
        $rc = Improvements::reclassifyInput($_POST);
        Improvements::refusedToTicket($tid, (int) Session::getLoginUserID(), $rc['kind']);
        Improvements::reclassify($tid, $rc);
        Session::addMessageAfterRedirect('A melhoria recusada virou o chamado #' . GlpiPlugin\Ativacentral\TicketNumbers::of((int) $tid) . '.');
        Html::redirect(\GlpiPlugin\Ativacentral\TicketView::url($tid));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Improvements::url() . '?tab=refused');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['improvement_bulk_status'])) {
    // Status em lote: o texto do cancelamento ou da entrega vale para todas as marcadas
    if (!Session::haveRight('ticket', UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    $status = (string) ($_POST['status'] ?? '');
    try {
        $res = Improvements::bulkStatus((array) ($_POST['ids'] ?? []), $status, (string) ($_POST['text'] ?? ''));
        if ($res['done'] > 0) {
            $n = $res['done'];
            $what = match ($status) {
                'cancelled' => $n === 1 ? 'cancelada' : 'canceladas',
                'done'      => ($n === 1 ? 'finalizada' : 'finalizadas') . ', aguardando o aceite de quem pediu',
                default     => 'com o status ' . \GlpiPlugin\Ativacentral\Statuses::STATUS[$status][0],
            };
            Session::addMessageAfterRedirect(htmlescape($n . ($n === 1 ? ' melhoria ' : ' melhorias ') . $what . '.'));
        }
        if ($res['skipped'] !== []) {
            Session::addMessageAfterRedirect('Ficaram de fora:<br>' . implode('<br>', array_map('htmlescape', $res['skipped'])), false, WARNING);
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    $tab = (string) ($_POST['tab'] ?? '');
    Html::redirect(Improvements::url() . (in_array($tab, ['refused', 'cancelled'], true) ? '?tab=' . $tab : ''));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'improvements';
Html::header('Melhorias', '', 'ac_improvements');
TemplateRenderer::getInstance()->display('@ativacentral/improvements.html.twig', Improvements::listData((string) ($_GET['tab'] ?? 'approved')));
Html::footer();
