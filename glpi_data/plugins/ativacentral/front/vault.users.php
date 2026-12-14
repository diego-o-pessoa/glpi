<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultLock;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cofre > Usuarios da Ativa: contas dos colaboradores (Microsoft 365 e outras),
// separadas dos acessos de equipamentos e sistemas. Mesma senha do cofre.
Session::checkCentralAccess();
if (!Vault::canView()) {
    throw new AccessDeniedHttpException();
}
if (!VaultLock::isUnlocked()) {
    Html::redirect(Vault::url());
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['vault_action'] ?? '')) {
            case 'save':
                $new = (int) ($_POST['id'] ?? 0) <= 0;
                Vault::save(['kind' => 'user'] + $_POST);
                Session::addMessageAfterRedirect($new ? 'Usuário cadastrado.' : 'Usuário salvo.');
                break;
            case 'delete':
                Vault::delete((int) ($_POST['id'] ?? 0));
                Session::addMessageAfterRedirect('Usuário excluído do cofre.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Vault::usersUrl());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'vault';
Html::header('Cofre de acessos', '', 'ac_vault');
TemplateRenderer::getInstance()->display('@ativacentral/vault_users.html.twig', [
    'items'          => Vault::users(),
    'branch_options' => Vault::branchOptions(),
    'can_manage'     => Vault::canManage(),
    'csrf'           => Session::getNewCSRFToken(),
    'action'         => Vault::usersUrl(),
    'vault_url'      => Vault::url(),
    'secret_url'     => Vault::secretUrl(),
    'css_url'        => Shell::assetUrl('css/app.css'),
]);
Html::footer();
