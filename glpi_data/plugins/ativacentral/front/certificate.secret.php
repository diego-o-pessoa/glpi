<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\CertRegistry;
use GlpiPlugin\Ativacentral\Certificates;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Senha (JSON) ou arquivo do certificado cadastrado: so quem pode alterar o certificado.
Session::checkCentralAccess();
$id = (int) ($_GET['id'] ?? 0);
$cert = new Certificate();
if ($id <= 0 || !$cert->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$cert->can($id, UPDATE)) {
    throw new AccessDeniedHttpException();
}
Toolbox::logInFile('ativacentral', sprintf("Certificado %d: %s acessado por %s\n", $id, ($_GET['what'] ?? '') === 'file' ? 'arquivo' : 'senha', (string) Session::getLoginUserID()));

if (($_GET['what'] ?? '') === 'file') {
    $file = CertRegistry::file($id);
    if ($file === null) {
        throw new NotFoundHttpException();
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $file['name']) . '"');
    header('Content-Length: ' . strlen($file['content']));
    header('Cache-Control: no-store');
    echo $file['content'];
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['password' => CertRegistry::password($id), 'username' => (string) (Certificates::info($id)['username'] ?? '')]);
