<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';
require_once dirname(__DIR__) . '/inc/status.php';

// Visao Geral do Self-Service: cards de atalho (pedidos comuns) e os
// chamados em andamento de quem esta logado.
$ctx = painel_user_context('/front/central.php');
global $DB, $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$uid = (int) $ctx['uid'];
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

$mine = [];
foreach ($DB->request([
    'SELECT'     => ['t.id', 't.name', 't.status', 't.date_mod'],
    'FROM'       => 'glpi_tickets AS t',
    'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
    'WHERE'      => ['tu.users_id' => $uid, 'tu.type' => 1, 't.is_deleted' => 0, 't.status' => [1, 2, 3, 4]],
    'ORDER'      => 't.date_mod DESC',
    'LIMIT'      => 8,
]) as $r) {
    $st = painel_ticket_status((int) $r['id'], (int) $r['status']);
    $mine[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'label' => $st['label'], 'class' => $st['class'], 'date' => Html::convDateTime((string) $r['date_mod'])];
}
$cards = [
    ['icon' => 'fa-user-plus', 'title' => 'Onboarding de Colaborador', 'text' => 'Peça acessos e equipamentos para quem está chegando. Prazo: 3 dias úteis (30 com compra de equipamento).', 'url' => $root . '/plugins/painel/front/onboarding.php', 'button' => 'Iniciar onboarding'],
    ['icon' => 'fa-certificate', 'title' => 'Solicitar certificado', 'text' => 'Peça a instalação de um certificado digital na sua máquina. Depois de aprovado, ele é instalado sozinho.', 'url' => $root . '/plugins/painel/front/certificates.php', 'button' => 'Solicitar certificado'],
];
// Aprovador de certificados: mostra quantos pedidos aguardam a aprovacao dele
if (class_exists(\GlpiPlugin\Ativacentral\CertRequests::class) && \GlpiPlugin\Ativacentral\Certificates::canDecide((int) ($ctx['uid'] ?? 0))) {
    $certPending = \GlpiPlugin\Ativacentral\CertRequests::countPending();
    if ($certPending > 0) {
        $cards[1]['badge'] = $certPending . ($certPending === 1 ? ' pedido aguardando sua aprovação' : ' pedidos aguardando sua aprovação');
    }
}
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
        .ov-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 26px; }
        .ov-card { display: flex; flex-direction: column; gap: 10px; padding: 20px; border: 1.5px solid #e9ecf4; transition: border-color .15s, transform .15s; }
        .ov-card:hover { border-color: #0b457e; transform: translateY(-2px); }
        .ov-card .ic { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 12px; background: #eaf1f9; color: #0b457e; font-size: 20px; }
        .ov-card b { color: #1A1F36; font-size: 16px; }
        .ov-badge { align-self: flex-start; padding: 4px 10px; border-radius: 999px; background: #fee2e2; color: #b91c1c; font-size: 12px; font-weight: 700; }
        .ov-card p { color: #6b7280; font-size: 13px; line-height: 1.5; flex: 1; }
        .ov-card .go { align-self: flex-start; padding: 9px 16px; border-radius: 9px; background: #0b457e; color: #fff; font-size: 13px; font-weight: 700; }
        .ov-sec { padding: 20px 22px; }
        .ov-sec h2 { margin-bottom: 10px; color: #1A1F36; font-size: 16px; font-weight: 800; }
        .ov-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 11px 0; border-top: 1px solid #f1f2f5; font-size: 14px; color: #1A1F36; }
        .ov-row:first-of-type { border-top: 0; }
        .ov-row small { color: #9aa2b5; font-size: 12px; margin-left: 8px; }
        .ov-row:hover span.t { color: #0b457e; }
        .ov-pill { flex: none; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
        .st-gray.ov-pill { background: #eef0f3; color: #4b5563; } .st-cyan.ov-pill { background: #cffafe; color: #0e7490; }
        .st-orange.ov-pill { background: #fef3c7; color: #b45309; } .st-pink.ov-pill { background: #fce7f3; color: #be185d; }
        .st-purple.ov-pill { background: #ede9fe; color: #6d28d9; } .st-green.ov-pill { background: #d1fae5; color: #047857; }
        .st-red.ov-pill { background: #fee2e2; color: #b91c1c; } .st-blue.ov-pill { background: #dbeafe; color: #1d4ed8; }
        .ov-empty { padding: 18px 0 6px; color: #7a85a3; font-size: 14px; }
        @media (max-width: 900px) { .ov-cards { grid-template-columns: minmax(0, 1fr); } }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container">
        <div class="header-action">
            <h1>Olá, <?= $h($ctx['primeiro_nome'] ?? '') ?></h1>
            <p class="header-subtitle">Atalhos para os pedidos mais comuns e o resumo dos seus chamados.</p>
        </div>

        <div class="ov-cards">
            <?php foreach ($cards as $c): ?>
                <a class="card ov-card" href="<?= $h($c['url']) ?>">
                    <span class="ic"><i class="fa-solid <?= $h($c['icon']) ?>"></i></span>
                    <b><?= $h($c['title']) ?></b>
                    <?php if (!empty($c['badge'])): ?><span class="ov-badge"><i class="fa-solid fa-hourglass-half"></i> <?= $h($c['badge']) ?></span><?php endif; ?>
                    <p><?= $h($c['text']) ?></p>
                    <span class="go"><?= $h($c['button']) ?> <i class="fa-solid fa-arrow-right"></i></span>
                </a>
            <?php endforeach; ?>
        </div>

        <section class="card ov-sec">
            <h2>Meus chamados em andamento</h2>
            <?php if ($mine === []): ?>
                <div class="ov-empty">Nenhum chamado em andamento.</div>
            <?php endif; ?>
            <?php foreach ($mine as $t): ?>
                <a class="ov-row" href="<?= $h($root) ?>/front/ticket.form.php?id=<?= (int) $t['id'] ?>">
                    <span class="t">#<?= (int) $t['id'] ?> <?= $h($t['name']) ?><small><?= $h($t['date']) ?></small></span>
                    <span class="ov-pill <?= $h($t['class']) ?>"><?= $h($t['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </section>
    </div>
</body>
</html>
