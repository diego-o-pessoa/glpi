<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\DeliveryReport;
use GlpiPlugin\Ativacentral\Hubs;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Atendimento > Relatorios: Entregas no prazo (projetos e melhorias) e atalhos
// para os relatorios e ferramentas do GLPI (antigo modulo Ferramentas).
Session::checkCentralAccess();
$tools = Hubs::get('tools');
if (!DeliveryReport::canProjects() && !DeliveryReport::canImprovements() && $tools === null) {
    throw new AccessDeniedHttpException();
}

$data = DeliveryReport::data($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    DeliveryReport::csv($data);
    exit;
}

// Atalhos: os cards do modulo Ferramentas, sem a Base de conhecimento (ja esta no menu)
$links = [];
foreach ((array) ($tools['groups'] ?? []) as $g) {
    foreach ((array) ($g['cards'] ?? []) as $c) {
        if (($c['key'] ?? '') !== 'knowbaseitem' && !empty($c['url'])) {
            $links[] = ['title' => (string) $c['title'], 'desc' => (string) ($c['desc'] ?? ''), 'icon' => (string) ($c['icon'] ?? 'ti ti-file'), 'url' => (string) $c['url']];
        }
    }
}
$data['links'] = $links;
$data['action'] = DeliveryReport::url();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Relatórios', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/reports.html.twig', $data);
Html::footer();
