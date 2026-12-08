<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\SshLink;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Baixa o instalador do atalho ativa-ssh:// (botao Acesso SSH do computador).
Session::checkCentralAccess();
if (!SshLink::canUse()) {
    throw new AccessDeniedHttpException();
}
$body = SshLink::setupCmd();
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="instalar-acesso-ssh.cmd"');
header('Content-Length: ' . strlen($body));
echo $body;
