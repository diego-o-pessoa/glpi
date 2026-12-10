<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\SlaReport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > SLA dos chamados: 1o atendimento e encerramento por mes.
Session::checkCentralAccess();
if (!SlaReport::canView()) {
    throw new AccessDeniedHttpException();
}

$data = SlaReport::data($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    SlaReport::csv($data);
    exit;
}
$data['action'] = SlaReport::url();
$data['export_url'] = SlaReport::url(array_filter(['month' => $data['month'], 'agent' => $data['agent'], 'export' => 'csv']));
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('SLA dos chamados', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/sla_report.html.twig', $data);
Html::footer();
