<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\ShiftLog;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Diario do plantao: o que foi feito no dia (chamados, melhorias e projetos).
Session::checkCentralAccess();
if (!ShiftLog::canView()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $day = (string) ($_POST['day'] ?? '');
    try {
        if (($_POST['shift_action'] ?? '') === 'approve') {
            ShiftLog::approve($day, (string) ($_POST['notes'] ?? ''));
            Session::addMessageAfterRedirect('Plantão aprovado.');
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(ShiftLog::url(['day' => $day]));
}

$data = ShiftLog::data($_GET);
$data['action'] = ShiftLog::url();
$data['csrf'] = Session::getNewCSRFToken();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'shift';
Html::header('Diário do plantão', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/shift.html.twig', $data);
Html::footer();
