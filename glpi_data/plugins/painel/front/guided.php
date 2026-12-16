<?php
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}

require_once __DIR__ . '/_common.php';

use GlpiPlugin\Ativacentral\GuidedForms;

// Abertura guiada (cards da Visao Geral): formulario da subcategoria definido
// em GuidedForms::FORMS; vira chamado ja organizado. ?f=<chave>
$ctx = painel_user_context('/front/central.php');
global $CFG_GLPI;
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$enabled = class_exists(GuidedForms::class) && Plugin::isPluginActive('ativacentral');
$slug = (string) ($_GET['f'] ?? '');
$form = $enabled ? GuidedForms::form($slug) : null;
if ($form === null) {
    Html::redirect($root . '/plugins/painel/front/overview.php');
}
$self = $root . '/plugins/painel/front/guided.php?f=' . rawurlencode($slug);

$old = [];
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $old = $_POST;
    try {
        $id = GuidedForms::create($slug, $_POST, $_FILES['files'] ?? [], (int) $ctx['uid']);
        $kind = (string) GuidedForms::rule($form['kind'], $_POST);
        $early = class_exists(\GlpiPlugin\Ativacentral\OpenApproval::class) && \GlpiPlugin\Ativacentral\OpenApproval::has($id);
        Session::addMessageAfterRedirect(htmlescape(match (true) {
            $kind === 'improvement' => 'Melhoria #' . $id . ' enviada para análise do gestor.',
            !empty($form['signature_request']) => 'Chamado #' . \GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . ' aberto e enviado para a aprovação do T.I. Aprovado, a assinatura é atualizada sozinha.',
            $early                  => 'Chamado #' . \GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . ' aberto e enviado para a aprovação do gestor do módulo. Depois de aprovado, segue para o T.I.',
            default                 => 'Chamado #' . \GlpiPlugin\Ativacentral\TicketNumbers::of((int) $id) . ' aberto. O T.I. já foi avisado.',
        }));
        Html::redirect($root . '/front/ticket.form.php?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
$csrf = Session::getNewCSRFToken();
// 'prefill' => 'email': o e-mail do usuario ja vem preenchido
$myEmail = '';
try {
    $myEmail = (string) UserEmail::getDefaultForUser((int) $ctx['uid']);
} catch (\Throwable $e) {
    $myEmail = '';
}
// 'prefill' => 'computer'|'phone': patrimonio do cadastro do usuario
$assets = [];
$v = static function (string $k, array $f) use ($old, $myEmail, $ctx, &$assets): string {
    $kind = (string) ($f['prefill'] ?? '');
    if (in_array($kind, ['computer', 'phone'], true) && !isset($assets[$kind])) {
        $assets[$kind] = GuidedForms::assetOf((int) $ctx['uid'], $kind);
    }
    if ($kind === 'branch' && !isset($assets['branch'])) {
        $assets['branch'] = GuidedForms::branchOf((int) $ctx['uid']);
    }
    $pre = $kind === 'email' ? $myEmail : ($assets[$kind] ?? '');
    return (string) ($old[$k] ?? ($f['default'] ?? $pre));
};

// Configuracao para o navegador (regras iguais as do servidor)
$jsFields = [];
foreach ($form['fields'] as $key => $f) {
    $jsFields[$key] = [
        'type' => $f['type'], 'label' => $f['label'] ?? '', 'required' => !empty($f['required']),
        'show' => $f['show'] ?? null, 'hide' => $f['hide'] ?? null, 'req_if' => $f['req_if'] ?? null,
        'options' => in_array($f['type'], ['select', 'choice', 'seg'], true) ? GuidedForms::options($f) : null,
    ];
}
$js = [
    'fields' => $jsFields, 'kind' => $form['kind'], 'prio' => $form['prio'],
    'prios' => GuidedForms::PRIORITIES,
];
// {ti_phone} no aviso = telefone/ramal do T.I. (Configurar > Plugins > Ativa Central)
$tiPhone = '';
try {
    $tiPhone = trim((string) (\Config::getConfigurationValues('plugin:ativacentral', ['ti_phone'])['ti_phone'] ?? ''));
} catch (\Throwable $e) {
    $tiPhone = '';
}
$noticeText = str_replace('{ti_phone}', $tiPhone !== '' ? ' (' . $tiPhone . ')' : '', (string) ($form['notice'][1] ?? ''));
$icons = ['Protheus' => 'fa-solid fa-cubes', 'Dados / BI' => 'fa-solid fa-chart-pie', 'Software Diversos' => 'fa-solid fa-laptop-code', 'Infraestrutura' => 'fa-solid fa-server', 'Administrativo' => 'fa-solid fa-briefcase'];

$renderField = static function (string $key, array $f) use ($h, $v, $ctx): string {
    $req = !empty($f['required']) ? ' <b>*</b>' : '';
    $out = '<div class="fld' . (!empty($f['half']) ? ' half' : '') . '" data-key="' . $h($key) . '">';
    $label = '<label class="lb">' . $h($f['label'] ?? '') . '<b class="rq"' . (!empty($f['required']) ? '' : ' hidden') . '>*</b></label>';
    $val = $v($key, $f);
    switch ($f['type']) {
        case 'text':
            $out .= $label . '<input class="in" name="' . $h($key) . '" maxlength="250" placeholder="' . $h($f['placeholder'] ?? '') . '" value="' . $h($val) . '">'
                . (isset($f['hint']) ? '<div class="hint">' . $h($f['hint']) . '</div>' : '');
            break;
        case 'note':
            // Aviso que aparece conforme as respostas (nao vai para o chamado)
            $out .= '<div class="notice ' . $h($f['tone'] ?? 'info') . '" style="margin:0"><i class="fa-solid ' . (($f['tone'] ?? '') === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-info') . '"></i><div>' . $h($f['text']) . '</div></div>';
            break;
        case 'textarea':
            $out .= $label . '<textarea class="in" name="' . $h($key) . '" maxlength="5000" placeholder="' . $h($f['placeholder'] ?? '') . '">' . $h($val) . '</textarea>';
            break;
        case 'number':
            $out .= $label . '<input class="in" type="number" min="1" step="1" name="' . $h($key) . '" placeholder="' . $h($f['placeholder'] ?? '') . '" value="' . $h($val) . '">'
                . (isset($f['hint']) ? '<div class="hint">' . $h($f['hint']) . '</div>' : '');
            break;
        case 'date':
            $out .= $label . '<input class="in" type="date" name="' . $h($key) . '" value="' . $h($val) . '" style="max-width:220px">';
            break;
        case 'select':
            // Filial: botoes, escolhe uma so
            if (($f['source'] ?? '') === 'branches' && !isset($f['filter_by'])) {
                $out .= $label . '<div class="chips">';
                foreach (GuidedForms::options($f) as $ov => $ol) {
                    $out .= '<label><input type="radio" name="' . $h($key) . '" value="' . $h($ov) . '"' . ((string) $ov === $val ? ' checked' : '') . '><span>' . $h($ol) . '</span></label>';
                }
                $out .= '</div>';
                break;
            }
            // data-rank = filial da opcao (lista filtrada por outra, 'filter_by')
            $ranks = GuidedForms::optionRanks($f);
            $byField = isset($f['filter_by']) && $f['filter_by'] !== 'user';
            // 'filter_by' => 'user': so as opcoes da filial do usuario (e as sem filial)
            $myRank = ($f['filter_by'] ?? '') === 'user' ? GuidedForms::userRank((int) $ctx['uid']) : 100;
            $out .= $label . '<select class="in" name="' . $h($key) . '"' . ($byField ? ' data-filter="' . $h($f['filter_by']) . '"' : '') . '><option value="">Selecione</option>';
            // Com opcoes da filial do usuario, as sem filial tambem saem (sobra "Outra")
            $hideUnknown = $myRank !== 100 && in_array($myRank, $ranks, true);
            foreach (GuidedForms::options($f) as $ov => $ol) {
                $or = $ranks[(string) $ov] ?? 100;
                $isOther = isset($f['other']) && (string) $ov === 'other';
                if ($myRank !== 100 && !$isOther && $or !== $myRank && ($or !== 100 || $hideUnknown) && (string) $ov !== $val) {
                    continue;
                }
                $rk = isset($ranks[(string) $ov]) ? ' data-rank="' . (int) $ranks[(string) $ov] . '"' : '';
                $out .= '<option value="' . $h($ov) . '"' . $rk . ((string) $ov === $val ? ' selected' : '') . '>' . $h($ol) . '</option>';
            }
            $out .= '</select>';
            break;
        case 'people_roles':
            // Uma linha por pessoa com o cargo novo; as pessoas entram pela busca
            $people = [];
            foreach (GuidedForms::options($f) as $pid => $pname) {
                $people[] = [(int) $pid, (string) $pname];
            }
            $old = [];
            foreach ((array) ($_POST[$key] ?? []) as $pid => $prole) {
                $old[(string) (int) $pid] = (string) $prole;
            }
            $out .= $label . '<div class="pr" data-pr="' . $h($key) . '" data-people="' . $h(json_encode($people, JSON_UNESCAPED_UNICODE)) . '" data-old="' . $h(json_encode((object) $old, JSON_UNESCAPED_UNICODE)) . '">'
                . '<div class="pr-find"><i class="fa-solid fa-magnifying-glass"></i><input class="in" type="search" placeholder="Digite o nome da pessoa para adicionar…" data-pr-q autocomplete="off"><div class="pr-sug" data-pr-sug hidden></div></div>'
                . '<div class="pr-all" data-pr-all hidden><span>Mesmo cargo para todas:</span><input class="in" type="text" maxlength="80" placeholder="Ex.: Analista Financeiro" data-pr-allv><button type="button" class="pr-btn" data-pr-apply>Aplicar</button></div>'
                . '<div class="pr-table" data-pr-table hidden><div class="pr-head"><span>Pessoa</span><span>Novo cargo</span><span></span></div><div data-pr-rows></div></div>'
                . '<div class="pr-empty" data-pr-empty><i class="fa-solid fa-user-plus"></i> Nenhuma pessoa adicionada. Busque pelo nome acima: cada pessoa entra numa linha com o cargo novo dela.</div>'
                . '</div>';
            break;
        case 'multi':
            $sel = array_map('strval', (array) ($_POST[$key] ?? []));
            if (!empty($f['search'])) {
                // Lista grande (pessoas): busca + lista que rola + escolhidas em cima
                $out .= $label . '<div class="ms" data-ms><div class="ms-sel" data-ms-sel><span class="ms-none">Ninguém escolhido</span></div>'
                    . '<input class="in ms-q" type="search" placeholder="Buscar pelo nome…" data-ms-q>'
                    . '<div class="ms-list">';
                foreach (GuidedForms::options($f) as $ov => $ol) {
                    $out .= '<label data-n="' . $h(mb_strtolower((string) $ol)) . '"><input type="checkbox" name="' . $h($key) . '[]" value="' . $h($ov) . '"' . (in_array((string) $ov, $sel, true) ? ' checked' : '') . '><span>' . $h($ol) . '</span></label>';
                }
                $out .= '</div></div>' . (isset($f['hint']) ? '<div class="hint">' . $h($f['hint']) . '</div>' : '');
                break;
            }
            $out .= $label . '<div class="chips">';
            foreach (GuidedForms::options($f) as $ov => $ol) {
                $out .= '<label><input type="checkbox" name="' . $h($key) . '[]" value="' . $h($ov) . '"' . (in_array((string) $ov, $sel, true) ? ' checked' : '') . '><span>' . $h($ol) . '</span></label>';
            }
            $out .= '</div>';
            break;
        case 'choice':
            $out .= $label . '<div class="opts">';
            foreach ($f['options'] as $ov => [$ol, $oi]) {
                $out .= '<label><input type="radio" name="' . $h($key) . '" value="' . $h($ov) . '"' . ((string) $ov === $val ? ' checked' : '') . '><span class="oc"><i class="' . $h($oi) . '"></i><b>' . str_replace('/', '/<wbr>', $h($ol)) . '</b></span></label>';
            }
            $out .= '</div>';
            break;
        case 'seg':
            $out .= '<div class="q">' . $h($f['label']) . '<div class="seg">';
            foreach ($f['options'] as $ov => $ol) {
                $out .= '<label><input type="radio" name="' . $h($key) . '" value="' . $h($ov) . '"' . ((string) $ov === $val ? ' checked' : '') . '><span>' . $h($ol) . '</span></label>';
            }
            $out .= '</div></div>';
            break;
        case 'priority':
            // Prioridade definida pela regra: so mostra
            $out .= $label . '<div class="prio"><span class="pval" id="prio-val"></span><span class="prio-help" id="prio-txt"></span></div>';
            break;
        case 'files':
            $out .= $label . '<label class="drop"><i class="fa-solid fa-camera"></i> ' . $h($f['hint'] ?? 'Clique, arraste ou cole aqui') . ' <span>Clique, arraste ou cole aqui</span>'
                . '<input type="file" name="files[]" id="f-files" multiple hidden></label><div class="files" id="files"></div>';
            break;
    }
    return $out . '</div>';
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($form['sub']) ?> - <?= $h($form['cat']) ?> - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .container { max-width: 880px; }
        .back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; color: #6b7280; font-size: 13px; font-weight: 600; }
        .crumb { display: inline-flex; align-items: center; gap: 7px; margin-bottom: 6px; color: #0b457e; font-size: 12px; font-weight: 800; letter-spacing: .02em; text-transform: uppercase; }
        .notice { display: flex; gap: 12px; margin-bottom: 18px; padding: 14px 16px; border: 1px solid #F5D49A; border-radius: 12px; background: #FFF7E6; color: #7A4B00; font-size: 13.5px; line-height: 1.5; }
        .notice.info { border-color: #c7d6e8; background: #f4f8fc; color: #0b3a68; }
        .notice i { margin-top: 3px; font-size: 17px; }
        .sec { margin-bottom: 16px; padding: 22px 24px; }
        .grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 16px 14px; }
        .fld { grid-column: 1 / -1; }
        .fld.half { grid-column: span 3; }
        .lb { display: block; margin-bottom: 6px; color: #374151; font-size: 12.5px; font-weight: 700; }
        .lb .rq { margin-left: 3px; color: #dc2626; }
        .hint { margin-top: 5px; color: #6b7280; font-size: 12px; }
        .in { width: 100%; height: 40px; padding: 0 12px; border: 1px solid #E5E7EB; border-radius: 8px; background: #F3F4F6; color: #374151; font-size: 13.5px; outline: none; }
        .in:focus { border-color: #0b457e; background: #fff; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        textarea.in { height: 92px; padding: 10px 12px; resize: vertical; }
        .opts { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); grid-auto-rows: 1fr; gap: 10px; }
        .opts label { display: flex; min-width: 0; }
        .opts .oc { width: 100%; }
        .opts label { cursor: pointer; }
        .opts input { position: absolute; opacity: 0; pointer-events: none; }
        .opts .oc { display: flex; flex-direction: column; align-items: flex-start; gap: 9px; height: 100%; padding: 13px 14px; border: 1px solid #E5E7EB; border-radius: 12px; background: #fff; transition: .15s; }
        .opts .oc i { display: grid; place-items: center; width: 32px; height: 32px; border-radius: 9px; background: #f3f4f6; color: #4b5563; font-size: 14px; }
        .opts .oc b { color: #1A1F36; font-size: 13px; line-height: 1.3; overflow-wrap: break-word; }
        .opts label:hover .oc { border-color: #c7d6e8; }
        .opts input:checked + .oc { border-color: #0b457e; background: #f4f8fc; box-shadow: 0 0 0 3px rgba(11,69,126,.1); }
        .opts input:checked + .oc i { background: #0b457e; color: #fff; }
        .q { display: flex; align-items: center; justify-content: space-between; gap: 12px; color: #1A1F36; font-size: 13.5px; font-weight: 600; }
        .seg { display: inline-flex; overflow: hidden; border: 1px solid #E5E7EB; border-radius: 9px; }
        .seg label { margin: 0; cursor: pointer; }
        .seg input { position: absolute; opacity: 0; pointer-events: none; }
        .seg span { display: block; padding: 7px 14px; border-left: 1px solid #E5E7EB; color: #6b7280; font-size: 12.5px; font-weight: 700; }
        .seg label:first-child span { border-left: 0; }
        .seg input:checked + span { background: #0b457e; color: #fff; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .chips label { cursor: pointer; }
        .chips input { position: absolute; opacity: 0; pointer-events: none; }
        .chips span { display: block; padding: 6px 12px; border: 1px solid #E5E7EB; border-radius: 999px; color: #4b5563; font-size: 12.5px; font-weight: 700; }
        .chips input:checked + span { border-color: #0b457e; background: #eaf1f9; color: #0b457e; }
        .ms { border: 1px solid #E5E7EB; border-radius: 10px; padding: 10px; background: #fff; }
        .ms-sel { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
        .ms-sel .ms-none { color: #9ca3af; font-size: 12.5px; }
        .ms-sel button { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border: 0; border-radius: 999px; background: #eaf1f9; color: #0b457e; font-size: 12.5px; font-weight: 700; cursor: pointer; }
        .ms-list { max-height: 220px; overflow: auto; margin-top: 8px; display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 2px 10px; }
        .ms-list label { display: flex; align-items: center; gap: 8px; padding: 6px 8px; border-radius: 7px; color: #374151; font-size: 13px; cursor: pointer; }
        .ms-list label:hover { background: #f4f8fc; }
        .ms-list input { accent-color: #0b457e; }
        .pr { border: 1px solid #E5E7EB; border-radius: 12px; background: #fff; }
        .pr-find { position: relative; padding: 12px; border-bottom: 1px solid #f0f1f4; }
        .pr-find > i { position: absolute; left: 25px; top: 25px; color: #9ca3af; font-size: 13px; }
        .pr-find .in { padding-left: 36px; }
        .pr-sug { position: absolute; left: 12px; right: 12px; top: 54px; z-index: 20; max-height: 260px; overflow: auto; background: #fff; border: 1px solid #E5E7EB; border-radius: 10px; box-shadow: 0 10px 24px rgba(16,24,40,.12); padding: 4px; }
        .pr-sug button { display: flex; align-items: center; gap: 10px; width: 100%; padding: 8px 10px; border: 0; border-radius: 7px; background: none; color: #1f2937; font-size: 13.5px; text-align: left; cursor: pointer; }
        .pr-sug button:hover, .pr-sug button.on { background: #eaf1f9; color: #0b457e; }
        .pr-sug .av, .pr-row .av { flex: none; display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: #0b457e; color: #fff; font-size: 11.5px; font-weight: 800; }
        .pr-sug .none { padding: 10px; color: #6b7280; font-size: 13px; }
        .pr-all { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-bottom: 1px solid #f0f1f4; background: #f9fafb; font-size: 12.5px; font-weight: 700; color: #4b5563; }
        .pr-all .in { flex: 1; height: 36px; }
        .pr-btn { flex: none; height: 36px; padding: 0 14px; border: 1px solid #0b457e; border-radius: 8px; background: #fff; color: #0b457e; font-size: 12.5px; font-weight: 800; cursor: pointer; }
        .pr-btn:hover { background: #0b457e; color: #fff; }
        .pr-head, .pr-row { display: grid; grid-template-columns: minmax(180px, 1fr) minmax(200px, 1.2fr) 36px; gap: 12px; align-items: center; padding: 8px 12px; }
        .pr-head { color: #6b7280; font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .03em; }
        .pr-row { border-top: 1px solid #f0f1f4; }
        .pr-row .who { display: flex; align-items: center; gap: 10px; min-width: 0; font-size: 13.5px; font-weight: 600; color: #1f2937; }
        .pr-row .who span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pr-row .in { height: 36px; }
        .pr-row .in.bad { border-color: #dc2626; background: #fef2f2; }
        .pr-row .x { width: 32px; height: 32px; border: 0; border-radius: 8px; background: none; color: #9ca3af; cursor: pointer; }
        .pr-row .x:hover { background: #fee2e2; color: #dc2626; }
        .pr-empty { padding: 18px 14px; color: #6b7280; font-size: 13px; text-align: center; }
        .pr-empty i { margin-right: 6px; color: #9ca3af; }
        @media (max-width: 800px) { .pr-head { display: none; } .pr-row { grid-template-columns: 1fr 36px; } .pr-row .in { grid-column: 1 / 2; } .pr-all { flex-wrap: wrap; } }
        .prio { display: flex; align-items: center; gap: 12px; }
        .pval { flex: none; padding: 6px 14px; border-radius: 999px; font-size: 12.5px; font-weight: 800; background: #eaf1f9; color: #0b457e; }
        .pval.p5 { background: #fee2e2; color: #991b1b; } .pval.p4 { background: #ffedd5; color: #9a3412; } .pval.p2 { background: #f3f4f6; color: #4b5563; }
        .prio-help { color: #4b5563; font-size: 12.5px; line-height: 1.4; }
        .drop { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 6px 10px; padding: 16px; border: 1.5px dashed #cbd5e1; border-radius: 10px; color: #6b7280; font-size: 13px; font-weight: 600; cursor: pointer; }
        .drop span { color: #9ca3af; font-weight: 500; }
        .drop:hover, .drop.on { border-color: #0b457e; background: #f4f8fc; color: #0b457e; }
        .drop.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .files { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .files span { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 8px; background: #f3f4f6; color: #374151; font-size: 12.5px; }
        .files span i.x { color: #dc2626; cursor: pointer; }
        .submit { width: 100%; padding: 14px; border: 0; border-radius: 10px; background: #0b457e; color: #fff; font-size: 15px; font-weight: 800; cursor: pointer; }
        .submit:hover { background: #08335e; }
        [hidden] { display: none !important; }
        @media (max-width: 800px) { .grid { grid-template-columns: 1fr; } .fld { grid-column: 1 / -1 !important; } .prio { flex-direction: column; align-items: flex-start; } }
    </style>
</head>
<body>
    <?php painel_render_topbar('visao', $ctx, true, '?switch_to_admin=1'); ?>
    <div class="container">
        <a class="back" href="<?= $h($root) ?>/plugins/painel/front/overview.php"><i class="fa-solid fa-arrow-left"></i> Visão Geral</a>
        <div class="header-action">
            <div class="crumb"><i class="<?= $h($icons[$form['cat']] ?? 'fa-solid fa-folder') ?>"></i><?= $h($form['cat']) ?></div>
            <h1><?= $h($form['sub']) ?></h1>
            <p class="header-subtitle">Responda o que for pedido: o chamado chega ao T.I. em <?= $h($form['cat']) ?> › <?= $h($form['sub']) ?>.</p>
        </div>
        <?php if ($error !== ''): ?>
            <div class="flash is-error"><?= $h($error) ?></div>
        <?php endif; ?>
        <?php if (!empty($form['notice'])): ?>
            <div class="notice <?= $h($form['notice'][0]) ?>"><i class="fa-solid <?= $form['notice'][0] === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-info' ?>"></i><div><?= $h($noticeText) ?></div></div>
        <?php endif; ?>

        <form method="post" action="<?= $h($self) ?>" id="gf" enctype="multipart/form-data" autocomplete="off" novalidate>
            <input type="hidden" name="_glpi_csrf_token" value="<?= $h($csrf) ?>">
            <section class="card sec"><div class="grid">
                <?php foreach ($form['fields'] as $key => $f) { echo $renderField($key, $f); } ?>
            </div></section>

            <button type="submit" class="submit"><i class="fa-solid fa-paper-plane"></i> <?= ($form['kind']['default'] ?? '') === 'improvement' ? 'Enviar melhoria para análise' : 'Abrir chamado' ?></button>
        </form>
    </div>
    <?php require_once __DIR__ . '/_kb_suggest.php'; painel_kb_widget('#gf textarea, #gf input[type="text"]', '#gf button.submit', 'overview.php'); ?>
    <script>
    (function () {
        var C = <?= json_encode($js, JSON_UNESCAPED_UNICODE) ?>;
        var form = document.getElementById('gf');
        var prio = document.getElementById('prio-val');
        function value(k) {
            var f = C.fields[k]; if (!f) { return ''; }
            if (f.type === 'choice' || f.type === 'seg') { var c = form.querySelector('input[name="' + k + '"]:checked'); return c ? c.value : ''; }
            if (f.type === 'multi') { return Array.prototype.map.call(form.querySelectorAll('input[name="' + k + '[]"]:checked'), function (i) { return i.value; }); }
            if (f.type === 'files') { return dt.files.length ? 'x' : ''; }
            if (f.type === 'people_roles') { return form.querySelectorAll('[data-pr="' + k + '"] .pr-row').length ? 'x' : ''; }
            var el = form.elements[k]; return el ? el.value.trim() : '';
        }
        function match(cond) { if (!cond) { return true; } for (var k in cond) { if (cond[k].indexOf(value(k)) < 0) { return false; } } return true; }
        function visible(f) { return (!f.show || match(f.show)) && !(f.hide && match(f.hide)); }
        function required(f) { return f.required || (f.req_if && match(f.req_if)); }
        function rule(def) { var r = def.rules || []; for (var i = 0; i < r.length; i++) { if (match(r[i].if)) { return r[i].then; } } return def['default']; }
        // Lista filtrada pela filial: so as opcoes da filial escolhida (sem filial e "Outra" sempre)
        function filterLists() {
            form.querySelectorAll('select[data-filter]').forEach(function (sel) {
                var src = form.elements[sel.dataset.filter], opt = src && src.selectedOptions[0];
                var rank = opt && opt.value !== '' ? opt.dataset.rank : null;
                Array.prototype.forEach.call(sel.options, function (o) {
                    var show = o.value === '' || !o.dataset.rank || rank === null || o.dataset.rank === rank || o.dataset.rank === '100';
                    o.hidden = !show; o.disabled = !show;
                });
                if (sel.selectedOptions[0] && sel.selectedOptions[0].hidden) { sel.value = ''; }
            });
        }
        function refresh() {
            filterLists();
            Object.keys(C.fields).forEach(function (k) {
                var f = C.fields[k], box = form.querySelector('.fld[data-key="' + k + '"]'), on = visible(f);
                box.hidden = !on;
                box.querySelectorAll('input,select,textarea').forEach(function (el) { if (el.type !== 'file') { el.disabled = !on; } });
                var rq = box.querySelector('.rq'); if (rq) { rq.hidden = !required(f); }
            });
            // Campos curtos seguidos dividem a linha: 3 = 3 colunas, 2 = 2, 1 sozinho = linha toda
            var halves = [];
            function pair() {
                var n = halves.length, span = n === 1 ? 6 : (n % 3 === 0 ? 2 : 3);
                halves.forEach(function (x, i) { x.style.gridColumn = 'span ' + (span === 3 && n % 2 === 1 && i === n - 1 ? 6 : span); });
                halves = [];
            }
            form.querySelectorAll('.grid > .fld').forEach(function (el) {
                if (el.hidden) { return; }
                if (el.classList.contains('half')) { halves.push(el); } else { pair(); }
            });
            pair();
            // Prioridade pela regra (muda com as respostas)
            if (prio) {
                var pv = String(rule(C.prio));
                prio.textContent = C.prios[pv][0];
                prio.className = 'pval p' + pv;
                document.getElementById('prio-txt').textContent = C.prios[pv][1];
            }
        }
        // Pessoas e cargos: busca com sugestoes; cada pessoa vira uma linha com o cargo dela
        form.querySelectorAll('[data-pr]').forEach(function (pr) {
            var key = pr.dataset.pr, people = JSON.parse(pr.dataset.people || '[]'), old = JSON.parse(pr.dataset.old || '{}');
            var q = pr.querySelector('[data-pr-q]'), sug = pr.querySelector('[data-pr-sug]'), rows = pr.querySelector('[data-pr-rows]');
            var norm = function (t) { return String(t).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
            var initials = function (n) { var w = n.split(/\s+/); return ((w[0] || '')[0] + ((w.length > 1 ? w[w.length - 1] : '')[0] || '')).toUpperCase(); };
            var esc = function (t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; };
            var added = function (id) { return !!rows.querySelector('.pr-row[data-id="' + id + '"]'); };
            var pos = 0;
            function sync() {
                var n = rows.children.length;
                pr.querySelector('[data-pr-table]').hidden = !n;
                pr.querySelector('[data-pr-empty]').hidden = !!n;
                pr.querySelector('[data-pr-all]').hidden = n < 2;
                refresh();
            }
            function add(id, name, role) {
                if (added(id)) { return; }
                var row = document.createElement('div');
                row.className = 'pr-row'; row.dataset.id = id;
                row.innerHTML = '<div class="who"><span class="av">' + esc(initials(name)) + '</span><span title="' + esc(name) + '">' + esc(name) + '</span></div>'
                    + '<input class="in" type="text" maxlength="80" name="' + key + '[' + id + ']" placeholder="Novo cargo de ' + esc(name.split(' ')[0]) + '">'
                    + '<button type="button" class="x" title="Tirar"><i class="fa-solid fa-xmark"></i></button>';
                var input = row.querySelector('input');
                input.value = role || '';
                input.addEventListener('input', function () { input.classList.remove('bad'); });
                row.querySelector('.x').onclick = function () { row.remove(); sync(); q.focus(); };
                rows.appendChild(row);
                sync();
                return input;
            }
            function show() {
                var t = norm(q.value.trim());
                if (!t) { sug.hidden = true; return; }
                // Comeca com o que foi digitado primeiro, depois palavra que comeca, depois o resto
                var rank = function (n) { n = norm(n); return n.indexOf(t) === 0 ? 0 : (n.indexOf(' ' + t) >= 0 ? 1 : 2); };
                var list = people.filter(function (p) { return !added(p[0]) && norm(p[1]).indexOf(t) >= 0; })
                    .sort(function (a, b) { return rank(a[1]) - rank(b[1]); }).slice(0, 8);
                pos = 0;
                sug.innerHTML = list.length ? '' : '<div class="none">Ninguém com esse nome.</div>';
                list.forEach(function (p, i) {
                    var b = document.createElement('button');
                    b.type = 'button'; b.className = i === 0 ? 'on' : '';
                    b.innerHTML = '<span class="av">' + esc(initials(p[1])) + '</span>' + esc(p[1]);
                    b.onmousedown = function (e) { e.preventDefault(); pick(p); };
                    sug.appendChild(b);
                });
                sug.hidden = false;
            }
            function pick(p) {
                var input = add(p[0], p[1], pr.querySelector('[data-pr-allv]').value.trim());
                q.value = ''; sug.hidden = true;
                if (input && !input.value) { input.focus(); } else { q.focus(); }
            }
            q.addEventListener('input', show);
            q.addEventListener('focus', show);
            q.addEventListener('blur', function () { setTimeout(function () { sug.hidden = true; }, 150); });
            q.addEventListener('keydown', function (e) {
                var items = sug.querySelectorAll('button');
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (!items.length) { return; }
                    pos = (pos + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length;
                    items.forEach(function (b, i) { b.classList.toggle('on', i === pos); });
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if (items[pos]) { items[pos].dispatchEvent(new MouseEvent('mousedown')); }
                } else if (e.key === 'Escape') { sug.hidden = true; }
            });
            // Enter no cargo volta para a busca (adicionar a proxima pessoa)
            rows.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); q.focus(); } });
            pr.querySelector('[data-pr-apply]').onclick = function () {
                var v = pr.querySelector('[data-pr-allv]').value.trim();
                if (!v) { return; }
                rows.querySelectorAll('input').forEach(function (i) { i.value = v; i.classList.remove('bad'); });
            };
            pr.querySelector('[data-pr-allv]').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); pr.querySelector('[data-pr-apply]').click(); } });
            // Volta o que estava preenchido quando o envio deu erro
            people.forEach(function (p) { if (Object.prototype.hasOwnProperty.call(old, String(p[0]))) { add(p[0], p[1], old[String(p[0])]); } });
            sync();
        });

        // Lista com busca (pessoas): filtra pelo nome e mostra as escolhidas em cima
        form.querySelectorAll('[data-ms]').forEach(function (ms) {
            var q = ms.querySelector('[data-ms-q]'), sel = ms.querySelector('[data-ms-sel]');
            var norm = function (t) { return t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
            function chips() {
                sel.innerHTML = '';
                var on = ms.querySelectorAll('.ms-list input:checked');
                if (!on.length) { sel.innerHTML = '<span class="ms-none">Ninguém escolhido</span>'; }
                Array.prototype.forEach.call(on, function (i) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.textContent = i.nextElementSibling.textContent;
                    var x = document.createElement('i'); x.className = 'fa-solid fa-xmark'; b.appendChild(x);
                    b.onclick = function () { i.checked = false; chips(); refresh(); };
                    sel.appendChild(b);
                });
            }
            q.addEventListener('input', function () {
                var t = norm(q.value.trim());
                ms.querySelectorAll('.ms-list label').forEach(function (l) { l.hidden = t !== '' && norm(l.dataset.n).indexOf(t) < 0; });
            });
            q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
            ms.addEventListener('change', chips);
            chips();
        });
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);

        // Anexos: clicar, arrastar ou colar
        var input = document.getElementById('f-files'), list = document.getElementById('files');
        var drop = input ? input.closest('.drop') : null;
        var dt = new DataTransfer();
        function draw() {
            input.files = dt.files;
            list.innerHTML = '';
            Array.prototype.forEach.call(dt.files, function (f, i) {
                var s = document.createElement('span');
                s.innerHTML = '<i class="fa-solid fa-paperclip"></i> ' + f.name.replace(/[<>&]/g, '') + ' <i class="fa-solid fa-xmark x"></i>';
                s.querySelector('.x').onclick = function (e) { e.preventDefault(); var n = new DataTransfer(); Array.prototype.forEach.call(dt.files, function (g, j) { if (j !== i) { n.items.add(g); } }); dt = n; draw(); };
                list.appendChild(s);
            });
            drop.classList.remove('bad');
            refresh();
        }
        function add(files) {
            Array.prototype.forEach.call(files, function (f) {
                if (f.type.indexOf('image/') === 0 && f.name === 'image.png') { f = new File([f], 'print_' + Date.now() + '.png', {type: f.type}); }
                dt.items.add(f);
            });
            draw();
        }
        if (input) {
            input.addEventListener('change', function () { add(Array.prototype.slice.call(input.files)); });
            ['dragover', 'dragenter'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('on'); }); });
            ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('on'); }); });
            drop.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) { add(e.dataTransfer.files); } });
            document.addEventListener('paste', function (e) { if (e.clipboardData && e.clipboardData.files.length) { add(e.clipboardData.files); } });
        }

        // Confere os obrigatorios antes de enviar
        form.addEventListener('submit', function (e) {
            var miss = [], first = null;
            Object.keys(C.fields).forEach(function (k) {
                var f = C.fields[k], v = value(k);
                if (visible(f) && required(f) && (v === '' || (Array.isArray(v) && !v.length))) {
                    miss.push(f.label);
                    var box = form.querySelector('.fld[data-key="' + k + '"]'); first = first || box;
                    if (f.type === 'files' && drop) { drop.classList.add('bad'); }
                }
            });
            // Cada pessoa precisa do cargo novo
            form.querySelectorAll('.pr-row input').forEach(function (i) {
                if (!i.value.trim()) {
                    i.classList.add('bad');
                    if (miss.indexOf('Cargo de cada pessoa') < 0) { miss.push('Cargo de cada pessoa'); }
                    first = first || i;
                }
            });
            if (miss.length) {
                e.preventDefault();
                alert('Preencha: ' + miss.join(', ') + '.');
                if (first) { first.scrollIntoView({behavior: 'smooth', block: 'center'}); }
            }
        });
        refresh();
    })();
    </script>
</body>
</html>
