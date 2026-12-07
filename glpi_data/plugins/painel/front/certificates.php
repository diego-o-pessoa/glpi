<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';

use GlpiPlugin\Ativacentral\CertRequests;
use GlpiPlugin\Ativacentral\Certificates;

// Certificados digitais no Self-Service: o usuario pede para instalar um
// certificado na maquina dele; o aprovador de certificados aprova aqui mesmo.
$ctx = painel_user_context('/plugins/ativacentral/front/certificates.php');
$self = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/painel/front/certificates.php';
$enabled = class_exists(CertRequests::class) && Plugin::isPluginActive('ativacentral');
$uid = (int) $ctx['uid'];
$isApprover = $enabled && Certificates::canDecide($uid);

if ($enabled && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (isset($_POST['request_cert'])) {
            $msg = CertRequests::create((int) ($_POST['certificates_id'] ?? 0), $uid, (string) ($_POST['comment'] ?? ''));
        } elseif (isset($_POST['decide'], $_POST['request_id'])) {
            $msg = CertRequests::decide((int) $_POST['request_id'], $_POST['decide'] === 'approve', (string) ($_POST['comment'] ?? ''), $uid);
        } else {
            $msg = '';
        }
        if ($msg !== '') {
            Session::addMessageAfterRedirect(htmlescape($msg));
        }
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect($self);
}

