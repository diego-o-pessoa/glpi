<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Certificates;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Certificados digitais (Parceiros): encontrados pelo agente, sem repetir, com aprovacao.
Session::checkCentralAccess();
if (!Certificate::canView()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (isset($_POST['resync'])) {
            if (!Certificate::canUpdate()) {
                throw new AccessDeniedHttpException();
            }
            $n = Certificates::resyncAll();
            Session::addMessageAfterRedirect(htmlescape($n > 0 ? 'Certificados lidos de ' . $n . ' inventário(s).' : 'Nenhum inventário com certificados ainda (o agente novo precisa enviar o próximo).'));
        } elseif (isset($_POST['set_approver'])) {
            if (!Session::haveRight('config', UPDATE)) {
                throw new AccessDeniedHttpException();
            }
            Certificates::setApprover((int) ($_POST['approver'] ?? 0));
            Session::addMessageAfterRedirect(htmlescape('Aprovador de certificados salvo.'));
        } elseif (isset($_POST['cert_action'])) {
            // Aprovar/reprovar direto da caixa de pendentes.
            $cert = new Certificate();
            if (!$cert->getFromDB((int) ($_POST['id'] ?? 0))) {
                throw new InvalidArgumentException('Certificado não encontrado.');
            }
            Session::addMessageAfterRedirect(htmlescape(Certificates::handle($cert, $_POST)));
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(Certificates::listUrl());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'certificates';
Html::header('Certificados', '', 'ac_certificate');
TemplateRenderer::getInstance()->display('@ativacentral/certificates.html.twig', Certificates::listData());
Html::footer();
