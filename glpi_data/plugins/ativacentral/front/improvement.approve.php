<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\TaskApproval;
use GlpiPlugin\Ativacentral\TicketForm;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Aprovacao da melhoria pelo gestor (pagina propria, sem o menu do GLPI:
// abre igual para quem usa o Super-Admin ou o Self-Service).
Session::checkLoginUser();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$ticket = new Ticket();
if ($id <= 0 || !$ticket->getFromDB($id) || !empty($ticket->fields['is_deleted']) || !Improvements::isImprovement($id)) {
    throw new NotFoundHttpException();
}
$me = (int) Session::getLoginUserID();
$canDecide = Improvements::canDecide($id, $me);
if (!$canDecide && !$ticket->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

$error = '';
$done = '';
$old = $_POST;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (($_POST['decision'] ?? '') === 'refuse') {
            Improvements::refuse($id, $me, (string) ($_POST['reason'] ?? ''));
            $done = 'refused';
        } else {
            Improvements::approve($id, $me, $_POST);
            $done = 'approved';
        }
        $canDecide = false;
        $old = [];
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}

$requesters = [];
foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id, 'type' => 1]]) as $r) {
    $requesters[] = TaskApproval::userName((int) $r['users_id']);
}
$known = Improvements::known();
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';

header('Content-Type: text/html; charset=utf-8');
TemplateRenderer::getInstance()->display('@ativacentral/improvement_approve.html.twig', [
    'id'          => $id,
    'subject'     => (string) $ticket->fields['name'],
    'content'     => trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '</p>'], "\n", html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES, 'UTF-8'))), ENT_QUOTES, 'UTF-8')),
    'requester'   => implode(', ', array_filter($requesters)),
    'created'     => date('d/m/Y H:i', strtotime((string) $ticket->fields['date'])),
    'imp'         => Improvements::summary($id, $me),
    'can_decide'  => $canDecide,
    'done'        => $done,
    'error'       => $error,
    'old'         => $old,
    'priorities'  => TicketForm::PRIORITIES,
    'known_tools'   => $known['tools'],
    'known_modules' => $known['modules'],
    'csrf'        => Session::getNewCSRFToken(),
    'action'      => Shell::url('/front/improvement.approve.php'),
    'back'        => $isHelpdesk ? Shell::glpiUrl('/') : GlpiPlugin\Ativacentral\TicketView::url($id),
]);
