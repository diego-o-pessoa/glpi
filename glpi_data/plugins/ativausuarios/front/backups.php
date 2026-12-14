<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Backup;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Backup do OneDrive de quem saiu: comecar, acompanhar, historico
$json = static function (array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if (isset($_GET['check'])) {
    try {
        $json(['ok' => true] + Backup::check((string) $_GET['check']));
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()]);
    }
}
if (isset($_GET['status'])) {
    $out = [];
    foreach (array_slice(array_filter(array_map('intval', explode(',', (string) $_GET['status']))), 0, 20) as $id) {
        try {
            $v = Backup::refresh($id);
        } catch (Throwable $e) {
            $v = null;
        }
        if ($v !== null) {
            $out[] = $v;
        }
    }
    $json(['ok' => true, 'items' => $out]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['bk_action'] ?? '')) {
            case 'start':
                $id = Backup::start((string) ($_POST['source'] ?? ''), (string) ($_POST['dest'] ?? ''));
                $r = Backup::get($id);
                ativausuarios_back('backups.php?open=' . $id, 'Backup iniciado: ' . (int) ($r['items'] ?? 0) . ' item(ns) sendo copiados para ' . ($r['folder'] ?? '') . ' no OneDrive de ' . ($r['dest'] ?? '') . '.');
                break;
            case 'delete':
                Backup::delete((int) ($_POST['id'] ?? 0));
                ativausuarios_back('backups.php', 'Backup tirado da lista (os arquivos copiados continuam no destino).');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('backups.php', $e->getMessage(), true);
    }
    ativausuarios_back('backups.php');
}

$rows = Backup::rows();
ativausuarios_render('Backup do OneDrive', 'backups', 'backups.html.twig', [
    'items'      => $rows,
    'open'       => (int) ($_GET['open'] ?? 0),
    'source'     => explode('@', (string) ($_GET['source'] ?? ''))[0],
    'graph_ok'   => Graph::configured(),
    'domain'     => UsersConfig::domain(),
    'action'     => UsersConfig::url('backups.php'),
    'n_running'  => count(array_filter($rows, static fn ($r) => $r['status'] === 'running')),
]);
