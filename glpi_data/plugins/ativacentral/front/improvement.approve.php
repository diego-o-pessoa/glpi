<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\TicketForm;
use GlpiPlugin\Ativacentral\TicketView;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Tela da melhoria: detalhes, aprovacao do gestor (horas, prioridade,
// ferramenta, modulo), mudar o tipo para Servico e lembrar o gestor.
// No Super-Admin abre dentro do GLPI; no Self-Service, pagina propria.
Session::checkLoginUser();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$ticket = new Ticket();
if ($id <= 0 || !$ticket->getFromDB($id) || !empty($ticket->fields['is_deleted'])) {
    throw new NotFoundHttpException();
}
// Virou servico: e um chamado normal agora.
if (!Improvements::isImprovement($id)) {
    Html::redirect(Session::getCurrentInterface() === 'central' ? TicketView::url($id) : Shell::glpiUrl('/'));
}
$me = (int) Session::getLoginUserID();
// Aprovada ou reprovada: no Super-Admin segue na tela do chamado (conversa,
// resposta ao usuario, documentos) com os dados da melhoria ao lado.
if (Session::getCurrentInterface() === 'central' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && in_array(Improvements::row($id)['status'], ['approved', 'refused'], true)) {
    Html::redirect(TicketView::url($id));
}
$canDecide = Improvements::canDecide($id, $me);
$isApprover = in_array($me, Improvements::approvers($id), true);
if (!$canDecide && !$isApprover && !$ticket->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

$error = '';
$done = '';
$old = $_POST;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['decision'] ?? 'approve')) {
            case 'refuse':
                // Janela "Reprovar": tipo errado (vira chamado) ou rejeitar de vez.
                if (($_POST['refuse_mode'] ?? '') === 'type') {
                    // Assunto, categoria/subcategoria, modulo e tipo escolhidos na janela
                    $rc = Improvements::reclassifyInput($_POST);
                    $kind = $rc['kind'];
                    Improvements::convertTo($id, $me, $kind);
                    Improvements::reclassify($id, $rc);
                    Improvements::privateNote($id, (string) ($_POST['type_note'] ?? ''));
                    Session::addMessageAfterRedirect('Tipo alterado para ' . GlpiPlugin\Ativacentral\Statuses::KINDS[$kind][0] . ': agora é o chamado #' . GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . '.');
                    Html::redirect(Session::getCurrentInterface() === 'central' ? TicketView::url($id) : Shell::glpiUrl('/'));
                }
                Improvements::refuse($id, $me, (string) ($_POST['reason'] ?? ''), (string) ($_POST['reason_code'] ?? 'other'), !empty($_POST['notify_requester']));
                $done = 'refused';
                break;
            case 'kind':
                $kind = (string) ($_POST['kind'] ?? 'improvement');
                if ($kind === 'improvement') {
                    break;
                }
                Improvements::convertTo($id, $me, $kind);
                Session::addMessageAfterRedirect('Tipo alterado para ' . GlpiPlugin\Ativacentral\Statuses::KINDS[$kind][0] . ': agora é o chamado #' . GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . '.');
                Html::redirect(Session::getCurrentInterface() === 'central' ? TicketView::url($id) : Shell::glpiUrl('/'));
                break;
            case 'remind':
                Improvements::remind($id);
                $done = 'reminded';
                break;
            default:
                Improvements::approve($id, $me, $_POST);
                $done = 'approved';
                if (Session::getCurrentInterface() === 'central') {
                    Session::addMessageAfterRedirect('Melhoria aprovada. Agora é só acompanhar e responder ao usuário por aqui.');
                    Html::redirect(TicketView::url($id));
                }
        }
        $canDecide = Improvements::canDecide($id, $me);
        $old = [];
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}

$known = Improvements::known();
$central = Session::getCurrentInterface() === 'central';
$data = [
    'id'          => $id,
    'subject'     => (string) $ticket->fields['name'],
    'content'     => trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '</p>'], "\n", html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES, 'UTF-8'))), ENT_QUOTES, 'UTF-8')),
    'created'     => date('d/m/Y H:i', strtotime((string) $ticket->fields['date'])),
    'imp'         => Improvements::summary($id, $me),
    'can_decide'  => $canDecide,
    'done'        => $done,
    'error'       => $error,
    'old'         => $old,
    'priorities'  => TicketForm::PRIORITIES,
    'refuse_reasons' => Improvements::REFUSE_REASONS,
    'techs'       => Improvements::techOptions($id),
    'rc'          => Improvements::reclassifyData($id),
    'kinds'       => array_map(static fn (array $k): string => $k[0], GlpiPlugin\Ativacentral\Statuses::KINDS),
    'tool_default'  => Improvements::toolFor((int) $ticket->fields['itilcategories_id']),
    'known_tools'   => Improvements::TOOLS,
    'known_modules' => Improvements::MODULES,
    'csrf'        => Session::getNewCSRFToken(),
    'action'      => Shell::url('/front/improvement.approve.php'),
    'embedded'    => $central,
    'open_refuse' => !empty($_GET['refuse']) && $done === '',
    'back'        => $central ? Improvements::url() : Shell::glpiUrl('/'),
    'ticket_url'  => $central ? TicketView::url($id) : '',
    'can_delete'  => $central && Session::haveRight('ticket', PURGE),
    'delete_url'  => Shell::url('/front/tickets.delete.php'),
    'css_url'     => Shell::assetUrl('css/app.css'),
];

if ($central) {
    $GLOBALS['ATIVACENTRAL_SECTION'] = 'improvements';
    Html::header('Melhoria #' . (int) ($data['imp']['number'] ?? 0), '', 'ac_improvements');
    TemplateRenderer::getInstance()->display('@ativacentral/improvement_approve.html.twig', $data);
    Html::footer();
} else {
    header('Content-Type: text/html; charset=utf-8');
    TemplateRenderer::getInstance()->display('@ativacentral/improvement_approve.html.twig', $data);
}
