<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Janetia\JanetConfig;
use GlpiPlugin\Janetia\Schema;
use GlpiPlugin\Janetia\StatusReport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Janet IA: tela de botoes (Status Report). O chat continua em chat.php, desligado na configuracao
Session::checkCentralAccess();
if (!JanetConfig::canUse()) {
    throw new AccessDeniedHttpException();
}
Schema::ensure();
$me = (int) Session::getLoginUserID();

$json = static function (callable $make): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = ['ok' => true] + $make();
    } catch (Throwable $e) {
        Toolbox::logInFile('janetia', 'Status Report: ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
        $out = ['ok' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Não consegui montar o relatório. O erro foi para o log do T.I.'];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['report_action'] ?? '');
    $json(static function () use ($act, $me): array {
        switch ($act) {
            case 'create':
                return ['report' => StatusReport::create($me, $_POST)];
            case 'delete':
                StatusReport::delete($me, (int) ($_POST['id'] ?? 0));
                return ['recent' => StatusReport::recent($me)];
            default:
                throw new RuntimeException('Ação inválida.');
        }
    });
    return;
}
// Numeros para as perguntas, relatorio guardado e andamento do texto
if (isset($_GET['context'])) {
    $json(static fn (): array => ['context' => StatusReport::context(StatusReport::params($_GET, $me))]);
    return;
}
if (isset($_GET['open'])) {
    $json(static fn (): array => ['report' => StatusReport::open($me, (int) $_GET['open']) ?? throw new RuntimeException('Esse relatório não existe mais.')]);
    return;
}
if (isset($_GET['poll'])) {
    session_write_close();
    $json(static fn (): array => StatusReport::poll($me, (int) $_GET['poll']));
    return;
}
if (isset($_GET['recent'])) {
    $json(static fn (): array => ['recent' => StatusReport::recent($me)]);
    return;
}

global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$name = \GlpiPlugin\Janetia\Tools::personName($me);
$people = [];
foreach (StatusReport::people() as $id => $n) {
    if ($id !== $me) {
        $people[] = ['id' => $id, 'name' => $n];
    }
}
$GLOBALS['ATIVACENTRAL_SECTION'] = 'janetia';
Html::header('Janet IA', '', 'ac_janetia_chat');
$m = static fn (string $f): int => (int) @filemtime(PLUGIN_JANETIA_DIR . '/public/' . $f);
TemplateRenderer::getInstance()->display('@janetia/report.html.twig', [
    'css_url'    => $root . '/plugins/janetia/css/report.css?m=' . $m('css/report.css'),
    'pptx_url'   => $root . '/plugins/janetia/js/report-pptx.js?m=' . $m('js/report-pptx.js'),
    'js_url'     => $root . '/plugins/janetia/js/report.js?m=' . $m('js/report.js'),
    'config_url' => JanetConfig::canConfigure() ? JanetConfig::url('config.php') : '',
    'chat_url'   => JanetConfig::chat() ? JanetConfig::url('chat.php') : '',
    'first'      => explode(' ', $name)[0] ?: $name,
    'hello'      => (int) date('G') < 12 ? 'Bom dia' : ((int) date('G') < 18 ? 'Boa tarde' : 'Boa noite'),
    'boot'       => [
        'url'     => JanetConfig::url('report.php'),
        'open'    => (int) ($_GET['r'] ?? 0),
        'recent'  => StatusReport::recent($me),
        'periods' => StatusReport::PERIODS,
        'team'    => StatusReport::canTeam(),
        'people'  => $people,
        'audiences' => StatusReport::AUDIENCES,
        'focus'   => StatusReport::FOCUS,
        'last'    => StatusReport::last($me),
        'ai'      => JanetConfig::ready(),
        'days'    => StatusReport::CLOSED_DAYS,
        'me'      => $me,
        'today'   => date('Y-m-d'),
        'month'   => date('Y-m-01'),
        'pptx'    => $root . '/plugins/janetia/js/vendor/pptxgen.bundle.js',
        'logo'    => $root . '/plugins/janetia/img/ativa-logo.png',
    ],
]);
Html::footer();
