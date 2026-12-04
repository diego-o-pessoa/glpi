<?php

declare(strict_types=1);

// Diagnostico das notificacoes do Windows: escolhe a pessoa e mostra os
// computadores dela (pela VPN ou no nome dela no GLPI), cada etapa e os avisos.

use GlpiPlugin\Ativacentral\CertRequests;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativaguardian\ConfigService;
use GlpiPlugin\Ativaguardian\MachineRepository;
use GlpiPlugin\Ativaguardian\PageLayout;

include('../../../inc/includes.php');

Session::checkRight('config', UPDATE);

global $DB, $GLPI_CACHE, $CFG_GLPI;

// Endereco fixo: no GLPI 11 o PHP_SELF nao e esta pagina (o envio caia em Chamados).
$self = $CFG_GLPI['root_doc'] . '/plugins/ativaguardian/front/notify_check.php';
$uid = (int) ($_GET['users_id'] ?? 0);

Html::header(__('Ativa Guardian', 'ativaguardian'), $self, 'plugins', 'ativaguardian');
echo PageLayout::header('overview');

$e = static fn ($v): string => htmlescape((string) $v);
$ok = static fn (bool $b): string => $b ? "<span style='color:#15803d;font-weight:700'>OK</span>" : "<span style='color:#b42318;font-weight:700'>FALHOU</span>";
$table = static function (array $steps) use ($e, $ok): string {
    $h = "<table class='table table-sm' style='max-width:980px'><tbody>";
    foreach ($steps as [$label, $pass, $detail]) {
        $h .= '<tr><td style="width:40%">' . $e($label) . '</td><td style="width:90px">' . $ok($pass) . '</td><td>' . $e($detail) . '</td></tr>';
    }
    return $h . '</tbody></table>';
};

echo "<article class='ag-card'><header class='ag-card-header'><h2 class='ag-card-title'><i class='fas fa-bell'></i>Diagnóstico das notificações do Windows</h2></header><div class='ag-card-body' style='padding:16px'>";
echo "<form method='get' action='" . $e($self) . "' style='display:flex;gap:8px;align-items:center;max-width:620px;margin-bottom:16px'>"
    . "<div style='flex:1'>" . User::dropdown(['name' => 'users_id', 'value' => $uid, 'right' => 'all', 'display' => false, 'width' => '100%']) . '</div>'
    . "<button class='btn btn-primary' type='submit'>Verificar</button></form>";

