<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\Protheus;
use GlpiPlugin\Ativausuarios\Requests;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
Session::checkCentralAccess();
header('Content-Type: application/json; charset=utf-8');
if (!UsersConfig::canUse()) {
    http_response_code(403);
    echo json_encode(['error' => 'Sem acesso.']);
    return;
}
// Busca o colaborador pela matricula no Protheus e sugere o e-mail
session_write_close();
try {
    $found = Protheus::find((string) ($_GET['mat'] ?? ''), (string) ($_GET['fil'] ?? ''));
    foreach ($found as $i => $f) {
        $found[$i]['upn'] = Requests::suggestUpn($f['name']);
        $found[$i]['branch'] = UsersConfig::branchFromProtheus($f['branch_code']);
    }
    echo json_encode(['items' => $found], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
