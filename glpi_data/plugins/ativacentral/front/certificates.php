<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\CertRequests;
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
        } elseif (isset($_POST['cert_action'], $_POST['request_id'])) {
            // Aprovar/reprovar um pedido de instalacao direto da caixa de pendentes.
            Session::addMessageAfterRedirect(htmlescape(CertRequests::decide((int) $_POST['request_id'], $_POST['cert_action'] === 'approve', (string) ($_POST['comment'] ?? ''), (int) Session::getLoginUserID())));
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
