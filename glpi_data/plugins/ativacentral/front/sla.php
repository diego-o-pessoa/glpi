<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Sla;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cadastros > SLA dos chamados (horas de 1o atendimento e encerramento).
Session::checkCentralAccess();
if (!Sla::canView()) {
    throw new AccessDeniedHttpException();
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (isset($_POST['recalc'])) {
            if (!Sla::canEdit()) {
                throw new \InvalidArgumentException('Sem permissão.');
            }
            $n = Sla::recalcOpen();
            Session::addMessageAfterRedirect(htmlescape('Prazos recalculados em ' . $n . ($n === 1 ? ' chamado aberto.' : ' chamados abertos.')));
        } else {
            Sla::save($_POST);
            Session::addMessageAfterRedirect(htmlescape('SLA salvo. Vale para os chamados novos e quando a prioridade ou a categoria mudar; use "Recalcular chamados abertos" para aplicar nos atuais.'));
        }
    } catch (\InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Sla::url());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'registers';
Html::header('SLA dos chamados', '', 'ac_registers');
TemplateRenderer::getInstance()->display('@ativacentral/sla.html.twig', Sla::viewData() + [
    'action'  => Sla::url(),
    'csrf'    => Session::getNewCSRFToken(),
    'css_url' => Shell::assetUrl('css/app.css'),
    'start'   => Sla::DAY_START,
    'end'     => Sla::DAY_END,
]);
Html::footer();
