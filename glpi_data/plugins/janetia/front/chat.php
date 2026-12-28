<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Janetia\Actions;
use GlpiPlugin\Janetia\Attachments;
use GlpiPlugin\Janetia\Chat;
use GlpiPlugin\Janetia\JanetConfig;
use GlpiPlugin\Janetia\Memory;
use GlpiPlugin\Janetia\Profile;
use GlpiPlugin\Janetia\Schema;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Janet IA: chat com o Claude, ferramentas do GLPI e memoria no MySQL
Session::checkCentralAccess();
if (!JanetConfig::canUse()) {
    throw new AccessDeniedHttpException();
}
Schema::ensure();
$me = (int) Session::getLoginUserID();
// Memoria da Janet antiga (arquivos .md) vem para o banco uma vez
try {
    Memory::migrateOld();
} catch (Throwable $e) {
    Toolbox::logInFile('janetia', 'Migracao da memoria antiga: ' . $e->getMessage() . "\n");
}

$json = static function (array $out): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
};

// Anexo de uma mensagem (so de conversa da propria pessoa)
if (isset($_GET['file'])) {
    session_write_close();
    global $DB;
    $msg = $DB->request([
        'SELECT' => ['m.id', 'm.meta'], 'FROM' => Schema::MESSAGES . ' AS m',
        'INNER JOIN' => [Schema::CONVERSATIONS . ' AS c' => ['ON' => ['c' => 'id', 'm' => 'conversations_id']]],
        'WHERE' => ['m.id' => (int) $_GET['file'], 'c.users_id' => $me], 'LIMIT' => 1,
    ])->current();
    $meta = $msg ? (json_decode((string) $msg['meta'], true) ?: []) : [];
    $f = $meta['files'][(int) ($_GET['i'] ?? -1)] ?? null;
    $path = $f ? Attachments::path((int) $msg['id'], (string) $f['f']) : null;
    if ($path === null) {
        http_response_code(404);
        return;
    }
    $type = (string) ($f['t'] ?? 'application/octet-stream');
    $inline = (str_starts_with($type, 'image/') && $type !== 'image/svg+xml') || str_starts_with($type, 'video/') || $type === 'application/pdf';
    header('Content-Type: ' . ($inline ? $type : 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline && empty($_GET['dl']) ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode((string) $f['n']));
    readfile($path);
    return;
}

// Largura da lateral de conversas (guardada por pessoa)
if (($_POST['janet_action'] ?? '') === 'side') {
    session_write_close();
    $w = max(200, min(520, (int) ($_POST['width'] ?? 272)));
    Config::setConfigurationValues(JanetConfig::CONTEXT, ['side_' . $me => (string) $w]);
    header('Content-Type: application/json');
    echo '{"ok":true}';
    return;
}

// Sincronia com o Ativa Atendimento: a tela consulta o carimbo a cada poucos segundos
if (isset($_GET['stamp'])) {
    session_write_close();
    try {
        $json(['ok' => true] + Chat::stamp($me, (int) ($_GET['c'] ?? 0)));
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()]);
    }
    return;
}

// Botao + do chat: chamados, melhorias e projetos para por na conversa
if (isset($_GET['refs'])) {
    session_write_close();
    try {
        $json(['ok' => true, 'refs' => \GlpiPlugin\Ativacentral\DeskJanet::refs((string) ($_GET['q'] ?? ''), (string) ($_GET['kind'] ?? ''))]);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()]);
    }
    return;
}

