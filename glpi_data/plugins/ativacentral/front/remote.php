<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\RemoteAccess;

include '../../../inc/includes.php';

// Acesso remoto pelo chamado: GET ?id=<chamado> ou ?client=<computador>; POST do=request|connect|close
Session::checkCentralAccess();
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : null;
if ($post === null) {
    // Consulta a cada 2 s: nao segura a sessao das outras telas
    session_write_close();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(RemoteAccess::api($post, $_GET), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
