<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Admitted;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\Protheus;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Admitidos do Protheus x contas Microsoft: quem ainda precisa de conta
$days = (int) ($_GET['days'] ?? 90);
if (!isset(Admitted::PERIODS[$days])) {
    $days = 90;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if ((string) ($_POST['ad_action'] ?? '') === 'refresh') {
            Protheus::forgetDismissed();
            Graph::forgetUsers();
            Graph::forgetLicenses();
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('admitted.php?days=' . $days, $e->getMessage(), true);
    }
    ativausuarios_back('admitted.php?days=' . $days);
}

global $CFG_GLPI;
$data = Admitted::data($days);
$rows = $data['rows'];
$count = static fn (string $st) => count(array_filter($rows, static fn ($r) => $r['state'] === $st));
ativausuarios_render('Admitidos', 'admitted', 'admitted.html.twig', [
    'rows'           => $rows,
    'protheus_error' => $data['protheus_error'],
    'graph_error'    => $data['graph_error'],
    'days'           => $days,
    'periods'        => Admitted::PERIODS,
    'n_all'          => count($rows),
    'n_none'         => $count('none'),
    'n_pending'      => $count('pending'),
    'n_ok'           => $count('ok'),
    'n_nolic'        => $count('nolic'),
    'n_skip'         => $count('skip'),
    'js_url'         => $CFG_GLPI['root_doc'] . '/plugins/ativausuarios/js/colfilter.js?m=' . (int) @filemtime(PLUGIN_ATIVAUSUARIOS_DIR . '/public/js/colfilter.js'),
    'action'         => UsersConfig::url('admitted.php'),
    'accounts_url'   => UsersConfig::url('accounts.php'),
    'account_url'    => UsersConfig::url('account.php'),
]);
