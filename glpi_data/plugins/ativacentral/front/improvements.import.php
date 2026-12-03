<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ImprovementImport;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Importar melhorias por planilha: enviar -> conferir (nada gravado) -> importar.
// O arquivo fica na pasta temporaria do GLPI ate importar ou cancelar.
Session::checkCentralAccess();
if (!Session::haveRight('ticket', CREATE) || !Session::haveRight('ticket', UPDATE)) {
    throw new AccessDeniedHttpException();
}

$self = Shell::url('/front/improvements.import.php');
$job = $_SESSION['ac_imp_import'] ?? null;
$path = is_array($job) ? GLPI_TMP_DIR . '/' . basename((string) $job['file']) : '';
$opts = [
    'other' => in_array($_REQUEST['other'] ?? '', ['imp', 'ticket'], true) ? (string) $_REQUEST['other'] : '',
    'dups'  => !isset($_REQUEST['opts']) || !empty($_REQUEST['dups']),
];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$drop = static function () use ($path): void {
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
    unset($_SESSION['ac_imp_import']);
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
        $file = 'acimp_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file((string) $f['tmp_name'], GLPI_TMP_DIR . '/' . $file)) {
            throw new InvalidArgumentException('Não foi possível receber o arquivo.');
        }
        ImprovementImport::read(GLPI_TMP_DIR . '/' . $file, (string) $f['name']);
        $_SESSION['ac_imp_import'] = ['file' => $file, 'name' => (string) $f['name']];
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

// Importa em lotes (chamadas em sequencia pela pagina) para nao estourar o tempo da requisicao:
// a fila com as linhas conferidas fica num arquivo temporario.
if ($method === 'POST' && isset($_POST['import']) && $path !== '' && is_file($path)) {
    $plan = ImprovementImport::plan(ImprovementImport::read($path, (string) $job['name']), $opts['other'], $opts['dups']);
    $queue = array_values(array_filter($plan['items'], static fn (array $it): bool => $it['result'] !== 'skip'));
    $qfile = 'acimpq_' . bin2hex(random_bytes(8)) . '.json';
    file_put_contents(GLPI_TMP_DIR . '/' . $qfile, json_encode($queue));
    $drop();
    $_SESSION['ac_imp_queue'] = ['file' => $qfile, 'total' => count($queue), 'created' => 0, 'failed' => []];
    Html::redirect($self . '?run=1');
}

$q = $_SESSION['ac_imp_queue'] ?? null;
// Lote via fetch (sem recarregar a pagina): processa 10 e responde o andamento em JSON
if (isset($_GET['batch']) && is_array($q)) {
    $qpath = GLPI_TMP_DIR . '/' . basename((string) $q['file']);
    $queue = is_file($qpath) ? (array) json_decode((string) file_get_contents($qpath), true) : [];
    @set_time_limit(0);
    ignore_user_abort(true);
    $batch = array_splice($queue, 0, 10);
    if ($batch) {
        $r = ImprovementImport::run(['items' => $batch]);
        $q['created'] += $r['created'];
        $q['failed'] = array_merge($q['failed'], $r['failed']);
    }
    $finished = !$queue;
    if ($finished) {
        @unlink($qpath);
        unset($_SESSION['ac_imp_queue']);
        $_SESSION['ac_imp_import_done'] = ['created' => $q['created'], 'failed' => $q['failed'], 'total' => $q['total']];
    } else {
        file_put_contents($qpath, json_encode($queue));
        $_SESSION['ac_imp_queue'] = $q;
    }
    header('Content-Type: application/json');
    echo json_encode(['done' => $q['total'] - count($queue), 'total' => $q['total'], 'created' => $q['created'], 'finished' => $finished]);
    return;
}
if (isset($_GET['run']) && is_array($q)) {
    $GLOBALS['ATIVACENTRAL_SECTION'] = 'improvements';
    Html::header('Importar melhorias', '', 'ac_improvements');
    TemplateRenderer::getInstance()->display('@ativacentral/improvements_import.html.twig', [
        'css_url' => Shell::assetUrl('css/app.css'), 'action' => $self, 'back' => Improvements::url(),
        'step' => 3, 'labels' => [], 'opts' => $opts,
        'running' => ['done' => 0, 'total' => $q['total'], 'batch' => $self . '?batch=1', 'done_url' => $self . '?done=1'],
    ]);
    Html::footer();
    return;
}

$data = [
    'css_url'   => Shell::assetUrl('css/app.css'),
    'action'    => $self,
    'back'      => Improvements::url(),
    'csrf'      => Session::getNewCSRFToken(),
    'step'      => 1,
    'opts'      => $opts,
    'labels'    => ImprovementImport::LABELS,
];
if (isset($_GET['done']) && isset($_SESSION['ac_imp_import_done'])) {
    $data['step'] = 3;
    $data['done'] = $_SESSION['ac_imp_import_done'];
    unset($_SESSION['ac_imp_import_done']);
} elseif ($path !== '' && is_file($path)) {
    try {
        $read = ImprovementImport::read($path, (string) $job['name']);
        $plan = ImprovementImport::plan($read, $opts['other'], $opts['dups']);
        $data['step'] = 2;
        $data['file_name'] = (string) $job['name'];
        $data['sheet'] = $read['sheet'];
        $data['header_row'] = $read['header_row'];
        $data['columns'] = $read['columns'];
        $data['missing'] = array_values(array_diff(array_keys(ImprovementImport::LABELS), $read['columns']));
        $data['items'] = $plan['items'];
        $data['counts'] = $plan['counts'];
    } catch (InvalidArgumentException $e) {
        $drop();
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
        Html::redirect($self);
    }
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'improvements';
Html::header('Importar melhorias', '', 'ac_improvements');
TemplateRenderer::getInstance()->display('@ativacentral/improvements_import.html.twig', $data);
Html::footer();
