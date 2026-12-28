<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\FirstReply;
use GlpiPlugin\Ativacentral\Performance;
use GlpiPlugin\Ativacentral\PerformanceExport;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Desempenho da equipe de T.I.: nota por tecnico e % do premio.
Session::checkCentralAccess();
if (!Performance::canView()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $quarter = Performance::quarterOf($_POST['q'] ?? '');
    try {
        switch ((string) ($_POST['perf_action'] ?? '')) {
            case 'params':
                Performance::saveParams($quarter, $_POST);
                Session::addMessageAfterRedirect('Alvos e pesos salvos.');
                break;
            case 'people':
                Performance::savePeople($quarter, $_POST);
                Session::addMessageAfterRedirect('Técnicos e dias trabalhados salvos.');
                break;
            case 'skip':
                Performance::skip((int) ($_POST['ticket'] ?? 0), (string) ($_POST['reason'] ?? ''));
                Session::addMessageAfterRedirect('Chamado desconsiderado.');
                break;
            case 'reply_valid':
            case 'reply_invalid':
                Session::addMessageAfterRedirect(FirstReply::decide((int) ($_POST['ticket'] ?? 0), $_POST['perf_action'] === 'reply_valid' ? 'valid' : 'invalid', (string) ($_POST['reason'] ?? '')));
                break;
            case 'unskip':
                Performance::unskip((int) ($_POST['ticket'] ?? 0));
                Session::addMessageAfterRedirect('O chamado voltou para a conta.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect(htmlescape($exception->getMessage()), false, ERROR);
    }
    Html::redirect(Performance::url(array_filter(['q' => $quarter, 'tech' => (int) ($_POST['tech'] ?? 0),
        // Decidindo as primeiras respostas: volta para a mesma lista
        'open' => str_starts_with((string) ($_POST['perf_action'] ?? ''), 'reply_') ? 'tto' : ''])));
}

if (isset($_GET['list'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    try {
        echo json_encode(Performance::items(Performance::quarterOf($_GET['q'] ?? ''), (int) ($_GET['tech'] ?? 0), (string) $_GET['list']), JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (InvalidArgumentException $exception) {
        http_response_code(403);
        echo json_encode(['error' => $exception->getMessage()]);
    }
    exit;
}
if (($_GET['export'] ?? '') === 'xlsx') {
    PerformanceExport::send(Performance::quarterOf($_GET['q'] ?? ''));
    exit;
}

$data = Performance::data($_GET);
$data['action'] = Performance::url();
$data['csrf'] = Session::getNewCSRFToken();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'reports';
Html::header('Desempenho da equipe de T.I.', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/performance.html.twig', $data);
Html::footer();
