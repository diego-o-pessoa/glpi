<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';
require_once dirname(__DIR__) . '/inc/status.php';

use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\MyApprovals;
use GlpiPlugin\Ativacentral\TicketCategories;

// Visao Geral do Self-Service: resumo (esquerda), categorias dos pedidos
// (centro) e Minhas aprovacoes do gestor (direita).
$ctx = painel_user_context('/front/central.php');
global $DB, $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$uid = (int) $ctx['uid'];
$myGroups = array_values(array_map('intval', (array) ($ctx['my_groups'] ?? $_SESSION['glpigroups'] ?? [])));
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$self = $root . '/plugins/painel/front/overview.php';
$central = class_exists(MyApprovals::class);

// Aprovar / recusar direto do card
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $central && isset($_POST['ov_action'])) {
    try {
        $msg = MyApprovals::decide((string) ($_POST['type'] ?? ''), (int) ($_POST['id'] ?? 0), $_POST['ov_action'] === 'approve', (string) ($_POST['reason'] ?? ''), $uid, $myGroups);
        $_SESSION['painel_ov_flash'] = ['ok', $msg];
    } catch (\Throwable $e) {
        // Erro inesperado: vai para o log com o lugar exato e aparece na tela
        Toolbox::logInFile('ativacentral', sprintf("Minhas aprovacoes (%s #%d, %s): %s: %s em %s:%d\n%s\n",
            (string) ($_POST['type'] ?? ''), (int) ($_POST['id'] ?? 0), (string) $_POST['ov_action'], get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()));
        $_SESSION['painel_ov_flash'] = ['err', $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Não foi possível registrar a decisão (' . $e->getMessage() . ').'];
    }
    unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
    Html::redirect($self);
}
// Janela "Detalhes" de um pedido pendente (fragmento HTML carregado por fetch)
if ($central && isset($_GET['detail'])) {
    $d = MyApprovals::details((string) ($_GET['type'] ?? ''), (int) ($_GET['id'] ?? 0), $uid, $myGroups);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    if ($d === null) {
        http_response_code(404);
        echo '<div class="md-body"><div class="ov-ap-empty">Este pedido não está mais aguardando você.</div></div>';
        exit;
    }
    $icons = ['cert' => ['fa-certificate', 'k-cert'], 'improvement' => ['fa-lightbulb', 'k-improvement'], 'task' => ['fa-diagram-project', 'k-task'], 'validation' => ['fa-ticket', 'k-validation']];
    [$ic, $kc] = $icons[$d['type']] ?? ['fa-circle', 'k-validation'];
    $form = static function (string $action, string $label, string $cls, string $icon) use ($d, $h, $self): string {
        return '<form method="post" action="' . $h($self) . '">'
            . '<input type="hidden" name="_glpi_csrf_token" value="' . $h(Session::getNewCSRFToken()) . '">'
            . '<input type="hidden" name="ov_action" value="' . $action . '"><input type="hidden" name="type" value="' . $h($d['type']) . '">'
            . '<input type="hidden" name="id" value="' . (int) $d['id'] . '"><input type="hidden" name="reason" value="">'
            . '<button type="submit" class="ov-btn ' . $cls . '" onclick="return ' . ($action === 'approve' ? "confirm('Aprovar este pedido?')" : 'ovReason(this)') . ';"><i class="fa-solid ' . $icon . '"></i> ' . $label . '</button></form>';
    };
    ?>
    <div class="md-head">
        <span class="k ov-k <?= $kc ?>"><i class="fa-solid <?= $ic ?>"></i></span>
        <div><small><?= $h($d['kind']) ?></small><h3><?= $h($d['title']) ?></h3><p><?= $h($d['sub']) ?></p></div>
        <button type="button" class="md-x" data-md-close title="Fechar"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="md-body">
        <?php if ($d['fields'] !== []): ?>
            <div class="md-grid">
                <?php foreach ($d['fields'] as [$label, $value]): ?><div class="md-f"><span><?= $h($label) ?></span><b><?= $h($value) ?></b></div><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php foreach ($d['sections'] as $sec): ?>
            <div class="md-sec"><h4><?= $h($sec['title']) ?></h4>
                <?php if (isset($sec['rich'])): ?><div class="md-box md-rich"><?= painel_rich_html((string) $sec['rich']) ?></div>
                <?php elseif (isset($sec['text'])): ?><div class="md-box"><?= nl2br($h($sec['text'])) ?></div>
                <?php elseif (isset($sec['chips'])): ?><div class="md-chips"><?php foreach ($sec['chips'] as $c): ?><span><?= $h($c) ?></span><?php endforeach; ?><?php if (!empty($sec['more'])): ?><span>+<?= (int) $sec['more'] ?></span><?php endif; ?></div>
                <?php elseif (isset($sec['checks'])): ?><div class="md-chips"><?php foreach ($sec['checks'] as [$label, $ok]): ?><span class="<?= $ok ? 'is-ok' : 'is-no' ?>"><i class="fa-solid <?= $ok ? 'fa-check' : 'fa-xmark' ?>"></i> <?= $h($label) ?></span><?php endforeach; ?></div>
                <?php elseif (isset($sec['links'])): ?><div class="md-chips"><?php foreach ($sec['links'] as [$name, $url]): ?><a href="<?= $h($url) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip"></i> <?= $h($name) ?></a><?php endforeach; ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php foreach ($d['alerts'] as $al): ?><div class="md-alert"><i class="fa-solid fa-triangle-exclamation"></i> <?= $h($al) ?></div><?php endforeach; ?>
    </div>
    <div class="md-foot">
        <a href="<?= $h($d['link']) ?>"><?= $h($d['link_label']) ?> <i class="fa-solid fa-arrow-up-right-from-square"></i></a>
        <div class="b">
            <?= $form('refuse', 'Recusar', 'no', 'fa-xmark') ?>
            <?php if ($d['inline']): ?><?= $form('approve', 'Aprovar', 'ok', 'fa-check') ?>
            <?php else: ?><a class="ov-btn ok" href="<?= $h($d['link']) ?>"><i class="fa-solid fa-check"></i> Aprovar</a><?php endif; ?>
        </div>
    </div>
    <?php
    exit;
}
$flash = $_SESSION['painel_ov_flash'] ?? null;
unset($_SESSION['painel_ov_flash']);

// Esquerda: meus chamados, melhorias e projetos
$isImp = $central ? Improvements::excludeCriteria('t') : [];
$base = [
    'FROM'       => 'glpi_tickets AS t',
    'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
    'WHERE'      => ['tu.users_id' => $uid, 'tu.type' => 1, 't.is_deleted' => 0, 't.status' => [1, 2, 3, 4]],
];
$tk = ['total' => 0, 'new' => 0];
$q = $base;
$q['WHERE'] += $isImp;
foreach ($DB->request(['SELECT' => ['t.id', 't.status'], 'DISTINCT' => true] + $q) as $r) {
    $tk['total']++;
    if ((int) $r['status'] === 1) {
        $tk['new']++;
    }
}
$imp = ['total' => 0, 'pending' => 0, 'approved' => 0];
if ($central && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds') && $DB->tableExists(Improvements::TABLE)) {
    $q = $base;
    $q['INNER JOIN']['glpi_plugin_ativacentral_ticketkinds AS k'] = ['ON' => ['k' => 'tickets_id', 't' => 'id']];
    // Mesmo criterio da aba Melhorias: so as com cadastro e numero proprio.
    $q['INNER JOIN'][Improvements::TABLE . ' AS i'] = ['ON' => ['i' => 'tickets_id', 't' => 'id']];
    $q['WHERE']['k.kind'] = 'improvement';
    $q['WHERE']['i.status'] = ['pending', 'approved'];
    $q['WHERE']['i.number'] = ['>', 0];
    foreach ($DB->request(['SELECT' => ['t.id', 'i.status'], 'DISTINCT' => true] + $q) as $r) {
        $imp['total']++;
        $st = (string) ($r['status'] ?? '');
        if ($st === 'approved') {
            $imp['approved']++;
        } else {
            $imp['pending']++;
        }
    }
}
$pj = painel_user_projects_data($uid, $myGroups)['kpis'] ?? [];
$pjActive = (int) ($pj['active']['value'] ?? 0);
$pjRunning = (int) ($pj['running']['value'] ?? 0);
$pct = static fn (int $part, int $total): int => $total > 0 ? (int) round(100 * $part / $total) : 0;
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$summary = [
    ['label' => 'Meus chamados abertos', 'icon' => 'fa-solid fa-ticket', 'tone' => 'blue', 'value' => $tk['total'],
        'text' => $tk['total'] > 0 ? $tk['new'] . ' aguardando início' . ($tk['total'] > $tk['new'] ? ' · ' . ($tk['total'] - $tk['new']) . ' em atendimento' : '') : 'Nenhum chamado aberto',
        'bar' => $pct($tk['total'] - $tk['new'], $tk['total']), 'url' => painel_home_url()],
    ['label' => 'Minhas melhorias abertas', 'icon' => 'fa-solid fa-lightbulb', 'tone' => 'purple', 'value' => $imp['total'],
        'text' => $imp['total'] > 0 ? $imp['pending'] . ' em análise · ' . $plural($imp['approved'], 'aprovada', 'aprovadas') : 'Nenhuma melhoria aberta',
        'bar' => $pct($imp['approved'], $imp['total']), 'url' => $root . '/plugins/painel/front/improvements.php'],
    ['label' => 'Meus projetos ativos', 'icon' => 'fa-solid fa-diagram-project', 'tone' => 'green', 'value' => $pjActive,
        'text' => $pjActive > 0 ? $pjRunning . ' em andamento · ' . ($pjActive - $pjRunning) . ' aguardando' : 'Nenhum projeto ativo',
        'bar' => $pct($pjRunning, $pjActive), 'url' => painel_projects_url()],
];
// Centro: categorias (so as que tem formulario proprio abrem algo por enquanto;
// as do Protheus vem da abertura guiada, GuidedForms)
$links = [
    'Onboarding de Colaborador' => $root . '/plugins/painel/front/onboarding.php',
    'Solicitar certificado'     => $root . '/plugins/painel/front/certificates.php',
    'Impressoras'               => $root . '/plugins/painel/front/printer.php',
];
$sections = [];
if ($central) {
    TicketCategories::ensure();
    foreach (TicketCategories::SUB_INFO as $cat => $subs) {
        $items = [];
        foreach ($subs as $name => [$icon, $desc]) {
            // Abertura guiada (GuidedForms) vale pela categoria + subcategoria
            $guided = class_exists(\GlpiPlugin\Ativacentral\GuidedForms::class) ? \GlpiPlugin\Ativacentral\GuidedForms::slugFor($cat, $name) : '';
            $url = $guided !== '' ? $root . '/plugins/painel/front/guided.php?f=' . $guided : ($links[$name] ?? '');
            $items[] = ['name' => $name, 'icon' => $icon, 'desc' => $desc, 'url' => $url];
        }
        $sections[] = ['name' => $cat, 'color' => TicketCategories::CATEGORY_COLORS[$cat] ?? '#0b457e', 'items' => $items];
    }
}
// Tela que cabe na janela: categorias grandes de 2 em 2 lado a lado, as de ate
// 3 opcoes numa linha inteira no fim; altura de cada linha pelo numero de opcoes
$big = [];
$wide = [];
foreach ($sections as $sec) {
    if (count($sec['items']) <= 3) {
        $wide[] = $sec;
    } else {
        $big[] = $sec;
    }
}
$catOrder = [];
$catRows = [];
for ($i = 0; $i < count($big); $i += 2) {
    if (isset($big[$i + 1])) {
        $catOrder[] = $big[$i] + ['wide' => false];
        $catOrder[] = $big[$i + 1] + ['wide' => false];
        $n = max(ceil(count($big[$i]['items']) / 2), ceil(count($big[$i + 1]['items']) / 2));
    } else {
        $catOrder[] = $big[$i] + ['wide' => true];
        $n = ceil(count($big[$i]['items']) / 3);
    }
    $catRows[] = 'minmax(0, ' . ($n + 0.6) . 'fr)';
}
foreach ($wide as $sec) {
    $catOrder[] = $sec + ['wide' => true];
    $catRows[] = 'minmax(0, ' . (ceil(count($sec['items']) / 3) + 0.6) . 'fr)';
}

// Direita: aprovacoes do gestor
$history = isset($_GET['hist']);
$pending = $central ? MyApprovals::pending($uid, $myGroups) : [];
$isApprover = $central && MyApprovals::isApprover($uid, $pending);
// Todos veem o card: quem aprova decide aqui, e cada um acompanha os proprios pedidos
$showApprovals = $central;
$history = $history && $isApprover;
$decided = $history ? MyApprovals::history($uid) : [];
$myReqs = $central && !$history ? MyApprovals::myRequests($uid) : [];
$myWaiting = count(array_filter($myReqs, static fn (array $r): bool => $r['extra'] === 'Aguardando aprovação'));
$token = static fn (): string => Session::getNewCSRFToken();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visão Geral - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container.ov { max-width: 1840px; margin: 28px auto; padding: 0 36px; }
        .ov-grid { display: grid; grid-template-columns: 270px minmax(0, 1fr) 370px; gap: 24px; align-items: start; }
        .ov-col { display: flex; flex-direction: column; gap: 14px; min-width: 0; }
        .ov-flash { grid-column: 1 / -1; }
        .card { border-radius: 14px; box-shadow: 0 1px 2px rgba(16,24,40,.04); }
        /* Resumo */
        .ov-sum { display: block; padding: 16px 16px 18px; transition: border-color .15s, transform .15s; }
        .ov-sum:hover { border-color: #c9d5ec; transform: translateY(-1px); }
        .ov-sum-top { display: flex; justify-content: space-between; gap: 10px; }
        .ov-sum-top span { color: #3b4458; font-size: 13.5px; line-height: 1.35; }
        .ov-sum-ic { flex: none; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; font-size: 13px; }
        .ov-sum b { display: block; margin: 8px 0 4px; color: #1A1F36; font-size: 26px; font-weight: 800; }
        .ov-sum small { display: block; color: #4b5563; font-size: 12.5px; line-height: 1.4; }
        .ov-bar { height: 4px; margin-top: 14px; border-radius: 999px; background: #eceff5; overflow: hidden; }
        .ov-bar i { display: block; height: 100%; border-radius: 999px; }
        .t-blue .ov-sum-ic { background: #e7ebfd; color: #4f5bd5; } .t-blue .ov-bar i { background: #4f5bd5; }
        .t-purple .ov-sum-ic { background: #f1e8fd; color: #8b3fd9; } .t-purple .ov-bar i { background: #8b3fd9; }
        .t-green .ov-sum-ic { background: #e3f4e8; color: #2f8a4e; } .t-green .ov-bar i { background: #2f8a4e; }
        /* Categorias */
        .ov-cat { overflow: hidden; }
        .ov-cat-head { display: flex; align-items: center; gap: 10px; padding: 13px 16px; border-bottom: 1px solid #eef0f4; }
        .ov-cat-head i.mark { width: 4px; height: 16px; border-radius: 4px; }
        .ov-cat-head b { flex: 1; color: #1A1F36; font-size: 14px; font-weight: 700; }
        .ov-cat-head small { color: #6b7280; font-size: 12px; }
        .ov-tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px 14px; padding: 12px 12px 14px; }
        .ov-tile { display: flex; gap: 11px; padding: 9px 8px; border-radius: 10px; color: #1A1F36; }
        a.ov-tile { cursor: pointer; transition: background .15s; }
        a.ov-tile:hover { background: #f4f7fc; }
        a.ov-tile:hover strong { color: #0b457e; }
        .ov-tile .ic { flex: none; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 8px; font-size: 13px; }
        .ov-tile strong { display: block; font-size: 13.5px; font-weight: 600; }
        .ov-tile span { display: block; margin-top: 2px; color: #6b7280; font-size: 12px; line-height: 1.4; }
        .ov-none { display: none; padding: 22px; color: #7a85a3; font-size: 14px; text-align: center; }
        /* Busca e aprovacoes */
        .ov-search { display: flex; align-items: center; gap: 9px; padding: 0 14px; height: 42px; border: 1px solid #dfe3ec; border-radius: 999px; background: #fff; color: #6b7280; }
        .ov-search input { flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; font-size: 13.5px; color: #1A1F36; }
        .ov-search:focus-within { border-color: #0b457e; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        .ov-ap { padding: 16px 0 8px; }
        .ov-ap-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 0 16px; }
        .ov-ap-head b { color: #1A1F36; font-size: 15.5px; font-weight: 700; }
        .ov-ap-badge { flex: none; padding: 3px 10px; border-radius: 999px; background: #fdebd3; color: #b45309; font-size: 12px; font-weight: 700; }
        .ov-ap-sub { padding: 4px 16px 12px; color: #6b7280; font-size: 12.5px; border-bottom: 1px solid #eef0f4; }
        .ov-ap-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 4px; margin: 12px 16px 6px; padding: 4px; border-radius: 999px; background: #f1f3f7; }
        .ov-ap-tabs button { display: flex; align-items: center; justify-content: center; gap: 6px; height: 32px; border: 0; border-radius: 999px; background: transparent; color: #4b5563; font: 600 12.5px Inter, sans-serif; cursor: pointer; }
        .ov-ap-tabs button span { min-width: 20px; padding: 1px 6px; border-radius: 999px; background: #e2e6ee; color: #4b5563; font-size: 11px; font-weight: 700; }
        .ov-ap-tabs button.on { background: #fff; color: #0b457e; box-shadow: 0 1px 3px rgba(16,24,40,.12); }
        .ov-ap-tabs button.on span { background: #0b457e; color: #fff; }
        .ov-ap-list[hidden] { display: none; }
        .ov-it { display: flex; gap: 11px; padding: 11px 16px; border-bottom: 1px solid #f1f2f5; }
        .ov-it:last-child { border-bottom: 0; }
        .ov-it:hover { background: #fafbfd; }
        .ov-k { flex: none; display: grid; place-items: center; width: 32px; height: 32px; border-radius: 9px; font-size: 13px; }
        .k-cert { background: #e3f4e8; color: #2f8a4e; } .k-improvement { background: #f1e8fd; color: #8b3fd9; }
        .k-task { background: #e2f3f1; color: #0f766e; } .k-validation { background: #e7ebfd; color: #4f5bd5; } .k-delivery { background: #dbeafe; color: #1d4ed8; } .k-project { background: #fef3c7; color: #b45309; }
        .ov-it-body { flex: 1; min-width: 0; }
        .ov-it-top { display: flex; align-items: center; gap: 8px; }
        .ov-it a.tt { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #1A1F36; font-size: 13px; font-weight: 600; }
        .ov-it a.tt:hover { color: #0b457e; }
        .ov-it .meta { margin-top: 3px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #7a8193; font-size: 11.5px; }
        .ov-st { flex: none; display: inline-flex; align-items: center; gap: 4px; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .ov-st.ok { background: #dcf3e3; color: #1f6b35; } .ov-st.no { background: #fde4e4; color: #b91c1c; } .ov-st.wait { background: #fdf1dc; color: #a15c07; }
        .ov-st i { font-size: 9.5px; }
        .ov-ap-btns { display: flex; gap: 8px; margin-top: 9px; }
        .ov-ap-btns form { display: contents; }
        .ov-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; flex: 1; height: 30px; border-radius: 999px; font: 700 12px Inter, sans-serif; cursor: pointer; border: 1px solid transparent; }
        .ov-btn.ok { background: #2f7d43; color: #fff; } .ov-btn.ok:hover { background: #256936; }
        .ov-btn.no { background: #fff; color: #b91c1c; border-color: #e5c4c4; } .ov-btn.no:hover { background: #fdf2f2; }
        .ov-btn.det { flex: 0 0 auto; padding: 0 12px; background: #fff; color: #0b457e; border-color: #cfd9ea; } .ov-btn.det:hover { background: #f1f5fb; }
        .md-back { position: fixed; inset: 0; z-index: 1000; display: flex; align-items: center; justify-content: center; background: rgba(15,23,42,.45); }
        .md-back[hidden] { display: none; }
        .md { display: flex; flex-direction: column; width: 620px; max-width: calc(100% - 32px); max-height: calc(100vh - 60px); border-radius: 18px; background: #fff; box-shadow: 0 30px 70px -20px rgba(15,23,42,.45); overflow: hidden; }
        .md-head { display: flex; gap: 14px; align-items: flex-start; padding: 20px 22px 16px; border-bottom: 1px solid #eef0f4; }
        .md-head .k { width: 44px; height: 44px; border-radius: 12px; font-size: 18px; }
        .md-head > div { min-width: 0; }
        .md-head small { display: block; color: #1d4ed8; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; }
        .md-head h3 { margin-top: 3px; color: #1A1F36; font-size: 18px; font-weight: 800; line-height: 1.3; }
        .md-head p { margin-top: 4px; color: #6b7280; font-size: 12.5px; }
        .md-x { flex: none; margin-left: auto; width: 34px; height: 34px; border: 0; border-radius: 999px; background: #f1f3f7; color: #4b5563; cursor: pointer; }
        .md-x:hover { background: #e5e8ef; }
        .md-body { padding: 18px 22px; overflow: auto; }
        .md-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px 18px; }
        .md-f span { display: block; color: #7a8193; font-size: 11.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .3px; }
        .md-f b { display: block; margin-top: 3px; color: #1A1F36; font-size: 13.5px; font-weight: 600; word-break: break-word; }
        .md-sec { margin-top: 18px; }
        .md-sec h4 { margin-bottom: 8px; color: #1A1F36; font-size: 13px; font-weight: 800; }
        .md-box { padding: 12px 14px; border-radius: 12px; background: #f7f8fb; color: #374151; font-size: 13px; line-height: 1.55; word-break: break-word; }
        .md-rich p { margin: 0 0 6px; } .md-rich ul, .md-rich ol { margin: 4px 0 6px 18px; } .md-rich img { max-width: 100%; height: auto; } .md-rich table { border-collapse: collapse; } .md-rich td, .md-rich th { padding: 3px 8px; border: 1px solid #e5e7eb; }
        .md-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .md-chips span, .md-chips a { padding: 4px 10px; border-radius: 999px; background: #eef2fb; color: #0b457e; font-size: 12px; font-weight: 600; }
        .md-chips a:hover { background: #dfe7f7; }
        .md-chips span.is-ok { background: #dcf3e3; color: #1f6b35; } .md-chips span.is-no { background: #fde4e4; color: #b91c1c; }
        .md-alert { display: flex; gap: 9px; align-items: center; margin-top: 14px; padding: 10px 12px; border-radius: 10px; background: #fff6e6; color: #9a5a06; font-size: 12.5px; font-weight: 600; }
        .md-foot { display: flex; gap: 10px; justify-content: space-between; align-items: center; padding: 14px 22px; border-top: 1px solid #eef0f4; background: #fcfcfd; }
        .md-foot > a { color: #0b457e; font-size: 12.5px; font-weight: 700; }
        .md-foot .b { display: flex; gap: 8px; } .md-foot .b form { display: contents; }
        .md-foot .ov-btn { flex: none; width: 130px; height: 38px; font-size: 13px; }
        .md-load { padding: 40px; color: #6b7280; font-size: 13px; text-align: center; }
        @media (max-width: 600px) { .md-grid { grid-template-columns: 1fr; } .md-foot { flex-direction: column; align-items: stretch; } .md-foot .ov-btn { width: auto; flex: 1; } }
        .ov-ap-empty { padding: 22px 16px; color: #6b7280; font-size: 13px; text-align: center; }
        .ov-ap-empty i { display: block; margin-bottom: 6px; color: #2f8a4e; font-size: 20px; }
        .ov-ap-foot { display: block; margin-top: 4px; padding: 10px 16px 4px; border-top: 1px solid #eef0f4; color: #0b457e; font-size: 12.5px; font-weight: 700; }
        .ov-ap-foot:hover { text-decoration: underline; }
        @media (max-width: 960px) { .ov-grid { grid-template-columns: 230px minmax(0, 1fr); } .ov-right { grid-column: 1 / -1; } .ov-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 760px) { .container.ov { padding: 0 16px; } .ov-grid { grid-template-columns: minmax(0, 1fr); } .ov-tiles { grid-template-columns: minmax(0, 1fr); } }
        /* Tela que cabe na janela (notebook e monitor): sem rolar a pagina,
           medidas pela altura da janela, categorias alinhadas com o card da TI */
        .ov-cats { display: flex; flex-direction: column; gap: 14px; }
        @media (min-width: 961px) {
            .container.ov { --g: clamp(10px, 1.8vh, 22px); --pad: clamp(10px, 1.6vh, 16px);
                --fs: clamp(11.5px, 1.6vh, 15px); --fs-s: clamp(10.5px, 1.35vh, 13px);
                height: max(calc(100vh - var(--ov-top, 64px)), 400px); margin: 0 auto; padding: var(--g) 36px; }
            .ov-grid { height: 100%; grid-template-columns: 260px minmax(0, 1fr) 350px; grid-template-rows: minmax(0, 1fr); gap: var(--g); align-items: stretch; }
            .ov-grid.has-flash { grid-template-rows: auto minmax(0, 1fr); }
            .ov-col { min-height: 0; gap: var(--g); }
            .ov-left { align-self: start; }
            .ov-search { flex: none; height: clamp(34px, 4.6vh, 42px); }
            .ov-cats { flex: 1; min-height: 0; display: grid; grid-template-columns: 1fr 1fr; grid-template-rows: var(--ov-rows); gap: var(--g); }
            .ov-cats.is-search { grid-template-rows: none; grid-auto-rows: min-content; align-content: start; overflow: auto; }
            .ov-cats .is-wide, .ov-none { grid-column: 1 / -1; }
            .ov-cat { min-height: 0; display: flex; flex-direction: column; }
            .ov-cat-head { flex: none; padding: clamp(7px, 1.2vh, 13px) 16px; }
            .ov-cat-head b { font-size: var(--fs); }
            .ov-cat-head small { font-size: var(--fs-s); }
            .ov-tiles { flex: 1; min-height: 0; grid-template-columns: repeat(2, minmax(0, 1fr)); grid-auto-rows: 1fr; gap: 2px 12px; padding: clamp(4px, .8vh, 10px) 8px; }
            .ov-cats.is-search .ov-tiles { grid-auto-rows: auto; }
            .ov-cat.is-wide .ov-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .ov-tile { align-items: center; padding: 4px 8px; }
            .ov-tile > div { min-width: 0; }
            .ov-tile .ic { width: clamp(26px, 3.8vh, 38px); height: clamp(26px, 3.8vh, 38px); font-size: clamp(12px, 1.6vh, 15px); }
            .ov-tile strong { font-size: var(--fs); line-height: 1.3; }
            .ov-tile span { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; font-size: var(--fs-s); line-height: 1.35; }
            .ov-right .ov-ap { flex: 1; min-height: 0; display: flex; flex-direction: column; padding-top: var(--pad); }
            .ov-right .ov-ap > * { flex: none; }
            .ov-right .ov-ap > .ov-ap-list { flex: 1; min-height: 0; overflow: auto; }
            .ov-it { padding: clamp(7px, 1.1vh, 11px) 16px; }
            .ov-ti { flex: none; }
            .ov-right > .ov-ti:first-child { flex: 1; }
            .ov-ti-body { height: clamp(96px, 16vh, 170px); overflow: auto; }
        }
        @media (min-width: 961px) and (max-height: 700px) {
            .ov-tile span { -webkit-line-clamp: 1; }
            .ov-tile strong { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; line-height: 1.2; }
            .ov-sum { padding: 11px 14px 12px; }
            .ov-sum-top span { font-size: 12.5px; }
            .ov-sum b { margin: 3px 0 2px; font-size: 22px; }
            .ov-sum small { font-size: 11.5px; line-height: 1.3; }
            .ov-bar { margin-top: 8px; }
            .ov-ti-head { padding: 9px 14px 7px; }
            .ov-ti-body { height: clamp(88px, 100vh - 400px, 156px); padding: 8px 14px 4px; font-size: 12px; line-height: 1.45; }
            .ov-ti-dots { padding: 6px 14px 9px; }
        }
        /* Notebook (1366 px): colunas do lado mais estreitas e, no lugar da
           descricao cortada, o nome inteiro (a descricao aparece com o mouse) */
        @media (min-width: 961px) and (max-width: 1440px) {
            .container.ov { padding-left: 20px; padding-right: 20px; }
            .ov-grid { grid-template-columns: 220px minmax(0, 1fr) 310px; }
            .ov-tile { gap: 9px; padding: 3px 6px; }
            .ov-tile strong { font-size: max(var(--fs), 12.5px); }
            .ov-cat:not(.is-wide) .ov-tile span:not(.ic) { display: none; }
        }
        @media (min-width: 961px) and (max-width: 1250px) {
            .container.ov { padding-left: 14px; padding-right: 14px; }
            .ov-grid { grid-template-columns: 176px minmax(0, 1fr) 262px; }
            .ov-tile strong { font-size: 12px; }
            .ov-cat-head { padding-left: 12px; padding-right: 12px; }
            .ov-tiles { gap: 0 4px; padding-left: 5px; padding-right: 5px; }
            .ov-ap-head, .ov-it { padding-left: 12px; padding-right: 12px; }
            .ov-ap-tabs { margin: 8px 12px 4px; }
            .ov-ap-head b { font-size: 14px; white-space: nowrap; }
            .ov-ap-badge { padding: 2px 8px; font-size: 11px; white-space: nowrap; }
            .ov-ap-tabs button { gap: 4px; font-size: 11.5px; white-space: nowrap; }
        }
        @media (min-width: 961px) and (max-width: 1060px) {
            .ov-grid { grid-template-columns: 150px minmax(0, 1fr) 236px; }
            .ov-tile { gap: 7px; padding: 3px 4px; }
            .ov-tile strong { font-size: 11.5px; }
            .ov-ap-tabs button span { min-width: 0; padding: 1px 5px; }
            .ov-ap-badge { display: none; }
        }
        @media (min-width: 961px) and (max-height: 530px) { .ov-tiles .ov-tile span { display: none; } }
        /* Nossa TI: missao, visao e valores */
        .ov-ti { overflow: hidden; }
        .ov-ti-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px 10px; }
        .ov-ti-head .ic { flex: none; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; background: #0b2d5b; color: #fff; font-size: 13px; }
        .ov-ti-head b { display: block; color: #1A1F36; font-size: 14px; font-weight: 700; }
        .ov-ti-head small { color: #6b7280; font-size: 11.5px; }
        .ov-ti-tabs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; margin: 0 14px; padding: 4px; border-radius: 999px; background: #f1f3f7; }
        .ov-ti-tabs button { border: 0; background: transparent; border-radius: 999px; padding: 5px 0; font: inherit; font-size: 12px; font-weight: 600; color: #4b5563; cursor: pointer; }
        .ov-ti-tabs button.on { background: #fff; color: #0b2d5b; box-shadow: 0 1px 2px rgba(0,0,0,.08); }
        .ov-ti-body { padding: 12px 16px 6px; color: #374151; font-size: 12.8px; line-height: 1.55; }
        .ov-ti-body p { margin: 0; }
        .ov-ti-body ul { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 9px; }
        .ov-ti-body li b { display: block; color: #0b2d5b; font-size: 13px; }
        .ov-ti-dots { display: flex; gap: 6px; padding: 8px 16px 14px; }
        .ov-ti-dots i { width: 6px; height: 6px; border-radius: 9px; background: #d6dbe6; transition: width .2s; }
        .ov-ti-dots i.on { width: 16px; background: #0b2d5b; }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container ov">
        <div class="ov-grid<?= $flash ? ' has-flash' : '' ?>">
            <?php if ($flash): ?>
                <div class="ov-flash flash <?= $flash[0] === 'err' ? 'is-error' : '' ?>"><?= $h($flash[1]) ?></div>
            <?php endif; ?>

            <aside class="ov-col ov-left">
                <?php foreach ($summary as $s): ?>
                    <a class="card ov-sum t-<?= $h($s['tone']) ?>" href="<?= $h($s['url']) ?>">
                        <div class="ov-sum-top"><span><?= $h($s['label']) ?></span><i class="ov-sum-ic <?= $h($s['icon']) ?>"></i></div>
                        <b><?= (int) $s['value'] ?></b>
                        <small><?= $h($s['text']) ?></small>
                        <div class="ov-bar"><i style="width: <?= (int) $s['bar'] ?>%"></i></div>
                    </a>
                <?php endforeach; ?>
            </aside>

            <main class="ov-col ov-mid">
                <label class="ov-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="ov-q" placeholder="Buscar: senha, impressora, VPN..." autocomplete="off"></label>
                <div class="ov-cats" id="ov-cats" style="--ov-rows: <?= $h(implode(' ', $catRows)) ?>">
                <?php foreach ($catOrder as $sec): ?>
                    <section class="card ov-cat<?= $sec['wide'] ? ' is-wide' : '' ?>" data-cat>
                        <div class="ov-cat-head">
                            <i class="mark" style="background: <?= $h($sec['color']) ?>"></i>
                            <b><?= $h($sec['name']) ?></b>
                            <small data-count><?= count($sec['items']) ?> opções</small>
                        </div>
                        <div class="ov-tiles">
                            <?php foreach ($sec['items'] as $it):
                                $tag = $it['url'] !== '' ? 'a' : 'div'; ?>
                                <<?= $tag ?> class="ov-tile"<?= $it['url'] !== '' ? ' href="' . $h($it['url']) . '"' : '' ?> title="<?= $h($it['desc']) ?>" data-search="<?= $h(mb_strtolower($sec['name'] . ' ' . $it['name'] . ' ' . $it['desc'])) ?>">
                                    <i class="ic <?= $h($it['icon']) ?>" style="color: <?= $h($sec['color']) ?>; background: <?= $h($sec['color']) ?>14"></i>
                                    <div><strong><?= $h($it['name']) ?></strong><span><?= $h($it['desc']) ?></span></div>
                                </<?= $tag ?>>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
                <div class="card ov-none" id="ov-none">Nada encontrado para essa busca.</div>
                </div>
            </main>

            <aside class="ov-col ov-right">

                <?php if ($showApprovals):
                    $kindIcon = ['cert' => 'fa-certificate', 'improvement' => 'fa-lightbulb', 'task' => 'fa-diagram-project', 'validation' => 'fa-ticket', 'delivery' => 'fa-clipboard-check', 'project' => 'fa-star'];
                    $tab = $pending !== [] ? 'todo' : 'mine'; ?>
                    <section class="card ov-ap">
                        <div class="ov-ap-head">
                            <b><?= $history ? 'Histórico de aprovações' : 'Minhas aprovações' ?></b>
                            <?php if (!$history && !$isApprover && $myWaiting > 0): ?><span class="ov-ap-badge"><?= $myWaiting ?> aguardando</span><?php endif; ?>
                        </div>
                        <?php if ($history): ?>
                            <div class="ov-ap-sub">Suas últimas decisões.</div>
                            <div class="ov-ap-list">
                                <?php if ($decided === []): ?><div class="ov-ap-empty">Nenhuma decisão ainda.</div><?php endif; ?>
                                <?php foreach ($decided as $a): $ok = $a['extra'] === 'Aprovado'; ?>
                                    <div class="ov-it">
                                        <span class="ov-k k-<?= $h($a['type']) ?>"><i class="fa-solid <?= $h($kindIcon[$a['type']] ?? 'fa-circle') ?>"></i></span>
                                        <div class="ov-it-body">
                                            <div class="ov-it-top"><a class="tt" href="<?= $h($a['url']) ?>" title="<?= $h($a['title']) ?>"><?= $h($a['title']) ?></a>
                                                <span class="ov-st <?= $ok ? 'ok' : 'no' ?>"><i class="fa-solid <?= $ok ? 'fa-check' : 'fa-xmark' ?>"></i> <?= $h($a['extra']) ?></span></div>
                                            <div class="meta"><?= $h($a['kind']) ?> · <?= $h($a['when']) ?><?= $a['who'] !== '' ? ' · ' . $h($a['who']) : '' ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <a class="ov-ap-foot" href="<?= $h($self) ?>">← Voltar</a>
                        <?php else: ?>
                            <?php // Abas para todos: Para aprovar (inclui entregas a aceitar) e Meus pedidos ?>
                                <div class="ov-ap-tabs" role="tablist">
                                    <button type="button" data-ap-tab="todo" class="<?= $tab === 'todo' ? 'on' : '' ?>">Para aprovar <span><?= count($pending) ?></span></button>
                                    <button type="button" data-ap-tab="mine" class="<?= $tab === 'mine' ? 'on' : '' ?>">Meus pedidos <span><?= count($myReqs) ?></span></button>
                                </div>
                                <div class="ov-ap-list" data-ap-pane="todo"<?= $tab === 'todo' ? '' : ' hidden' ?>>
                                    <?php if ($pending === []): ?><div class="ov-ap-empty"><i class="fa-solid fa-circle-check"></i>Nada aguardando você.</div><?php endif; ?>
                                    <?php foreach ($pending as $a): ?>
                                        <div class="ov-it">
                                            <span class="ov-k k-<?= $h($a['type']) ?>"><i class="fa-solid <?= $h($kindIcon[$a['type']] ?? 'fa-circle') ?>"></i></span>
                                            <div class="ov-it-body">
                                                <div class="ov-it-top"><a class="tt" href="<?= $h($a['url']) ?>" title="<?= $h($a['title']) ?>"><?= $h($a['title']) ?></a></div>
                                                <div class="meta"><?= $h($a['kind']) ?> · <?= $h($a['when']) ?> · <?= $h($a['who'] !== '' ? $a['who'] : '—') ?><?= $a['extra'] !== '' ? ' · ' . $h($a['extra']) : '' ?></div>
                                                <div class="ov-ap-btns">
                                                    <?php if (!in_array($a['type'], ['delivery', 'project'], true)): ?><button type="button" class="ov-btn det" data-detail="<?= $h($a['type']) ?>:<?= (int) $a['id'] ?>" title="Ver o que vai aprovar"><i class="fa-regular fa-eye"></i> Detalhes</button><?php endif; ?>
                                                    <?php if ($a['inline']): ?>
                                                        <form method="post" action="<?= $h($self) ?>">
                                                            <input type="hidden" name="_glpi_csrf_token" value="<?= $h($token()) ?>">
                                                            <input type="hidden" name="ov_action" value="approve">
                                                            <input type="hidden" name="type" value="<?= $h($a['type']) ?>">
                                                            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                                            <button type="submit" class="ov-btn ok" onclick="return confirm('Aprovar este pedido?');"><i class="fa-solid fa-check"></i> Aprovar</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <a class="ov-btn ok" href="<?= $h($a['url']) ?>"><i class="fa-solid fa-check"></i> Aprovar</a>
                                                    <?php endif; ?>
                                                    <?php if ($a['type'] !== 'project'): // aceite do projeto e so a nota ?><form method="post" action="<?= $h($self) ?>">
                                                        <input type="hidden" name="_glpi_csrf_token" value="<?= $h($token()) ?>">
                                                        <input type="hidden" name="ov_action" value="refuse">
                                                        <input type="hidden" name="type" value="<?= $h($a['type']) ?>">
                                                        <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                                        <input type="hidden" name="reason" value="">
                                                        <button type="submit" class="ov-btn no" onclick="return ovReason(this);"><i class="fa-solid fa-xmark"></i> Recusar</button>
                                                    </form><?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <div class="ov-ap-list" data-ap-pane="mine"<?= $tab !== 'mine' ? ' hidden' : '' ?>>
                                <?php if ($myReqs === []): ?><div class="ov-ap-empty"><i class="fa-solid fa-circle-check"></i>Nenhum pedido com aprovação.</div><?php endif; ?>
                                <?php foreach ($myReqs as $a):
                                    $tone = $a['extra'] === 'Aprovado' ? 'ok' : (in_array($a['extra'], ['Recusado', 'Cancelado'], true) ? 'no' : 'wait'); ?>
                                    <div class="ov-it">
                                        <span class="ov-k k-<?= $h($a['type']) ?>"><i class="fa-solid <?= $h($kindIcon[$a['type']] ?? 'fa-circle') ?>"></i></span>
                                        <div class="ov-it-body">
                                            <div class="ov-it-top"><a class="tt" href="<?= $h($a['url']) ?>" title="<?= $h($a['title']) ?>"><?= $h($a['title']) ?></a>
                                                <span class="ov-st <?= $tone ?>"><i class="fa-solid <?= $tone === 'ok' ? 'fa-check' : ($a['extra'] === 'Cancelado' ? 'fa-ban' : ($tone === 'no' ? 'fa-xmark' : 'fa-hourglass-half')) ?>"></i> <?= $tone === 'wait' ? 'Aguardando' : $h($a['extra']) ?></span></div>
                                            <div class="meta"><?= $h($a['kind']) ?> · <?= $h($a['when']) ?><?= $a['by'] !== '' ? ' · por ' . $h($a['by']) : '' ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($isApprover): ?><a class="ov-ap-foot" href="<?= $h($self) ?>?hist=1">Histórico de aprovações →</a><?php endif; ?>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
                <?php // Missao, visao e valores da TI (texto fixo) ?>
                <section class="card ov-ti" id="ov-ti">
                    <div class="ov-ti-head"><span class="ic"><i class="fa-solid fa-bullseye"></i></span><div><b>Tecnologia da Informação</b><small>Missão, visão e valores</small></div></div>
                    <div class="ov-ti-tabs" role="tablist">
                        <button type="button" class="on" data-ti="0">Missão</button><button type="button" data-ti="1">Visão</button><button type="button" data-ti="2">Valores</button>
                    </div>
                    <div class="ov-ti-body" data-ti-pane="0"><p>Prover soluções de tecnologia seguras, confiáveis e eficientes, garantindo a continuidade das operações, a integridade das informações e o suporte estratégico ao negócio, contribuindo para a inovação e a excelência operacional da empresa.</p></div>
                    <div class="ov-ti-body" data-ti-pane="1" hidden><p>Ser reconhecida como uma área estratégica e parceira do negócio, impulsionando a inovação, a sustentabilidade e a escalabilidade das soluções corporativas, em alinhamento com os objetivos estratégicos da organização e sua liderança nacional.</p></div>
                    <div class="ov-ti-body" data-ti-pane="2" hidden><ul>
                        <li><b>Honestidade</b>Ética, transparência e responsabilidade na gestão das informações, recursos tecnológicos e decisões estratégicas.</li>
                        <li><b>Respeito</b>Relacionamento profissional, colaborativo e respeitoso com todas as áreas da organização, valorizando pessoas e processos.</li>
                        <li><b>Compromisso</b>Responsabilidade com a continuidade dos serviços, a segurança da informação e a entrega de resultados consistentes ao negócio.</li>
                    </ul></div>
                    <div class="ov-ti-dots"><i class="on"></i><i></i><i></i></div>
                </section>
                <script>
                (function () {
                    var box = document.getElementById('ov-ti');
                    if (!box) { return; }
                    var tabs = box.querySelectorAll('[data-ti]'), panes = box.querySelectorAll('[data-ti-pane]'), dots = box.querySelectorAll('.ov-ti-dots i');
                    var cur = 0, timer = null, hold = false;
                    function show(n) {
                        cur = n;
                        tabs.forEach(function (t, i) { t.classList.toggle('on', i === n); });
                        panes.forEach(function (p, i) { p.hidden = i !== n; });
                        dots.forEach(function (d, i) { d.classList.toggle('on', i === n); });
                    }
                    // Troca sozinha a cada 10 s; parada enquanto o mouse esta em cima ou depois de clicar
                    timer = setInterval(function () { if (!hold) { show((cur + 1) % 3); } }, 10000);
                    box.addEventListener('mouseenter', function () { hold = true; });
                    box.addEventListener('mouseleave', function () { if (timer) { hold = false; } });
                    tabs.forEach(function (t, i) { t.addEventListener('click', function () { clearInterval(timer); timer = null; hold = true; show(i); }); });
                })();
                </script>
            </aside>
        </div>
    </div>
    <script>
    (function () {
        // Altura real do topo para a tela caber na janela sem rolar
        var c = document.querySelector('.container.ov');
        var fit = function () { if (c) { document.documentElement.style.setProperty('--ov-top', Math.round(c.getBoundingClientRect().top + window.scrollY) + 'px'); } };
        fit(); window.addEventListener('resize', fit);
    })();
    function ovReason(btn) {
        var r = prompt('Motivo da recusa (quem pediu recebe):', '');
        if (r === null) { return false; }
        if (r.trim().length < 3) { alert('Escreva o motivo da recusa.'); return false; }
        btn.form.querySelector('[name=reason]').value = r.trim();
        return true;
    }
    document.querySelectorAll('[data-ap-tab]').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('[data-ap-tab]').forEach(function (x) { x.classList.toggle('on', x === b); });
            document.querySelectorAll('[data-ap-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-ap-pane') !== b.getAttribute('data-ap-tab'); });
        });
    });
    (function () {
        var q = document.getElementById('ov-q');
        if (!q) { return; }
        var norm = function (s) { return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
        q.addEventListener('input', function () {
            var term = norm(q.value.trim()), any = false;
            document.querySelectorAll('[data-cat]').forEach(function (sec) {
                var n = 0;
                sec.querySelectorAll('[data-search]').forEach(function (t) {
                    var hit = term === '' || norm(t.getAttribute('data-search')).indexOf(term) !== -1;
                    t.style.display = hit ? '' : 'none';
                    if (hit) { n++; }
                });
                sec.style.display = n ? '' : 'none';
                sec.querySelector('[data-count]').textContent = n + (n === 1 ? ' opção' : ' opções');
                if (n) { any = true; }
            });
            document.getElementById('ov-none').style.display = any ? 'none' : 'block';
            // Buscando: as categorias que sobraram ficam em cima, sem esticar
            document.getElementById('ov-cats').classList.toggle('is-search', term !== '');
        });
    })();
    </script>
    <div class="md-back" id="md-back" hidden><div class="md" id="md" role="dialog" aria-modal="true"></div></div>
    <script>
    (function () {
        var back = document.getElementById('md-back'), box = document.getElementById('md');
        var close = function () { back.hidden = true; box.innerHTML = ''; };
        back.addEventListener('click', function (e) { if (e.target === back || e.target.closest('[data-md-close]')) { close(); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !back.hidden) { close(); } });
        document.querySelectorAll('[data-detail]').forEach(function (b) {
            b.addEventListener('click', function () {
                var p = b.getAttribute('data-detail').split(':');
                box.innerHTML = '<div class="md-load"><i class="fa-solid fa-spinner fa-spin"></i> Carregando detalhes...</div>';
                back.hidden = false;
                fetch(<?= json_encode($self) ?> + '?detail=1&type=' + encodeURIComponent(p[0]) + '&id=' + encodeURIComponent(p[1]), { credentials: 'same-origin' })
                    .then(function (r) { return r.text(); })
                    .then(function (html) { box.innerHTML = html; })
                    .catch(function () { box.innerHTML = '<div class="md-load">Não foi possível carregar os detalhes.</div>'; });
            });
        });
    })();
    </script>
</body>
</html>
