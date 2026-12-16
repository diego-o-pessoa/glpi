<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ProjectPage;
use GlpiPlugin\Ativacentral\ProjectTaskImport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Importar tarefas de um projeto por planilha: enviar -> conferir (nada gravado) -> importar.
// O arquivo fica na pasta temporaria do GLPI ate importar ou cancelar.
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$project = new Project();
if ($id <= 0 || !$project->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!ProjectTask::canCreate() || !$project->can($id, UPDATE)) {
    throw new AccessDeniedHttpException();
}

if (isset($_GET['model'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="modelo-tarefas-projeto.csv"');
    echo ProjectTaskImport::modelCsv();
    return;
}

$self = Shell::url('/front/project.tasks.import.php') . '?id=' . $id;
$back = ProjectPage::url($id, 'tasks');
$job = $_SESSION['ac_ptask_import'][$id] ?? null;
$path = is_array($job) ? GLPI_TMP_DIR . '/' . basename((string) $job['file']) : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$drop = static function () use ($path, $id): void {
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
    unset($_SESSION['ac_ptask_import'][$id]);
};

if ($method === 'POST' && isset($_POST['upload'])) {
    $drop();
    $f = $_FILES['sheet'] ?? null;
    try {
        if (!is_array($f) || (int) ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Escolha a planilha para enviar.');
        }
        $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new InvalidArgumentException('Envie uma planilha .xlsx, .xls ou .csv.');
        }
        $file = 'acptk_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file((string) $f['tmp_name'], GLPI_TMP_DIR . '/' . $file)) {
            throw new InvalidArgumentException('Não foi possível receber o arquivo.');
        }
        ProjectTaskImport::read(GLPI_TMP_DIR . '/' . $file, (string) $f['name']);
        $_SESSION['ac_ptask_import'][$id] = ['file' => $file, 'name' => (string) $f['name']];
    } catch (InvalidArgumentException $e) {
        if (isset($file) && is_file(GLPI_TMP_DIR . '/' . $file)) {
            @unlink(GLPI_TMP_DIR . '/' . $file);
        }
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($self);
}

if ($method === 'POST' && isset($_POST['cancel'])) {
    $drop();
    Html::redirect($self);
}

if ($method === 'POST' && isset($_POST['import']) && $path !== '' && is_file($path)) {
    try {
        $plan = ProjectTaskImport::plan($project, ProjectTaskImport::read($path, (string) $job['name']));
        $_SESSION['ac_ptask_import_done'][$id] = ProjectTaskImport::run($project, $plan) + ['total' => $plan['counts']['import']];
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    $drop();
    Html::redirect($self . '&done=1');
}

$data = [
    'css_url'   => Shell::assetUrl('css/app.css'),
    'action'    => $self,
    'back'      => $back,
    'model_url' => $self . '&model=1',
    'project'   => (string) $project->fields['name'],
    'csrf'      => Session::getNewCSRFToken(),
    'step'      => 1,
    'labels'    => ProjectTaskImport::LABELS,
];
if (isset($_GET['done']) && isset($_SESSION['ac_ptask_import_done'][$id])) {
    $data['step'] = 3;
    $data['done'] = $_SESSION['ac_ptask_import_done'][$id];
    unset($_SESSION['ac_ptask_import_done'][$id]);
} elseif ($path !== '' && is_file($path)) {
    try {
        $read = ProjectTaskImport::read($path, (string) $job['name']);
        $plan = ProjectTaskImport::plan($project, $read);
        $data['step'] = 2;
        $data['file_name'] = (string) $job['name'];
        $data['sheet'] = $read['sheet'];
        $data['header_row'] = $read['header_row'];
        $data['columns'] = $read['columns'];
        $data['missing'] = array_values(array_diff(array_keys(ProjectTaskImport::LABELS), $read['columns']));
        $data['items'] = $plan['items'];
        $data['counts'] = $plan['counts'];
    } catch (InvalidArgumentException $e) {
        $drop();
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
        Html::redirect($self);
    }
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'projects';
Html::header('Importar tarefas', '', 'ac_project');
TemplateRenderer::getInstance()->display('@ativacentral/project_tasks_import.html.twig', $data);
Html::footer();
