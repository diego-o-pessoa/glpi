<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultImport;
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
            case 'import_upload':
                // Planilha: le e guarda (criptografado) para conferir antes de gravar
                VaultImport::upload((array) ($_FILES['file'] ?? []));
                Html::redirect(Vault::url() . '?import=1');
                break;
            case 'import_run':
                $r = VaultImport::run();
                Session::addMessageAfterRedirect(sprintf(
                    'Importação concluída: %d novo(s), %d atualizado(s)%s%s.',
                    $r['new'],
                    $r['update'],
                    $r['skip'] > 0 ? ', ' . $r['skip'] . ' repetido(s) ignorado(s)' : '',
                    $r['no_password'] > 0 ? ' — ' . $r['no_password'] . ' sem senha na planilha' : ''
                ));
                break;
            case 'import_cancel':
                VaultImport::clear();
                break;
            case 'confirm':
                Vault::confirm((int) ($_POST['id'] ?? 0));
                Session::addMessageAfterRedirect('Senha confirmada: o prazo recomeça hoje.');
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
$data = Vault::data();
$data['import'] = isset($_GET['import']) ? VaultImport::preview() : null;
TemplateRenderer::getInstance()->display('@ativacentral/vault.html.twig', $data);
Html::footer();
