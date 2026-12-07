<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Vault;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Acessos estrategicos > Cofre de acessos: logins e senhas criptografados (so o T.I.).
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
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Vault::url());
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'vault';
Html::header('Cofre de acessos', '', 'ac_vault');
TemplateRenderer::getInstance()->display('@ativacentral/vault.html.twig', Vault::data());
Html::footer();
