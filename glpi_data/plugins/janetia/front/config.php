<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\RedirectException;
use GlpiPlugin\Janetia\Cli;
use GlpiPlugin\Janetia\JanetConfig;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Janet IA: instalar a CLI do Claude, conectar a conta, modelo e esforco (so quem configura o GLPI)
Session::checkCentralAccess();
if (!JanetConfig::canConfigure()) {
    throw new AccessDeniedHttpException();
}

function janetia_back(string $msg = '', bool $error = false): void
{
    if ($msg !== '') {
        Session::addMessageAfterRedirect(htmlescape($msg), false, $error ? ERROR : INFO);
    }
    Html::redirect(JanetConfig::url('config.php'));
}

// Andamento da instalacao (a tela consulta a cada 2 s sem recarregar)
if (isset($_GET['poll'])) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'installing' => Cli::installing(),
        'log'        => Cli::logTail(),
        'exit'       => Cli::lastExit(),
    ], JSON_UNESCAPED_UNICODE);
    return;
}

$test = null;
$status = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $act = (string) ($_POST['jn_action'] ?? '');
        if ($act === 'install') {
            Cli::startInstall();
            janetia_back('Instalação da CLI do Claude iniciada.');
        }
        if ($act === 'kit_install') {
            $st = \GlpiPlugin\Janetia\Kits::install((string) ($_POST['kit'] ?? ''));
            janetia_back($st === 'já instalada' ? 'Essa ferramenta já está instalada.' : 'Baixando e instalando a ferramenta (1 a 2 minutos).');
        }
        if ($act === 'digest_now' && JanetConfig::auto()) {
            // Teste: monta agora o resumo de quem esta configurando (refaz o de hoje)
            $kind = (string) ($_POST['digest_kind'] ?? 'morning');
            $conv = \GlpiPlugin\Janetia\Digest::start((int) Session::getLoginUserID(), $kind, true);
            Session::addMessageAfterRedirect(htmlescape('A Janet está montando o resumo. Ele chega no sino em 1 a 2 minutos (a ação automática Digest termina e avisa).'));
            Html::redirect(JanetConfig::url('chat.php?c=' . $conv));
        }
        if ($act === 'forget') {
            JanetConfig::forget();
            janetia_back('Token e chave da API apagados.');
        }
        if ($act === 'save' || $act === 'test') {
            JanetConfig::set($_POST);
        }
        if ($act === 'save') {
            janetia_back('Configuração salva.');
        }
        if ($act === 'test') {
            set_time_limit(240);
            $test = Cli::ask('Responda em uma frase curta, em português, apenas: "Olá! Sou a Janet e estou conectada."');
        }
        if ($act === 'status') {
            $status = Cli::authStatus();
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        janetia_back($e->getMessage(), true);
    }
}

$installed = Cli::installed();
\GlpiPlugin\Janetia\Schema::ensure();
$spendToday = \GlpiPlugin\Janetia\Chat::spending(date('Y-m-d 00:00:00'));
$spendMonth = \GlpiPlugin\Janetia\Chat::spending(date('Y-m-01 00:00:00'));
global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$GLOBALS['ATIVACENTRAL_SECTION'] = 'janetia';
Html::header('Configurar Janet IA', '', 'ac_janetia');
TemplateRenderer::getInstance()->display('@janetia/config.html.twig', [
    'csrf'        => Session::getNewCSRFToken(),
    'action'      => JanetConfig::url('config.php'),
    'app_css'     => class_exists(\GlpiPlugin\Ativacentral\Shell::class) ? \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css') : '',
    'css_url'     => $root . '/plugins/janetia/css/janetia.css?m=' . (int) @filemtime(PLUGIN_JANETIA_DIR . '/public/css/janetia.css'),
    'installed'   => $installed,
    'installing'  => Cli::installing(),
    'last_exit'   => Cli::lastExit(),
    'log'         => Cli::logTail(),
    'version'     => $installed ? Cli::version() : '',
    'diagnosis'   => $installed ? [] : Cli::diagnosis(),
    'home'        => Cli::home(),
    'user'        => Cli::systemUser(),
    'cmd_token'   => Cli::terminalCommand('setup-token'),
    'cmd_login'   => Cli::terminalCommand('auth login'),
    'auth_mode'   => JanetConfig::get('auth_mode'),
    'has_token'   => JanetConfig::get('oauth_token') !== '',
    'has_key'     => JanetConfig::get('api_key') !== '',
    'model'       => JanetConfig::model(),
    'effort'      => JanetConfig::effort(),
    'models'      => JanetConfig::MODELS,
    'efforts'     => JanetConfig::EFFORTS,
    'no_effort'   => JanetConfig::NO_EFFORT,
    'test'        => $test,
    'status'      => $status,
    'poll_url'    => JanetConfig::url('config.php?poll=1'),
    'subagents'   => JanetConfig::subagents(),
    'learn'       => JanetConfig::learn(),
    'sub_model'   => JanetConfig::subModel(),
    'limit_question' => JanetConfig::limitQuestion(),
    'limit_day'   => JanetConfig::limitDay(),
    'spent_today' => array_sum(array_column($spendToday, 'total')),
    'spent_month' => array_sum(array_column($spendMonth, 'total')),
    'spending_month' => $spendMonth,
    'kits'        => \GlpiPlugin\Janetia\Kits::status(),
    'digest_morning' => JanetConfig::digestTime('morning'),
    'digest_evening' => JanetConfig::digestTime('evening'),
    'digest_model'   => JanetConfig::digestModel(),
    'article'        => JanetConfig::article(),
    'article_model'  => JanetConfig::articleModel(),
    'articles'       => \GlpiPlugin\Janetia\Article::recent(),
    'triage'         => JanetConfig::triage(),
    'triage_model'   => JanetConfig::triageModel(),
    'triage_today'   => \GlpiPlugin\Janetia\Triage::today(),
    'digests'        => \GlpiPlugin\Janetia\Digest::today(),
    'reply_mode'  => JanetConfig::replyMode(),
    'reply_model' => JanetConfig::replyModel(),
    'reply_limit' => JanetConfig::replyLimit(),
    'reply_spent' => class_exists(\GlpiPlugin\Ativacentral\FirstReply::class) ? \GlpiPlugin\Ativacentral\FirstReply::spentMonth() : ['cost' => 0, 'n' => 0],
    'reply_test'  => JanetConfig::url('replytest.php'),
    'chat'        => JanetConfig::chat(),
    'auto'        => JanetConfig::auto(),
    'home_url'    => JanetConfig::home(),
]);
Html::footer();
