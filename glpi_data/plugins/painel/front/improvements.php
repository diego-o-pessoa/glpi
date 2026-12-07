<?php
// Melhorias do Self-Service: so listagem das melhorias de quem esta logado
// (solicitante e, na aba Acompanhando, visualizador). Saem da aba Chamados.
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';
require_once dirname(__DIR__) . '/inc/status.php';

use GlpiPlugin\Ativacentral\Improvements;

$ctx = painel_user_context();
$uid = (int) $ctx['uid'];
global $DB, $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

$open = [];
$closed = [];
$refused = [];
$cancelled = [];
$follow = [];
$kpi = ['pending' => 0, 'approved' => 0];

// Etapa da melhoria (as mesmas da barra na tela da melhoria)
$stage = static function (string $impStatus, int $status): array {
    $i = Improvements::stageIndex($impStatus, $status);
    if ($i < 0) {
        return ['Recusada', 'st-red'];
    }
    $classes = ['st-gray', 'st-purple', 'st-green', 'st-blue', 'st-orange', 'st-green'];
    return [Improvements::STAGES[$i], $classes[$i]];
};

if (class_exists(Improvements::class) && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
    $hasTable = $DB->tableExists(Improvements::TABLE);
    $q = [
        'SELECT'     => ['t.id', 't.name', 't.status', 't.date', 'tu.type'],
        'DISTINCT'   => true,
        'FROM'       => 'glpi_tickets AS t',
        'INNER JOIN' => [
            'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']],
            'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
        ],
        'WHERE'      => ['tu.users_id' => $uid, 'tu.type' => [1, 3], 't.is_deleted' => 0],
        'ORDER'      => 't.date DESC',
    ];
    // Mesmo criterio da lista do Super-Admin: so melhorias com cadastro (numero
    // proprio) e status Aguardando/Aprovada/Recusada. Chamado marcado como
    // Melhoria sem cadastro (ex.: teste antigo) nao aparece.
    if (!$hasTable) {
        $q['WHERE'][] = ['k.kind' => '__none__'];
    } else {
        $q['SELECT'] = array_merge($q['SELECT'], ['i.number', 'i.status AS imp_status', 'i.tool']);
        $q['INNER JOIN'][Improvements::TABLE . ' AS i'] = ['ON' => ['i' => 'tickets_id', 't' => 'id']];
        $q['WHERE'][] = ['OR' => ['k.kind' => 'improvement', 'i.status' => 'refused']];
        $q['WHERE']['i.status'] = ['pending', 'approved', 'refused'];
        $q['WHERE']['i.number'] = ['>', 0];
    }
    $seen = [];
    foreach ($DB->request($q) as $r) {
        $id = (int) $r['id'];
        $isOwn = (int) $r['type'] === 1;
        // Solicitante vence visualizador quando a pessoa e os dois
        if (isset($seen[$id]) && ($seen[$id] || !$isOwn)) {
            continue;
        }
        if (isset($seen[$id]) && $isOwn) {
            unset($follow[$id]);
        }
        $seen[$id] = $isOwn;
        $status = (int) $r['status'];
        $st = painel_ticket_status($id, $status);
        $impStatus = (string) ($r['imp_status'] ?? '');
        [$stageLabel, $stageClass] = $stage($impStatus, $status);
        $isCancelled = $status >= 5 && \GlpiPlugin\Ativacentral\Statuses::isCancelled($id);
        if ($isCancelled) {
            [$stageLabel, $stageClass] = ['Cancelada', 'st-red'];
        } elseif ($impStatus === 'refused') {
            // Recusada: o chamado fica fechado, mas o status mostrado e Recusada
            $st = ['label' => 'Recusada', 'class' => 'st-red'];
        }
        $row = [
            'id'     => $id,
            'number' => (int) ($r['number'] ?? 0),
            'name'   => (string) $r['name'],
            'tool'   => (string) ($r['tool'] ?? ''),
            'stage'  => $stageLabel,
            'stage_class' => $stageClass,
            'date'   => $r['date'] ? date('d/m/Y', strtotime((string) $r['date'])) : '',
            'status' => $st['label'],
            'status_class' => $st['class'],
            'url'    => $root . '/front/ticket.form.php?id=' . $id,
        ];
        if (!$isOwn) {
            $follow[$id] = $row;
        } elseif ($impStatus === 'refused') {
            $refused[$id] = $row;
        } elseif ($isCancelled) {
            $cancelled[$id] = $row;
        } elseif ($status >= 5) {
            $closed[$id] = $row;
        } else {
            $open[$id] = $row;
            if ($impStatus === 'approved') {
                $kpi['approved']++;
            } else {
                $kpi['pending']++;
            }
        }
    }
}

