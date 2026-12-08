<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\AgentLoad;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Atendimento > Pendencias: demandas em aberto e carga de cada atendente.
Session::checkCentralAccess();
if (!AgentLoad::canView()) {
    throw new AccessDeniedHttpException();
}

$data = AgentLoad::data($_GET);
$data['action'] = AgentLoad::url();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'pending';
Html::header('Pendências por atendente', '', 'helpdesk');
TemplateRenderer::getInstance()->display('@ativacentral/pending.html.twig', $data);
Html::footer();
