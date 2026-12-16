<?php

declare(strict_types=1);

use GlpiPlugin\Ativaassinatura\Jobs;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Andamento dos envios (?ids=1,2): a tela consulta a cada 3 s, sem F5.
session_write_close();
if (isset($_GET['read'])) {
    // Andamento da leitura da assinatura atual (Buscar assinatura atual)
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(Jobs::readStatus((int) $_GET['read']), JSON_UNESCAPED_UNICODE);
    return;
}
$out = [];
foreach (array_slice(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))), 0, 200) as $id) {
    if (($job = Jobs::find($id)) !== null) {
        $out[$id] = $job;
    }
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['jobs' => $out], JSON_UNESCAPED_UNICODE);