if ($uid > 0) {
    $interval = ConfigService::notifyInterval();
    echo "<h3 style='margin:8px 0'>" . $e(getUserName($uid)) . '</h3>';
    echo $table([['Notificações ligadas no GLPI', $interval > 0, 'Intervalo: ' . ($interval > 0 ? $interval . ' s' : 'desligado')]]);

    // Maquinas do Guardian: as que a VPN aponta para a pessoa e as que estao
    // no nome dela no GLPI (para mostrar por que a VPN nao bateu).
    $owned = [];
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_computers', 'WHERE' => ['users_id' => $uid, 'is_deleted' => 0]]) as $c) {
        $owned[(int) $c['id']] = true;
    }
    $user = new User();
    $names = $user->getFromDB($uid) ? CertRequests::userNames($user) : [];
    $machines = [];
    foreach ($DB->request(['FROM' => MachineRepository::MACHINES_TABLE, 'WHERE' => ['computers_id' => ['>', 0]], 'ORDER' => 'last_contact DESC']) as $m) {
        $pc = (int) $m['computers_id'];
        if (isset($machines[$pc])) {
            continue;
        }
        // So confere a fundo (varre os usuarios) quando o nome da VPN parece ser dela.
        $looks = false;
        foreach (CertRequests::machineState($pc)['vpn'] as $p) {
            $looks = $looks || in_array(CertRequests::vpnUser($p), $names, true);
        }
        if (!$looks && !isset($owned[$pc])) {
            continue;
        }
        $byVpn = CertRequests::userByVpn($pc);
        if ($byVpn === $uid || isset($owned[$pc])) {
            $machines[$pc] = $m + ['_vpn_uid' => $byVpn];
        }
    }
    if ($machines === []) {
        echo "<p style='color:#b42318;font-weight:700'>Nenhum computador com o Guardian tem a VPN dessa pessoa (nem está no nome dela no GLPI). "
            . 'Sem isso o servidor não sabe em qual máquina mostrar a notificação.</p>';
    }
    foreach ($machines as $pc => $m) {
        $steps = [];
        $version = (string) $m['guardian_version'];
        $steps[] = ['Guardian com notificações (1.6.21 ou mais novo)', version_compare($version, '1.6.21', '>='), 'Versão: ' . ($version ?: '?') . ' · último contato ' . $m['last_contact']];
        $poll = null;
        try {
            $poll = $GLPI_CACHE?->get('ativaguardian_notif_poll_' . md5((string) $m['machine_id']));
        } catch (\Throwable $ex) {
            $poll = null;
        }
        $steps[] = ['Agente consultando as notificações', is_array($poll), is_array($poll)
            ? 'Última consulta ' . $poll['at'] . ' · Windows: ' . ($poll['user'] !== '' ? $poll['user'] : '(ninguém logado)') . ' · enviadas: ' . (int) $poll['sent']
            : 'Nenhuma consulta registrada (agente antigo, sem rede ou serviço parado)'];
        $vpns = CertRequests::machineState($pc)['vpn'];
        $steps[] = ['Perfil da VPN encontrado', $vpns !== [], $vpns !== [] ? implode('; ', array_map(static fn ($p) => $p . ' → ' . CertRequests::vpnUser($p), $vpns)) : 'Nenhum perfil de VPN no Workspace nem no Ativa Rede'];
        $who = (int) $m['_vpn_uid'];
        $steps[] = ['A VPN aponta para esta pessoa', $who === $uid, $who === $uid ? 'Sim' : ($who > 0 ? 'Aponta para ' . getUserName($who) : 'Não achou ninguém, ou achou mais de uma pessoa')];
        try {
            $GLPI_CACHE?->delete('ativacentral_notif_user_' . $pc);
        } catch (\Throwable $ex) {
            // segue
        }
        echo "<h4 style='margin:16px 0 6px'>" . $e($m['hostname']) . (isset($owned[$pc]) ? ' <small style="color:#667085">(no nome dela no GLPI)</small>' : '') . '</h4>';
        echo $table($steps);
    }

    echo "<p style='margin:16px 0 4px;font-weight:700'>Últimos avisos dessa pessoa</p>";
    $feed = [];
    if ($DB->tableExists(NotificationsMenu::FEED_TABLE)) {
        $hasToast = $DB->fieldExists(NotificationsMenu::FEED_TABLE, 'toasted_at', false);
        foreach ($DB->request(['FROM' => NotificationsMenu::FEED_TABLE, 'WHERE' => ['users_id' => $uid], 'ORDER' => 'id DESC', 'LIMIT' => 10]) as $f) {
            $feed[] = $f + ($hasToast ? [] : ['toasted_at' => null]);
        }
    }
    if ($feed === []) {
        echo '<p>Nenhum aviso gerado para ela.</p>';
    } else {
        echo "<table class='table table-sm' style='max-width:980px'><thead><tr><th>Quando</th><th>Aviso</th><th>Notificação</th><th>Visto</th></tr></thead><tbody>";
        foreach ($feed as $f) {
            echo '<tr><td>' . $e($f['date']) . '</td><td>' . $e($f['title'] . ' — ' . $f['sub']) . '</td><td>'
                . $e($f['toasted_at'] ? 'enviada ' . $f['toasted_at'] : 'não enviada') . '</td><td>' . $e($f['seen_at'] ?: '—') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
echo '</div></article>';
Html::footer();
