<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Janet;
use GlpiPlugin\Ativacentral\JanetMemory;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Janet (teste): chat do T.I. que aprende sem IA, memoria em arquivos .md.
Session::checkCentralAccess();
if (!Janet::canUse()) {
    throw new AccessDeniedHttpException();
}
// Com a Janet IA ativa, a tela antiga leva para o chat novo
if (Plugin::isPluginActive('janetia') && class_exists(\GlpiPlugin\Janetia\JanetConfig::class) && \GlpiPlugin\Janetia\JanetConfig::canUse()
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    Html::redirect(\GlpiPlugin\Janetia\JanetConfig::url('chat.php'));
}
$me = (int) Session::getLoginUserID();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $action = (string) ($_POST['janet_action'] ?? '');
    $out = ['ok' => true];
    if ($action === 'ask') {
        $out['msg'] = Janet::ask((string) ($_POST['text'] ?? ''), $me);
        $out['tree'] = JanetMemory::tree($me);
    } elseif ($action === 'clear') {
        Janet::clear();
    } elseif ($action === 'view' || $action === 'forget') {
        $file = JanetMemory::resolve((string) ($_POST['rel'] ?? ''));
        if ($file === '') {
            $out = ['ok' => false, 'error' => 'Arquivo não encontrado.'];
        } elseif ($action === 'view') {
            $out['name'] = basename($file);
            $out['content'] = (string) file_get_contents($file);
        } else {
            @unlink($file);
            $out['tree'] = JanetMemory::tree($me);
        }
    } else {
        $out = ['ok' => false, 'error' => 'Ação inválida.'];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    return;
}

// Ao abrir: resumo do que esta atrasado, vencendo hoje ou esperando a pessoa
Janet::greet($me);

Html::header('Janet', '', 'ac_janet');
TemplateRenderer::getInstance()->display('@ativacentral/janet.html.twig', [
    'action'   => Janet::url(),
    'log'      => Janet::log(),
    'tree'     => JanetMemory::tree($me),
    'nickname' => Janet::nickname($me),
    'css_url'  => Shell::assetUrl('css/app.css'),
]);
Html::footer();
