<?php

declare(strict_types=1);

// Anexos das tarefas de projeto no Self-Service.
// GET  ?task=T&doc=D  -> baixa o arquivo (so quem ve o projeto da tarefa).
// POST task_id, project_id, files[] -> anexa (quem esta na tarefa ou o gerente).

if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';

if (Session::getLoginUserID() === false) {
    http_response_code(403);
    exit;
}

$uid = (int) Session::getLoginUserID();
$myGroups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));

/** Projeto da tarefa, se a pessoa tem acesso a ele (e a tarefa esta nele). */
$accessTask = static function (int $taskId) use ($uid, $myGroups): ?array {
    global $DB;
    $row = $DB->request(['SELECT' => ['projects_id'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['id' => $taskId, 'is_deleted' => 0]])->current();
    if (!$row) {
        return null;
    }
    $detail = painel_project_detail((int) $row['projects_id'], $uid, $myGroups);
    if ($detail === null || !isset($detail['tasks_map'][$taskId])) {
        return null;
    }
    return $detail;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $taskId = (int) ($_GET['task'] ?? 0);
    $docId = (int) ($_GET['doc'] ?? 0);
    $linked = countElementsInTable('glpi_documents_items', ['documents_id' => $docId, 'itemtype' => 'ProjectTask', 'items_id' => $taskId]) > 0;
    $doc = new Document();
    if ($accessTask($taskId) === null || !$linked || !$doc->getFromDB($docId) || (int) $doc->fields['is_deleted'] === 1) {
        http_response_code(404);
        echo 'Arquivo não encontrado ou sem acesso.';
        exit;
    }
    $path = GLPI_DOC_DIR . '/' . $doc->fields['filepath'];
    if ((string) $doc->fields['filepath'] === '' || !is_file($path)) {
        http_response_code(404);
        echo 'Arquivo não encontrado.';
        exit;
    }
    $name = (string) ($doc->fields['filename'] ?: 'arquivo');
    $mime = (string) ($doc->fields['mime'] ?: 'application/octet-stream');
    // Imagens e PDF abrem no navegador; o resto baixa.
    $inline = preg_match('#^(image/(png|jpe?g|gif|webp)|application/pdf)$#i', $mime) === 1;
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$respond = static function (array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload + ['csrf' => Session::getNewCSRFToken()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

$taskId = (int) ($_POST['task_id'] ?? 0);
$projectId = (int) ($_POST['project_id'] ?? 0);
$detail = $accessTask($taskId);
if ($detail === null || (int) $detail['id'] !== $projectId) {
    $respond(['ok' => false, 'message' => 'Tarefa não encontrada ou sem acesso.'], 404);
    return;
}
global $DB;
// Excluir anexo: quem anexou ou o gerente do projeto
if ((string) ($_POST['doc_action'] ?? '') === 'delete') {
    $docId = (int) ($_POST['doc_id'] ?? 0);
    $doc = new Document();
    $link = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_documents_items', 'WHERE' => ['documents_id' => $docId, 'itemtype' => 'ProjectTask', 'items_id' => $taskId], 'LIMIT' => 1])->current();
    if (!$link || !$doc->getFromDB($docId)) {
        $respond(['ok' => false, 'message' => 'Anexo não encontrado nesta tarefa.'], 404);
        return;
    }
    if ((int) $doc->fields['users_id'] !== $uid && empty($detail['can_approve'])) {
        $respond(['ok' => false, 'message' => 'Só quem anexou ou o gerente do projeto pode excluir este arquivo.'], 403);
        return;
    }
    (new Document_Item())->delete(['id' => (int) $link['id']], true);
    // Arquivo que nao esta em mais nenhum lugar sai de vez
    if (countElementsInTable('glpi_documents_items', ['documents_id' => $docId]) === 0) {
        $doc->delete(['id' => $docId], true);
    }
    unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
    $fresh = painel_project_detail($projectId, $uid, $myGroups);
    $payload = painel_project_client_payload($fresh);
    $respond(['ok' => true, 'message' => 'Anexo excluído.', 'project' => $payload, 'task' => $payload['tasks'][(string) $taskId] ?? null]);
    return;
}
if (empty($detail['tasks_map'][$taskId]['mine']) && empty($detail['can_approve'])) {
    $respond(['ok' => false, 'message' => 'Só quem está na tarefa ou o gerente do projeto pode anexar arquivos.'], 403);
    return;
}
if (!class_exists(\GlpiPlugin\Ativacentral\DocumentsPanel::class)) {
    $respond(['ok' => false, 'message' => 'Anexos indisponíveis no momento.'], 400);
    return;
}

$task = new ProjectTask();
$task->getFromDB($taskId);
$files = \GlpiPlugin\Ativacentral\DocumentsPanel::normalizeFiles($_FILES['files'] ?? []);
if ($files === []) {
    $respond(['ok' => false, 'message' => 'Escolha pelo menos um arquivo.'], 400);
    return;
}
$added = 0;
$errors = [];
foreach ($files as $upload) {
    try {
        $docId = \GlpiPlugin\Ativacentral\DocumentsPanel::storeUpload($upload, [
            'entities_id'  => (int) $task->fields['entities_id'],
            'is_recursive' => (int) $task->fields['is_recursive'],
            'itemtype'     => 'ProjectTask',
            'items_id'     => $taskId,
        ]);
        if ($docId > 0) {
            $added++;
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}
// Sem os avisos tecnicos do GLPI ("Criar uma pasta...") na proxima tela.
unset($_SESSION['MESSAGE_AFTER_REDIRECT']);

$fresh = painel_project_detail($projectId, $uid, $myGroups);
$payload = painel_project_client_payload($fresh);
$respond([
    'ok'      => $added > 0,
    'message' => $added > 0 ? ($added === 1 ? 'Arquivo anexado.' : $added . ' arquivos anexados.') . ($errors ? ' ' . implode(' ', $errors) : '') : ($errors ? implode(' ', $errors) : 'Nenhum arquivo foi aceito (confira o tipo do arquivo).'),
    'project' => $payload,
    'task'    => $payload['tasks'][(string) $taskId] ?? null,
], $added > 0 ? 200 : 400);
