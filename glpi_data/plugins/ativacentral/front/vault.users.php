<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultLock;
use GlpiPlugin\Ativacentral\VaultUserImport;
use GlpiPlugin\Ativacentral\VaultVpn;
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
            case 'import_upload':
                // Planilha (abas todos e Usuarios): le e guarda criptografado para conferir
                VaultUserImport::upload((array) ($_FILES['file'] ?? []));
                Html::redirect(Vault::usersUrl() . '?import=1');
                break;
            case 'import_run':
                $r = VaultUserImport::run();
                Session::addMessageAfterRedirect(sprintf(
                    'Importação concluída: %d novo(s), %d atualizado(s)%s%s%s.',
                    $r['new'],
                    $r['update'],
                    $r['skip'] > 0 ? ', ' . $r['skip'] . ' repetido(s) ignorado(s)' : '',
                    $r['removed'] > 0 ? ', ' . $r['removed'] . ' repetido(s) juntado(s) no cofre' : '',
                    ($r['synced'] ?? 0) > 0 ? ', ' . $r['synced'] . ' acertado(s) pelo Protheus' : ''
                ));
                break;
            case 'protheus_sync':
                $n = VaultUserImport::syncProtheus();
                Session::addMessageAfterRedirect($n < 0 ? 'Protheus não configurado ou fora do ar (Ativa Usuários > Configurações).' : ($n > 0 ? $n . ' usuário(s) acertado(s) pelo Protheus.' : 'Todos já estavam de acordo com o Protheus.'), false, $n < 0 ? ERROR : INFO);
                break;
            case 'merge_dups':
                $n = VaultUserImport::mergeDuplicates();
                Session::addMessageAfterRedirect($n > 0 ? $n . ' registro(s) repetido(s) juntado(s).' : 'Nenhum usuário repetido.');
                break;
            case 'import_cancel':
                VaultUserImport::clear();
                break;
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(Vault::usersUrl());
}

// Acerta sozinho pelo Protheus no maximo 1x por hora (promovido aparecia como desligado)
$syncAt = (string) (Config::getConfigurationValues('plugin:ativacentral', ['vault_users_protheus_at'])['vault_users_protheus_at'] ?? '');
if ($syncAt === '' || strtotime($syncAt) < time() - 3600) {
    Config::setConfigurationValues('plugin:ativacentral', ['vault_users_protheus_at' => date('Y-m-d H:i:s')]);
    try {
        VaultUserImport::syncProtheus();
    } catch (Throwable $e) {
        // sem Protheus: segue com o que esta no cofre
    }
}

// Contas criadas pelo Contas Microsoft sem aba, Protheus e VPN: completa 1x
if (Plugin::isPluginActive('ativausuarios') && class_exists(GlpiPlugin\Ativausuarios\Requests::class)) {
    GlpiPlugin\Ativausuarios\Requests::fixVaultOnce();
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'vault';
Html::header('Cofre de acessos', '', 'ac_vault');
TemplateRenderer::getInstance()->display('@ativacentral/vault_users.html.twig', [
    'items'          => Vault::users(),
    'import'         => isset($_GET['import']) ? VaultUserImport::preview() : null,
    'dup_count'      => array_sum(array_map(static fn ($g) => count($g['others']), VaultUserImport::duplicates())),
    'js_url'         => Shell::assetUrl('js/colfilter.js'),
    'vpn_url'        => VaultVpn::url(),
    'vpn_js_url'     => Shell::assetUrl('js/vaultvpn.js'),
    'branch_options' => Vault::branchOptions(),
    'can_manage'     => Vault::canManage(),
    'csrf'           => Session::getNewCSRFToken(),
    'action'         => Vault::usersUrl(),
    'vault_url'      => Vault::url(),
    'secret_url'     => Vault::secretUrl(),
    'css_url'        => Shell::assetUrl('css/app.css'),
]);
Html::footer();
