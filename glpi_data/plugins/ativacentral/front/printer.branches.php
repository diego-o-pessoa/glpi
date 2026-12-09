<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\GuidedForms;
use GlpiPlugin\Ativacentral\Managers;
use GlpiPlugin\Ativacentral\PrinterBranches;
use GlpiPlugin\Ativaworkspace\MachineAction;

include '../../../inc/includes.php';

// Diagnostico da filial das impressoras (abertura guiada): computadores dos
// gestores, ultima varredura da rede de cada um e a filial de cada impressora.
Session::checkRight('config', READ);
global $DB;

$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$inv = 'glpi_plugin_ativaworkspace_inventory';
$hasWs = $DB->tableExists($inv) && class_exists(MachineAction::class);
PrinterBranches::ensure();

// Computadores com Workspace que sao de gestor (cadastro ou VPN)
$pcs = [];
if ($hasWs) {
    foreach ($DB->request([
        'SELECT' => ['i.computers_id', 'i.hostname', 'i.agent_version', 'i.reported_at', 'c.name'],
        'FROM'   => $inv . ' AS i',
        'INNER JOIN' => ['glpi_computers AS c' => ['ON' => ['c' => 'id', 'i' => 'computers_id']]],
        'WHERE'  => ['c.is_deleted' => 0],
    ]) as $r) {
        $uid = PrinterBranches::managerOf((int) $r['computers_id']);
        if ($uid > 0) {
            $pcs[] = $r + ['manager' => $uid];
        }
    }
}

$msg = '';
if (($_POST['scan_now'] ?? '') !== '' && Session::haveRight('config', UPDATE) && $hasWs) {
    $n = 0;
    foreach ($pcs as $pc) {
        if (version_compare((string) $pc['agent_version'], '1.8.30', '>=')) {
            MachineAction::queueSystem((int) $pc['computers_id'], MachineAction::ACTION_PRINTER_SCAN, 'Procurar impressoras na rede da filial');
            $n++;
        }
    }
    $msg = $n . ' computador(es) vão procurar as impressoras nos próximos minutos (o Workspace consulta a cada 5 min).';
}

$pending = [];
if ($hasWs) {
    foreach ($DB->request(['SELECT' => ['computers_id', 'status', 'message', 'date_mod'], 'FROM' => MachineAction::TABLE, 'WHERE' => ['action' => MachineAction::ACTION_PRINTER_SCAN], 'ORDER' => 'id DESC', 'LIMIT' => 500]) as $r) {
        $pending[(int) $r['computers_id']] ??= $r;
    }
}

Html::header('Filial das impressoras', $_SERVER['PHP_SELF'], 'config');
echo '<div class="container-fluid" style="max-width:1200px">';
echo '<h2 class="mb-1">Filial das impressoras</h2><p class="text-muted">A lista da abertura guiada mostra só as impressoras da filial de quem abre. A filial vem da varredura da rede feita 1x por dia pelo computador de cada gestor (Gestores).</p>';
if ($msg !== '') {
    echo '<div class="alert alert-success">' . $h($msg) . '</div>';
}

// Gestores sem computador achado
$withPc = array_unique(array_column($pcs, 'manager'));
$missing = [];
foreach (Managers::all() as $m) {
    if (!in_array($m['users_id'], $withPc, true)) {
        $missing[$m['users_id']] = $m['name'] . ($m['unit'] !== '' ? ' (' . $m['unit'] . ')' : '');
    }
}

