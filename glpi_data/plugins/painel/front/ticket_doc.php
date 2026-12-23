<?php

declare(strict_types=1);

// Anexos do chamado/melhoria no Self-Service.
// GET ?ticket=T&doc=D -> abre o arquivo para quem ve o chamado em ticket.php
// (solicitante, visualizador ou quem tem aprovacao pendente nele).
// O document.send.php do GLPI depende das permissoes do perfil e da unidade
// ativa, e negava o print da resposta ao proprio solicitante.

if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

Session::checkLoginUser();
global $DB, $CFG_GLPI;

$uid = (int) Session::getLoginUserID();
$ticketId = (int) ($_GET['ticket'] ?? 0);
$docId = (int) ($_GET['doc'] ?? 0);

// Mesma regra de acesso da tela do chamado
$allowed = countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $uid, 'type' => [1, 3]]) > 0;
if (!$allowed) {
    $groups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
    $or = [['itemtype_target' => 'User', 'items_id_target' => $uid], ['users_id_validate' => $uid]];
    if ($groups !== []) {
        $or[] = ['itemtype_target' => 'Group', 'items_id_target' => $groups];
    }
    $allowed = countElementsInTable('glpi_ticketvalidations', ['tickets_id' => $ticketId, 'status' => TicketValidation::WAITING, 'OR' => $or]) > 0;
}

// So o que aparece na conversa: chamado, respostas e tarefas publicas e solucoes
$linked = false;
if ($allowed) {
    foreach ($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_documents_items', 'WHERE' => ['documents_id' => $docId, 'itemtype' => ['Ticket', 'ITILFollowup', 'TicketTask', 'ITILSolution']]]) as $r) {
        $id = (int) $r['items_id'];
        $linked = match ((string) $r['itemtype']) {
            'Ticket'       => $id === $ticketId,
            'ITILFollowup' => countElementsInTable('glpi_itilfollowups', ['id' => $id, 'itemtype' => 'Ticket', 'items_id' => $ticketId, 'is_private' => 0]) > 0,
            'TicketTask'   => countElementsInTable('glpi_tickettasks', ['id' => $id, 'tickets_id' => $ticketId, 'is_private' => 0]) > 0,
            default        => countElementsInTable('glpi_itilsolutions', ['id' => $id, 'itemtype' => 'Ticket', 'items_id' => $ticketId]) > 0,
        };
        if ($linked) {
            break;
        }
    }
}

$doc = new Document();
$path = '';
if ($linked && $doc->getFromDB($docId) && (int) $doc->fields['is_deleted'] === 0 && (string) $doc->fields['filepath'] !== '') {
    $path = GLPI_DOC_DIR . '/' . $doc->fields['filepath'];
}
if ($path === '' || !is_file($path)) {
    // Outro caso (sem acesso, arquivo de outro item, arquivo que sumiu): o GLPI decide e mostra o motivo
    Html::redirect($CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $docId . '&itemtype=Ticket&items_id=' . $ticketId);
}

$name = (string) ($doc->fields['filename'] ?: 'arquivo');
$mime = (string) ($doc->fields['mime'] ?: 'application/octet-stream');
// Imagens e PDF abrem no navegador; o resto baixa.
$inline = preg_match('#^(image/(png|jpe?g|gif|webp|bmp)|application/pdf)$#i', $mime) === 1;
session_write_close();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
