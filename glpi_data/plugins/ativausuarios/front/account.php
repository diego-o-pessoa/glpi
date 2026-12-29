<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\Requests;
use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Pedido de conta: conferir/editar, Aprovar e criar, Recusar.
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
if (isset($_GET['ticket'])) {
    // Botao do chamado de onboarding: abre o pedido dele (monta com os dados do chamado se nao houver)
    $ticket = new Ticket();
    if (!$ticket->getFromDB((int) $_GET['ticket']) || !$ticket->canViewItem()) {
        ativausuarios_back('accounts.php', 'Chamado não encontrado.', true);
    }
    try {
        $id = Requests::openForTicket($ticket);
    } catch (Throwable $e) {
        ativausuarios_back('accounts.php', $e->getMessage(), true);
    }
    ativausuarios_back('account.php?id=' . $id);
}
$req = Requests::get($id);
if ($req === null) {
    ativausuarios_back('accounts.php', 'Pedido não encontrado.', true);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['acc_action'] ?? '')) {
            case 'save':
                Requests::update($id, $_POST);
                ativausuarios_back('account.php?id=' . $id, 'Pedido salvo.');
                break;
            case 'save_create':
                Requests::update($id, $_POST);
                // no break: salva e cria
            case 'create':
                $r = Requests::approveAndCreate($id);
                ativausuarios_back('account.php?id=' . $id, 'Conta ' . $r['upn'] . ' criada.' . ($r['warnings'] !== [] ? ' Com avisos: ' . implode(' | ', $r['warnings']) : ''), $r['warnings'] !== []);
                break;
            case 'sheet':
                ativausuarios_back('account.php?id=' . $id, Requests::completeSheet($id));
                break;
            case 'delete':
                Requests::delete($id);
                ativausuarios_back('accounts.php', 'Pedido excluído.');
                break;
            case 'refuse':
                Requests::refuse($id, (string) ($_POST['reason'] ?? ''));
                ativausuarios_back('account.php?id=' . $id, 'Pedido recusado.');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('account.php?id=' . $id, $e->getMessage(), true);
    }
    ativausuarios_back('account.php?id=' . $id);
}

$vaultUrl = class_exists(\GlpiPlugin\Ativacentral\Vault::class) ? \GlpiPlugin\Ativacentral\Vault::usersUrl() : '';
ativausuarios_render('Conta Microsoft · ' . $req['name'], 'accounts', 'account.html.twig', [
    'r'          => Requests::view($req),
    'main'       => Graph::configured() ? Graph::mainLicense() : null,
    'branches'   => Signature::BRANCHES,
    'sig_id'     => Signature::forRequest($id),
    'sig_url'    => UsersConfig::url('signatures.php'),
    'png_url'    => UsersConfig::url('signature.png.php'),
    'vault_url'  => $vaultUrl,
    'can_sheet'  => UsersConfig::sheetConfigured(),
    'logins'     => Requests::logins((string) $req['upn']),
    'action'     => UsersConfig::url('account.php'),
    'back_url'   => UsersConfig::url('accounts.php'),
    'domain'     => UsersConfig::domain(),
]);
