<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ImprovementReport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Melhorias: fila numa data, resultado do ano, mes a mes e por ano.
Session::checkCentralAccess();
if (!ImprovementReport::canView()) {
    throw new AccessDeniedHttpException();
}

$data = ImprovementReport::data($_GET);
$data['action'] = ImprovementReport::url();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Melhorias', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/improvement_report.html.twig', $data);
Html::footer();