echo '<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><h3 class="card-title m-0">Computadores dos gestores</h3>';
if (Session::haveRight('config', UPDATE)) {
    echo '<form method="post" class="m-0"><input type="hidden" name="_glpi_csrf_token" value="' . $h(Session::getNewCSRFToken()) . '"><button class="btn btn-primary btn-sm" name="scan_now" value="1"><i class="ti ti-radar me-1"></i>Procurar agora</button></form>';
}
echo '</div><div class="table-responsive"><table class="table table-sm table-vcenter m-0"><thead><tr><th>Gestor</th><th>Computador</th><th>Workspace</th><th>Último inventário</th><th>Pedido</th><th>Última varredura</th></tr></thead><tbody>';
if ($pcs === []) {
    echo '<tr><td colspan="6" class="text-muted">Nenhum computador com Ativa Workspace é de um gestor (pelo cadastro do computador ou pela VPN).</td></tr>';
}
foreach ($pcs as $pc) {
    $cid = (int) $pc['computers_id'];
    $old = version_compare((string) $pc['agent_version'], '1.8.30', '<');
    $st = PrinterBranches::scanStatus($cid);
    $p = $pending[$cid] ?? null;
    $req = $p ? $h($p['status']) . ' · ' . $h(Html::convDateTime($p['date_mod'])) . ($p['message'] !== '' ? '<br><small class="text-muted">' . $h($p['message']) . '</small>' : '') : '—';
    $scan = $st === [] ? '<span class="text-muted">ainda não</span>'
        : $h(Html::convDateTime($st['at'])) . ' · ' . (int) $st['found'] . ' achada(s) em ' . $h($st['ip']) . '<br>'
          . ($st['branch'] !== '' ? '<span class="badge bg-green-lt">' . $h($st['branch']) . '</span>' : '<span class="badge bg-red-lt">não valeu: ' . $h($st['why'] ?? '') . '</span>');
    echo '<tr><td>' . $h(getUserName((int) $pc['manager'])) . '</td><td><a href="computer.view.php?id=' . $cid . '">' . $h($pc['name']) . '</a></td>'
        . '<td>' . $h($pc['agent_version']) . ($old ? ' <span class="badge bg-orange-lt">precisa 1.8.30</span>' : '') . '</td>'
        . '<td>' . $h(Html::convDateTime($pc['reported_at'])) . '</td><td>' . $req . '</td><td>' . $scan . '</td></tr>';
}
echo '</tbody></table></div>';
if ($missing !== []) {
    echo '<div class="card-footer text-muted small">Gestores sem computador achado: ' . $h(implode(', ', $missing)) . '. Ligue o computador ao usuário no GLPI (campo Usuário) ou confira o perfil da VPN.</div>';
}
echo '</div>';

// Impressoras do Ativa Print
$ranks = array_map(static fn (array $p): int => $p['rank'], GuidedForms::printerList());
$scanIps = [];
foreach ($DB->request(['SELECT' => ['ip', 'branch'], 'FROM' => PrinterBranches::NET]) as $r) {
    $scanIps[(string) $r['ip']][(string) $r['branch']] = true;
}
echo '<div class="card"><div class="card-header"><h3 class="card-title m-0">Impressoras do Ativa Print</h3></div><div class="table-responsive"><table class="table table-sm table-vcenter m-0"><thead><tr><th>Impressora</th><th>IP</th><th>Filial</th><th>Varredura achou em</th></tr></thead><tbody>';
if ($DB->tableExists('glpi_plugin_ativaprint_printers')) {
    foreach ($DB->request(['SELECT' => ['id', 'name', 'model', 'ip', 'branch'], 'FROM' => 'glpi_plugin_ativaprint_printers', 'WHERE' => ['is_active' => 1], 'ORDER' => 'name']) as $r) {
        $rank = $ranks['ap' . $r['id']] ?? 100;
        $b = $rank < 100 ? \GlpiPlugin\Ativacentral\Branch::ORDER[$rank] : '';
        $seen = array_keys($scanIps[trim((string) $r['ip'])] ?? []);
        echo '<tr><td>' . $h(trim($r['model'] . ' ' . $r['name'])) . '</td><td>' . $h($r['ip']) . '</td><td>'
            . ($b !== '' ? $h($b) : '<span class="text-muted">sem filial (aparece para todos)</span>') . '</td><td>'
            . ($seen === [] ? '—' : $h(implode(', ', $seen)) . (count($seen) > 1 ? ' <span class="badge bg-orange-lt">mais de uma: ignorado</span>' : '')) . '</td></tr>';
    }
}
echo '</tbody></table></div></div></div>';
Html::footer();