$openCount = count($open);
$closedCount = count($closed);
$followCount = count($follow);
$refusedCount = count($refused);
$cancelledCount = count($cancelled);
$total = $openCount + $closedCount;
$pct = static fn (int $part, int $all): int => $all > 0 ? (int) round(100 * $part / $all) : 0;

$renderList = static function (array $rows, string $emptyTitle, string $emptyText, bool $viewer = false) use ($h, $root): void {
    if ($rows === []) {
        ?>
        <div class="empty-state">
            <img src="<?= $h($root) ?>/plugins/painel/front/logo.php" alt="Ativa Locação" style="max-width: 230px; height: auto; opacity: 0.85; margin-bottom: 16px;">
            <h3><?= $h($emptyTitle) ?></h3>
            <p><?= $h($emptyText) ?></p>
        </div>
        <?php
        return;
    }
    ?>
    <div class="tickets-list">
        <div class="ticket-header">
            <div class="t-id">ID</div>
            <div class="t-title">Título</div>
            <div class="t-tool">Ferramenta</div>
            <div class="t-stage">Etapa</div>
            <div class="t-date">Aberta em</div>
            <div class="t-status">Status</div>
        </div>
        <?php foreach ($rows as $r): ?>
            <a href="<?= $h($r['url']) ?>" class="ticket-card" data-search="<?= $h(mb_strtolower('#' . $r['number'] . ' ' . $r['number'] . ' ' . $r['name'])) ?>">
                <div class="t-id">#<?= (int) $r['number'] ?></div>
                <div class="t-title"><?= $h($r['name']) ?><?php if ($viewer): ?> <span class="viewer-tag"><i class="fa-regular fa-eye"></i> Visualizador</span><?php endif; ?></div>
                <div class="t-tool"><?= $h($r['tool'] !== '' ? $r['tool'] : '—') ?></div>
                <div class="t-stage"><span class="stage-dot <?= $h($r['stage_class']) ?>"></span><?= $h($r['stage']) ?></div>
                <div class="t-date"><?= $h($r['date']) ?></div>
                <div class="t-status <?= $h($r['status_class']) ?>"><span class="status-badge"><?= $h($r['status']) ?></span></div>
            </a>
        <?php endforeach; ?>
        <div class="no-match" hidden>Nenhuma melhoria encontrada para essa busca.</div>
    </div>
    <?php
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Melhorias - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container { max-width: 1300px; }
        <?= painel_kpi_styles() ?>

        .list-bar { display: flex; align-items: center; gap: 12px; margin-bottom: 18px; flex-wrap: wrap; }
        .tabs { display: flex; gap: 6px; }
        .tab { padding: 11px 20px; font-size: 13px; font-weight: 700; color: #7a85a3; cursor: pointer; border-radius: 10px; transition: all 0.2s; }
        .tab:hover { color: #1a2340; background: rgba(74, 108, 247, 0.06); }
        .tab.active { background-color: #FFFFFF; color: #1a2340; box-shadow: 0 2px 10px rgba(0,0,0,0.04); border: 1px solid #e9ecf4; }
        .search { margin-left: auto; position: relative; width: 300px; max-width: 100%; }
        .search i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #98A2B3; font-size: 13px; }
        .search input { width: 100%; height: 40px; border: 1px solid #e3e7f1; border-radius: 10px; padding: 0 14px 0 36px; font-size: 13.5px; background: #fff; color: #1a2340; outline: none; }
        .search input:focus { border-color: #8b9cf7; box-shadow: 0 0 0 3px rgba(74, 108, 247, 0.12); }
        .tab-content { display: none; background-color: #FFFFFF; border-radius: 16px; box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04), 0 12px 30px -20px rgba(16, 24, 40, 0.22); padding: 24px 28px; min-height: 300px; border: 1px solid #e9ecf4; }
        .tab-content.active { display: block; }
        .empty-state { text-align: center; padding: 40px 0; }
        .empty-state h3 { font-size: 20px; font-weight: 700; color: #1A1F36; margin-bottom: 12px; }
        .empty-state p { font-size: 15px; color: #666; line-height: 1.6; }
        .tickets-list { width: 100%; }
        .ticket-header { display: flex; padding: 12px 16px; border-bottom: 2px solid #F4F5F7; text-transform: uppercase; letter-spacing: 0.5px; }
        .ticket-header > div { font-size: 12px; font-weight: 700; color: #6B7280; }
        .ticket-card { display: flex; align-items: center; padding: 16px; border-bottom: 1px solid #F4F5F7; transition: all 0.2s; }
        .ticket-card:hover { background-color: #FAFBFC; transform: translateX(2px); }
        .ticket-card[hidden] { display: none; }
        .t-id { width: 90px; font-weight: 700; color: #3949ab; font-size: 14px; }
        .t-title { flex: 1; min-width: 0; font-weight: 600; color: #222; font-size: 14.5px; padding-right: 20px; }
        .t-tool { width: 150px; color: #555; font-size: 13.5px; }
        .t-stage { width: 180px; color: #555; font-size: 13.5px; display: flex; align-items: center; gap: 8px; }
        .t-date { width: 120px; color: #666; font-size: 13.5px; }
        .t-status { width: 170px; text-align: right; }
        .stage-dot { width: 8px; height: 8px; border-radius: 50%; background: #9CA3AF; flex-shrink: 0; }
        .stage-dot.st-purple { background: #7C3AED; } .stage-dot.st-blue { background: #2563EB; } .stage-dot.st-green { background: #059669; }
        .stage-dot.st-orange { background: #D97706; } .stage-dot.st-red { background: #DC2626; }
        .status-badge { display: inline-block; padding: 6px 12px; border-radius: 20px; font-weight: 700; font-size: 11px; background: #F3F4F6; color: #4B5563; }
        .st-blue .status-badge { background: #DBEAFE; color: #1D4ED8; }
        .st-orange .status-badge { background: #FEF3C7; color: #B45309; }
        .st-purple .status-badge { background: #EDE9FE; color: #6D28D9; }
        .st-pink .status-badge { background: #FCE7F3; color: #BE185D; }
        .st-cyan .status-badge { background: #CFFAFE; color: #0E7490; }
        .st-green .status-badge { background: #D1FAE5; color: #047857; }
        .st-red .status-badge { background: #FEE2E2; color: #B91C1C; }
        .viewer-tag { display:inline-flex; align-items:center; gap:4px; margin-left:8px; padding:2px 8px; border-radius:999px; background:#EEF2FF; color:#4338CA; font-size:11px; font-weight:700; vertical-align:middle; }
        .list-foot { margin-top: 12px; font-size: 12px; color: #98A2B3; }
        .no-match { padding: 24px; text-align: center; color: #98A2B3; font-size: 13.5px; }
        .no-match[hidden] { display: none; }
        @media (max-width: 900px) {
            .t-tool, .t-stage { display: none; }
            .search { width: 100%; }
        }
    </style>
</head>
<body>
    <?php painel_render_topbar('melhorias', $ctx, true, '?switch_to_admin=1'); ?>

    <div class="container">
        <div class="header-action">
            <h1>Melhorias</h1>
            <p class="header-subtitle">Acompanhe suas sugestões de melhoria, da análise até a entrega.</p>
        </div>

        <div class="ac-kpi-grid">
            <button type="button" class="ac-kpi-card is-blue" data-jump-tab="abertas">
                <div class="ac-kpi-top">
                    <span class="ac-kpi-label">Minhas melhorias abertas</span>
                    <span class="ac-kpi-tile"><i class="fa-regular fa-lightbulb"></i></span>
                </div>
                <div class="ac-kpi-value"><?= $openCount ?></div>
                <div class="ac-kpi-note"><?= $openCount > 0 ? 'aguardando entrega' : 'nenhuma melhoria aberta' ?></div>
                <div class="ac-kpi-bar"><span style="width: <?= $pct($openCount, $total) ?>%"></span></div>
            </button>
            <button type="button" class="ac-kpi-card is-violet" data-jump-tab="abertas">
                <div class="ac-kpi-top">
                    <span class="ac-kpi-label">Em análise</span>
                    <span class="ac-kpi-tile"><i class="fa-solid fa-magnifying-glass"></i></span>
                </div>
                <div class="ac-kpi-value"><?= $kpi['pending'] ?></div>
                <div class="ac-kpi-note"><?= $kpi['pending'] > 0 ? 'aguardando aprovação do gestor' : 'nenhuma em análise' ?></div>
                <div class="ac-kpi-bar"><span style="width: <?= $pct($kpi['pending'], $openCount) ?>%"></span></div>
            </button>
            <button type="button" class="ac-kpi-card is-orange" data-jump-tab="abertas">
                <div class="ac-kpi-top">
                    <span class="ac-kpi-label">Aprovadas</span>
                    <span class="ac-kpi-tile"><i class="fa-regular fa-thumbs-up"></i></span>
                </div>
                <div class="ac-kpi-value"><?= $kpi['approved'] ?></div>
                <div class="ac-kpi-note"><?= $kpi['approved'] > 0 ? 'na fila de desenvolvimento' : 'nenhuma aprovada ainda' ?></div>
                <div class="ac-kpi-bar"><span style="width: <?= $pct($kpi['approved'], $openCount) ?>%"></span></div>
            </button>
            <button type="button" class="ac-kpi-card is-green" data-jump-tab="concluidas">
                <div class="ac-kpi-top">
                    <span class="ac-kpi-label">Concluídas</span>
                    <span class="ac-kpi-tile"><i class="fa-regular fa-circle-check"></i></span>
                </div>
                <div class="ac-kpi-value"><?= $closedCount ?></div>
                <div class="ac-kpi-note"><?= $total > 0 ? 'de ' . $total . ($total === 1 ? ' melhoria sua' : ' melhorias suas') : 'nenhuma entregue ainda' ?></div>
                <div class="ac-kpi-bar"><span style="width: <?= $pct($closedCount, $total) ?>%"></span></div>
            </button>
        </div>

        <div id="imp-box">
            <div class="list-bar">
                <div class="tabs">
                    <div class="tab active" data-target="abertas">ABERTAS (<?= $openCount ?>)</div>
                    <div class="tab" data-target="concluidas">CONCLUÍDAS (<?= $closedCount ?>)</div>
                    <?php if ($refusedCount > 0): ?>
                        <div class="tab" data-target="recusadas">RECUSADAS (<?= $refusedCount ?>)</div>
                    <?php endif; ?>
                    <?php if ($cancelledCount > 0): ?>
                        <div class="tab" data-target="canceladas">CANCELADAS (<?= $cancelledCount ?>)</div>
                    <?php endif; ?>
                    <?php if ($followCount > 0): ?>
                        <div class="tab" data-target="acompanhando">ACOMPANHANDO (<?= $followCount ?>)</div>
                    <?php endif; ?>
                </div>
                <label class="search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" id="imp-search" placeholder="Buscar por título ou número" autocomplete="off">
                </label>
            </div>

            <div class="tab-content active" id="tab-abertas">
                <?php $renderList($open, 'Nenhuma melhoria aberta', 'Quando você pedir uma melhoria, ela aparece aqui com o andamento.'); ?>
                <?php if ($open !== []): ?><div class="list-foot">Clique na melhoria para abrir.</div><?php endif; ?>
            </div>
            <div class="tab-content" id="tab-concluidas">
                <?php $renderList($closed, 'Nenhuma melhoria concluída', 'As melhorias entregues aparecem aqui.'); ?>
            </div>
            <?php if ($refusedCount > 0): ?>
                <div class="tab-content" id="tab-recusadas">
                    <?php $renderList($refused, '', ''); ?>
                </div>
            <?php endif; ?>
            <?php if ($cancelledCount > 0): ?>
                <div class="tab-content" id="tab-canceladas">
                    <?php $renderList($cancelled, '', ''); ?>
                </div>
            <?php endif; ?>
            <?php if ($followCount > 0): ?>
                <div class="tab-content" id="tab-acompanhando">
                    <?php $renderList($follow, '', '', true); ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var tabs = document.querySelectorAll('.tab');
        var contents = document.querySelectorAll('.tab-content');
        var search = document.getElementById('imp-search');
        function activate(target) {
            tabs.forEach(function (t) { t.classList.toggle('active', t.getAttribute('data-target') === target); });
            contents.forEach(function (c) { c.classList.toggle('active', c.id === 'tab-' + target); });
        }
        tabs.forEach(function (t) { t.addEventListener('click', function () { activate(t.getAttribute('data-target')); }); });
        document.querySelectorAll('[data-jump-tab]').forEach(function (card) {
            card.addEventListener('click', function () {
                activate(card.getAttribute('data-jump-tab'));
                document.getElementById('imp-box').scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });
        // Busca por titulo ou numero em todas as abas
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            document.querySelectorAll('.tickets-list').forEach(function (list) {
                var shown = 0;
                list.querySelectorAll('.ticket-card').forEach(function (card) {
                    var ok = q === '' || card.getAttribute('data-search').indexOf(q) !== -1;
                    card.hidden = !ok;
                    shown += ok ? 1 : 0;
                });
                var none = list.querySelector('.no-match');
                if (none) { none.hidden = shown > 0; }
            });
        });
    });
    </script>
</body>
</html>
