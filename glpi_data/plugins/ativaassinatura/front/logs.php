<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativaassinatura\Jobs;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Log do T.I.: cada envio com o resultado completo da gravacao no computador
// (etapa, telas e combos lidos), para diagnostico. O RH so ve o andamento.
if (!Jobs::isTI()) {
    throw new AccessDeniedHttpException();
}

$jobId = (int) ($_GET['job'] ?? 0);
$computer = (int) ($_GET['c'] ?? 0);

$GLOBALS['ATIVACENTRAL_SECTION'] = 'ativaassinatura';
Html::header('Logs das assinaturas', '', 'admin');
TemplateRenderer::getInstance()->display('@ativaassinatura/logs.html.twig', [
    'rows'     => Jobs::logs($jobId, $computer),
    'filtered' => $jobId > 0 || $computer > 0,
    'self'     => Jobs::url('logs.php'),
    'back'     => Jobs::url('signatures.php'),
    'app_css'  => class_exists(\GlpiPlugin\Ativacentral\Shell::class) ? \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css') : '',
]);
Html::footer();
