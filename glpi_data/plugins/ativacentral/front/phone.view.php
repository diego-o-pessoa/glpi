<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\PhonePage;
use GlpiPlugin\Ativacentral\UseTerms;
use GlpiPlugin\Ativacentral\PhoneTabs;
use GlpiPlugin\Ativacentral\Telephony;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Telefonia > tela do celular com abas.
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$phone = new Phone();
if ($id <= 0 || !$phone->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$phone->can($id, READ)) {
    throw new AccessDeniedHttpException();
}
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'main');
if (!isset(PhonePage::TABS[$tab])) {
    $tab = 'main';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['term_action'])) {
    // Termo de responsabilidade de quem usa o celular
    if (!$phone->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        Session::addMessageAfterRedirect(htmlescape(UseTerms::handle($phone, $_POST, (array) ($_FILES['file'] ?? []))));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(PhonePage::url($id, 'users'));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['tab_action'])) {
    // Chip e linha, Compra e garantia, Contratos
    if (!$phone->can($id, UPDATE)) {
        throw new AccessDeniedHttpException();
    }
    try {
        Session::addMessageAfterRedirect(htmlescape(PhoneTabs::action($phone, $_POST)));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(PhonePage::url($id, $tab));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['tel_action'])) {
    $action = (string) $_POST['tel_action'];
    if (!in_array($action, ['phone_save', 'phone_user', 'phone_delete'], true)) {
        throw new AccessDeniedHttpException();
    }
    $_POST['id'] = $id;
    try {
        Session::addMessageAfterRedirect(htmlescape(Telephony::action($_POST)));
        if ($action === 'phone_delete') {
            Html::redirect(Telephony::url('phones'));
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(PhonePage::url($id, $tab));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'telephony';
Html::header('Telefonia', '', 'ac_telephony');
TemplateRenderer::getInstance()->display('@ativacentral/phone_view.html.twig', PhonePage::viewData($phone, $tab));
Html::footer();
