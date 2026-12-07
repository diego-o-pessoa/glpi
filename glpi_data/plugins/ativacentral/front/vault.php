<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Vault;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Acessos estrategicos > Cofre de acessos: logins e senhas criptografados.
Session::checkCentralAccess();
if (!Vault::canView()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['vault_action'] ?? '')) {
            case 'save':
                $new = (int) ($_POST['id'] ?? 0) <= 0;
                Vault::save($_POST);
                Session::addMessageAfterRedirect($new ? 'Acesso cadastrado.' : 'Acesso salvo.');
                break;
            case 'delete':
                Vault::delete((int) ($_POST['id'] ?? 0));
                Session::addMessageAfterRedirect('Acesso excluído.');
                break;
            case 'grant':
                Vault::grant((int) ($_POST['users_id'] ?? 0));
                Session::addMessageAfterRedirect('Pessoa liberada no cofre.');
                break;
            case 'revoke':
                Vault::revoke((int) ($_POST['users_id'] ?? 0));
                Session::addMessageAfterRedirect('Pessoa retirada do cofre.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Vault::url());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'vault';
Html::header('Cofre de acessos', '', 'ac_vault');
$data = Vault::data();
if ($data['can_manage']) {
    $data['user_dropdown'] = User::dropdown(['name' => 'users_id', 'right' => 'all', 'display' => false, 'width' => '100%', 'used' => Vault::allowedUsers()]);
}
TemplateRenderer::getInstance()->display('@ativacentral/vault.html.twig', $data);
Html::footer();
