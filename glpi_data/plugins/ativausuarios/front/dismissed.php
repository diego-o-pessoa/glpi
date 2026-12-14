<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Dismissed;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\Protheus;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Desligados do Protheus x contas Microsoft: quem ainda tem licenca
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['dm_action'] ?? '')) {
            case 'remove_license':
                $upn = trim((string) ($_POST['upn'] ?? ''));
                if ($upn === '') {
                    throw new RuntimeException('Conta não informada.');
                }
                $removed = Graph::removeLicenses($upn);
                ativausuarios_back('dismissed.php', 'Licença tirada de ' . $upn . ': ' . implode(', ', $removed) . '.');
                break;
            case 'refresh':
                Protheus::forgetDismissed();
                Graph::forgetUsers();
                Graph::forgetLicenses();
                ativausuarios_back('dismissed.php');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('dismissed.php', $e->getMessage(), true);
    }
    ativausuarios_back('dismissed.php');
}

$data = Dismissed::data();
$rows = $data['rows'];
$count = static fn (string $lic) => count(array_filter($rows, static fn ($r) => $r['lic'] === $lic && !$r['active_elsewhere']));
$branches = array_values(array_unique(array_map(static fn ($r) => $r['branch_label'], $rows)));
sort($branches);
$years = array_values(array_unique(array_filter(array_map(static fn ($r) => $r['year'], $rows))));
rsort($years);
ativausuarios_render('Desligados', 'dismissed', 'dismissed.html.twig', [
    'rows'           => $rows,
    'protheus_error' => $data['protheus_error'],
    'graph_error'    => $data['graph_error'],
    'n_all'          => count($rows),
    'n_licensed'     => $count('licensed'),
    'n_free'         => $count('free'),
    'n_none'         => $count('none'),
    'n_back'         => count(array_filter($rows, static fn ($r) => $r['active_elsewhere'])),
    'branches'       => $branches,
    'years'          => $years,
    'action'         => UsersConfig::url('dismissed.php'),
    'backup_url'     => UsersConfig::url('backups.php'),
]);
