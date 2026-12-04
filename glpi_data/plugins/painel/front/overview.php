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
        $_SESSION['painel_ov_flash'] = ['err', $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Não foi possível registrar a decisão.'];
    }
    unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
    Html::redirect($self);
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
    $q['LEFT JOIN'] = [Improvements::TABLE . ' AS i' => ['ON' => ['i' => 'tickets_id', 't' => 'id']]];
    $q['WHERE']['k.kind'] = 'improvement';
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
        'bar' => $pct($imp['approved'], $imp['total']), 'url' => painel_home_url()],
    ['label' => 'Meus projetos ativos', 'icon' => 'fa-solid fa-diagram-project', 'tone' => 'green', 'value' => $pjActive,
        'text' => $pjActive > 0 ? $pjRunning . ' em andamento · ' . ($pjActive - $pjRunning) . ' aguardando' : 'Nenhum projeto ativo',
        'bar' => $pct($pjRunning, $pjActive), 'url' => painel_projects_url()],
];
// Centro: categorias (so Onboarding e Solicitar certificado abrem algo por enquanto)
$links = [
    'Onboarding de Colaborador' => $root . '/plugins/painel/front/onboarding.php',
    'Solicitar certificado'     => $root . '/plugins/painel/front/certificates.php',
];
$sections = [];
if ($central) {
    TicketCategories::ensure();
    foreach (TicketCategories::SUB_INFO as $cat => $subs) {
        $items = [];
        foreach ($subs as $name => [$icon, $desc]) {
            $items[] = ['name' => $name, 'icon' => $icon, 'desc' => $desc, 'url' => $links[$name] ?? ''];
        }
        $sections[] = ['name' => $cat, 'color' => TicketCategories::CATEGORY_COLORS[$cat] ?? '#0b457e', 'items' => $items];
    }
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
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container.ov { max-width: 1240px; margin: 28px auto; }
        .ov-grid { display: grid; grid-template-columns: 220px minmax(0, 1fr) 250px; gap: 20px; align-items: start; }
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
        .ov-search { display: flex; align-items: center; gap: 9px; padding: 0 13px; height: 40px; border: 1px solid #dfe3ec; border-radius: 999px; background: #fff; color: #6b7280; }
        .ov-search input { flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; font-size: 13px; color: #1A1F36; }
        .ov-search:focus-within { border-color: #0b457e; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        .ov-ap { padding: 14px 0 12px; }
        .ov-ap-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; padding: 0 14px; }
        .ov-ap-head b { color: #1A1F36; font-size: 15px; font-weight: 700; line-height: 1.25; }
        .ov-ap-badge { flex: none; padding: 3px 10px; border-radius: 999px; background: #fdebd3; color: #b45309; font-size: 12px; font-weight: 700; }
        .ov-ap-sub { padding: 4px 14px 10px; color: #6b7280; font-size: 12px; border-bottom: 1px solid #eef0f4; }
        .ov-ap-item { padding: 11px 14px; border-bottom: 1px solid #eef0f4; }
        .ov-ap-meta { display: flex; justify-content: space-between; gap: 8px; font-size: 11px; }
        .ov-ap-meta em { font-style: normal; color: #1d4ed8; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ov-ap-meta span { flex: none; color: #6b7280; }
        .ov-ap-item a.tt { display: block; margin-top: 3px; color: #1A1F36; font-size: 13px; font-weight: 700; line-height: 1.35; }
        .ov-ap-item a.tt:hover { color: #0b457e; }
        .ov-ap-item small { display: block; margin-top: 3px; color: #4b5563; font-size: 12px; }
        .ov-ap-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 9px; }
        .ov-ap-btns form { display: contents; }
        .ov-btn { display: grid; place-items: center; height: 32px; border-radius: 999px; font-size: 12.5px; font-weight: 700; cursor: pointer; border: 1px solid transparent; font-family: inherit; }
        .ov-btn.ok { background: #2f7d43; color: #fff; } .ov-btn.ok:hover { background: #256936; }
        .ov-btn.no { background: #fff; color: #b91c1c; border-color: #e5c4c4; } .ov-btn.no:hover { background: #fdf2f2; }
        .ov-tag { display: inline-block; margin-top: 6px; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .ov-tag.ok { background: #dcf3e3; color: #1f6b35; } .ov-tag.no { background: #fde4e4; color: #b91c1c; } .ov-tag.wait { background: #fdf1dc; color: #a15c07; }
        .ov-tag i { font-size: 10px; margin-right: 2px; }
        .ov-ap-group { padding: 12px 14px 4px; color: #6b7280; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; }
        .ov-ap-empty { padding: 18px 14px; color: #6b7280; font-size: 13px; text-align: center; border-bottom: 1px solid #eef0f4; }
        .ov-ap-empty i { display: block; margin-bottom: 6px; color: #2f8a4e; font-size: 20px; }
        .ov-ap-foot { display: block; padding: 10px 14px 0; color: #0b457e; font-size: 12.5px; font-weight: 700; }
        .ov-ap-foot:hover { text-decoration: underline; }
        @media (max-width: 1100px) { .ov-grid { grid-template-columns: 200px minmax(0, 1fr); } .ov-right { grid-column: 1 / -1; } .ov-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 760px) { .container.ov { padding: 0 16px; } .ov-grid { grid-template-columns: minmax(0, 1fr); } .ov-tiles { grid-template-columns: minmax(0, 1fr); } }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container ov">
        <div class="ov-grid">
            <?php if ($flash): ?>
                <div class="ov-flash flash <?= $flash[0] === 'err' ? 'is-error' : '' ?>"><?= $h($flash[1]) ?></div>
            <?php endif; ?>

            <aside class="ov-col">
                <?php foreach ($summary as $s): ?>
                    <a class="card ov-sum t-<?= $h($s['tone']) ?>" href="<?= $h($s['url']) ?>">
                        <div class="ov-sum-top"><span><?= $h($s['label']) ?></span><i class="ov-sum-ic <?= $h($s['icon']) ?>"></i></div>
                        <b><?= (int) $s['value'] ?></b>
                        <small><?= $h($s['text']) ?></small>
                        <div class="ov-bar"><i style="width: <?= (int) $s['bar'] ?>%"></i></div>
                    </a>
                <?php endforeach; ?>
            </aside>

            <main class="ov-col" id="ov-cats">
                <?php foreach ($sections as $sec): ?>
                    <section class="card ov-cat" data-cat>
                        <div class="ov-cat-head">
                            <i class="mark" style="background: <?= $h($sec['color']) ?>"></i>
                            <b><?= $h($sec['name']) ?></b>
                            <small data-count><?= count($sec['items']) ?> opções</small>
                        </div>
                        <div class="ov-tiles">
                            <?php foreach ($sec['items'] as $it):
                                $tag = $it['url'] !== '' ? 'a' : 'div'; ?>
                                <<?= $tag ?> class="ov-tile"<?= $it['url'] !== '' ? ' href="' . $h($it['url']) . '"' : '' ?> data-search="<?= $h(mb_strtolower($sec['name'] . ' ' . $it['name'] . ' ' . $it['desc'])) ?>">
                                    <i class="ic <?= $h($it['icon']) ?>" style="color: <?= $h($sec['color']) ?>; background: <?= $h($sec['color']) ?>14"></i>
                                    <div><strong><?= $h($it['name']) ?></strong><span><?= $h($it['desc']) ?></span></div>
                                </<?= $tag ?>>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
                <div class="card ov-none" id="ov-none">Nada encontrado para essa busca.</div>
            </main>

            <aside class="ov-col ov-right">
                <label class="ov-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="ov-q" placeholder="Buscar: senha, impressora, VPN..." autocomplete="off"></label>

                <?php if ($showApprovals): ?>
                    <section class="card ov-ap">
                        <div class="ov-ap-head">
                            <b><?= $history ? 'Histórico de aprovações' : 'Minhas aprovações' ?></b>
                            <?php if (!$history && $pending !== []): ?><span class="ov-ap-badge"><?= count($pending) ?> <?= count($pending) === 1 ? 'pendente' : 'pendentes' ?></span>
                            <?php elseif (!$history && !$isApprover && $myWaiting > 0): ?><span class="ov-ap-badge"><?= $myWaiting ?> aguardando</span><?php endif; ?>
                        </div>
                        <div class="ov-ap-sub"><?= $history ? 'Suas últimas decisões.' : ($isApprover ? 'Pedidos da sua equipe aguardando você.' : 'Seus pedidos que passam pela aprovação do gestor.') ?></div>

                        <?php if ($history): ?>
                            <?php if ($decided === []): ?><div class="ov-ap-empty">Nenhuma decisão ainda.</div><?php endif; ?>
                            <?php foreach ($decided as $a): ?>
                                <div class="ov-ap-item">
                                    <div class="ov-ap-meta"><em><?= $h($a['kind']) ?></em><span><?= $h($a['when']) ?></span></div>
                                    <a class="tt" href="<?= $h($a['url']) ?>"><?= $h($a['title']) ?></a>
                                    <?php if ($a['who'] !== ''): ?><small>Solicitante: <?= $h($a['who']) ?></small><?php endif; ?>
                                    <span class="ov-tag <?= $a['extra'] === 'Aprovado' ? 'ok' : 'no' ?>"><?= $h($a['extra']) ?></span>
                                </div>
                            <?php endforeach; ?>
                            <a class="ov-ap-foot" href="<?= $h($self) ?>">← Voltar às pendentes</a>
                        <?php else: ?>
                            <?php if ($isApprover && $pending === []): ?><div class="ov-ap-empty"><i class="fa-solid fa-circle-check"></i>Nada aguardando você.</div><?php endif; ?>
                            <?php foreach ($pending as $a): ?>
                                <div class="ov-ap-item">
                                    <div class="ov-ap-meta"><em><?= $h($a['kind']) ?></em><span><?= $h($a['when']) ?></span></div>
                                    <a class="tt" href="<?= $h($a['url']) ?>"><?= $h($a['title']) ?></a>
                                    <small>Solicitante: <?= $h($a['who'] !== '' ? $a['who'] : '—') ?><?= $a['extra'] !== '' ? ' · ' . $h($a['extra']) : '' ?></small>
                                    <div class="ov-ap-btns">
                                        <?php if ($a['inline']): ?>
                                            <form method="post" action="<?= $h($self) ?>">
                                                <input type="hidden" name="_glpi_csrf_token" value="<?= $h($token()) ?>">
                                                <input type="hidden" name="ov_action" value="approve">
                                                <input type="hidden" name="type" value="<?= $h($a['type']) ?>">
                                                <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                                <button type="submit" class="ov-btn ok" onclick="return confirm('Aprovar este pedido?');">Aprovar</button>
                                            </form>
                                        <?php else: ?>
                                            <a class="ov-btn ok" href="<?= $h($a['url']) ?>">Aprovar</a>
                                        <?php endif; ?>
                                        <form method="post" action="<?= $h($self) ?>">
                                            <input type="hidden" name="_glpi_csrf_token" value="<?= $h($token()) ?>">
                                            <input type="hidden" name="ov_action" value="refuse">
                                            <input type="hidden" name="type" value="<?= $h($a['type']) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                            <input type="hidden" name="reason" value="">
                                            <button type="submit" class="ov-btn no" onclick="return ovReason(this);">Recusar</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($isApprover && $myReqs !== []): ?><div class="ov-ap-group">Meus pedidos</div><?php endif; ?>
                            <?php if (!$isApprover && $myReqs === []): ?><div class="ov-ap-empty"><i class="fa-solid fa-circle-check"></i>Nenhum pedido aguardando aprovação.</div><?php endif; ?>
                            <?php foreach ($myReqs as $a):
                                $tone = $a['extra'] === 'Aprovado' ? 'ok' : ($a['extra'] === 'Recusado' ? 'no' : 'wait'); ?>
                                <div class="ov-ap-item">
                                    <div class="ov-ap-meta"><em><?= $h($a['kind']) ?></em><span><?= $h($a['when']) ?></span></div>
                                    <a class="tt" href="<?= $h($a['url']) ?>"><?= $h($a['title']) ?></a>
                                    <span class="ov-tag <?= $tone ?>"><i class="fa-solid <?= $tone === 'ok' ? 'fa-check' : ($tone === 'no' ? 'fa-xmark' : 'fa-hourglass-half') ?>"></i> <?= $h($a['extra']) ?><?= $a['by'] !== '' ? ' por ' . $h($a['by']) : '' ?></span>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($isApprover): ?><a class="ov-ap-foot" href="<?= $h($self) ?>?hist=1">Histórico de aprovações →</a><?php endif; ?>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
    </div>
    <script>
    function ovReason(btn) {
        var r = prompt('Motivo da recusa (quem pediu recebe):', '');
        if (r === null) { return false; }
        if (r.trim().length < 3) { alert('Escreva o motivo da recusa.'); return false; }
        btn.form.querySelector('[name=reason]').value = r.trim();
        return true;
    }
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
        });
    })();
    </script>
</body>
</html>
