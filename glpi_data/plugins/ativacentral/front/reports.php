<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\DeliveryReport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Atendimento > Relatorios: Entregas no prazo (projetos e melhorias).
Session::checkCentralAccess();
if (!DeliveryReport::canProjects() && !DeliveryReport::canImprovements()) {
    throw new AccessDeniedHttpException();
}

$data = DeliveryReport::data($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    DeliveryReport::csv($data);
    exit;
}

$data['action'] = DeliveryReport::url();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Relatórios', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/reports.html.twig', $data);
Html::footer();
