<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\UsersConfig;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';
Session::checkCentralAccess();
if (!UsersConfig::canUse()) {
    throw new AccessDeniedHttpException();
}
session_write_close();

// PNG da assinatura: guardada (?id=) ou previa com os campos do formulario (GET)
$id = (int) ($_GET['id'] ?? 0);
$data = $id > 0 ? Signature::get($id) : $_GET;
if ($data === null) {
    http_response_code(404);
    return;
}
try {
    $png = Signature::render($data);
} catch (Throwable $e) {
    http_response_code(500);
    echo htmlescape($e->getMessage());
    return;
}
header('Content-Type: image/png');
header('Cache-Control: no-store');
if (!empty($_GET['download'])) {
    header('Content-Disposition: attachment; filename="' . Signature::fileName($data) . '"');
}
echo $png;
