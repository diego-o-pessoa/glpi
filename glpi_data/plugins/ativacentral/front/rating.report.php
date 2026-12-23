<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\RatingReport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Notas das entregas: media das avaliacoes, chamados e melhorias separados.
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
// As abas mantem o mes
$data['tabs'] = [];
foreach ($data['kinds'] as $k => $label) {
    $data['tabs'][] = ['key' => $k, 'label' => $label, 'url' => RatingReport::url(['month' => $data['month'], 'kind' => $k])];
}
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header($data['kind'] === 'imp' ? 'Notas das melhorias' : 'Notas dos chamados', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/rating_report.html.twig', $data);
Html::footer();
