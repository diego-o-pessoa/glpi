<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';

use GlpiPlugin\Ativacentral\Onboarding;

// Onboarding de Colaborador (card da Visao Geral): o DP pede acessos e
// equipamentos; vira chamado Administrativo > Onboarding de Colaborador.
$ctx = painel_user_context('/front/central.php');
global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$self = $root . '/plugins/painel/front/onboarding.php';
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$enabled = class_exists(Onboarding::class) && Plugin::isPluginActive('ativacentral');

$old = [];
$error = '';
if ($enabled && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $old = $_POST;
    try {
        $res = Onboarding::create($_POST, (int) $ctx['uid']);
        $msg = 'Chamado de onboarding #' . $res['id'] . ' aberto.';
        if ($res['purchase'] > 0) {
            $msg .= ' Sem equipamento em estoque: aberto também o chamado de Compras #' . $res['purchase'] . ' (prazo de ' . Onboarding::BUY_DAYS . ' dias úteis).';
        }
        if ($res['late']) {
            $msg .= ' Pedido fora do prazo: será atendido conforme disponibilidade.';
        }
        Session::addMessageAfterRedirect(htmlescape($msg));
        Html::redirect($root . '/front/ticket.form.php?id=' . $res['id']);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
$opts = $enabled ? Onboarding::options() : ['groups' => [], 'locations' => []];
$stock = $enabled ? Onboarding::stock() : ['notebook' => 0, 'desktop' => 0, 'monitor' => 0];
$csrf = Session::getNewCSRFToken();
$v = static fn (string $k, string $def = ''): string => (string) ($old[$k] ?? $def);
// Sim/Nao em botoes (radio)
$seg = static function (string $name, array $choices, string $value) use ($h): string {
    $out = '<div class="seg" data-name="' . $h($name) . '">';
    foreach ($choices as $val => $label) {
        $out .= '<label><input type="radio" name="' . $h($name) . '" value="' . $h($val) . '"' . ($value === (string) $val ? ' checked' : '') . '><span>' . $h($label) . '</span></label>';
    }
    return $out . '</div>';
};
$yn = ['yes' => 'Sim', 'no' => 'Não'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Onboarding de Colaborador - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container { max-width: 880px; }
        .back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; color: #6b7280; font-size: 13px; font-weight: 600; }
        .warn { display: flex; gap: 12px; margin-bottom: 18px; padding: 14px 16px; border: 1px solid #F5D49A; border-radius: 12px; background: #FFF7E6; color: #7A4B00; font-size: 13.5px; line-height: 1.5; }
        .warn i { margin-top: 3px; font-size: 17px; }
        .sec { margin-bottom: 16px; padding: 22px 24px; }
        .sec h2 { display: flex; align-items: center; gap: 9px; margin-bottom: 16px; color: #1A1F36; font-size: 15px; font-weight: 800; }
        .sec h2 span { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 8px; background: #eaf1f9; color: #0b457e; font-size: 13px; }
        .row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        .row3 { grid-template-columns: 1fr 1fr 1fr; }
        .f label { display: block; margin-bottom: 6px; color: #374151; font-size: 12.5px; font-weight: 700; }
        .f label b { color: #dc2626; }
        .in { width: 100%; height: 40px; padding: 0 12px; border: 1px solid #E5E7EB; border-radius: 8px; background: #F3F4F6; color: #374151; font-size: 13.5px; outline: none; }
        .in:focus { border-color: #0b457e; background: #fff; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        textarea.in { height: 90px; padding: 10px 12px; resize: vertical; }
        .hint { margin-top: 5px; color: #b45309; font-size: 12px; font-weight: 600; }
        .prev { margin-top: 4px; padding: 10px 12px; border: 1px dashed rgba(11,69,126,.4); border-radius: 10px; background: rgba(11,69,126,.05); font-size: 13px; }
        .prev small { display: block; margin-bottom: 3px; color: #6b7280; font-size: 11px; font-weight: 700; }
        .q { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 10px 12px; padding: 11px 0; border-top: 1px solid #f1f2f5; color: #1A1F36; font-size: 13.5px; font-weight: 600; }
        .q:first-of-type { border-top: 0; }
        .q .more { grid-column: 1 / -1; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .q .more.one { grid-template-columns: 1fr; }
        .q .more .in { background: #fff; }
        .seg { display: inline-flex; overflow: hidden; border: 1px solid #E5E7EB; border-radius: 9px; }
        .seg label { margin: 0; cursor: pointer; }
        .seg input { position: absolute; opacity: 0; pointer-events: none; }
        .seg span { display: block; padding: 7px 14px; border-left: 1px solid #E5E7EB; color: #6b7280; font-size: 12.5px; font-weight: 700; }
        .seg label:first-child span { border-left: 0; }
        .seg input:checked + span { background: #0b457e; color: #fff; }
        .locked { opacity: .4; pointer-events: none; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .chips label { cursor: pointer; }
        .chips input { position: absolute; opacity: 0; pointer-events: none; }
        .chips span { display: block; padding: 6px 12px; border: 1px solid #E5E7EB; border-radius: 999px; color: #4b5563; font-size: 12.5px; font-weight: 700; }
        .chips input:checked + span { border-color: #0b457e; background: #eaf1f9; color: #0b457e; }
        .note { grid-column: 1 / -1; padding: 10px 12px; border: 1px solid #FECACA; border-radius: 10px; background: #FEF2F2; color: #991B1B; font-size: 12.5px; }
        .note.ok { border-color: #bbf7d0; background: #f0fdf4; color: #166534; }
        .info { margin-top: 8px; color: #6b7280; font-size: 12px; }
        .submit { width: 100%; padding: 14px; border: 0; border-radius: 10px; background: #0b457e; color: #fff; font-size: 15px; font-weight: 800; cursor: pointer; }
        .submit:hover { background: #08335e; }
        [hidden] { display: none !important; }
        @media (max-width: 800px) { .row, .row3, .q .more { grid-template-columns: 1fr; } .q { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container">
        <a class="back" href="<?= $h($root) ?>/plugins/painel/front/overview.php"><i class="fa-solid fa-arrow-left"></i> Visão Geral</a>
        <div class="header-action">
            <h1>Onboarding de Colaborador</h1>
            <p class="header-subtitle">Vira um chamado Administrativo › Onboarding de Colaborador para o T.I.</p>
        </div>
        <?php if (!$enabled): ?>
            <div class="flash is-error">Formulário indisponível (plugin Ativa Central desativado).</div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="flash is-error"><?= $h($error) ?></div>
        <?php endif; ?>

        <div class="warn"><i class="fa-solid fa-triangle-exclamation"></i><div><b>Prazo:</b> para entrada de novos colaboradores são necessários <b>3 dias úteis</b> antes da data de início. Se for necessária compra de equipamento, o prazo é de <b>30 dias úteis</b>. Pedidos fora do prazo serão atendidos conforme disponibilidade.</div></div>

        <form method="post" action="<?= $h($self) ?>" id="onb" autocomplete="off">
            <input type="hidden" name="_glpi_csrf_token" value="<?= $h($csrf) ?>">

            <section class="card sec">
                <h2><span>1</span>Dados do colaborador</h2>
                <div class="row">
                    <div class="f"><label>Nome completo <b>*</b></label><input class="in" name="name" id="f-name" required maxlength="150" value="<?= $h($v('name')) ?>"></div>
                    <div class="f"><label>Matrícula <b>*</b></label><input class="in" name="registration" required maxlength="50" value="<?= $h($v('registration')) ?>"></div>
                </div>
                <div class="row row3">
                    <div class="f"><label>Data de início <b>*</b></label><input class="in" type="date" name="start_date" id="f-date" required value="<?= $h($v('start_date')) ?>"><div class="hint" id="f-date-hint" hidden></div></div>
                    <div class="f"><label>Cargo <b>*</b></label><input class="in" name="role" required maxlength="100" value="<?= $h($v('role')) ?>"></div>
                    <div class="f"><label>Setor <b>*</b></label>
                        <select class="in" name="group" id="f-group" required>
                            <option value="">Selecione</option>
                            <?php foreach ($opts['groups'] as $id => $name): ?><option value="<?= (int) $id ?>" <?= (int) $v('group') === $id ? 'selected' : '' ?>><?= $h($name) ?></option><?php endforeach; ?>
                        </select></div>
                </div>
                <div class="row">
                    <div class="f"><label>Unidade <b>*</b></label>
                        <select class="in" name="location" required>
                            <option value="">Selecione</option>
                            <?php foreach ($opts['locations'] as $id => $name): ?><option value="<?= (int) $id ?>" <?= (int) $v('location') === $id ? 'selected' : '' ?>><?= $h($name) ?></option><?php endforeach; ?>
                        </select></div>
                </div>
                <div class="prev"><small>ASSUNTO DO CHAMADO (automático)</small><span id="f-subject">[Onboarding] …</span></div>
            </section>

            <section class="card sec">
                <h2><span>2</span>Acessos</h2>
                <div class="q">Copiar perfil de acessos de outro usuário?<?= $seg('copy_profile', $yn, $v('copy_profile', 'no')) ?>
                    <div class="more one" data-show="copy_profile=yes"><input class="in" name="copy_from" maxlength="150" placeholder="Nome do usuário que tem os mesmos acessos" value="<?= $h($v('copy_from')) ?>"></div></div>
                <div id="access-list">
                    <div class="q">E-mail corporativo<?= $seg('email', $yn, $v('email', 'yes')) ?></div>
                    <div class="q">Microsoft 365 / Teams<?= $seg('m365', $yn, $v('m365', 'yes')) ?></div>
                    <div class="q">Protheus<?= $seg('protheus', $yn, $v('protheus', 'no')) ?>
                        <div class="more" data-show="protheus=yes"><input class="in" name="protheus_modules" placeholder="Módulos (ex.: 06-Financeiro, 05-Faturamento)" value="<?= $h($v('protheus_modules')) ?>"><input class="in" name="protheus_branches" placeholder="Filiais" value="<?= $h($v('protheus_branches')) ?>"></div></div>
                    <div class="q">CRM<?= $seg('crm', $yn, $v('crm', 'no')) ?>
                        <div class="more one" data-show="crm=yes"><input class="in" name="crm_profile" placeholder="Perfil no CRM" value="<?= $h($v('crm_profile')) ?>"></div></div>
                    <div class="q">Painéis de BI<?= $seg('bi', $yn, $v('bi', 'no')) ?>
                        <div class="more one" data-show="bi=yes"><input class="in" name="bi_panels" placeholder="Quais painéis?" value="<?= $h($v('bi_panels')) ?>"></div></div>
                </div>
                <div class="f" style="margin-top:10px"><label>Outros sistemas</label><input class="in" name="other_systems" maxlength="300" placeholder="Opcional" value="<?= $h($v('other_systems')) ?>"></div>
                <p class="info"><i class="fa-solid fa-circle-info"></i> Copiando o perfil de outro usuário, as opções acima ficam bloqueadas.</p>
            </section>

            <section class="card sec">
                <h2><span>3</span>Equipamentos</h2>
                <div class="q">Já tem computador disponível?<?= $seg('has_pc', ['yes' => 'Sim', 'no' => 'Não, precisa de um'], $v('has_pc', 'yes')) ?>
                    <div class="note" id="pc-note" hidden></div></div>
                <div class="q" id="pc-type">Tipo de computador<?= $seg('pc_type', ['notebook' => 'Notebook', 'desktop' => 'Desktop'], $v('pc_type', 'notebook')) ?></div>
                <div class="q" id="mon-q">Monitor adicional<?= $seg('monitor', ['yes' => 'Sim', 'need' => 'Não, precisa de um'], $v('monitor', 'yes')) ?>
                    <div class="note" id="mon-note" hidden></div></div>
                <div class="q">Periféricos
                    <div class="chips">
                        <?php $per = (array) ($old['peripherals'] ?? []); foreach (Onboarding::PERIPHERALS as $p): ?>
                            <label><input type="checkbox" name="peripherals[]" value="<?= $h($p) ?>" <?= in_array($p, $per, true) ? 'checked' : '' ?>><span><?= $h($p) ?></span></label>
                        <?php endforeach; ?>
                    </div></div>
                <div class="q">Celular corporativo<?= $seg('phone', Onboarding::PHONE, $v('phone', 'no')) ?></div>
                <div class="row" style="margin-top:12px;margin-bottom:0">
                    <div class="f"><label>Impressora a configurar</label><input class="in" name="printer" maxlength="200" placeholder="Opcional" value="<?= $h($v('printer')) ?>"></div>
                    <div class="f"><label>Estação de trabalho / mesa</label><input class="in" name="desk" maxlength="200" placeholder="Opcional" value="<?= $h($v('desk')) ?>"></div>
                </div>
            </section>

            <section class="card sec">
                <h2><span>4</span>Observações</h2>
                <textarea class="in" name="notes" maxlength="3000" placeholder="Algo mais que o T.I. precisa saber?"><?= $h($v('notes')) ?></textarea>
            </section>

            <button type="submit" class="submit" <?= $enabled ? '' : 'disabled' ?>><i class="fa-solid fa-paper-plane"></i> Abrir chamado de onboarding</button>
        </form>
    </div>
    <script>
    (function () {
        var form = document.getElementById('onb');
        var stock = <?= json_encode($stock) ?>;
        var MIN = <?= (int) Onboarding::MIN_DAYS ?>, BUY = <?= (int) Onboarding::BUY_DAYS ?>;
        function val(name) { var c = form.querySelector('input[name="' + name + '"]:checked'); return c ? c.value : ''; }
        // Dias uteis entre hoje e a data (sem contar os dois), igual ao servidor
        function bizDays(iso) {
            var p = iso.split('-'); if (p.length !== 3) { return null; }
            var end = new Date(+p[0], +p[1] - 1, +p[2]);
            var d = new Date(); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() + 1);
            var n = 0;
            while (d < end && n < 400) { var w = d.getDay(); if (w !== 0 && w !== 6) { n++; } d.setDate(d.getDate() + 1); }
            return n;
        }
        function fmt(iso) { var p = iso.split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : ''; }
        function refresh() {
            // Campos que aparecem com "Sim"
            form.querySelectorAll('[data-show]').forEach(function (el) {
                var kv = el.getAttribute('data-show').split('=');
                el.hidden = val(kv[0]) !== kv[1];
            });
            // Copiar perfil bloqueia as opcoes de acesso
            document.getElementById('access-list').classList.toggle('locked', val('copy_profile') === 'yes');
            // Prazo
            var date = form.start_date.value, hint = document.getElementById('f-date-hint');
            var n = date ? bizDays(date) : null;
            hint.hidden = !(n !== null && n < MIN);
            if (!hint.hidden) { hint.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> Faltam ' + n + ' dia' + (n === 1 ? '' : 's') + ' úte' + (n === 1 ? 'il' : 'is') + ': fora do prazo de ' + MIN + ' dias úteis.'; }
            // Computador: com um disponivel, tipo fica bloqueado
            var needPc = val('has_pc') === 'no';
            document.getElementById('pc-type').classList.toggle('locked', !needPc);
            var type = val('pc_type') || 'notebook', pcNote = document.getElementById('pc-note');
            pcNote.hidden = !needPc;
            if (needPc) {
                var has = stock[type] > 0, name = type === 'desktop' ? 'desktop' : 'notebook';
                pcNote.className = 'note' + (has ? ' ok' : '');
                pcNote.innerHTML = has
                    ? '<i class="fa-solid fa-box"></i> Há ' + stock[type] + ' ' + name + (stock[type] > 1 ? 's' : '') + ' em estoque.'
                    : '<i class="fa-solid fa-box-open"></i> Sem ' + name + ' em estoque: será aberto um chamado em <b>Administrativo › Compras</b> e o prazo passa a ser de <b>' + BUY + ' dias úteis</b>.';
            }
            // Ja tem computador: o monitor adicional fica como esta (sem pedir outro)
            var monQ = document.getElementById('mon-q');
            monQ.classList.toggle('locked', !needPc);
            if (!needPc) {
                var monYes = form.querySelector('input[name=monitor][value=yes]');
                if (monYes) { monYes.checked = true; }
            }
            var needMon = val('monitor') === 'need', monNote = document.getElementById('mon-note');
            monNote.hidden = !needMon;
            if (needMon) {
                var hm = stock.monitor > 0;
                monNote.className = 'note' + (hm ? ' ok' : '');
                monNote.innerHTML = hm
                    ? '<i class="fa-solid fa-box"></i> Há ' + stock.monitor + ' monitor' + (stock.monitor > 1 ? 'es' : '') + ' em estoque.'
                    : '<i class="fa-solid fa-box-open"></i> Sem monitor em estoque: será aberto um chamado em <b>Administrativo › Compras</b> (prazo de ' + BUY + ' dias úteis).';
            }
            // Assunto
            var g = form.group.options[form.group.selectedIndex];
            document.getElementById('f-subject').textContent = '[Onboarding] ' + (document.getElementById('f-name').value.trim() || '{nome}') + ' – início ' + (fmt(date) || '{data}') + ' – ' + (g && g.value ? g.text : '{setor}');
        }
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);
        refresh();
    })();
    </script>
</body>
</html>
