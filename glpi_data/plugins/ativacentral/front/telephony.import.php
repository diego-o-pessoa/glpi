<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Telephony;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Telefonia > Importar planilha de celulares: enviar, conferir (nada gravado), importar.
Session::checkCentralAccess();
if (!Phone::canCreate()) {
    throw new AccessDeniedHttpException();
}
$key = 'ativacentral_tel_import';
$error = '';
$plan = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['run'])) {
        $saved = $_SESSION[$key] ?? null;
        $pick = array_map('intval', (array) ($_POST['rows'] ?? []));
        if (!is_array($saved)) {
            Session::addMessageAfterRedirect(htmlescape('A conferência expirou. Envie a planilha de novo.'), false, ERROR);
            Html::redirect(Telephony::importUrl());
        }
        $items = array_values(array_filter($saved['items'], static fn ($it, $i) => in_array($i, $pick, true), ARRAY_FILTER_USE_BOTH));
        $res = Telephony::importRun($items);
        unset($_SESSION[$key]);
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            'Importação concluída: %d novo(s), %d atualizado(s)%s.',
            $res['created'],
            $res['updated'],
            $res['failed'] > 0 ? ', ' . $res['failed'] . ' com falha' : ''
        )));
        Html::redirect(Telephony::url());
    }
    $file = $_FILES['sheet'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
        $error = 'Escolha a planilha para enviar.';
    } else {
        try {
            $plan = Telephony::importPlan((string) $file['tmp_name'], (string) $file['name']);
            $plan['file'] = (string) $file['name'];
            $_SESSION[$key] = $plan;
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'telephony';
Html::header('Importar telefones', '', 'ac_telephony');
TemplateRenderer::getInstance()->display('@ativacentral/telephony_import.html.twig', [
    'plan'    => $plan,
    'error'   => $error,
    'action'  => Telephony::importUrl(),
    'back'    => Telephony::url(),
    'csrf'    => Session::getNewCSRFToken(),
    'css_url' => Shell::assetUrl('css/app.css'),
]);
Html::footer();
