<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ProjectPage;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Tela do projeto no estilo do Ativa Central (Etapa 2 do Super-Admin).
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$project = new Project();
if ($id <= 0 || !$project->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$project->can($id, READ)) {
    throw new AccessDeniedHttpException();
}

// Andamento e datas reais atualizados (calculo do plugin Painel, se estiver ativo).
$progressFile = GLPI_ROOT . '/plugins/painel/inc/progress.php';
if (!function_exists('painel_project_recalc') && is_file($progressFile) && (new Plugin())->isActivated('painel')) {
    require_once $progressFile;
}
if (function_exists('painel_project_recalc')) {
    painel_project_recalc($id);
    $project->getFromDB($id);
}

$tab = (string) ($_GET['tab'] ?? 'main');
if (!isset(ProjectPage::TABS[$tab])) {
    $tab = 'main';
}

$message = '';
$error = '';
$old = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['blueprint_add'])) {
    // Aba Tarefas: trazer fases (com as tarefas) do modelo padrao.
    if (!ProjectTask::canCreate() || !$project->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    $keys = GlpiPlugin\Ativacentral\ProjectBlueprint::keysFrom(['blueprint' => 'custom'] + $_POST);
    $created = $keys !== [] ? GlpiPlugin\Ativacentral\ProjectBlueprint::apply($project, $keys) : 0;
    Session::addMessageAfterRedirect(
        $created > 0 ? ($created === 1 ? 'Fase adicionada com as tarefas do modelo.' : $created . ' fases adicionadas com as tarefas do modelo.') : 'Nenhuma fase adicionada (escolha uma fase que o projeto ainda não tenha).',
        false,
        $created > 0 ? INFO : WARNING
    );
    Html::redirect(ProjectPage::url($id, 'tasks'));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['closure_action'])) {
    // Encerramento: pedir a avaliacao ao solicitante ou encerrar o projeto (gerente).
    $me = (int) Session::getLoginUserID();
    // So vai se quem encerra mexeu no texto: senao vale o que o responsavel gravou
    $clean = static fn ($v): string => trim(str_replace("\r\n", "\n", (string) $v));
    $text = (string) ($_POST['summary'] ?? '');
    $changed = isset($_POST['summary']) && $clean($text) !== $clean($_POST['summary_was'] ?? '');
    try {
        // O texto e do responsavel (equipe); pedir e encerrar, so do gerente
        if ($_POST['closure_action'] !== 'summary' && !GlpiPlugin\Ativacentral\TaskApproval::canApprove($project, $me)) {
            throw new InvalidArgumentException('Só o gerente do projeto pode fazer isso.');
        }
        if ($_POST['closure_action'] === 'close') {
            GlpiPlugin\Ativacentral\ProjectClosure::close($project, $me, $changed ? $text : null);
            Session::addMessageAfterRedirect('Projeto encerrado.');
        } elseif ($_POST['closure_action'] === 'summary') {
            GlpiPlugin\Ativacentral\ProjectClosure::saveSummary($project, $me, (string) ($_POST['summary'] ?? ''));
            Session::addMessageAfterRedirect('O que foi feito foi salvo.');
        } else {
            GlpiPlugin\Ativacentral\ProjectClosure::request($project, $me);
            Session::addMessageAfterRedirect(htmlescape(GlpiPlugin\Ativacentral\ProjectClosure::$notice));
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(ProjectPage::url($id));
}
// Arrastar e soltar na aba Tarefas: nova principal e ordem dos irmaos.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['task_order'])) {
    try {
        GlpiPlugin\Ativacentral\TaskOrder::move($project, (int) ($_POST['task_id'] ?? 0), (int) ($_POST['parent_id'] ?? 0), (array) ($_POST['order'] ?? []));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(ProjectPage::url($id, 'tasks'));
}
// Copiar tarefa filha para a mesma principal.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['task_copy'])) {
    try {
        $newId = GlpiPlugin\Ativacentral\TaskOrder::copy($project, (int) $_POST['task_copy']);
        Session::addMessageAfterRedirect('Tarefa copiada.');
        Html::redirect(GlpiPlugin\Ativacentral\TaskForm::editUrl($newId));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(ProjectPage::url($id, 'tasks'));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['team_action'])) {
    // Aba Equipe: adicionar/remover membros.
    try {
        Session::addMessageAfterRedirect(GlpiPlugin\Ativacentral\ProjectTeamView::handle($project, $_POST));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(ProjectPage::url($id, 'team'));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['delete'])) {
        if (!$project->can($id, DELETE)) {
            throw new AccessDeniedHttpException();
        }
        // exclui de vez (com tarefas e equipe); antes ia para a lixeira e
        // continuava aparecendo em consultas. Sem direito de apagar de vez,
        // segue para a lixeira como antes
        $project->delete(['id' => $id], $project->can($id, PURGE));
        Html::redirect(Shell::url('/front/projects.php'));
    }
    if (!$project->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        ProjectPage::save($project, $_POST);
        Session::addMessageAfterRedirect('Projeto salvo.');
        Html::redirect(ProjectPage::url($id));
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
        $old = $_POST;
    }
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'projects';
Html::header((string) $project->fields['name'], '', 'ac_project');
TemplateRenderer::getInstance()->display('@ativacentral/project_view.html.twig', ProjectPage::viewData($project, $tab, $message, $error, $old));
Html::footer();