// Andamento da resposta: a tela consulta a cada segundo (sem prender a sessao)
if (isset($_GET['poll'])) {
    session_write_close();
    try {
        $json(['ok' => true] + Chat::poll($me, (int) $_GET['poll']));
    } catch (Throwable $e) {
        $json(['ok' => false, 'done' => true, 'error' => $e->getMessage()]);
    }
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['janet_action'] ?? '');
    $canGeneral = JanetConfig::canManage();
    try {
        $out = ['ok' => true];
        switch ($act) {
            case 'ask':
                $text = trim((string) ($_POST['text'] ?? ''));
                $refs = array_filter(explode(',', (string) ($_POST['refs'] ?? '')));
                if ($refs !== []) {
                    $text = \GlpiPlugin\Ativacentral\DeskJanet::withRefs(array_values($refs), $text);
                }
                $out += Chat::ask($me, (int) ($_POST['conversation'] ?? 0), $text, (array) ($_FILES['files'] ?? []));
                break;
            case 'cancel':
                Chat::cancel($me, (int) ($_POST['job'] ?? 0));
                break;
            case 'load':
                $c = Chat::conversation($me, (int) ($_POST['conversation'] ?? 0));
                if ($c === null) {
                    throw new RuntimeException('Conversa não encontrada.');
                }
                $out['conversation'] = $c;
                break;
            case 'list':
                $out['conversations'] = Chat::conversations($me);
                break;
            case 'rename':
                Chat::rename($me, (int) ($_POST['conversation'] ?? 0), (string) ($_POST['title'] ?? ''));
                break;
            case 'pin':
                Chat::pin($me, (int) ($_POST['conversation'] ?? 0), !empty($_POST['on']));
                break;
            case 'delete':
                Chat::delete($me, (int) ($_POST['conversation'] ?? 0));
                break;
            case 'action_confirm':
                $out['action'] = Actions::confirm($me, (int) ($_POST['id'] ?? 0));
                break;
            case 'action_cancel':
                $out['action'] = Actions::cancel($me, (int) ($_POST['id'] ?? 0));
                break;
            case 'memories':
                break;
            case 'digest_pref':
                // Resumo da manha e do fim do dia: liga/desliga so para a propria pessoa
                \GlpiPlugin\Janetia\Digest::setEnabled($me, !empty($_POST['on']));
                $act = 'memories';
                break;
            case 'profile_reset':
                Profile::reset($me);
                $act = 'memories';
                break;
            case 'memory_add':
                Memory::save($me, (string) ($_POST['text'] ?? ''), (string) ($_POST['kind'] ?? 'pessoal'), $canGeneral && ($_POST['scope'] ?? '') === 'geral');
                break;
            case 'memory_edit':
                if (!Memory::edit($me, (int) ($_POST['id'] ?? 0), (string) ($_POST['text'] ?? ''), $canGeneral)) {
                    throw new RuntimeException('Não consegui mudar essa memória.');
                }
                break;
            case 'memory_forget':
                if (!Memory::forget($me, (int) ($_POST['id'] ?? 0), $canGeneral)) {
                    throw new RuntimeException('Não consegui esquecer essa memória.');
                }
                break;
            default:
                throw new RuntimeException('Ação inválida.');
        }
        if (str_starts_with($act, 'memor')) {
            $out['memories'] = Memory::listFor($me, 1000);
            $p = Profile::get($me);
            $out['profile'] = ['style' => $p['style'], 'topics' => array_slice(array_keys($p['topics']), 0, 10), 'questions' => $p['questions']];
            $out['digest'] = ['recipient' => JanetConfig::auto() && \GlpiPlugin\Janetia\Digest::isRecipient($me), 'on' => \GlpiPlugin\Janetia\Digest::enabledFor($me),
                'morning' => JanetConfig::digestTime('morning'), 'evening' => JanetConfig::digestTime('evening')];
        }
        $json($out);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()]);
    }
    return;
}

// Chat desligado: abre a tela de botoes; aviso do sino (?c=) abre so para leitura
$reader = !JanetConfig::chat();
if ($reader && (int) ($_GET['c'] ?? 0) <= 0) {
    Html::redirect(JanetConfig::url('report.php'));
}

global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$name = \GlpiPlugin\Janetia\Tools::personName($me);
$GLOBALS['ATIVACENTRAL_SECTION'] = 'janetia';
Html::header('Janet IA', '', 'ac_janetia_chat');
$m = static fn (string $f) => (int) @filemtime(PLUGIN_JANETIA_DIR . '/public/' . $f);
TemplateRenderer::getInstance()->display('@janetia/chat.html.twig', [
    'app_css'   => class_exists(\GlpiPlugin\Ativacentral\Shell::class) ? \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css') : '',
    'css_url'   => $root . '/plugins/janetia/css/chat.css?m=' . $m('css/chat.css'),
    'js_url'    => $root . '/plugins/janetia/js/chat.js?m=' . $m('js/chat.js'),
    'reader'    => $reader,
    'home_url'  => JanetConfig::url('report.php'),
    'boot'      => [
        'url'          => JanetConfig::url('chat.php'),
        'ready'        => JanetConfig::ready(),
        'configUrl'    => JanetConfig::canConfigure() ? JanetConfig::url('config.php') : '',
        'name'         => explode(' ', $name)[0] ?: $name,
        'model'        => JanetConfig::MODELS[JanetConfig::model()][0] ?? JanetConfig::model(),
        'effort'       => in_array(JanetConfig::model(), JanetConfig::NO_EFFORT, true) ? '' : (JanetConfig::EFFORTS[JanetConfig::effort()][0] ?? ''),
        'canGeneral'   => JanetConfig::canManage(),
        'conversations' => Chat::conversations($me),
        'open'         => (int) ($_GET['c'] ?? 0),
        'kinds'        => Memory::KINDS,
        'suggest'      => Profile::get($me)['suggestions'],
        'side'         => (int) (Config::getConfigurationValues(JanetConfig::CONTEXT, ['side_' . $me])['side_' . $me] ?? 0),
        'refs'         => class_exists(\GlpiPlugin\Ativacentral\DeskJanet::class),
        'maxFiles'     => Attachments::MAX_FILES,
        'tools'        => array_map(static fn ($v) => ['label' => $v[0], 'icon' => $v[1]], Chat::TOOL_LABELS),
    ],
]);
Html::footer();
