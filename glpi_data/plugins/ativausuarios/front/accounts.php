<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\Protheus;
use GlpiPlugin\Ativausuarios\Requests;
use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Contas Microsoft: pedidos (onboarding e manuais), licencas e nova conta.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['acc_action'] ?? '')) {
            case 'new':
                $id = Requests::createManual($_POST);
                if (($_POST['then'] ?? '') === 'create') {
                    $r = Requests::approveAndCreate($id);
                    ativausuarios_back('account.php?id=' . $id, 'Conta ' . $r['upn'] . ' criada.' . ($r['warnings'] !== [] ? ' Com avisos: ' . implode(' | ', $r['warnings']) : ''), $r['warnings'] !== []);
                }
                ativausuarios_back('account.php?id=' . $id, 'Pedido salvo.');
                break;
            case 'refresh':
                Graph::forgetLicenses();
                ativausuarios_back('accounts.php');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('accounts.php', $e->getMessage(), true);
    }
    ativausuarios_back('accounts.php');
}

$licenses = [];
$licError = '';
if (Graph::configured()) {
    try {
        $licenses = Graph::licenses();
    } catch (Throwable $e) {
        $licError = $e->getMessage();
    }
} else {
    $licError = 'Microsoft Graph não configurado: use as credenciais do app em Ativa Workspace > Configurações.';
}

ativausuarios_render('Contas Microsoft', 'accounts', 'accounts.html.twig', [
    'rows'        => Requests::rows(),
    'licenses'    => $licenses,
    'main'        => Graph::configured() ? Graph::mainLicense() : null,
    'lic_error'   => $licError,
    'branches'    => Signature::BRANCHES,
    'protheus_ok' => UsersConfig::protheusConfigured() && Protheus::driverReady(),
    'protheus_url' => UsersConfig::url('protheus.php'),
    'action'      => UsersConfig::url('accounts.php'),
    'account_url' => UsersConfig::url('account.php'),
    'domain'      => UsersConfig::domain(),
]);
