<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ProjectPage;
use GlpiPlugin\Ativacentral\TaskForm;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Tela simplificada de tarefa do projeto: criar (?projects_id=N) e editar (?id=N).
Session::checkCentralAccess();

$taskId = (int) ($_GET['id'] ?? 0);
$task = null;
$project = new Project();
if ($taskId > 0) {
    $task = new ProjectTask();
    if (!$task->getFromDB($taskId) || (int) ($task->fields['is_deleted'] ?? 0) === 1 || !$project->getFromDB((int) $task->fields['projects_id'])) {
        throw new NotFoundHttpException();
    }
    if (!$task->can($taskId, READ)) {
        throw new AccessDeniedHttpException();
    }
    $canSave = $task->can($taskId, UPDATE);
} else {
    $projectId = (int) ($_GET['projects_id'] ?? 0);
    if ($projectId <= 0 || !$project->getFromDB($projectId)) {
        throw new NotFoundHttpException();
    }
    $canSave = ProjectTask::canCreate() && $project->can($projectId, READ);
    if (!$canSave) {
        throw new AccessDeniedHttpException();
    }
}

$error = '';
$old = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$canSave) {
        throw new AccessDeniedHttpException();
    }
    if ($task !== null && isset($_POST['delete'])) {
        if (!$task->can($taskId, DELETE)) {
            throw new AccessDeniedHttpException();
        }
        // Exclui de vez (a lixeira do GLPI deixava a tarefa nos relatorios)
        TaskForm::purge($task);
        Session::addMessageAfterRedirect('Tarefa excluída.');
        Html::redirect(ProjectPage::url((int) $project->getID(), 'tasks'));
    }
    if ($task !== null && isset($_POST['note_content'])) {
        try {
            TaskForm::addNote($task, (string) $_POST['note_content']);
            Session::addMessageAfterRedirect('Atualização registrada.');
        } catch (InvalidArgumentException $exception) {
            Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
        }
        Html::redirect(TaskForm::editUrl($taskId));
    }
    if ($task !== null && ($_POST['approval_action'] ?? '') === 'resubmit') {
        // Reprovada e corrigida: pede a aprovacao de novo
        try {
            $done = GlpiPlugin\Ativacentral\TaskApproval::finish($task, $project, (int) Session::getLoginUserID());
            Session::addMessageAfterRedirect($done ? 'Tarefa concluída.' : 'Aprovação pedida de novo ao gestor.');
        } catch (InvalidArgumentException $exception) {
            Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
        }
        Html::redirect(TaskForm::editUrl($taskId));
    }
    if ($task !== null && isset($_POST['approval_action'])) {
        // Gestor aprova ou reprova a tarefa encerrada.
        try {
            if ($_POST['approval_action'] === 'approve') {
                GlpiPlugin\Ativacentral\TaskApproval::approve($task, $project, (int) Session::getLoginUserID());
                Session::addMessageAfterRedirect('Tarefa aprovada e concluída.');
            } else {
                GlpiPlugin\Ativacentral\TaskApproval::reject($task, $project, (int) Session::getLoginUserID(), (string) ($_POST['reason'] ?? ''));
                Session::addMessageAfterRedirect('Tarefa reprovada: voltou para "Em andamento" e a data de fim foi limpa.');
            }
        } catch (InvalidArgumentException $exception) {
            Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
            Html::redirect(TaskForm::editUrl($taskId));
        }
        Html::redirect(ProjectPage::url((int) $project->getID(), 'tasks'));
    }
    try {
        TaskForm::save($project, $task, $_POST);
        Session::addMessageAfterRedirect(TaskForm::$notice !== '' ? TaskForm::$notice : ($task === null ? 'Tarefa criada.' : 'Tarefa salva.'));
        if (GlpiPlugin\Ativacentral\ProjectClosure::$notice !== '') {
            Session::addMessageAfterRedirect(htmlescape(GlpiPlugin\Ativacentral\ProjectClosure::$notice));
        }
        Html::redirect(ProjectPage::url((int) $project->getID(), 'tasks'));
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
        $old = $_POST + ['team' => []];
    }
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'projects';
Html::header($task === null ? 'Nova tarefa' : (string) $task->fields['name'], '', 'ac_project');
TemplateRenderer::getInstance()->display('@ativacentral/task_form.html.twig', TaskForm::viewData($project, $task, $old, $error) + ['can_save' => $canSave]);
Html::footer();
