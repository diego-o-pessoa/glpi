<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\DeskClients;
use GlpiPlugin\Ativacentral\DeskRelease;
use GlpiPlugin\Ativaupdater\PageLayout;

include('../../../inc/includes.php');

// Aba Ativa Atendimento do Ativa Updater: publicar a versao do programa do T.I.
// (atualiza sozinho nas maquinas), ver em quais computadores ele esta e pedir
// "Verificar agora" (o programa recebe em ate ~15 s e instala na hora).
global $CFG_GLPI;
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/ativaupdater/front/desk.php';

if (!Session::haveRight(PluginAtivaupdaterProfile::RIGHT_VIEW, READ)) {
    Session::checkRight('config', UPDATE);
}
$canManage = Session::haveRight(PluginAtivaupdaterProfile::RIGHT_MANAGE, UPDATE) || Session::haveRight('config', UPDATE);
$hasDesk = Plugin::isPluginActive('ativacentral') && class_exists(DeskRelease::class);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $hasDesk) {
    if (!$canManage) {
        Session::checkRight('config', UPDATE);
    }
    $act = (string) ($_POST['desk_action'] ?? '');
    try {
        if ($act === 'publish') {
            Session::addMessageAfterRedirect(DeskRelease::publish($_FILES['setup'] ?? [], (string) ($_POST['notes'] ?? '')), false, INFO);
        } elseif ($act === 'check') {
            $n = DeskClients::request((int) ($_POST['id'] ?? 0));
            Session::addMessageAfterRedirect($n > 0 ? 'Pedido enviado. O programa aberto verifica em até 15 segundos; fechado, ao abrir.' : 'Nenhum computador para pedir.', false, INFO);
        } elseif ($act === 'remove') {
            DeskClients::remove((int) ($_POST['id'] ?? 0));
            Session::addMessageAfterRedirect('Computador tirado da lista (volta se o programa for aberto nele).', false, INFO);
        }
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($selfUrl);
}

Html::header(__('Ativa Updater', 'ativaupdater'), $selfUrl, 'plugins', 'ativaupdater');
echo PageLayout::header('desk', $canManage, false);

$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$csrf = static fn (): string => "<input type='hidden' name='_glpi_csrf_token' value='" . htmlspecialchars(Session::getNewCSRFToken(), ENT_QUOTES) . "'>";
$when = static function ($v): string {
    if (empty($v)) {
        return '—';
    }
    $t = strtotime((string) $v);
    $d = time() - $t;
    if ($d < 60) {
        return 'agora';
    }
    if ($d < 3600) {
        return 'há ' . intdiv($d, 60) . ' min';
    }
    return date(date('Y-m-d', $t) === date('Y-m-d') ? 'H:i' : 'd/m/Y H:i', $t);
};

if (!$hasDesk) {
    echo "<div class='aw-alert aw-alert-danger'>O plugin Ativa Central precisa estar ativo para o Ativa Atendimento.</div>";
    echo PageLayout::footer();
    Html::footer();
    return;
}

$cur = DeskRelease::current();
$pub = (string) ($cur['version'] ?? '');
$clients = DeskClients::all();
$total = count($clients);
$upToDate = count(array_filter($clients, static fn ($c) => $pub !== '' && version_compare((string) $c['version'], $pub, '>=')));
$online = count(array_filter($clients, static fn ($c) => $c['online']));

echo "<section class='aw-kpis'>";
foreach ([
    ['fa-tag', 'Versão publicada', $pub !== '' ? $pub : '—', '', ''],
    ['fa-desktop', 'Instalado em', (string) $total, 'computador(es)', ''],
    ['fa-check-circle', 'Atualizados', (string) $upToDate, 'de ' . $total, 'is-green'],
    ['fa-circle', 'Abertos agora', (string) $online, '', 'is-green'],
] as [$icon, $label, $value, $note, $cls]) {
    echo "<div class='aw-kpi {$cls}'><span class='aw-kpi-icon'><i class='fas {$icon}'></i></span><div><div class='aw-kpi-label'>{$e($label)}</div>"
        . "<div class='aw-kpi-value'>{$e($value)}<span class='aw-kpi-note'>{$e($note)}</span></div></div></div>";
}
echo "</section>";

// Computadores
echo "<section class='aw-card'><div class='aw-card-header'><h2 class='aw-card-title'><i class='fas fa-desktop'></i>Computadores com o Ativa Atendimento</h2>";
if ($canManage && $total > 0) {
    echo "<form method='post' action='{$e($selfUrl)}' style='margin:0'>{$csrf()}<input type='hidden' name='desk_action' value='check'><input type='hidden' name='id' value='0'>"
        . "<button class='btn aw-primary-btn' style='height:34px' onclick=\"return confirm('Pedir para todos os computadores verificarem a atualização agora?')\"><i class='fas fa-sync-alt'></i>Verificar agora em todos</button></form>";
}
echo "</div><div class='aw-card-body' style='padding:0'>";
if ($total === 0) {
    echo "<p class='aw-empty' style='padding:15px 17px'>Nenhum computador ainda. Aparecem aqui quando o programa (versão 1.9 ou mais nova) é aberto.</p>";
} else {
    $states = [
        'requested' => ['Pedido enviado, aguardando o programa', '#b45309'],
        'checking'  => ['Programa recebeu o pedido', '#1d4ed8'],
        'installing' => ['Instalando a versão nova', '#1d4ed8'],
        'uptodate'  => ['Já estava atualizado', '#15803d'],
        'updated'   => ['Atualizado', '#15803d'],
        'failed'    => ['Falhou', '#b91c1c'],
    ];
    echo "<table class='aw-computers-table'><thead><tr><th>Computador</th><th>Pessoa</th><th>Versão</th><th>Visto por último</th><th>Última verificação</th><th></th></tr></thead><tbody>";
    foreach ($clients as $c) {
        $ver = (string) $c['version'];
        $old = $pub !== '' && $ver !== '' && version_compare($ver, $pub, '<');
        $badge = $ver === '' ? '—' : "<strong style='color:" . ($old ? '#b45309' : '#15803d') . "'>{$e($ver)}</strong>"
            . ($old ? "<span class='aw-mini-note'>desatualizado</span>" : "<span class='aw-mini-note'>atualizado</span>");
        $dot = $c['online'] ? "<i class='fas fa-circle' style='color:#35bf62;font-size:8px' title='Programa aberto'></i> " : '';
        $st = $states[$c['state']] ?? null;
        $state = $st ? "<span style='color:{$st[1]};font-weight:600'>{$e($st[0])}</span><span class='aw-mini-note'>{$e($c['state_note'])} · {$e($when($c['state_at']))}</span>" : '—';
        echo "<tr><td><div class='aw-computer'><i class='fas fa-desktop'></i><span><strong>{$dot}{$e($c['machine'])}</strong><small>{$e($c['ip'])}</small></span></div></td>"
            . "<td>{$e($c['user'] ?: '—')}<span class='aw-mini-note'>Windows: {$e($c['winuser'])}</span></td>"
            . "<td>{$badge}</td><td>{$e($when($c['last_seen']))}</td><td>{$state}</td><td><div class='aw-actions'>";
        if ($canManage) {
            echo "<form method='post' action='{$e($selfUrl)}' style='margin:0'>{$csrf()}<input type='hidden' name='desk_action' value='check'><input type='hidden' name='id' value='{$e($c['id'])}'>"
                . "<button class='aw-button'><i class='fas fa-sync-alt'></i>Verificar agora</button></form>"
                . "<form method='post' action='{$e($selfUrl)}' style='margin:0'>{$csrf()}<input type='hidden' name='desk_action' value='remove'><input type='hidden' name='id' value='{$e($c['id'])}'>"
                . "<button class='aw-button' title='Tirar da lista' onclick=\"return confirm('Tirar este computador da lista?')\"><i class='fas fa-times'></i></button></form>";
        }
        echo "</div></td></tr>";
    }
    echo "</tbody></table>";
}
echo "</div></section>";

// Versao publicada e envio
echo "<div class='aw-grid'>";
echo "<section class='aw-card'><div class='aw-card-header'><h2 class='aw-card-title'><i class='fas fa-box'></i>Versão publicada</h2></div><div class='aw-card-body'>";
if ($cur === []) {
    echo "<p class='aw-empty'>Nenhuma versão publicada ainda.</p>";
} else {
    echo "<dl class='aw-package-data'><dt>Versão</dt><dd>{$e($cur['version'])}</dd>"
        . "<dt>Tamanho</dt><dd>" . $e(round($cur['size'] / 1048576, 1)) . " MB</dd>"
        . "<dt>Publicada</dt><dd>{$e(date('d/m/Y H:i', strtotime($cur['date'])))} por {$e($cur['by'])}</dd>"
        . (!empty($cur['notes']) ? "<dt>O que mudou</dt><dd style='white-space:pre-wrap'>{$e($cur['notes'])}</dd>" : '')
        . "<dt>SHA-256</dt><dd><div class='aw-hash'>{$e($cur['sha256'])}</div></dd></dl>";
}
echo "</div></section>";
echo "<section class='aw-card'><div class='aw-card-header'><h2 class='aw-card-title'><i class='fas fa-upload'></i>Publicar versão nova</h2></div><div class='aw-card-body'>";
if ($canManage) {
    echo "<form method='post' enctype='multipart/form-data' action='{$e($selfUrl)}'>{$csrf()}<input type='hidden' name='desk_action' value='publish'>"
        . "<div class='aw-form-grid'><label>Instalador</label><div><input type='file' name='setup' accept='.exe' class='form-control' required>"
        . "<div class='form-text'>AtivaAtendimento-Setup-&lt;versão&gt;.exe, em C:\\Github\\glpi\\glpi_data\\plugins\\ativacentral\\desk-app\\output</div></div>"
        . "<label>O que mudou</label><div><textarea name='notes' class='form-control' rows='3' placeholder='Opcional: aparece uma vez no programa depois de atualizar'></textarea></div>"
        . "<div class='aw-submit-row'><button class='btn aw-submit-btn'><i class='fas fa-upload me-1'></i>Publicar</button></div></div></form>"
        . "<p class='aw-empty' style='margin-top:12px'>Depois de publicar, os programas abertos atualizam em até 2 horas (ou na hora com Verificar agora); os fechados, ao abrir.</p>";
} else {
    echo "<p class='aw-empty'>Só quem gerencia o Ativa Updater publica versões.</p>";
}
echo "</div></section></div>";

// Atualiza a lista sozinha enquanto ninguem mexe na tela
echo "<script>(function(){var t=Date.now();document.addEventListener('input',function(){t=Date.now()});setInterval(function(){"
    . "var f=document.querySelector('input[type=file]');if((!f||!f.value)&&Date.now()-t>20000&&!document.querySelector('textarea:focus')){location.reload();}},20000);})();</script>";

echo PageLayout::footer();
Html::footer();
