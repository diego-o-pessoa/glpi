<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultLock;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cofre: senha/observacoes de um acesso (JSON) ou o historico dele.
// Cada revelacao fica registrada (quem, quando, IP).
Session::checkCentralAccess();
if (!Vault::canView()) {
    throw new AccessDeniedHttpException();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// Cofre fechado (sem a senha ou parado ha mais de 15 min): a tela recarrega e pede a senha
if (!VaultLock::isUnlocked()) {
    http_response_code(423);
    echo json_encode(['error' => 'locked']);
    exit;
}
$id = (int) ($_GET['id'] ?? 0);
try {
    if (($_GET['what'] ?? '') === 'history') {
        echo json_encode(['history' => Vault::history($id, 40)]);
        exit;
    }
    echo json_encode(Vault::reveal($id, (string) ($_GET['what'] ?? 'view')));
} catch (InvalidArgumentException $exception) {
    http_response_code(404);
    echo json_encode(['error' => $exception->getMessage()]);
}
