<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';

use GlpiPlugin\Ativacentral\Onboarding;
use GlpiPlugin\Ativacentral\PrinterRequest;

// Impressoras (card da Visao Geral): formulario guiado que vira chamado
// Infraestrutura > Impressoras com tudo que o T.I. precisa saber.
$ctx = painel_user_context('/front/central.php');
global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$self = $root . '/plugins/painel/front/printer.php';
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$enabled = class_exists(PrinterRequest::class) && Plugin::isPluginActive('ativacentral');

$old = [];
$error = '';
if ($enabled && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $old = $_POST;
    try {
        $id = PrinterRequest::create($_POST, $_FILES['files'] ?? [], (int) $ctx['uid']);
        Session::addMessageAfterRedirect(htmlescape('Chamado #' . \GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . ' aberto. O T.I. já foi avisado.'));
        Html::redirect($root . '/front/ticket.form.php?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
$locations = $enabled ? Onboarding::options()['locations'] : [];
$printers = $enabled ? PrinterRequest::printers() : [];
$csrf = Session::getNewCSRFToken();
$v = static fn (string $k, string $def = ''): string => (string) ($old[$k] ?? $def);
$myLoc = $enabled ? PrinterRequest::userLocation((int) $ctx['uid']) : 0;
$seg = static function (string $name, array $choices, string $value) use ($h): string {
    $out = '<div class="seg">';
    foreach ($choices as $val => $label) {
        $out .= '<label><input type="radio" name="' . $h($name) . '" value="' . $h($val) . '"' . ($value === (string) $val ? ' checked' : '') . '><span>' . $h($label) . '</span></label>';
    }
    return $out . '</div>';
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Impressoras - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container { max-width: 880px; }
        .back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; color: #6b7280; font-size: 13px; font-weight: 600; }
        .sec { margin-bottom: 16px; padding: 22px 24px; }
        .sec h2 { display: flex; align-items: center; gap: 9px; margin-bottom: 16px; color: #1A1F36; font-size: 15px; font-weight: 800; }
        .sec h2 span { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 8px; background: #eaf1f9; color: #0b457e; font-size: 13px; }
        .row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        .f label { display: block; margin-bottom: 6px; color: #374151; font-size: 12.5px; font-weight: 700; }
        .f label b { color: #dc2626; }
        .in { width: 100%; height: 40px; padding: 0 12px; border: 1px solid #E5E7EB; border-radius: 8px; background: #F3F4F6; color: #374151; font-size: 13.5px; outline: none; }
        .in:focus { border-color: #0b457e; background: #fff; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        textarea.in { height: 100px; padding: 10px 12px; resize: vertical; }
        .probs { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 10px; }
        .probs label { cursor: pointer; }
        .probs input { position: absolute; opacity: 0; pointer-events: none; }
        .probs .pc { display: flex; gap: 11px; height: 100%; padding: 13px 14px; border: 1px solid #E5E7EB; border-radius: 12px; background: #fff; transition: .15s; }
        .probs .pc i { display: grid; place-items: center; flex: none; width: 34px; height: 34px; border-radius: 9px; background: #f3f4f6; color: #4b5563; font-size: 15px; }
        .probs .pc b { display: block; color: #1A1F36; font-size: 13.5px; }
        .probs .pc small { display: block; margin-top: 2px; color: #6b7280; font-size: 11.5px; line-height: 1.35; }
        .probs label:hover .pc { border-color: #c7d6e8; }
        .probs input:checked + .pc { border-color: #0b457e; background: #f4f8fc; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        .probs input:checked + .pc i { background: #0b457e; color: #fff; }
        .q { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 10px 12px; padding: 11px 0; border-top: 1px solid #f1f2f5; color: #1A1F36; font-size: 13.5px; font-weight: 600; }
        .q.first, .q:first-child { border-top: 0; }
        .q .more { grid-column: 1 / -1; }
        .q .more .in { background: #fff; }
        .seg { display: inline-flex; overflow: hidden; border: 1px solid #E5E7EB; border-radius: 9px; }
        .seg label { margin: 0; cursor: pointer; }
        .seg input { position: absolute; opacity: 0; pointer-events: none; }
        .seg span { display: block; padding: 7px 14px; border-left: 1px solid #E5E7EB; color: #6b7280; font-size: 12.5px; font-weight: 700; }
        .seg label:first-child span { border-left: 0; }
        .seg input:checked + span { background: #0b457e; color: #fff; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .chips label { cursor: pointer; }
        .chips input { position: absolute; opacity: 0; pointer-events: none; }
        .chips span { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border: 1px solid #E5E7EB; border-radius: 999px; color: #4b5563; font-size: 12.5px; font-weight: 700; }
        .chips span em { width: 10px; height: 10px; border-radius: 50%; }
        .chips input:checked + span { border-color: #0b457e; background: #eaf1f9; color: #0b457e; }
        .info { margin-top: 8px; color: #6b7280; font-size: 12px; }
        .drop { display: flex; align-items: center; justify-content: center; gap: 10px; padding: 16px; border: 1.5px dashed #cbd5e1; border-radius: 10px; color: #6b7280; font-size: 13px; font-weight: 600; cursor: pointer; }
        .drop:hover, .drop.on { border-color: #0b457e; background: #f4f8fc; color: #0b457e; }
        .files { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .files span { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 8px; background: #f3f4f6; color: #374151; font-size: 12.5px; }
        .files span i.x { color: #dc2626; cursor: pointer; }
        .subj { margin-bottom: 16px; padding: 10px 14px; border: 1px dashed rgba(11,69,126,.4); border-radius: 10px; background: rgba(11,69,126,.05); font-size: 13px; }
        .subj small { display: block; margin-bottom: 3px; color: #6b7280; font-size: 11px; font-weight: 700; }
        .submit { width: 100%; padding: 14px; border: 0; border-radius: 10px; background: #0b457e; color: #fff; font-size: 15px; font-weight: 800; cursor: pointer; }
        .submit:hover { background: #08335e; }
        [hidden] { display: none !important; }
        @media (max-width: 800px) { .row { grid-template-columns: 1fr; } .q { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container">
        <a class="back" href="<?= $h($root) ?>/plugins/painel/front/overview.php"><i class="fa-solid fa-arrow-left"></i> Visão Geral</a>
        <div class="header-action">
            <h1>Impressoras</h1>
            <p class="header-subtitle">Conte o que está acontecendo e o chamado chega ao T.I. em Infraestrutura › Impressoras.</p>
        </div>
        <?php if (!$enabled): ?>
            <div class="flash is-error">Formulário indisponível (plugin Ativa Central desativado).</div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="flash is-error"><?= $h($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= $h($self) ?>" id="prt" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="_glpi_csrf_token" value="<?= $h($csrf) ?>">

            <section class="card sec">
                <h2><span>1</span>O que está acontecendo? <b style="color:#dc2626">*</b></h2>
                <div class="probs">
                    <?php foreach (PrinterRequest::PROBLEMS as $key => [$name, $icon, , $tip]): ?>
                        <label><input type="radio" name="problem" value="<?= $h($key) ?>" required <?= $v('problem') === $key ? 'checked' : '' ?>>
                            <span class="pc"><i class="<?= $h($icon) ?>"></i><span><b><?= $h($name) ?></b><small><?= $h($tip) ?></small></span></span></label>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="card sec">
                <h2><span>2</span>Qual impressora?</h2>
                <div class="row">
                    <div class="f"><label>Unidade <b>*</b></label>
                        <select class="in" name="location" id="f-loc" required>
                            <option value="">Selecione</option>
                            <?php $selLoc = (int) $v('location', (string) $myLoc); foreach ($locations as $id => $name): ?><option value="<?= (int) $id ?>" <?= $selLoc === $id ? 'selected' : '' ?>><?= $h($name) ?></option><?php endforeach; ?>
                        </select></div>
                    <div class="f"><label>Impressora <b>*</b></label>
                        <select class="in" name="printer" id="f-printer">
                            <option value="">Selecione</option>
                            <?php foreach ($printers as $id => $p): ?><option value="<?= (int) $id ?>" data-loc="<?= (int) $p['loc'] ?>" data-name="<?= $h($p['name']) ?>" <?= (int) $v('printer') === $id ? 'selected' : '' ?>><?= $h(PrinterRequest::label($p)) ?></option><?php endforeach; ?>
                            <option value="0" <?= $v('printer') === '0' ? 'selected' : '' ?>>Não sei / não está na lista</option>
                        </select></div>
                </div>
                <div class="f" id="where-box" hidden><label>Onde ela fica? <b>*</b></label><input class="in" name="where" id="f-where" maxlength="200" placeholder="Ex.: sala do Financeiro, ao lado da recepção" value="<?= $h($v('where')) ?>"></div>
                <p class="info" id="loc-info" hidden><i class="fa-solid fa-circle-info"></i> Mostrando só as impressoras desta unidade.</p>
            </section>

            <section class="card sec" id="det" hidden>
                <h2><span>3</span>Detalhes</h2>
                <div data-for="toner">
                    <div class="q first">Quais cores?
                        <div class="chips">
                            <?php $cols = (array) ($old['colors'] ?? []); $dot = ['Preto' => '#111827', 'Ciano' => '#06b6d4', 'Magenta' => '#db2777', 'Amarelo' => '#facc15'];
                            foreach (PrinterRequest::COLORS as $c): ?>
                                <label><input type="checkbox" name="colors[]" value="<?= $h($c) ?>" <?= in_array($c, $cols, true) ? 'checked' : '' ?>><span><em style="background:<?= $dot[$c] ?>"></em><?= $h($c) ?></span></label>
                            <?php endforeach; ?>
                        </div></div>
                    <div class="q">Ainda está imprimindo?<?= $seg('still_prints', PrinterRequest::YN, $v('still_prints', 'yes')) ?></div>
                </div>
                <div data-for="jam">
                    <div class="q first">Já tentou retirar o papel?<?= $seg('tried_jam', PrinterRequest::YN, $v('tried_jam', 'no')) ?></div>
                </div>
                <div data-for="install">
                    <div class="q first">Nome do computador
                        <div class="more"><input class="in" name="computer" maxlength="100" placeholder="Etiqueta do patrimônio ou nome que aparece no Windows" value="<?= $h($v('computer')) ?>"></div></div>
                    <div class="q">Precisa do scanner também?<?= $seg('need_scan', PrinterRequest::YN, $v('need_scan', 'no')) ?></div>
                </div>
                <div data-for="noprint quality scanner other">
                    <div class="q first">Aparece alguma mensagem na tela ou no painel da impressora?
                        <div class="more"><input class="in" name="error_msg" maxlength="300" placeholder="Copie a mensagem, se tiver" value="<?= $h($v('error_msg')) ?>"></div></div>
                    <div class="q">Outras pessoas também têm o problema?<?= $seg('others', PrinterRequest::YNU, $v('others', 'unknown')) ?></div>
                </div>
                <div class="q">Está parando o seu trabalho?<?= $seg('blocking', PrinterRequest::YN, $v('blocking', 'no')) ?></div>
            </section>

            <section class="card sec">
                <h2><span id="n-desc">4</span>Descrição e fotos</h2>
                <textarea class="in" name="description" id="f-desc" maxlength="3000" placeholder="Conte o que aconteceu (opcional para toner, atolamento e instalação)"><?= $h($v('description')) ?></textarea>
                <label class="drop" id="drop" style="margin-top:12px"><i class="fa-solid fa-camera"></i> Foto da mensagem ou do painel ajuda muito: clique, arraste ou cole aqui
                    <input type="file" name="files[]" id="f-files" multiple accept="image/*,.pdf" hidden></label>
                <div class="files" id="files"></div>
            </section>

            <div class="subj"><small>Assunto do chamado</small><span id="f-subject"></span></div>
            <button type="submit" class="submit" <?= $enabled ? '' : 'disabled' ?>><i class="fa-solid fa-paper-plane"></i> Abrir chamado</button>
        </form>
    </div>
    <script>
    (function () {
        var form = document.getElementById('prt');
        var NAMES = <?= json_encode(array_map(static fn ($p) => $p[0], PrinterRequest::PROBLEMS), JSON_UNESCAPED_UNICODE) ?>;
        var loc = document.getElementById('f-loc'), prt = document.getElementById('f-printer');
        function val(name) { var c = form.querySelector('input[name="' + name + '"]:checked'); return c ? c.value : ''; }
        function filterPrinters() {
            // So as impressoras da unidade; sem nenhuma, mostra todas
            var l = loc.value, any = false;
            Array.prototype.forEach.call(prt.options, function (o) { if (o.dataset.loc && o.dataset.loc === l) { any = true; } });
            Array.prototype.forEach.call(prt.options, function (o) { if (o.dataset.loc) { o.hidden = any && o.dataset.loc !== l; } });
            if (prt.selectedOptions[0] && prt.selectedOptions[0].hidden) { prt.value = ''; }
            document.getElementById('loc-info').hidden = !any;
        }
        function refresh() {
            var p = val('problem');
            document.getElementById('det').hidden = !p;
            document.getElementById('n-desc').textContent = p ? '4' : '3';
            form.querySelectorAll('[data-for]').forEach(function (el) { el.hidden = el.dataset.for.split(' ').indexOf(p) < 0; });
            var none = prt.value === '0';
            document.getElementById('where-box').hidden = !none;
            document.getElementById('f-where').required = none;
            prt.required = true;
            document.getElementById('f-desc').required = p === 'other' || p === 'quality';
            var o = prt.selectedOptions[0], target = o && o.dataset.name ? o.dataset.name : (form.where.value.trim() || (loc.value ? loc.selectedOptions[0].text : '{impressora}'));
            document.getElementById('f-subject').textContent = '[Impressora] ' + (NAMES[p] || '{problema}') + ' – ' + target;
        }
        loc.addEventListener('change', function () { filterPrinters(); refresh(); });
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);
        filterPrinters();
        refresh();

        // Anexos: clicar, arrastar ou colar
        var input = document.getElementById('f-files'), list = document.getElementById('files'), drop = document.getElementById('drop');
        var dt = new DataTransfer();
        function draw() {
            input.files = dt.files;
            list.innerHTML = '';
            Array.prototype.forEach.call(dt.files, function (f, i) {
                var s = document.createElement('span');
                s.innerHTML = '<i class="fa-solid fa-image"></i> ' + f.name.replace(/[<>&]/g, '') + ' <i class="fa-solid fa-xmark x"></i>';
                s.querySelector('.x').onclick = function () { var n = new DataTransfer(); Array.prototype.forEach.call(dt.files, function (g, j) { if (j !== i) { n.items.add(g); } }); dt = n; draw(); };
                list.appendChild(s);
            });
        }
        function add(files) {
            Array.prototype.forEach.call(files, function (f) {
                if (f.type.indexOf('image/') === 0 && f.name === 'image.png') { f = new File([f], 'foto_' + Date.now() + '.png', {type: f.type}); }
                dt.items.add(f);
            });
            draw();
        }
        input.addEventListener('change', function (e) { e.stopPropagation(); var f = Array.prototype.slice.call(input.files); add(f); });
        ['dragover', 'dragenter'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('on'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('on'); }); });
        drop.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) { add(e.dataTransfer.files); } });
        document.addEventListener('paste', function (e) { if (e.clipboardData && e.clipboardData.files.length) { add(e.clipboardData.files); } });
    })();
    </script>
</body>
</html>
