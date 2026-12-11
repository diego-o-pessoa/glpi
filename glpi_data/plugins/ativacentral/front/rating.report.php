<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\RatingReport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Notas dos chamados: media das avaliacoes da entrega.
Session::checkCentralAccess();
if (!RatingReport::canView()) {
    throw new AccessDeniedHttpException();
}

$data = RatingReport::data($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    RatingReport::csv($data);
    exit;
}
$data['action'] = RatingReport::url();
$data['export_url'] = RatingReport::url(array_filter(['month' => $data['month'], 'agent' => $data['agent'], 'kind' => $data['kind'], 'export' => 'csv']));
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Notas dos chamados', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/rating_report.html.twig', $data);
Html::footer();
