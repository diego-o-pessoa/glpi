<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Telephony;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Gestao e sistema > Telefonia: telefones, chips e linhas ligados.
Session::checkCentralAccess();
if (!Phone::canView() && !Line::canView()) {
    throw new AccessDeniedHttpException();
}
$view = (string) ($_GET['view'] ?? $_POST['view'] ?? 'phones');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['tel_action'])) {
    try {
        Session::addMessageAfterRedirect(htmlescape(Telephony::action($_POST)));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(Telephony::url($view));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'telephony';
Html::header('Telefonia', '', 'ac_telephony');
TemplateRenderer::getInstance()->display('@ativacentral/telephony.html.twig', Telephony::listData($view));
Html::footer();
