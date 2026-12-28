<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Janetia\JanetConfig;
use GlpiPlugin\Janetia\ReplyTest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Validacao da 1a resposta: teste com 30 chamados antigos (gestor do T.I. ou quem configura a Janet)
Session::checkCentralAccess();
if (!ReplyTest::canUse()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['test_action'] ?? '');
    if ($act === 'mark' || $act === 'evaluate') {
        // A tela chama sem recarregar, um chamado por vez
        header('Content-Type: application/json; charset=utf-8');
        try {
            if ($act === 'mark') {
                ReplyTest::mark((int) ($_POST['id'] ?? 0), (string) ($_POST['value'] ?? ''));
                echo json_encode(['ok' => true]);
            } else {
                session_write_close();
                echo json_encode(['ok' => true, 'row' => ReplyTest::evaluate((int) ($_POST['id'] ?? 0))], JSON_UNESCAPED_UNICODE);
            }
        } catch (InvalidArgumentException $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        return;
    }
    if ($act === 'draw') {
        $n = ReplyTest::draw();
        Session::addMessageAfterRedirect($n > 0 ? $n . ' chamados sorteados. Marque Vale ou Não vale em cada um.' : 'Não achei chamados encerrados com primeira resposta.');
    } elseif ($act === 'restart') {
        ReplyTest::restart();
        Session::addMessageAfterRedirect('Avaliações da IA apagadas. As suas marcas continuam.');
    }
    Html::redirect(JanetConfig::url('replytest.php'));
}

global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$GLOBALS['ATIVACENTRAL_SECTION'] = 'janetia';
Html::header('Teste da 1ª resposta', '', 'ac_janetia');
TemplateRenderer::getInstance()->display('@janetia/replytest.html.twig', [
    'csrf'    => Session::getNewCSRFToken(),
    'action'  => JanetConfig::url('replytest.php'),
    'config'  => JanetConfig::canConfigure() ? JanetConfig::url('config.php') : '',
    'app_css' => \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css'),
    'css_url' => $root . '/plugins/janetia/css/janetia.css?m=' . (int) @filemtime(PLUGIN_JANETIA_DIR . '/public/css/janetia.css'),
    'rows'    => ReplyTest::rows(),
    'size'    => ReplyTest::SIZE,
    'max'     => ReplyTest::MAX_WRONG,
    'model'   => JanetConfig::MODELS[JanetConfig::replyModel()][0],
    'ready'   => JanetConfig::ready(),
]);
Html::footer();
