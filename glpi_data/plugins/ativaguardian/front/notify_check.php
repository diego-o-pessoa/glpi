<?php

declare(strict_types=1);

// Diagnostico das notificacoes do Windows: mostra, para uma maquina, cada
// etapa (agente consultando, VPN, pessoa do GLPI, avisos pendentes).

use GlpiPlugin\Ativacentral\CertRequests;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativaguardian\ConfigService;
use GlpiPlugin\Ativaguardian\MachineRepository;
use GlpiPlugin\Ativaguardian\PageLayout;

include('../../../inc/includes.php');

Session::checkRight('config', UPDATE);

global $DB, $GLPI_CACHE;

$self = $_SERVER['PHP_SELF'];
$q = trim((string) ($_GET['q'] ?? ''));

Html::header(__('Ativa Guardian', 'ativaguardian'), $self, 'plugins', 'ativaguardian');
echo PageLayout::header('overview');

$e = static fn ($v): string => htmlescape((string) $v);
$ok = static fn (bool $b): string => $b ? "<span style='color:#15803d;font-weight:700'>OK</span>" : "<span style='color:#b42318;font-weight:700'>FALHOU</span>";

echo "<article class='ag-card'><header class='ag-card-header'><h2 class='ag-card-title'><i class='fas fa-bell'></i>Diagnóstico das notificações do Windows</h2></header><div class='ag-card-body' style='padding:16px'>";
echo "<form method='get' action='" . $e($self) . "' style='display:flex;gap:8px;max-width:520px;margin-bottom:16px'>"
    . "<input class='form-control' name='q' value='" . $e($q) . "' placeholder='Nome do computador (ex.: ATV-NB-012)' required>"
    . "<button class='btn btn-primary' type='submit'>Verificar</button></form>";

if ($q !== '') {
    $rows = iterator_to_array($DB->request([
        'FROM'  => MachineRepository::MACHINES_TABLE,
        'WHERE' => ['hostname' => ['LIKE', '%' . $q . '%']],
        'ORDER' => 'last_contact DESC',
        'LIMIT' => 5,
    ]), false);
    if ($rows === []) {
        echo '<p>Nenhuma máquina do Guardian com esse nome.</p>';
    }
    $interval = ConfigService::notifyInterval();
    foreach ($rows as $m) {
        $steps = [];
        $version = (string) $m['guardian_version'];
        $steps[] = ['Guardian com notificações (1.6.21 ou mais novo)', version_compare($version, '1.6.21', '>='), 'Versão na máquina: ' . ($version ?: '?') . ' · último contato ' . $m['last_contact']];
        $steps[] = ['Notificações ligadas no GLPI', $interval > 0, 'Intervalo: ' . ($interval > 0 ? $interval . ' s' : 'desligado')];

        $poll = null;
        try {
            $poll = $GLPI_CACHE?->get('ativaguardian_notif_poll_' . md5((string) $m['machine_id']));
        } catch (\Throwable $ex) {
            $poll = null;
        }
        $steps[] = ['Agente consultando as notificações', is_array($poll), is_array($poll)
            ? 'Última consulta ' . $poll['at'] . ' · Windows: ' . ($poll['user'] !== '' ? $poll['user'] : '(ninguém logado)') . ' · enviados: ' . (int) $poll['sent']
            : 'Nenhuma consulta registrada (agente antigo, sem rede ou serviço parado)'];

        $pc = (int) $m['computers_id'];
        $steps[] = ['Máquina ligada a um computador do GLPI', $pc > 0, $pc > 0 ? 'Computador #' . $pc : 'Sem computador ligado (inventário ainda não juntou)'];

        $uid = 0;
        if ($pc > 0 && class_exists(CertRequests::class)) {
            $vpns = CertRequests::machineState($pc)['vpn'];
            $parsed = array_map(static fn ($p) => $p . ' → ' . CertRequests::vpnUser($p), $vpns);
            $steps[] = ['Perfil da VPN encontrado', $vpns !== [], $vpns !== [] ? implode('; ', $parsed) : 'Nenhum perfil de VPN no Workspace nem no Ativa Rede'];
            $uid = CertRequests::userByVpn($pc);
            $name = $uid > 0 ? getUserName($uid) : '';
            $steps[] = ['Pessoa do GLPI achada pela VPN (uma só)', $uid > 0, $uid > 0 ? $name . ' (#' . $uid . ')' : 'Nenhuma ou mais de uma pessoa com esse nome'];
            try {
                $GLPI_CACHE?->delete('ativacentral_notif_user_' . $pc);
            } catch (\Throwable $ex) {
                // segue
            }
        }

        $feed = [];
        if ($uid > 0 && $DB->tableExists(NotificationsMenu::FEED_TABLE)) {
            $hasToast = $DB->fieldExists(NotificationsMenu::FEED_TABLE, 'toasted_at', false);
            foreach ($DB->request([
                'FROM'  => NotificationsMenu::FEED_TABLE,
                'WHERE' => ['users_id' => $uid],
                'ORDER' => 'id DESC',
                'LIMIT' => 8,
            ]) as $f) {
                $feed[] = $f + ($hasToast ? [] : ['toasted_at' => null]);
            }
        }

        echo "<h3 style='margin:18px 0 8px'>" . $e($m['hostname']) . '</h3>';
        echo "<table class='table table-sm' style='max-width:980px'><tbody>";
        foreach ($steps as [$label, $pass, $detail]) {
            echo '<tr><td style="width:40%">' . $e($label) . '</td><td style="width:90px">' . $ok($pass) . '</td><td>' . $e($detail) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($uid > 0) {
            echo "<p style='margin:8px 0 4px;font-weight:700'>Últimos avisos dessa pessoa</p>";
            if ($feed === []) {
                echo '<p>Nenhum aviso gerado para ela (a resposta do T.I. não gerou aviso).</p>';
            } else {
                echo "<table class='table table-sm' style='max-width:980px'><thead><tr><th>Quando</th><th>Aviso</th><th>Notificação</th><th>Visto</th></tr></thead><tbody>";
                foreach ($feed as $f) {
                    echo '<tr><td>' . $e($f['date']) . '</td><td>' . $e($f['title'] . ' — ' . $f['sub']) . '</td><td>'
                        . $e($f['toasted_at'] ? 'enviada ' . $f['toasted_at'] : 'não enviada') . '</td><td>' . $e($f['seen_at'] ?: '—') . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        }
    }
}
echo '</div></article>';
Html::footer();
