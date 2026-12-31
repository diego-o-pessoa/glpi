<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\KpiReport;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Janetia\Recurrence;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Indicadores de T.I.: KPIs mes a mes, alertas, recorrentes e sugestoes.
Session::checkCentralAccess();
if (!KpiReport::canView()) {
    throw new AccessDeniedHttpException();
}
$ai = Plugin::isPluginActive('janetia') && class_exists(Recurrence::class);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $month = KpiReport::monthOf($_POST['month'] ?? '');
    try {
        if (($_POST['kpi_action'] ?? '') === 'save') {
            KpiReport::save($month, $_POST);
            Session::addMessageAfterRedirect('Indicadores e metas salvos.');
        } elseif (($_POST['kpi_action'] ?? '') === 'recurring' && $ai) {
            Recurrence::start((int) Session::getLoginUserID(), $month);
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(KpiReport::url(['month' => $month]) . (($_POST['kpi_action'] ?? '') === 'recurring' ? '#recorrentes' : ''));
}

if (isset($_GET['poll'])) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['status' => $ai ? Recurrence::state(KpiReport::monthOf($_GET['month'] ?? ''))['status'] : 'none']);
    exit;
}

$data = KpiReport::data($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    KpiReport::csv($data);
    exit;
}
$data['action'] = KpiReport::url();
$data['csrf'] = Session::getNewCSRFToken();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Indicadores de T.I.', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/kpi_report.html.twig', $data);
Html::footer();
