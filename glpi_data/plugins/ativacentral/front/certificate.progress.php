<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\CertRequests;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Situacao dos pedidos de instalacao do certificado (JSON), para a tela atualizar ao vivo.
Session::checkCentralAccess();
$id = (int) ($_GET['id'] ?? 0);
$cert = new Certificate();
if ($id <= 0 || !$cert->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$cert->can($id, READ)) {
    throw new AccessDeniedHttpException();
}
$html = [];
$live = false;
foreach (CertRequests::forCertificate($id) as $r) {
    $html[$r['id']] = TemplateRenderer::getInstance()->render('@ativacentral/_cert_req_status.html.twig', ['r' => $r]);
    $live = $live || !empty($r['progress']['live']) || $r['status'] === 'pending';
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['html' => $html, 'live' => $live]);
