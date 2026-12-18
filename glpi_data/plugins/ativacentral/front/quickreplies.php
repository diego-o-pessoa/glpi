<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\QuickReplies;
use GlpiPlugin\Ativacentral\Shell;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cadastros > Respostas prontas do T.I.
Session::checkCentralAccess();
if (!QuickReplies::canUse()) {
    throw new AccessDeniedHttpException();
}
$uid = (int) Session::getLoginUserID();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if (($_POST['qr_action'] ?? '') === 'delete') {
            QuickReplies::delete($id, $uid);
            Session::addMessageAfterRedirect(htmlescape('Resposta excluída.'));
            $id = 0;
        } else {
            $id = QuickReplies::save($_POST, $uid);
            Session::addMessageAfterRedirect(htmlescape('Resposta salva.'));
        }
    } catch (\InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(QuickReplies::url($id));
}

$all = QuickReplies::all($uid);
$id = (int) ($_GET['id'] ?? 0);
$current = null;
foreach ($all as $r) {
    if ($r['id'] === $id) {
        $current = $r;
    }
}
if ($current === null) {
    $current = ['id' => 0, 'title' => '', 'body' => "Olá, {nome}!\n\n\n\n{atendente} · T.I.", 'cat' => 0, 'personal' => false, 'can_edit' => true, 'uses' => 0];
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'registers';
Html::header('Respostas prontas', '', 'ac_registers');
TemplateRenderer::getInstance()->display('@ativacentral/quickreplies.html.twig', [
    'items'   => $all,
    'current' => $current,
    'scopes'  => QuickReplies::scopes(),
    'vars'    => QuickReplies::VARS,
    // Previa com um chamado de exemplo (dados ficticios)
    'sample'  => ['nome' => 'Ana', 'solicitante' => 'Ana Lima', 'numero' => '#214', 'assunto' => 'Computador lento ao abrir o Protheus',
        'atendente' => 'Você', 'prazo' => 'hoje, 17:00', 'categoria' => 'Computador e Notebook', 'computador' => 'NB-0142',
        'ramal' => (string) (\Config::getConfigurationValues('plugin:ativacentral', ['ti_phone'])['ti_phone'] ?? ''), 'link' => 'link do chamado no portal'],
    'uid'     => $uid,
    'action'  => QuickReplies::url(),
    'new_url' => QuickReplies::url() . '?id=0',
    'csrf'    => Session::getNewCSRFToken(),
    'css_url' => Shell::assetUrl('css/app.css'),
]);
Html::footer();
