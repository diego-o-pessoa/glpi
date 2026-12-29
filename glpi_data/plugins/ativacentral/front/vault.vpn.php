<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultLock;
use GlpiPlugin\Ativacentral\VaultVpn;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cofre > Usuarios da Ativa: arquivos da VPN de cada pessoa (listar, baixar,
// conferir de quem sao, anexar e tirar). Mesmo acesso e mesma tranca do cofre.
Session::checkCentralAccess();
if (!Vault::canView()) {
    throw new AccessDeniedHttpException();
}
$id = (int) ($_REQUEST['id'] ?? 0);
$download = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['get']);
if (!VaultLock::isUnlocked()) {
    if ($download) {
        Html::redirect(Vault::url());
    }
    http_response_code(423);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'locked']);
    exit;
}
header('Cache-Control: no-store');
if ($download) {
    try {
        $f = VaultVpn::download($id, (int) $_GET['get']);
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        Html::redirect(Vault::usersUrl());
    }
    $ascii = (string) preg_replace('/[^A-Za-z0-9._ ()-]/', '_', $f['name']);
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($f['name']));
    header('Content-Length: ' . strlen($f['content']));
    echo $f['content'];
    exit;
}
header('Content-Type: application/json; charset=utf-8');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $res = ['files' => VaultVpn::files($id)];
    } else {
        $names = json_decode((string) ($_POST['names'] ?? '[]'), true);
        $names = is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
        switch ((string) ($_POST['do'] ?? '')) {
            case 'match':
                $res = ['items' => VaultVpn::match($names)];
                break;
            case 'upload':
                $res = VaultVpn::upload($id, (array) ($_FILES['files'] ?? []), $names);
                break;
            case 'remove':
                VaultVpn::remove($id, (int) ($_POST['file'] ?? 0));
                $res = ['files' => VaultVpn::files($id)];
                break;
            default:
                throw new InvalidArgumentException('Ação desconhecida.');
        }
    }
    echo json_encode(['ok' => true] + $res);
} catch (InvalidArgumentException $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
