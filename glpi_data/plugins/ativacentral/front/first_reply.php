<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\FirstReply;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Confere a 1a resposta do chamado antes do envio (tela do chamado). So avalia:
// nao grava resposta nem muda o SLA.
Session::checkCentralAccess();
$ticket = new Ticket();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !$ticket->getFromDB((int) ($_POST['id'] ?? 0)) || !$ticket->canViewItem()) {
    throw new AccessDeniedHttpException();
}
// A IA leva alguns segundos: solta a sessao para as outras telas nao esperarem
session_write_close();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(FirstReply::check($ticket, (string) ($_POST['content'] ?? ''), !empty($_POST['files'])), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
