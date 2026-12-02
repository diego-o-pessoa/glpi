<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Certificates;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

include '../../../inc/includes.php';

// Ficha do certificado: dados (editaveis), aprovacao e aba Usuarios.
Session::checkCentralAccess();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$cert = new Certificate();
if ($id <= 0 || !$cert->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$cert->can($id, READ)) {
    throw new AccessDeniedHttpException();
}
$tab = (string) ($_GET['tab'] ?? 'main');
if (!isset(Certificates::TABS[$tab])) {
    $tab = 'main';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        Session::addMessageAfterRedirect(htmlescape(Certificates::handle($cert, $_POST, $_FILES)));
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(Certificates::url($id, $tab));
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'certificates';
Html::header((string) $cert->fields['name'], '', 'ac_certificate');
TemplateRenderer::getInstance()->display('@ativacentral/certificate_view.html.twig', Certificates::viewData($cert, $tab));
Html::footer();
