<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativausuarios\Requests;
use GlpiPlugin\Ativausuarios\UsersConfig;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

// Base das telas do Ativa Usuarios: so o T.I. (ou quem configura o GLPI).
Session::checkCentralAccess();
if (!UsersConfig::canUse()) {
    throw new AccessDeniedHttpException();
}

/** Abre a tela no visual do Ativa Central com as abas do plugin. */
function ativausuarios_render(string $title, string $tab, string $template, array $vars): void
{
    global $CFG_GLPI;
    $root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
    $GLOBALS['ATIVACENTRAL_SECTION'] = 'ativausuarios';
    Html::header($title, '', 'admin');
    $css = '/public/css/usuarios.css';
    TemplateRenderer::getInstance()->display('@ativausuarios/' . $template, $vars + [
        'title'       => $title,
        'tab'         => $tab,
        'csrf'        => Session::getNewCSRFToken(),
        'app_css'     => \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css'),
        'css_url'     => $root . '/plugins/ativausuarios/css/usuarios.css?m=' . (int) @filemtime(PLUGIN_ATIVAUSUARIOS_DIR . $css),
        'tabs'        => [
            'accounts'   => ['Contas Microsoft', 'ti ti-brand-office', UsersConfig::url('accounts.php'), Requests::waiting()],
            'admitted'   => ['Admitidos', 'ti ti-user-plus', UsersConfig::url('admitted.php'), 0],
            'dismissed'  => ['Desligados', 'ti ti-user-off', UsersConfig::url('dismissed.php'), 0],
            'signatures' => ['Assinaturas de e-mail', 'ti ti-signature', UsersConfig::url('signatures.php'), class_exists(\GlpiPlugin\Ativaassinatura\RhRequests::class) && Plugin::isPluginActive('ativaassinatura') ? \GlpiPlugin\Ativaassinatura\RhRequests::waiting() : 0],
            'backups'    => ['Backup do OneDrive', 'ti ti-cloud-upload', UsersConfig::url('backups.php'), 0],
        ] + (UsersConfig::canConfigure() ? ['config' => ['Configurações', 'ti ti-settings', UsersConfig::url('config.php'), 0]] : []),
    ]);
    Html::footer();
}

function ativausuarios_back(string $page, string $msg = '', bool $error = false): void
{
    if ($msg !== '') {
        Session::addMessageAfterRedirect(htmlescape($msg), false, $error ? ERROR : INFO);
    }
    Html::redirect(UsersConfig::url($page));
}