$available = $enabled ? CertRequests::available() : [];
$mine = $enabled ? CertRequests::mine($uid) : [];
$toDecide = $isApprover ? CertRequests::pending() : [];
$approverName = $enabled && Certificates::approverId() > 0 ? GlpiPlugin\Ativacentral\TaskApproval::userName(Certificates::approverId()) : '';
// Ultimo pedido do usuario por certificado (para o botao mostrar o andamento)
$lastByCert = [];
foreach ($mine as $r) {
    $lastByCert[$r['cert_id']] ??= $r;
}
// Instalado ou nao para a pessoa (inventario do Ativa Workspace); some durante a instalacao
$installed = $enabled ? CertRequests::installStatus($uid, array_column($available, 'id'), $lastByCert) : [];
$messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$csrf = Session::getNewCSRFToken();
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
// Andamento da instalacao automatica (etapas + o que acontece agora)
$progress = static function (?array $p) use ($h): string {
    if ($p === null) {
        return '';
    }
    $out = '<div class="prog is-' . $h($p['tone']) . '"><ol>';
    foreach ($p['steps'] as $st) {
        $out .= '<li class="is-' . $h($st['state']) . '"><i></i><b>' . $h($st['label']) . '</b>' . ($st['time'] !== '' ? '<small>' . $h($st['time']) . '</small>' : '') . '</li>';
    }
    return $out . '</ol><p>' . ($p['live'] ? '<span class="live"></span>' : '') . $h($p['hint']) . '</p></div>';
};
// Selo + andamento de um pedido; trocado ao vivo pelo JSON (?progress=1)
$block = static function (array $r) use ($h, $progress): string {
    // Pendente tambem: quando o gestor aprova, as etapas aparecem sozinhas.
    $isLive = !empty($r['progress']['live']) || $r['status'] === 'pending';
    $out = '<div class="req-live" data-req="' . (int) $r['id'] . '" data-live="' . ($isLive ? 1 : 0) . '">';
    // Pedido ja instalado: o selo que vale e o de cima (inventario da maquina); nao repete "Instalado"
    if (($r['install_status'] ?? '') !== 'installed') {
        $out .= '<span class="pill is-' . $h($r['state_tone']) . '">' . $h($r['state_label']) . '</span>';
    }
    if (!empty($r['progress']) && ($r['install_status'] ?? '') !== 'installed') {
        $out .= $progress($r['progress']);
    }
    return $out . '</div>';
};
$instPill = static function (int $certId) use ($h, $installed): string {
    $i = $installed[$certId] ?? null;
    if ($i === null || $i['busy']) {
        return '<span class="inst" data-cert="' . $certId . '"></span>';
    }
    return '<span class="inst" data-cert="' . $certId . '"><span class="pill is-' . $h($i['tone']) . '"'
        . ($i['hint'] !== '' ? ' title="' . $h($i['hint']) . '"' : '') . '><i class="fa-solid '
        . ($i['tone'] === 'green' ? 'fa-circle-check' : 'fa-circle-minus') . '"></i> ' . $h($i['label']) . '</span>'
        . ($i['hint'] !== '' ? '<small>' . $h($i['hint']) . '</small>' : '') . '</span>';
};
if (isset($_GET['progress'])) {
    $out = [];
    foreach ($mine as $r) {
        $out[$r['id']] = $block($r);
    }
    $inst = [];
    foreach ($available as $c) {
        $inst[$c['id']] = $instPill((int) $c['id']);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['html' => $out, 'inst' => $inst]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Certificados - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
        body { background-color: #F7F8FA; color: #333; }
        a { text-decoration: none; color: inherit; }

        .topbar { display: flex; justify-content: space-between; align-items: center; background-color: #FFFFFF; padding: 0 40px; height: 70px; box-shadow: 0 2px 10px rgba(0,0,0,0.03); }
        .topbar-left { display: flex; align-items: center; }
        .logo { display: flex; align-items: center; font-weight: 800; font-size: 20px; color: #0b457e; margin-right: 40px; }

        .nav-links { display: flex; gap: 30px; }
        .nav-links a { display: flex; align-items: center; padding: 24px 0; color: #555; font-weight: 600; font-size: 14px; border-bottom: 2px solid transparent; transition: color 0.2s; }
        .nav-links a:hover { color: #0b457e; }
        .nav-links a.active { color: #1A1F36; border-bottom: 2px solid #1A1F36; }
        .nav-links a i { margin-right: 8px; }

        .topbar-right { display: flex; align-items: center; }
        .btn-new-ticket { background-color: #0b457e; color: #FFF; padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; transition: background 0.2s; margin-right: 20px; }
        .btn-new-ticket:hover { background-color: #08335e; }

        .user-profile { display: flex; align-items: center; position: relative; cursor: pointer; }
        .avatar { width: 36px; height: 36px; border-radius: 50%; background-color: #E2E4E8; display: flex; align-items: center; justify-content: center; color: #666; margin-right: 12px; font-size: 14px; background-size: cover; background-position: center; overflow: hidden; }
        .user-name { font-size: 14px; color: #333; }

        .dropdown-menu { display: none; position: absolute; top: 45px; right: 0; background-color: #fff; box-shadow: 0 4px 15px rgba(0,0,0,0.08); border-radius: 8px; padding: 10px 0; min-width: 220px; z-index: 100; border: 1px solid #EEE; }
        .dropdown-menu::before { content: ''; position: absolute; top: -20px; left: 0; width: 100%; height: 20px; }
        .user-profile:hover .dropdown-menu { display: block; }
        .dropdown-menu a { display: block; padding: 12px 20px; font-size: 14px; color: #444; font-weight: 500; }
        .dropdown-menu a:hover { background-color: #F7F8FA; color: #0b457e; }
        .dropdown-menu i { margin-right: 12px; width: 16px; text-align: center; color: #888; }
        .nav-badge { display: inline-grid; place-items: center; min-width: 18px; height: 18px; margin-left: 6px; padding: 0 5px; border-radius: 999px; background: #ef4d5a; color: #fff; font-size: 11px; font-weight: 700; }

        .container { max-width: 1100px; margin: 36px auto; padding: 0 30px; }
        .header-action { margin-bottom: 24px; }
        .header-action h1 { font-size: 28px; font-weight: 800; color: #1A1F36; letter-spacing: -0.5px; }
        .header-subtitle { margin-top: 6px; color: #7a85a3; font-size: 14px; }
        .flash { margin-bottom: 18px; padding: 12px 16px; border-radius: 12px; background: rgba(47,182,124,.12); color: #167a4d; font-size: 14px; font-weight: 600; }
        .flash.is-error { background: rgba(239,77,90,.12); color: #b91c1c; }

        .sec { margin-bottom: 30px; }
        .sec-title { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; color: #1a2340; font-size: 17px; font-weight: 800; }
        .sec-title .count { padding: 2px 9px; border-radius: 999px; background: rgba(139,108,246,.14); color: #6d4fe0; font-size: 12px; }
        .card { border: 1px solid #e9ecf4; border-radius: 16px; background: #fff; box-shadow: 0 1px 2px rgba(16,24,40,.04), 0 12px 30px -20px rgba(16,24,40,.22); }

        .cert-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .cert { display: flex; flex-direction: column; gap: 12px; padding: 20px 22px; }
        .cert-top { display: flex; align-items: flex-start; gap: 14px; }
        .cert-ic { display: grid; place-items: center; flex: 0 0 44px; height: 44px; border-radius: 12px; background: rgba(74,108,247,.12); color: #4a6cf7; font-size: 19px; }
        .cert-name { color: #1a2340; font-size: 16px; font-weight: 800; line-height: 1.25; }
        .cert-doc { margin-top: 3px; color: #7a85a3; font-size: 13px; }
        .cert-meta { display: flex; flex-wrap: wrap; gap: 8px; }
        .chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border: 1px solid #e9ecf4; border-radius: 9px; background: #f8f9fc; color: #1a2340; font-size: 12px; font-weight: 600; }
        .chip i { color: #7a85a3; }
        .pill { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; }
        .pill.is-green { background: rgba(47,182,124,.14); color: #167a4d; }
        .pill.is-orange { background: rgba(245,159,50,.16); color: #a15c07; }
        .pill.is-purple { background: rgba(139,108,246,.14); color: #6d4fe0; }
        .pill.is-red { background: rgba(239,77,90,.14); color: #b91c1c; }
        .pill.is-gray { background: #eef1f8; color: #7a85a3; }
        .pill.is-blue { background: rgba(74,108,247,.13); color: #2f4bc7; }
        .who small { display: block; }
        .checks { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
        .checks span { padding: 2px 7px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .checks .is-ok { background: rgba(47,182,124,.14); color: #167a4d; }
        .checks .is-no { background: rgba(239,77,90,.12); color: #b91c1c; }

        .req-form { display: flex; gap: 8px; }
        .req-form input[type=text] { flex: 1 1 auto; min-width: 0; height: 40px; padding: 0 12px; border: 1px solid #e9ecf4; border-radius: 10px; font-size: 13.5px; outline: none; }
        .req-form input[type=text]:focus { border-color: rgba(74,108,247,.55); box-shadow: 0 0 0 4px rgba(74,108,247,.12); }
        .inst { display: inline-flex; align-items: center; gap: 6px; }
        .inst:empty { display: none; }
        .cert-inst { display: flex; min-height: 24px; align-items: center; }
        .cert-inst:has(.inst:empty) { display: none; }
        .inst .pill i { margin-right: 3px; }
        .inst small { color: #7a85a3; font-size: 11.5px; }
        .req-form .granted { flex: 1 1 auto; align-self: center; color: #1f8a5b; font-size: 12.5px; font-weight: 600; }
        .btn { display: inline-flex; align-items: center; gap: 7px; height: 40px; padding: 0 16px; border: 0; border-radius: 10px; cursor: pointer; font-size: 13.5px; font-weight: 700; white-space: nowrap; }
        .btn-primary { background: #4a6cf7; color: #fff; }
        .btn-primary:hover { background: #3c5ce8; }
        .btn-ok { background: #2fb67c; color: #fff; }
        .btn-no { background: #fff; color: #b91c1c; border: 1px solid rgba(239,77,90,.35); }
        .cert-state { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 12px; border-radius: 10px; background: #f8f9fc; color: #55607d; font-size: 13px; }

        .req { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1.4fr) minmax(0, 2fr); gap: 16px; align-items: center; padding: 16px 20px; border-top: 1px solid #eef1f8; }
        .req:first-child { border-top: 0; }
        .who { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .av { display: grid; place-items: center; flex: 0 0 34px; height: 34px; border-radius: 50%; background: rgba(74,108,247,.14); color: #4a6cf7; font-size: 12px; font-weight: 800; }
        .who b, .what b { display: block; color: #1a2340; font-size: 14px; }
        .who small, .what small { color: #7a85a3; font-size: 12px; }
        .what em { display: block; margin-top: 4px; color: #55607d; font-size: 12.5px; }

        .mine-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 20px; border-top: 1px solid #eef1f8; }
        .mine-row:first-child { border-top: 0; }
        .mine-prog { padding: 0 20px 14px; }
        .req-live { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
        .req-live .prog { align-self: stretch; }
        .prog { display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border-radius: 12px; background: #f3f5fa; }
        .prog ol { display: flex; margin: 0; padding: 0; list-style: none; }
        .prog li { position: relative; flex: 1 1 0; display: flex; flex-direction: column; align-items: center; gap: 2px; font-size: 11px; color: #7a85a3; text-align: center; }
        .prog li i { position: relative; z-index: 1; width: 12px; height: 12px; border-radius: 50%; border: 2px solid #cfd6e6; background: #fff; }
        .prog li + li::before { content: ''; position: absolute; top: 5px; right: 50%; width: 100%; height: 2px; background: #cfd6e6; }
        .prog li.is-done { color: #167a4d; } .prog li.is-done i { border-color: #2fb67c; background: #2fb67c; }
        .prog li.is-done + li::before { background: #2fb67c; }
        .prog li.is-current { color: #2f4bc7; } .prog li.is-current i { border-color: #4a6cf7; box-shadow: 0 0 0 4px rgba(74,108,247,.18); animation: pulse 1.4s infinite; }
        .prog li.is-error { color: #b91c1c; } .prog li.is-error i { border-color: #ef4d5a; background: #ef4d5a; }
        .prog p { margin: 0; font-size: 12.5px; color: #1a2340; }
        .prog.is-orange p { color: #a15c07; } .prog.is-red p { color: #b91c1c; } .prog.is-green p { color: #167a4d; }
        .prog .live { display: inline-block; width: 7px; height: 7px; margin-right: 6px; border-radius: 50%; background: #4a6cf7; animation: pulse 1.4s infinite; }
        @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
        .mine-row small { display: block; color: #7a85a3; font-size: 12px; margin-top: 3px; }
        .empty { padding: 40px 20px; text-align: center; color: #7a85a3; font-size: 14px; }
        @media (max-width: 900px) {
            .cert-grid { grid-template-columns: minmax(0, 1fr); }
            .req { grid-template-columns: minmax(0, 1fr); }
            .req-form { flex-wrap: wrap; }
        }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>

    <div class="container">
        <div class="header-action">
            <h1>Certificados digitais</h1>
            <p class="header-subtitle">Precisa de um certificado na sua máquina? Peça aqui, deste computador. O pedido vai para aprovação<?= $approverName !== '' ? ' de <b>' . $h($approverName) . '</b>' : '' ?> e, aprovado, é instalado sozinho nele.</p>
        </div>

        <?php foreach ($messages as $type => $list): foreach ((array) $list as $m): ?>
            <div class="flash <?= (int) $type === ERROR ? 'is-error' : '' ?>"><?= $m ?></div>
        <?php endforeach; endforeach; ?>

        <?php if (!$enabled): ?>
            <div class="card empty">Certificados indisponíveis no momento.</div>
        <?php else: ?>

        <?php if ($isApprover): ?>
            <section class="sec">
                <h2 class="sec-title"><i class="fa-solid fa-user-check" style="color:#8b6cf6"></i> Pedidos para você aprovar <span class="count"><?= count($toDecide) ?></span></h2>
                <div class="card">
                    <?php if ($toDecide === []): ?>
                        <div class="empty">Nenhum pedido aguardando.</div>
                    <?php endif; ?>
                    <?php foreach ($toDecide as $r): ?>
                        <div class="req">
                            <div class="who"><span class="av"><?= $h($r['initials']) ?></span><div><b><?= $h($r['user']) ?></b><small><?= $h($r['sector'] !== '' ? $r['sector'] . ' · ' : '') ?><?= $h($r['date']) ?></small><small><i class="fa-solid fa-desktop"></i> <?= $h($r['computer'] !== '' ? $r['computer'] : 'máquina não identificada') ?></small>
                                <div class="checks"><?php foreach (['ip' => 'IP do agente', 'vpn' => 'VPN'] as $k => $label): $okc = !empty($r['checks'][$k]); ?><span class="<?= $okc ? 'is-ok' : 'is-no' ?>"><i class="fa-solid <?= $okc ? 'fa-check' : 'fa-xmark' ?>"></i> <?= $h($label) ?><?= $k === 'vpn' && $r['vpn_user'] !== '' ? ': ' . $h($r['vpn_user']) : '' ?></span><?php endforeach; ?></div>
                                <?php if (!$r['checks_ok']): ?><small style="color:#a15c07">Não confere: se aprovar, o T.I. instala.</small><?php endif; ?></div></div>
                            <div class="what"><b><?= $h($r['holder']) ?></b><small><?= $h($r['doc']) ?></small><?php if ($r['comment'] !== ''): ?><em>"<?= $h($r['comment']) ?>"</em><?php endif; ?></div>
                            <form method="post" action="<?= $h($self) ?>" class="req-form">
                                <input type="hidden" name="_glpi_csrf_token" value="<?= $h($csrf) ?>">
                                <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                                <input type="text" name="comment" maxlength="500" placeholder="Observação (obrigatória para reprovar)">
                                <button class="btn btn-no" name="decide" value="refuse"><i class="fa-solid fa-xmark"></i> Reprovar</button>
                                <button class="btn btn-ok" name="decide" value="approve"><i class="fa-solid fa-check"></i> Aprovar</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="sec">
            <h2 class="sec-title"><i class="fa-solid fa-certificate" style="color:#4a6cf7"></i> Certificados disponíveis</h2>
            <?php if ($available === []): ?>
                <div class="card empty">Nenhum certificado disponível.</div>
            <?php else: ?>
                <div class="cert-grid">
                    <?php foreach ($available as $c): $last = $lastByCert[$c['id']] ?? null; ?>
                        <div class="card cert">
                            <div class="cert-top">
                                <span class="cert-ic"><i class="fa-solid fa-file-shield"></i></span>
                                <div><div class="cert-name"><?= $h($c['holder']) ?></div><div class="cert-doc"><?= $h($c['doc'] !== '' ? $c['doc'] : $c['issuer']) ?></div></div>
                            </div>
                            <div class="cert-meta">
                                <?php if ($c['type'] !== ''): ?><span class="chip"><i class="fa-solid fa-tag"></i> <?= $h($c['type']) ?></span><?php endif; ?>
                                <span class="chip"><i class="fa-regular fa-calendar"></i> Válido até <?= $h($c['valid_to']) ?></span>
                                <span class="pill is-<?= $h($c['status']['tone']) ?>"><?= $h($c['status']['label']) ?></span>
                            </div>
                            <div class="cert-inst"><?= $instPill((int) $c['id']) ?></div>
                            <?php if ($last !== null && $last['status'] === 'pending'): ?>
                                <div class="cert-state"><span><i class="fa-regular fa-clock"></i> Pedido enviado em <?= $h($last['date']) ?></span></div>
                                <?= $block($last) ?>
                            <?php else: ?>
                                <?php if ($last !== null && $last['status'] === 'approved'): ?>
                                    <div class="cert-state"><span>Aprovado em <?= $h($last['decided_at']) ?><?= $last['computer'] !== '' ? ' · ' . $h($last['computer']) : '' ?></span></div>
                                    <?= $block($last) ?>
                                <?php endif; ?>
                                <form method="post" action="<?= $h($self) ?>" class="req-form">
                                    <input type="hidden" name="_glpi_csrf_token" value="<?= $h($csrf) ?>">
                                    <input type="hidden" name="certificates_id" value="<?= (int) $c['id'] ?>">
                                    <input type="text" name="comment" maxlength="500" placeholder="Para que você precisa? (opcional)">
                                    <button class="btn btn-primary" name="request_cert" value="1"><i class="fa-solid fa-paper-plane"></i> <?= $last !== null && $last['status'] === 'approved' ? 'Pedir para instalar de novo' : 'Pedir para instalar' ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($mine !== []): ?>
            <section class="sec">
                <h2 class="sec-title"><i class="fa-regular fa-rectangle-list" style="color:#2fb67c"></i> Meus pedidos</h2>
                <div class="card">
                    <?php foreach ($mine as $r): ?>
                        <div class="mine-row">
                            <div><b><?= $h($r['holder']) ?></b>
                                <small>Pedido em <?= $h($r['date']) ?><?= $r['computer'] !== '' ? ' · ' . $h($r['computer']) : '' ?><?php if ($r['status'] !== 'pending'): ?> · <?= $h($r['decided_by']) ?> em <?= $h($r['decided_at']) ?><?php endif; ?><?php if ($r['decision_comment'] !== ''): ?> · "<?= $h($r['decision_comment']) ?>"<?php endif; ?></small></div>
                        </div>
                        <div class="mine-prog"><?= $block($r) ?></div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php endif; ?>
    </div>
    <script>
        (function () {
            // Andamento ao vivo: enquanto algum pedido instala, busca a situacao a cada 10 s
            function tick() {
                if (!document.querySelector('.req-live[data-live="1"]')) { return; }
                fetch(<?= json_encode($self . '?progress=1') ?>, {credentials: 'same-origin'})
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) {
                        if (d && d.html) {
                            document.querySelectorAll('.req-live').forEach(function (el) {
                                var html = d.html[el.getAttribute('data-req')];
                                if (html) { el.outerHTML = html; }
                            });
                            document.querySelectorAll('.inst[data-cert]').forEach(function (el) {
                                var html = d.inst && d.inst[el.getAttribute('data-cert')];
                                if (html) { el.outerHTML = html; }
                            });
                        }
                    })
                    .catch(function () {})
                    .then(function () { setTimeout(tick, 10000); });
            }
            setTimeout(tick, 10000);
        })();
    </script>
</body>
</html>
