<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ProjectClosure;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Avaliacao do projeto pelo solicitante (nota de 1 a 5). Pagina propria,
// sem o menu do GLPI: abre igual para quem usa o Super-Admin ou o Self-Service.
Session::checkLoginUser();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$project = new Project();
if ($id <= 0 || !$project->getFromDB($id) || !empty($project->fields['is_deleted'])) {
    throw new NotFoundHttpException();
}
$me = (int) Session::getLoginUserID();
$closure = ProjectClosure::view($project, $me);
// Ve a pagina: o solicitante, o gerente ou quem pode ver o projeto.
if (!$closure['is_requester'] && !$closure['is_manager'] && !$closure['is_writer'] && !$project->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

$error = '';
$done = false;
$saved = false;
$old = ['rating' => 0, 'comment' => ''];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['summary_save'])) {
        // Responsavel pelo projeto conta o que foi feito
        try {
            ProjectClosure::saveSummary($project, $me, (string) ($_POST['summary'] ?? ''));
            $saved = true;
            $closure = ProjectClosure::view($project, $me);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    } else {
        $old = ['rating' => (int) ($_POST['rating'] ?? 0), 'comment' => (string) ($_POST['comment'] ?? '')];
        try {
            ProjectClosure::rate($project, $me, $old['rating'], $old['comment']);
            $done = true;
            $closure = ProjectClosure::view($project, $me);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }
}

$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
$back = $isHelpdesk
    ? (is_file(GLPI_ROOT . '/plugins/painel/front/project_view.php') ? Shell::glpiUrl('/plugins/painel/front/project_view.php?id=' . $id) : Shell::glpiUrl('/'))
    : Shell::url('/front/project.view.php?id=' . $id);

header('Content-Type: text/html; charset=utf-8');
TemplateRenderer::getInstance()->display('@ativacentral/project_rate.html.twig', [
    'id'       => $id,
    'name'     => (string) $project->fields['name'],
    'manager'  => GlpiPlugin\Ativacentral\TaskApproval::userName((int) $project->fields['users_id']),
    'c'        => $closure,
    'error'    => $error,
    'done'     => $done,
    'saved'    => $saved,
    'old'      => $old,
    'csrf'     => Session::getNewCSRFToken(),
    'action'   => Shell::url('/front/project.rate.php'),
    'back'     => $back,
]);
