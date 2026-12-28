<?php
require_once dirname(__DIR__) . '/inc/status.php';
if (!defined('GLPI_ROOT')) {
    include ("../../../inc/includes.php");
}

Session::checkLoginUser();
global $DB, $CFG_GLPI;
$uid = Session::getLoginUserID();
$ticket_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if (!$ticket_id) {
    Html::redirect($CFG_GLPI["root_doc"] . "/");
}

// Acesso: solicitante (type 1) ou visualizador (type 3, so leitura)
$is_requester = countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket_id, 'users_id' => $uid, 'type' => 1]) > 0;
$is_viewer = !$is_requester && countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket_id, 'users_id' => $uid, 'type' => 3]) > 0;
// Aprovacao do chamado que espera a pessoa (ela mesma ou um grupo dela): aprova/recusa aqui
$my_validation = 0;
$my_groups_ids = array_values(array_map('intval', (array) ($_SESSION['glpigroups'] ?? [])));
$val_or = [['itemtype_target' => 'User', 'items_id_target' => (int) $uid], ['users_id_validate' => (int) $uid]];
if ($my_groups_ids !== []) {
    $val_or[] = ['itemtype_target' => 'Group', 'items_id_target' => $my_groups_ids];
}
foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => (int) $ticket_id, 'status' => TicketValidation::WAITING, 'OR' => $val_or], 'ORDER' => 'id ASC', 'LIMIT' => 1]) as $vr) {
    $my_validation = (int) $vr['id'];
}
if (!$is_requester && !$is_viewer && $my_validation === 0) {
    // Redireciona de volta ao painel se não tiver acesso
    Html::redirect($CFG_GLPI["root_doc"] . "/");
}
$people_ok = class_exists(\GlpiPlugin\Ativacentral\People::class);
$flash = $_SESSION['painel_ticket_flash'] ?? null;
unset($_SESSION['painel_ticket_flash']);

// Aceite da entrega (chamado finalizado pelo T.I.): so o solicitante
if ($is_requester && $people_ok && (isset($_POST['approve_delivery']) || isset($_POST['refuse_delivery']))) {
    try {
        $msg = \GlpiPlugin\Ativacentral\People::answerDelivery((int) $ticket_id, (int) $uid, isset($_POST['approve_delivery']), (string) ($_POST['delivery_comment'] ?? ''), (int) ($_POST['delivery_rating'] ?? 0));
        $_SESSION['painel_ticket_flash'] = ['ok', $msg];
    } catch (InvalidArgumentException $e) {
        $_SESSION['painel_ticket_flash'] = ['error', $e->getMessage()];
    }
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Decisao da aprovacao pela tela do chamado
if ($my_validation > 0 && (isset($_POST['val_approve']) || isset($_POST['val_refuse'])) && class_exists(\GlpiPlugin\Ativacentral\MyApprovals::class)) {
    try {
        $msg = \GlpiPlugin\Ativacentral\MyApprovals::decide('validation', $my_validation, isset($_POST['val_approve']), (string) ($_POST['val_reason'] ?? ''), (int) $uid, $my_groups_ids);
        $_SESSION['painel_ticket_flash'] = ['ok', $msg];
    } catch (InvalidArgumentException $e) {
        $_SESSION['painel_ticket_flash'] = ['error', $e->getMessage()];
    }
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Anexos e prints da conversa: pelo portal, com a mesma regra de acesso desta tela
$doc_url = static fn (int $doc_id): string => $CFG_GLPI['root_doc'] . '/plugins/painel/front/ticket_doc.php?ticket=' . (int) $ticket_id . '&doc=' . $doc_id;

// Pega dados do usuário atual (para a topbar)
$user = new User();
$user->getFromDB($uid);
$firstname = $user->fields['firstname'];
$realname = $user->fields['realname'];
$display_name = trim($firstname) ? trim($firstname) : (trim($realname) ? trim($realname) : $user->fields['name']);
$primeiro_nome = explode(' ', $display_name)[0];
$primeiro_nome = explode('-', $primeiro_nome)[0];

$picture = $user->fields['picture'] ?? '';
$avatar_url = $picture ? $CFG_GLPI['root_doc'] . '/front/document.send.php?file=_pictures/' . $picture : '';

// Verifica se o usuário tem perfil de Admin na sessão
$has_super_admin = false;
$super_admin_prof_id = 0;
if (isset($_SESSION['glpiprofiles'])) {
    foreach ($_SESSION['glpiprofiles'] as $id => $prof) {
        if (stripos($prof['name'], 'admin') !== false) {
            $has_super_admin = true;
            $super_admin_prof_id = $id;
            break;
        }
    }
}

if (isset($_GET['switch_to_admin']) && $has_super_admin) {
    Session::changeProfile($super_admin_prof_id);
    header("Location: " . $CFG_GLPI['root_doc'] . "/front/central.php");
    exit();
}

// Cancelar melhoria (com motivo): quem pediu ou quem aprova
$imp_can_cancel = class_exists(\GlpiPlugin\Ativacentral\Improvements::class) && \GlpiPlugin\Ativacentral\Improvements::canCancel((int) $ticket_id, (int) $uid);
if (isset($_POST['cancel_improvement']) && $imp_can_cancel) {
    try {
        \GlpiPlugin\Ativacentral\Improvements::cancel((int) $ticket_id, (int) $uid, (string) ($_POST['cancel_reason'] ?? ''));
        $_SESSION['painel_ticket_flash'] = ['ok', 'Melhoria cancelada.'];
    } catch (\Throwable $e) {
        $_SESSION['painel_ticket_flash'] = ['error', $e->getMessage()];
    }
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Reabrir chamado fechado (com motivo): so o solicitante
if (isset($_POST['reopen_ticket']) && $is_requester && $people_ok) {
    try {
        $msg = \GlpiPlugin\Ativacentral\People::reopenByRequester((int) $ticket_id, (int) $uid, (string) ($_POST['reopen_reason'] ?? ''));
        $_SESSION['painel_ticket_flash'] = ['ok', $msg];
    } catch (\Throwable $e) {
        $_SESSION['painel_ticket_flash'] = ['error', $e->getMessage()];
    }
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Fechar Chamado (Encerrar): so o solicitante
if (isset($_POST['close_ticket']) && $is_requester) {
    $ticket = new Ticket();
    if ($ticket->getFromDB($ticket_id)) {
        // Usuario encerrou antes do atendente concluir: Cancelado.
        if ((int) $ticket->fields['status'] < 5 && class_exists(\GlpiPlugin\Ativacentral\Statuses::class)) {
            \GlpiPlugin\Ativacentral\Statuses::markCancelled((int) $ticket_id);
        }
        $ticket->update([
            'id' => $ticket_id,
            'status' => 6 // Fechado/Finalizado
        ]);
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit;
    }
}

// Pega dados base do chamado
$ticket_data = [];
$t_iterator = $DB->request([
    'SELECT' => [
        't.id', 't.name', 't.status', 't.date', 't.content', 't.is_deleted', 't.type', 't.priority', 't.users_id_recipient',
        'c.completename AS category_name'
    ],
    'FROM' => 'glpi_tickets AS t',
    'LEFT JOIN' => [
        'glpi_itilcategories AS c' => [
            'ON' => ['t' => 'itilcategories_id', 'c' => 'id']
        ]
    ],
    'WHERE' => ['t.id' => $ticket_id]
]);
foreach ($t_iterator as $row) {
    $ticket_data = $row;
}
if (empty($ticket_data)) {
    Html::redirect($CFG_GLPI["root_doc"] . "/");
}

if ($ticket_data['is_deleted'] == 1) {
    $status_str = "Excluído";
    $status_class = "status-deleted";
} else {
    $st = painel_ticket_status((int) $ticket_id, (int) $ticket_data['status']);
    $status_str = $st['label'];
    $status_class = $st['class'];
}

// Calcula Base URL dinâmica para o Proxy (ex: /Helpdesk)
$base_url = preg_replace('/\/front\/.*$/', '', $_SERVER['REQUEST_URI']);

// Pega o ID do requerente (quem abriu o chamado)
$requester_id = 0;
$req_iter = $DB->request([
    'FROM' => 'glpi_tickets_users',
    'WHERE' => ['tickets_id' => $ticket_id, 'type' => 1]
]);
foreach ($req_iter as $rc) {
    $requester_id = $rc['users_id'];
    break;
}

// Monta a Linha do Tempo
$timeline = [];

// 1. Descrição Inicial
// Chamado e melhoria: o pedido e sempre do solicitante (quem abriu no GLPI ou
// importou a planilha pode ser do T.I.) e sem a linha "Importado da planilha".
// So a abertura do robo Jarbas (certificados) continua em nome dele.
$tk_jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
$tk_recipient = (int) ($ticket_data['users_id_recipient'] ?? 0);
$tk_by_requester = $requester_id && !($tk_jarbas > 0 && $tk_recipient === $tk_jarbas);
$tk_first = (string) $ticket_data['content'];
$tk_first = (string) preg_replace('~(?:<br\s*/?>|&lt;br\s*/?&gt;)?\s*(?:<i>|&lt;i&gt;)Importado da planilha.*?(?:</i>|&lt;/i&gt;)~isu', '', $tk_first);
$timeline[] = [
    'type' => 'Ticket',
    'id' => $ticket_data['id'],
    'date' => $ticket_data['date'],
    'content' => $tk_first,
    'users_id' => (int) ($tk_by_requester ? $requester_id : ($tk_recipient ?: ($requester_id ?: $uid))),
];

// 2. Acompanhamentos
$f_iterator = $DB->request([
    'SELECT' => ['id', 'date', 'content', 'users_id'],
    'FROM' => 'glpi_itilfollowups',
    // Notas privadas (do T.I., como o diagnostico do Jarbas) nao aparecem no portal
    'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket_id, 'is_private' => 0]
]);
foreach ($f_iterator as $row) {
    $row['type'] = 'ITILFollowup';
    $timeline[] = $row;
}

// 3. Tarefas
$t_iterator = $DB->request([
    'SELECT' => ['id', 'date', 'content', 'users_id'],
    'FROM' => 'glpi_tickettasks',
    'WHERE' => ['tickets_id' => $ticket_id, 'is_private' => 0]
]);
foreach ($t_iterator as $row) {
    $row['type'] = 'TicketTask';
    $timeline[] = $row;
}

// 4. Soluções
$s_iterator = $DB->request([
    'SELECT' => ['id', 'date_creation AS date', 'content', 'users_id'],
    'FROM' => 'glpi_itilsolutions',
    'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket_id]
]);
foreach ($s_iterator as $row) {
    $row['type'] = 'ITILSolution';
    $timeline[] = $row;
}

// 5. Avisos de status/atendente gravados pela tela do T.I. (Ativa Central)
if ($DB->tableExists('glpi_plugin_ativacentral_ticketevents')) {
    foreach ($DB->request(['SELECT' => ['id', 'date', 'text AS content', 'users_id'], 'FROM' => 'glpi_plugin_ativacentral_ticketevents', 'WHERE' => ['tickets_id' => $ticket_id]]) as $row) {
        $row['type'] = 'Event';
        $timeline[] = $row;
    }
}

// Ordena a linha do tempo (mais antigas primeiro)
usort($timeline, function($a, $b) {
    return strtotime($a['date']) - strtotime($b['date']);
});

// Cache de usuários
$users_cache = [];
foreach ($timeline as &$item) {
    $author_id = $item['users_id'];
    if (!isset($users_cache[$author_id])) {
        $u = new User();
        if ($u->getFromDB($author_id)) {
            $fname = $u->fields['firstname'];
            $rname = $u->fields['realname'];
            $name = trim($fname) ? trim($fname . ' ' . $rname) : $u->fields['name'];
            
            // Se for e-mail, extrai o nome
            if (strpos($name, '@') !== false) {
                $name = explode('@', $name)[0];
                $name = ucwords(str_replace(['.', '_', '-'], ' ', $name));
            } else {
                // Limpa o nome longo
                $name = str_replace(' - Ativa Locação', '', $name);
                $parts = explode(' ', trim($name));
                if (count($parts) > 1) {
                    $name = $parts[0] . ' ' . end($parts);
                } else {
                    $name = $parts[0];
                }
            }
            
            $cargo = '';
            if ($u->fields['usertitles_id'] > 0) {
                $ut = new UserTitle();
                if ($ut->getFromDB($u->fields['usertitles_id'])) {
                    $cargo = $ut->fields['name'];
                }
            }
            
            $setor = '';
            global $DB;
            $grp_iter = $DB->request([
                'SELECT' => ['g.name'],
                'FROM'   => 'glpi_groups_users AS gu',
                'INNER JOIN' => [
                    'glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]
                ],
                'WHERE'  => ['gu.users_id' => $author_id],
                'LIMIT'  => 1
            ])->current();
            if ($grp_iter) {
                $setor = $grp_iter['name'];
            }
            
            $filial = '';
            if ($u->fields['locations_id'] > 0) {
                $loc = new Location();
                if ($loc->getFromDB($u->fields['locations_id'])) {
                    $filial = $loc->fields['name'];
                }
            }
            
            $users_cache[$author_id] = [
                'name' => mb_convert_case(mb_strtolower($name), MB_CASE_TITLE, 'UTF-8'),
                'cargo' => $cargo,
                'setor' => $setor,
                'filial' => $filial
            ];
        } else {
            $users_cache[$author_id] = [
                'name' => 'SISTEMA',
                'cargo' => '',
                'setor' => '',
                'filial' => ''
            ];
        }
    }
    
    $item['author'] = $users_cache[$author_id]['name'];
    $ini = preg_split('/\s+/u', trim($item['author'])) ?: ['?'];
    $item['initials'] = mb_strtoupper(mb_substr($ini[0], 0, 1) . (count($ini) > 1 ? mb_substr((string) end($ini), 0, 1) : ''));
    // Foto do autor (miniatura do GLPI), se tiver
    if (!isset($users_cache[$author_id]['photo'])) {
        $pu = new User();
        $pp = $author_id > 0 && $pu->getFromDB($author_id) ? (string) ($pu->fields['picture'] ?? '') : '';
        $users_cache[$author_id]['photo'] = $pp !== '' ? $CFG_GLPI['root_doc'] . '/front/document.send.php?file=_pictures/' . $pp : '';
    }
    $item['photo'] = $users_cache[$author_id]['photo'];
    $item['cargo'] = $users_cache[$author_id]['cargo'];
    $item['setor'] = $users_cache[$author_id]['setor'];
    $item['filial'] = $users_cache[$author_id]['filial'];
    
    // Regra de Ouro (Revisada Definitiva):
    // Verifica primeiro se a mensagem possui a nossa tag de perfil inserida no envio
    // Marca escapada (&lt;!-- USER_REPLY --&gt;) vira a marca normal
    $item['content'] = (string) preg_replace('/&(?:amp;)*lt;!--\s*((?:USER|ATENDENTE)_REPLY)\s*--&(?:amp;)*gt;/i', '<!-- $1 -->', (string) $item['content']);
    if (strpos($item['content'], '<!-- ATENDENTE_REPLY -->') !== false) {
        $item['is_requester'] = false;
        $item['content'] = str_replace('<!-- ATENDENTE_REPLY -->', '', $item['content']);
    } elseif (strpos($item['content'], '<!-- USER_REPLY -->') !== false) {
        $item['is_requester'] = true;
        $item['content'] = str_replace('<!-- USER_REPLY -->', '', $item['content']);
    } else {
        // Fallback para mensagens antigas ou do GLPI nativo
        if ($item['type'] === 'ITILSolution' || $item['type'] === 'TicketTask') {
            // Solucao e tarefa so o T.I. registra: sempre do lado do atendimento
            $item['is_requester'] = false;
        } elseif ($item['type'] == 'Ticket') {
            // Abertura feita por outra pessoa (robo, atendente) aparece do lado do atendimento
            $item['is_requester'] = ($author_id == $requester_id || $author_id == $uid);
        } else {
            $item['is_requester'] = ($author_id == $requester_id);
        }
    }
    
    // Anexos
    $item['documents'] = [];
    $d_iterator = $DB->request([
        'SELECT' => ['d.id', 'd.filename', 'd.filepath'],
        'FROM' => 'glpi_documents_items AS di',
        'INNER JOIN' => [
            'glpi_documents AS d' => ['ON' => ['di' => 'documents_id', 'd' => 'id']]
        ],
        'WHERE' => [
            'di.itemtype' => $item['type'],
            'di.items_id' => $item['id']
        ]
    ]);
    foreach ($d_iterator as $doc) {
        $item['documents'][] = $doc;
    }
}
unset($item);

// Melhoria: etapas numa barra no topo (o andamento sai da conversa)
$imp_stages = class_exists(\GlpiPlugin\Ativacentral\Improvements::class) ? \GlpiPlugin\Ativacentral\Improvements::stages((int) $ticket_id) : null;
$imp_number = $imp_stages !== null ? \GlpiPlugin\Ativacentral\Improvements::number((int) $ticket_id) : 0;
$tk_label = class_exists(\GlpiPlugin\Ativacentral\TicketNumbers::class) ? \GlpiPlugin\Ativacentral\TicketNumbers::label((int) $ticket_id) : '#' . (int) $ticket_id;
$tk_was = $imp_stages === null && class_exists(\GlpiPlugin\Ativacentral\TicketNumbers::class) ? \GlpiPlugin\Ativacentral\TicketNumbers::was((int) $ticket_id) : '';
// Fases do chamado (Aberto > Atendente > Em analise > status > Concluido), so para chamado
$tk_phases = $imp_stages === null && class_exists(\GlpiPlugin\Ativacentral\TicketPhases::class) ? \GlpiPlugin\Ativacentral\TicketPhases::build((int) $ticket_id, true) : null;

// Atualizacoes (status, aprovacao, atendente) em linha do tempo compacta, com frases para o usuario
if (class_exists(\GlpiPlugin\Ativacentral\TimelineUpdates::class)) {
    foreach ($timeline as $k => &$item) {
        if ($item['type'] === 'Event') {
            $item['update'] = \GlpiPlugin\Ativacentral\TimelineUpdates::fromEvent((string) $item['content'], (string) $item['author'], (string) $item['date'], true);
            if ($imp_stages !== null || $tk_phases !== null) {
                // Status, aprovacao e atendente ja aparecem na barra de etapas
                $hide = $imp_stages !== null ? ['status', 'ok', 'no', 'ask'] : ['status', 'tech'];
                $item['update'] = array_values(array_filter($item['update'], static fn ($u) => !in_array($u['kind'], $hide, true)));
                if ($item['update'] === []) {
                    unset($timeline[$k]);
                }
            }
        }
    }
    unset($item);
    $timeline = array_values($timeline);
    $timeline = \GlpiPlugin\Ativacentral\TimelineUpdates::group($timeline);
}
// Com a barra de fases/etapas, a conversa fica so com as mensagens: o que foi
// feito (status, atendente, aprovacao...) ja aparece nas fases
if ($imp_stages !== null || $tk_phases !== null) {
    $timeline = array_values(array_filter($timeline, static fn ($it) => !in_array($it['type'], ['Event', 'Updates'], true)));
}

$is_open = $ticket_data['status'] != 5 && $ticket_data['status'] != 6 && $ticket_data['is_deleted'] == 0;
// Finalizado pelo T.I. e esperando o solicitante aprovar a entrega
$awaiting_delivery = (int) $ticket_data['status'] === 5 && $ticket_data['is_deleted'] == 0;

// Pessoas: solicitante, responsavel e visualizadores
$people_names = static function (int $type) use ($DB, $ticket_id): array {
    $out = [];
    foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticket_id, 'type' => $type], 'ORDER' => 'id ASC']) as $r) {
        $n = trim(str_replace(' - Ativa Locação', '', (string) getUserName((int) $r['users_id'])));
        if ($n !== '') {
            $out[] = $n;
        }
    }
    return $out;
};
$people_req = $people_names(1);
$people_resp = $people_names(2);
$people_view = $people_names(3);

// Departamento: grupo de quem abriu o chamado
$dept = '';
$dept_row = $DB->request([
    'SELECT' => ['g.name'],
    'FROM' => 'glpi_groups_users AS gu',
    'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]],
    'WHERE' => ['gu.users_id' => $requester_id],
    'LIMIT' => 1
])->current();
if ($dept_row) {
    $dept = $dept_row['name'];
}

// Atendentes atribuidos
$techs = [];
foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticket_id, 'type' => 2]]) as $tr) {
    $tn = getUserName((int) $tr['users_id']);
    $techs[] = trim(str_replace(' - Ativa Locação', '', $tn));
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $imp_stages !== null ? 'Melhoria #' . ($imp_number ?: (int) $ticket_id) : 'Chamado ' . $tk_label ?> - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=optional" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/tabler-icons/2.47.0/tabler-icons.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
        html, body { min-height: 100vh; background-color: #F5F6F8; color: #1F2937; }
        a { text-decoration: none; color: inherit; }

        /* Topbar reutilizada */
        .topbar { display: flex; justify-content: space-between; align-items: center; background-color: #FFFFFF; padding: 0 40px; height: 70px; box-shadow: 0 2px 10px rgba(0,0,0,0.03); }
        .topbar-left { display: flex; align-items: center; }
        .logo { display: flex; align-items: center; font-weight: 800; font-size: 20px; color: #0b457e; margin-right: 40px; }
        .nav-links { display: flex; gap: 30px; }
        .nav-links a { display: flex; align-items: center; padding: 25px 0; color: #555; font-weight: 600; font-size: 14px; border-bottom: 2px solid transparent; }
        .nav-links a.active { color: #333; border-bottom: 2px solid #333; }
        .nav-links a i { margin-right: 8px; }
        .topbar-right { display: flex; align-items: center; }
        .search-icon { font-size: 16px; color: #666; margin-right: 20px; cursor: pointer; }
        .user-profile { display: flex; align-items: center; position: relative; cursor: pointer; padding-bottom: 15px; margin-bottom: -15px; }
        .avatar { width: 36px; height: 36px; border-radius: 50%; background-color: #E2E4E8; display: flex; align-items: center; justify-content: center; color: #666; margin-right: 12px; font-size: 14px; background-size: cover; background-position: center; overflow: hidden; }
        .user-name { font-size: 14px; color: #333; }
        .dropdown-menu { display: none; position: absolute; top: 100%; right: 0; background-color: #fff; box-shadow: 0 4px 15px rgba(0,0,0,0.08); border-radius: 8px; padding: 10px 0; min-width: 220px; z-index: 100; border: 1px solid #EEE; }
        .dropdown-menu::before { content: ''; position: absolute; top: -20px; left: 0; width: 100%; height: 20px; }
        .user-profile:hover .dropdown-menu { display: block; }
        .dropdown-menu a { display: block; padding: 12px 20px; font-size: 14px; color: #444; font-weight: 500; }
        .dropdown-menu a:hover { background-color: #F7F8FA; color: #0b457e; }
        .dropdown-menu i { margin-right: 12px; width: 16px; text-align: center; color: #888; }

        /* Pagina do chamado */
        .container { max-width: 1320px; margin: 0 auto; padding: 24px 40px 40px; }
        .breadcrumb { display: flex; align-items: center; gap: 8px; font-size: 13px; color: #6B7280; margin-bottom: 26px; }
        .breadcrumb a { color: #111827; font-weight: 500; }
        .breadcrumb a:hover { color: #0b457e; }
        .breadcrumb i { font-size: 10px; color: #9CA3AF; }

        .ticket-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 20px; margin-bottom: 24px; }
        .ticket-meta { display: flex; align-items: center; gap: 14px; font-size: 12px; color: #6B7280; margin-bottom: 8px; }
        .ticket-meta b { color: #111827; font-weight: 700; }
        .status-pill { display: inline-flex; align-items: center; gap: 6px; }
        .status-pill::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: #9CA3AF; }
        .st-gray::before { background: #6B7280; }
        .st-blue::before { background: #2563EB; }
        .st-orange::before { background: #F59E0B; }
        .st-purple::before { background: #8B5CF6; }
        .st-pink::before { background: #EC4899; }
        .st-cyan::before { background: #0891B2; }
        .st-green::before { background: #10B981; }
        .status-deleted::before { background: #EF4444; }
        .status-pill { font-weight: 600; }
        .st-gray { color: #4B5563; } .st-blue { color: #2563EB; } .st-orange { color: #D97706; } .st-purple { color: #7C3AED; }
        .st-pink { color: #DB2777; } .st-cyan { color: #0E7490; } .st-green { color: #059669; }
        .st-red::before { background: #EF4444; } .st-red { color: #B91C1C; }
        .ticket-title { font-size: 24px; font-weight: 700; color: #111827; line-height: 1.3; }
        .head-actions { display: flex; align-items: center; gap: 14px; flex-shrink: 0; }
        .btn-icon { width: 40px; height: 40px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; color: #4B5563; font-size: 16px; transition: background 0.2s; }
        .btn-icon:hover { background: #E5E7EB; }
        .btn-close-ticket { background: #FFF; color: #059669; border: 1px solid #10B981; padding: 11px 18px; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; transition: all 0.2s; }
        .btn-close-ticket:hover { background: #ECFDF5; }
        .btn-close-ticket.is-cancel { color: #b91c1c; border-color: #fca5a5; display: inline-flex; align-items: center; gap: 7px; }
        .btn-close-ticket.is-cancel:hover { background: #fef2f2; }
        .btn-close-ticket.is-reopen { color: #1d4ed8; border-color: #93c5fd; display: inline-flex; align-items: center; gap: 7px; }
        .btn-close-ticket.is-reopen:hover { background: #eff6ff; }
        .cancel-reason { width: 100%; box-sizing: border-box; border: 1px solid #d1d5db; border-radius: 8px; padding: 10px 12px; font: inherit; font-size: 14px; resize: vertical; margin: -10px 0 20px; }
        .cancel-reason:focus { outline: none; border-color: #ef4444; box-shadow: 0 0 0 3px rgba(239, 68, 68, .15); }
        .modal-btn-confirm.is-danger { background: #dc2626; }

        .ticket-grid { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 28px; align-items: start; }
        .card { background: #FFF; border-radius: 12px; border: 1px solid #EEF0F3; box-shadow: 0 1px 3px rgba(0,0,0,0.03); }
        .card-title { font-size: 15px; font-weight: 700; color: #111827; padding: 20px 22px; border-bottom: 1px solid #EEF0F3; }

        /* Conversa */
        .conversation { padding: 0 22px; }
        /* Linha do tempo das atualizacoes (mesmo visual do Ativa Central) */
        .ac-tl { display: flex; flex-direction: column; gap: 9px; margin: 14px 0 14px 50px; padding: 2px 0 2px 18px; border-left: 2px solid #E5E7EB; }
        .ac-tl-ev, .ac-tl-more { position: relative; display: flex; align-items: center; gap: 8px; min-height: 22px; font-size: 13px; color: #111827; }
        .ac-tl-dot { position: absolute; left: -30px; width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center; background: #FFF; border: 2px solid #E5E7EB; color: #9CA3AF; font-size: 12px; }
        .ac-tl-text { min-width: 0; display: flex; align-items: center; flex-wrap: wrap; gap: 5px; }
        .ac-tl-what { color: #4B5563; } .ac-tl-by, .ac-tl-arrow { color: #9CA3AF; }
        .ac-tl-ev time { margin-left: auto; padding-left: 10px; color: #9CA3AF; font-size: 11.5px; white-space: nowrap; }
        .ac-tl-pill { display: inline-flex; padding: 1px 9px; border-radius: 999px; font-size: 12px; font-weight: 700; background: #F3F4F6; color: #4B5563; }
        .ac-tl-pill.is-blue { background: #DBEAFE; color: #1D4ED8; } .ac-tl-pill.is-cyan { background: #CFFAFE; color: #0E7490; }
        .ac-tl-pill.is-orange { background: #FFEDD5; color: #C2410C; } .ac-tl-pill.is-purple { background: #EDE9FE; color: #6D28D9; }
        .ac-tl-pill.is-pink { background: #FCE7F3; color: #BE185D; } .ac-tl-pill.is-green { background: #DCFCE7; color: #15803D; }
        .ac-tl-pill.is-red { background: #FEE2E2; color: #B91C1C; }
        .ac-tl-ev.is-status .ac-tl-dot { border-color: #93C5FD; color: #2563EB; } .ac-tl-ev.is-ok .ac-tl-dot { border-color: #86EFAC; color: #16A34A; }
        .ac-tl-ev.is-no .ac-tl-dot { border-color: #FCA5A5; color: #DC2626; } .ac-tl-ev.is-tech .ac-tl-dot { border-color: #FCD34D; color: #B45309; }
        .ac-tl-more { display: none; border: 0; background: none; padding: 0; font: inherit; font-size: 12.5px; font-weight: 700; color: #2563EB; cursor: pointer; }
        .ac-tl.is-folded .ac-tl-more { display: flex; } .ac-tl.is-folded .ac-tl-ev.is-old { display: none; }
        @media (max-width: 700px) { .ac-tl { margin-left: 12px; } }
        .msg-event { display: flex; justify-content: center; align-items: center; gap: 8px; padding: 12px 0; border-bottom: 1px solid #F1F2F4; color: #6B7280; font-size: 13px; }
        .msg-event i { color: #3B82F6; }
        .msg-event span { font-weight: 600; color: #374151; }
        .msg-event small { color: #9CA3AF; }
        .msg { display: flex; gap: 14px; padding: 22px 0; border-bottom: 1px solid #F1F2F4; }
        /* Lados: quem pediu a direita, T.I. a esquerda (no Super-Admin e o contrario) */
        .msg:not(.is-staff) { flex-direction: row-reverse; }
        .msg:not(.is-staff) .msg-main { margin-left: auto; }
        .msg:not(.is-staff) .msg-head { flex-direction: row-reverse; justify-content: flex-start; }
        /* Mensagem do solicitante (lado direito): nome e hora juntos e o texto num balao, para nao ficar solto na largura */
        .msg:not(.is-staff) .msg-date { margin-right: 2px; }
        .msg:not(.is-staff) .tl-body { background: #F5F3FF; border: 1px solid #EDE9FE; border-radius: 14px 4px 14px 14px; padding: 12px 16px; }
        .msg-main { max-width: 82%; }
        @media (max-width: 700px) { .msg-main { max-width: 100%; } }
        .msg-avatar { width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center; color: #FFF; font-size: 12px; font-weight: 700; background: #9333EA; }
        .msg.is-staff .msg-avatar { background: #0b457e; }
        .msg-main { flex: 0 1 auto; min-width: 0; }
        .msg-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 8px; }
        .msg-author { font-size: 14px; font-weight: 600; color: #4B5563; display: flex; align-items: center; gap: 8px; }
        .msg-date { font-size: 12px; color: #6B7280; white-space: nowrap; }
        .tl-role { font-size: 10px; font-weight: 700; background: #E0ECF8; color: #0b457e; padding: 2px 7px; border-radius: 10px; position: relative; cursor: help; }
        .tl-role.is-solution { background: #D1FAE5; color: #047857; }
        .tl-role .tooltip-card { display: none; position: absolute; top: 100%; left: 0; margin-top: 8px; background: #1e293b; color: #fff; padding: 12px; border-radius: 8px; width: 250px; z-index: 100; box-shadow: 0 4px 15px rgba(0,0,0,0.1); font-size: 12px; font-weight: 500; line-height: 1.4; }
        .tl-role:hover .tooltip-card { display: block; }
        .tooltip-card strong { color: #94a3b8; font-size: 10px; text-transform: uppercase; display: block; margin-top: 8px; }
        .tooltip-card strong:first-child { margin-top: 0; }
        .tooltip-card span { display: block; margin-bottom: 2px; }
        .tl-body { font-size: 14px; color: #111827; line-height: 1.6; overflow-wrap: anywhere; }
        .tl-body p { margin-bottom: 8px; }
        .tl-body p:last-child { margin-bottom: 0; }
        .tl-body img { max-width: 100%; height: auto !important; border-radius: 6px; display: block; margin: 10px 0; }
        /* Tabela colada do Word/Excel: bordas leves; tabela de uma coluna so (texto colado) fica sem moldura */
        .tl-body table { border-collapse: collapse !important; max-width: 100%; width: auto !important; margin: 8px 0; font-size: inherit; }
        .tl-body table, .tl-body th, .tl-body td { border: 1px solid #E5E7EB !important; }
        .tl-body th, .tl-body td { padding: 6px 10px !important; vertical-align: top; text-align: left; }
        .tl-body th { background: #F9FAFB; font-weight: 600; }
        .tl-body table:not(:has(td + td)):not(:has(th + th)) { display: block; border: 1px solid rgba(15,23,42,.07) !important; background: rgba(15,23,42,.035); border-radius: 10px; padding: 12px 14px !important; margin: 6px 0; width: auto !important; }
        .tl-body table:not(:has(td + td)):not(:has(th + th)) td { border: 0 !important; padding: 0 !important; background: transparent !important; }

        /* Anexos */
        .attachments { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .attachment-btn { display: inline-flex; align-items: center; border: 1px solid #E5E7EB; border-radius: 8px; padding: 7px 12px; font-size: 12px; font-weight: 500; color: #374151; background: #FFF; transition: all 0.2s; }
        .attachment-btn:hover { background: #F9FAFB; border-color: #D1D5DB; }
        .attachment-btn i.fa-file { font-size: 13px; color: #6B7280; margin-right: 8px; }
        .attachment-btn i.fa-download { font-size: 11px; color: #9CA3AF; margin-left: 10px; }

        /* Resposta */
        .reply-container { padding: 22px; }
        .reply-label { font-size: 14px; font-weight: 600; color: #111827; margin-bottom: 10px; }
        .reply-textarea { width: 100%; min-height: 150px; border: 1px solid #D1D5DB; border-radius: 10px; padding: 14px; font-size: 14px; font-family: inherit; resize: vertical; outline: none; background: #FFF; }
        .reply-textarea:focus { border-color: #0b457e; }
        .reply-actions { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 22px; padding-top: 22px; border-top: 1px solid #F1F2F4; }
        .right-actions { display: flex; gap: 10px; }
        .btn-attach, .btn-cancel { background: #FFF; color: #111827; border: 1px solid #D1D5DB; padding: 10px 16px; border-radius: 8px; cursor: pointer; font-size: 14px; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; transition: background 0.2s; }
        .btn-attach:hover, .btn-cancel:hover { background: #F9FAFB; }
        .btn-send { background: #0b457e; color: #FFF; border: none; padding: 10px 22px; border-radius: 8px; cursor: pointer; font-size: 14px; font-weight: 600; transition: background 0.2s; }
        .btn-send:hover { background: #08335e; }
        .file-list { display: flex; flex-direction: column; gap: 6px; margin-top: 10px; }
        .file-list:empty { display: none; }
        .file-item { display: flex; align-items: center; justify-content: space-between; background: #F9FAFB; padding: 8px 12px; border-radius: 8px; font-size: 13px; color: #374151; border: 1px solid #E5E7EB; }
        .file-item i.remove-file { color: #EF4444; cursor: pointer; margin-left: 10px; }
        .dl-box { margin: 18px 22px 22px; padding: 14px 16px; border: 1px solid #BFDBFE; background: #F5F9FF; border-radius: 12px; }
        .dl-msg { font-size: 13.5px; color: #1E3A8A; margin-bottom: 10px; }
        .dl-msg i { margin-right: 6px; color: #2563EB; }
        .dl-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
        .dl-rate { display: flex; align-items: center; gap: 6px; padding: 2px; border-radius: 10px; }
        .dl-rate.is-need { outline: 2px solid #F87171; outline-offset: 2px; }
        .dl-rate label { cursor: pointer; }
        .dl-rate input { display: none; }
        .dl-rate span { display: inline-flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 9px; border: 1px solid #E5E7EB; background: #fff; font-weight: 700; color: var(--rc); transition: all .15s; }
        .dl-rate label:hover span { border-color: var(--rc); }
        .dl-rate input:checked + span { background: var(--rc); border-color: var(--rc); color: #fff; }
        .dl-lbl { font-style: normal; font-size: 12.5px; font-weight: 600; color: #6B7280; margin-left: 4px; }
        .dl-btns { display: flex; gap: 8px; }
        .dl-btn { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 14px; border-radius: 9px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid transparent; }
        .dl-btn.is-ok { background: #16A34A; color: #fff; }
        .dl-btn.is-ok:hover { background: #15803D; }
        .dl-btn.is-no { background: #fff; color: #B91C1C; border-color: #FECACA; }
        .dl-btn.is-no:hover { background: #FEF2F2; }
        .dl-modal { position: fixed; inset: 0; background: rgba(15, 23, 42, .45); display: flex; align-items: center; justify-content: center; z-index: 9999; padding: 16px; }
        .dl-modal[hidden] { display: none; }
        .dl-modal-card { background: #fff; border-radius: 14px; padding: 24px 24px 20px; max-width: 380px; width: 100%; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,.25); animation: dlPop .15s ease-out; }
        .dl-modal-ic { width: 48px; height: 48px; margin: 0 auto 12px; border-radius: 50%; background: #FEF3C7; color: #D97706; display: flex; align-items: center; justify-content: center; font-size: 22px; }
        .dl-modal-card h4 { margin: 0 0 6px; font-size: 17px; color: #111827; }
        .dl-modal-card p { margin: 0 0 18px; font-size: 14px; color: #4B5563; line-height: 1.5; }
        .dl-modal-card .dl-btn { justify-content: center; min-width: 120px; }
        @keyframes dlPop { from { transform: scale(.94); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .dl-box textarea { width: 100%; padding: 9px 12px; border: 1px solid #D1D5DB; border-radius: 9px; font: inherit; font-size: 13.5px; resize: vertical; background: #fff; box-sizing: border-box; }
        .closed-box { margin: 22px; text-align: center; padding: 30px 20px; background: #F9FAFB; border: 1px dashed #D1D5DB; border-radius: 10px; color: #6B7280; font-size: 14px; }
        .closed-box i { font-size: 24px; color: #9CA3AF; margin-bottom: 10px; display: block; }
        .closed-box b { display: block; color: #374151; font-size: 15px; margin-bottom: 4px; }

        /* Informacoes */
        .info-card { padding: 20px 22px; }
        .info-card h3 { font-size: 15px; font-weight: 700; color: #111827; margin-bottom: 18px; }
        .info-item { margin-bottom: 16px; }
        .info-item small { display: block; font-size: 12px; color: #111827; font-weight: 500; margin-bottom: 5px; }
        .info-item span { font-size: 14px; color: #4B5563; }
        .info-sep { border: 0; border-top: 1px solid #EEF0F3; margin: 18px 0; }
        .info-toggle { width: 100%; display: flex; justify-content: space-between; align-items: center; background: none; border: 0; cursor: pointer; font-size: 14px; font-weight: 600; color: #374151; padding: 0; }
        .info-toggle i { font-size: 12px; color: #9CA3AF; transition: transform 0.2s; }
        .info-more { margin-top: 16px; }
        .info-more[hidden] { display: none; }
        .info-toggle[aria-expanded="false"] i { transform: rotate(180deg); }

        /* Pessoas: visualizador e aceite da entrega */
        .pp-banner { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; padding: 12px 16px; border-radius: 10px; background: #ede9fe; color: #5b21b6; font-size: 14px; font-weight: 600; }
        .imp-steps { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 8px; background: #FFF; border: 1px solid #EEF0F3; border-radius: 12px; padding: 16px 18px; margin-bottom: 22px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); }
        .imp-step > i { display: block; height: 5px; border-radius: 999px; background: #E5E7EB; margin-bottom: 9px; }
        .imp-step.is-done > i { background: #2E7D4F; }
        .imp-step.is-cur > i { background: #1f3b73; }
        .imp-step b { display: block; font-size: 12.5px; font-weight: 600; color: #6B7280; }
        .imp-step.is-done b { color: #374151; }
        .imp-step.is-cur b { color: #111827; font-weight: 800; }
        .imp-step small { display: block; font-size: 11.5px; color: #9CA3AF; margin-top: 4px; line-height: 1.35; }
        .imp-step.is-cur small { color: #1f3b73; font-weight: 600; }
        .imp-step.is-no > i { background: #DC2626; }
        .imp-step.is-no b { color: #B91C1C; font-weight: 800; }
        .imp-step.is-no small { color: #B91C1C; font-weight: 600; }
        .imp-steps.is-short { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .imp-why { grid-column: 1 / -1; margin-top: 4px; padding: 10px 12px; border-radius: 10px; background: #FEF2F2; border: 1px solid #FECACA; color: #7F1D1D; font-size: 13px; line-height: 1.45; }
        .imp-steps.is-phases { grid-template-columns: repeat(var(--n, 5), minmax(0, 1fr)); }
        .imp-step.is-cur.tone-cyan > i { background: #0891b2; } .imp-step.is-cur.tone-cyan small { color: #0e7490; }
        .imp-step.is-cur.tone-orange > i { background: #ea580c; } .imp-step.is-cur.tone-orange small { color: #c2410c; }
        .imp-step.is-cur.tone-pink > i { background: #db2777; } .imp-step.is-cur.tone-pink small { color: #be185d; }
        .imp-step.is-cur.tone-purple > i { background: #7c3aed; } .imp-step.is-cur.tone-purple small { color: #6d28d9; }
        .imp-step.is-cur.tone-gray > i { background: #9CA3AF; } .imp-step.is-cur.tone-gray small { color: #4B5563; }
        @media (max-width: 760px) { .imp-steps { grid-template-columns: repeat(3, minmax(0, 1fr)); row-gap: 14px; } }
        .pp-flash { display: flex; align-items: center; gap: 8px; margin-bottom: 16px; padding: 11px 16px; border-radius: 10px; font-size: 14px; font-weight: 600; }
        .pp-flash.is-ok { background: #d1fae5; color: #047857; }
        .pp-flash.is-error { background: #fee2e2; color: #b91c1c; }
        .pp-approve { margin-bottom: 18px; padding: 18px 20px; border: 1.5px solid #c7d7ee; border-radius: 14px; background: #f3f8fe; }
        .pp-approve-head { display: flex; gap: 14px; align-items: flex-start; }
        .pp-approve-head > i { font-size: 26px; color: #0b457e; margin-top: 2px; }
        .pp-approve-head b { display: block; color: #1A1F36; font-size: 16px; margin-bottom: 4px; }
        .pp-approve-head span { color: #4b5563; font-size: 13.5px; line-height: 1.5; }
        .pp-approve-form { margin-top: 14px; }
        .pp-approve-form textarea { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 10px; font: inherit; font-size: 14px; resize: vertical; background: #fff; }
        .pp-approve-btns { display: flex; justify-content: flex-end; gap: 10px; margin-top: 10px; }
        .pp-rate-q { font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 8px; }
        .pp-rate { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; margin-bottom: 10px; border-radius: 12px; }
        .pp-rate.is-need { outline: 2px solid #f87171; outline-offset: 3px; }
        .pp-rate-opt { display: flex; flex-direction: column; align-items: center; gap: 2px; padding: 9px 4px; border: 1px solid #e5e7eb; border-radius: 10px; background: #fff; cursor: pointer; transition: all .15s; }
        .pp-rate-opt input { display: none; }
        .pp-rate-opt b { font-size: 18px; color: var(--rc); }
        .pp-rate-opt span { font-size: 11.5px; color: #6b7280; }
        .pp-rate-opt:hover { border-color: var(--rc); }
        .pp-rate-opt:has(input:checked) { background: var(--rb); border-color: var(--rc); box-shadow: 0 0 0 1px var(--rc) inset; }
        .pp-rate-opt:has(input:checked) span { color: var(--rc); font-weight: 600; }
        .pp-rate-done { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: var(--rb); color: var(--rc); font-weight: 600; font-size: 13px; }
        .pp-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 9px; border: 0; font-size: 14px; font-weight: 700; cursor: pointer; }
        .pp-btn.is-approve { background: #059669; color: #fff; }
        .pp-btn.is-refuse { background: #fff; color: #b91c1c; border: 1.5px solid #fca5a5; }

        /* Modal */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; justify-content: center; align-items: center; }
        .modal-overlay.active { display: flex; }
        .modal-content { background: #FFF; padding: 30px; border-radius: 12px; width: 400px; max-width: 90%; box-shadow: 0 10px 25px rgba(0,0,0,0.1); text-align: center; }
        .modal-content h3 { margin-bottom: 15px; color: #1A1F36; font-size: 20px; font-weight: 700; }
        .modal-content p { color: #4B5563; font-size: 14px; margin-bottom: 25px; line-height: 1.5; }
        .modal-actions { display: flex; justify-content: center; gap: 15px; }
        .modal-btn { padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; border: none; }
        .modal-btn-cancel { background: #F3F4F6; color: #4B5563; }
        .modal-btn-confirm { background: #059669; color: #FFF; }

        /* Drag and Drop Global */
        .drag-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(11, 69, 126, 0.9); color: #FFF; z-index: 99999; justify-content: center; align-items: center; font-size: 28px; font-weight: bold; flex-direction: column; pointer-events: none; }
        .drag-overlay.active { display: flex; }
        .tox-tinymce { border-radius: 10px !important; border-color: #D1D5DB !important; }

        @media (max-width: 900px) {
            .container { padding: 20px 16px; }
            .ticket-grid { grid-template-columns: 1fr; }
            .ticket-head { flex-direction: column; align-items: flex-start; }
            .topbar { padding: 0 16px; }
            .logo { margin-right: 16px; }
            .nav-links { gap: 16px; }
            .user-name, .search-icon { display: none; }
        }
    </style>
</head>
<body>
    <div id="drag-overlay" class="drag-overlay">
        <i class="fa-solid fa-cloud-arrow-up" style="font-size: 80px; margin-bottom: 20px;"></i>
        Solte os arquivos para anexar
    </div>

    <?php require_once __DIR__ . '/_common.php'; painel_render_topbar($imp_stages !== null ? 'melhorias' : 'chamados', ['avatar_url' => $avatar_url, 'primeiro_nome' => $primeiro_nome, 'has_super_admin' => $has_super_admin], true, '?switch_to_admin=1&id=' . (int) $ticket_id); ?>

    <div class="container">
        <div class="breadcrumb">
            <?php if ($imp_stages !== null): ?>
                <a href="<?=$CFG_GLPI['root_doc']?>/plugins/painel/front/improvements.php">Melhorias</a>
            <?php else: ?>
                <a href="<?=$CFG_GLPI['root_doc']?>/">Chamados</a>
            <?php endif; ?>
            <i class="fa-solid fa-chevron-right"></i>
            <span><?=htmlspecialchars(str_replace(' > ', ' › ', $ticket_data['category_name'] ?? 'Sem categoria'))?></span>
        </div>

        <div class="ticket-head">
            <div>
                <div class="ticket-meta">
                    <b><?= $imp_stages !== null ? 'Melhoria #' . ($imp_number ?: (int) $ticket_data['id']) : $tk_label ?></b>
                    <?php if ($tk_was !== ''): ?><span title="O número deste chamado mudou"><?=htmlspecialchars($tk_was)?></span><?php endif; ?>
                    <span class="status-pill <?=$status_class?>"><?=$status_str?></span>
                    <span><?=date('d/m/Y H:i', strtotime($ticket_data['date']))?></span>
                </div>
                <h1 class="ticket-title"><?=htmlspecialchars($ticket_data['name'])?></h1>
            </div>
            <div class="head-actions">
                <a class="btn-icon" href="<?= $imp_stages !== null ? $CFG_GLPI['root_doc'] . '/plugins/painel/front/improvements.php' : $CFG_GLPI['root_doc'] . '/?chamados=1' ?>" title="<?= $imp_stages !== null ? 'Voltar para as melhorias' : 'Voltar para os chamados' ?>"><i class="fa-solid fa-reply"></i></a>
                <?php if ($imp_stages !== null): ?>
                    <?php if ($imp_can_cancel): ?>
                        <button type="button" class="btn-close-ticket is-cancel" onclick="openCancelModal()"><i class="fa-solid fa-ban"></i> Cancelar melhoria</button>
                    <?php endif; ?>
                <?php elseif ($is_open && $is_requester): ?>
                    <button type="button" class="btn-close-ticket" onclick="openCloseModal()">Encerrar Chamado</button>
                <?php elseif ($is_requester && $people_ok && (int) $ticket_data['status'] === 6 && (int) $ticket_data['is_deleted'] === 0): ?>
                    <button type="button" class="btn-close-ticket is-reopen" onclick="document.getElementById('reopen-modal').classList.add('active')"><i class="fa-solid fa-rotate-right"></i> Reabrir chamado</button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($tk_phases): ?>
            <div class="imp-steps is-phases" style="--n: <?= count($tk_phases) ?>">
                <?php foreach ($tk_phases as $step): ?>
                    <div class="imp-step is-<?= htmlspecialchars($step['state']) ?><?= $step['tone'] !== '' ? ' tone-' . htmlspecialchars($step['tone']) : '' ?>">
                        <i></i>
                        <b><?= htmlspecialchars($step['label']) ?></b>
                        <small><?= htmlspecialchars($step['sub']) ?></small>
                    </div>
                <?php endforeach; ?>
                <?php $tk_why = \GlpiPlugin\Ativacentral\TicketPhases::refusal($tk_phases); if ($tk_why !== ''): ?>
                    <div class="imp-why"><b>Motivo da recusa:</b> <?= htmlspecialchars($tk_why) ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($imp_stages !== null): ?>
            <div class="imp-steps<?= count($imp_stages) < 6 ? ' is-short' : '' ?>">
                <?php foreach ($imp_stages as $step): ?>
                    <div class="imp-step is-<?= htmlspecialchars($step['state']) ?>">
                        <i></i>
                        <b><?= htmlspecialchars($step['label']) ?></b>
                        <small><?= htmlspecialchars($step['sub']) ?></small>
                    </div>
                <?php endforeach; ?>
                <?php $imp_last = end($imp_stages); if (($imp_last['state'] ?? '') === 'no' && trim((string) ($imp_last['reason'] ?? '')) !== ''): ?>
                    <div class="imp-why"><b><?= ($imp_last['label'] ?? '') === 'Cancelada' ? 'Motivo do cancelamento' : 'Motivo da recusa' ?>:</b> <?= htmlspecialchars((string) $imp_last['reason']) ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($flash): ?>
            <div class="pp-flash is-<?= $flash[0] === 'ok' ? 'ok' : 'error' ?>"><i class="fa-solid <?= $flash[0] === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i> <?= htmlspecialchars((string) $flash[1]) ?></div>
        <?php endif; ?>
        <?php if ($is_viewer): ?>
            <div class="pp-banner"><i class="fa-solid fa-eye"></i> Você foi incluído como visualizador: pode acompanhar <?= $imp_stages !== null ? 'esta melhoria' : 'este chamado' ?>, mas não responder nem encerrar<?= $my_validation > 0 ? '; a aprovação abaixo é sua' : '' ?>.</div>
        <?php endif; ?>
        <?php if ($my_validation > 0): ?>
            <div class="pp-approve">
                <div class="pp-approve-head"><i class="fa-solid fa-user-check"></i><div><b><?= $imp_stages !== null ? 'Esta melhoria' : 'Este chamado' ?> aguarda a sua aprovação</b><span>Confira o pedido na conversa. Aprovado, segue para o T.I.; recusado, <?= $imp_stages !== null ? 'a melhoria é encerrada' : 'o chamado é encerrado' ?> e quem pediu vê o motivo.</span></div></div>
                <form method="POST" class="pp-approve-form">
                    <input type="hidden" name="_glpi_csrf_token" value="<?= Session::getNewCSRFToken() ?>">
                    <textarea name="val_reason" rows="2" placeholder="Comentário (obrigatório para recusar)"></textarea>
                    <div class="pp-approve-btns">
                        <button type="submit" name="val_refuse" value="1" class="pp-btn is-refuse" onclick="var t=this.form.val_reason; if(t.value.trim().length<3){t.focus(); t.placeholder='Conte o motivo para recusar'; return false;}"><i class="fa-solid fa-xmark"></i> Recusar</button>
                        <button type="submit" name="val_approve" value="1" class="pp-btn is-approve"><i class="fa-solid fa-check"></i> Aprovar</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <?php $tk_rating = (int) $ticket_data['status'] === 6 ? \GlpiPlugin\Ativacentral\People::rating((int) $ticket_id) : null; ?>
        <?php if ($tk_rating !== null): ?>
            <div class="pp-banner"><i class="fa-solid fa-star"></i> Entrega aprovada <?= (int) $tk_rating['users_id'] === (int) $uid ? 'por você' : 'pelo solicitante' ?> · nota
                <span class="pp-rate-done" style="--rc: <?= htmlspecialchars($tk_rating['color']) ?>; --rb: <?= htmlspecialchars($tk_rating['bg']) ?>"><?= (int) $tk_rating['rating'] ?> · <?= htmlspecialchars($tk_rating['label']) ?></span></div>
        <?php endif; ?>

        <div class="ticket-grid">
        <div class="card">
            <div class="card-title">Conversa</div>
            <div class="conversation">
            <?php foreach($timeline as $item):
                if ($item['type'] === 'Updates'):
                    $hidden = (int) $item['hidden'];
            ?>
                <div class="ac-tl<?= $hidden ? ' is-folded' : '' ?>">
                    <?php if ($hidden): ?><button type="button" class="ac-tl-more" onclick="this.parentNode.classList.remove('is-folded')"><span class="ac-tl-dot"><i class="ti ti-dots"></i></span> + <?= $hidden ?> <?= $hidden === 1 ? 'atualização anterior' : 'atualizações anteriores' ?></button><?php endif; ?>
                    <?php foreach ($item['updates'] as $k => $u):
                        $uts = strtotime((string) $u['date_raw']);
                        $uwhen = date('Y-m-d', $uts) === date('Y-m-d') ? date('H:i', $uts) : date('d/m/Y H:i', $uts);
                    ?>
                        <div class="ac-tl-ev is-<?= htmlspecialchars($u['kind']) ?><?= $k < $hidden ? ' is-old' : '' ?>">
                            <span class="ac-tl-dot"><i class="ti <?= htmlspecialchars($u['icon']) ?>"></i></span>
                            <span class="ac-tl-text"><?= $u['html'] ?></span>
                            <time title="<?= date('d/m/Y H:i', $uts) ?>"><?= $uwhen ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php continue; endif;
                $ts = strtotime($item['date']);
                $when = date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('d/m/Y H:i', $ts);
                if ($item['type'] === 'Event'):
            ?>
                <div class="msg-event"><i class="fa-solid fa-circle-info"></i> <span><?=htmlspecialchars($item['content'])?></span> <small title="<?=date('d/m/Y H:i', $ts)?>"><?=$when?></small></div>
            <?php continue; endif; ?>
                <div class="msg <?= $item['is_requester'] ? '' : 'is-staff' ?>">
                    <div class="msg-avatar"<?= $item['photo'] !== '' ? ' style="background: center / cover no-repeat url(\'' . htmlspecialchars($item['photo']) . '\'); color: transparent;"' : '' ?>><?=htmlspecialchars($item['initials'])?></div>
                    <div class="msg-main">
                        <div class="msg-head">
                            <div class="msg-author">
                                <?=htmlspecialchars($item['author'])?>
                                <?php if ($item['type'] === 'ITILSolution'): ?>
                                    <span class="tl-role is-solution">Solução</span>
                                <?php elseif(!$item['is_requester']): ?>
                                    <span class="tl-role">
                                        T.I.
                                        <div class="tooltip-card">
                                            <strong>Cargo</strong>
                                            <span><?=htmlspecialchars($item['cargo'] ?: 'Não informado')?></span>
                                            <strong>Setor</strong>
                                            <span><?=htmlspecialchars($item['setor'] ?: 'Não informado')?></span>
                                            <strong>Filial</strong>
                                            <span><?=htmlspecialchars($item['filial'] ?: 'Não informado')?></span>
                                        </div>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="msg-date" title="<?=date('d/m/Y H:i', $ts)?>"><?=$when?></div>
                        </div>
                        <div class="tl-body">
                            <?=preg_replace_callback('~(["\'])[^"\']*/front/document\.send\.php\?docid=(\d+)[^"\']*\1~i', static fn ($m) => $m[1] . htmlspecialchars($doc_url((int) $m[2])) . $m[1], html_entity_decode($item['content']))?>
                        </div>
                        <?php if(!empty($item['documents'])): ?>
                            <div class="attachments">
                                <?php foreach($item['documents'] as $doc): ?>
                                    <a href="<?=htmlspecialchars($doc_url((int) $doc['id']))?>" target="_blank" class="attachment-btn" title="<?=htmlspecialchars($doc['filename'])?>">
                                        <i class="fa-solid fa-file"></i>
                                        <?=htmlspecialchars(mb_strlen($doc['filename']) > 28 ? mb_substr($doc['filename'], 0, 25).'...' : $doc['filename'])?>
                                        <i class="fa-solid fa-download"></i>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>

        <!-- Formulário de Resposta -->
        <?php if ($is_open && !$is_requester): ?>
        <div class="closed-box">
            <i class="fa-solid fa-lock"></i>
            <b>Somente leitura</b>
            Respostas e encerramento ficam com o solicitante.
        </div>
        <?php elseif ($is_open): ?>
        <div class="reply-container">
            <form action="" method="POST" enctype="multipart/form-data" onsubmit="if (!replyHasContent(this)) { return false; } try { sessionStorage.setItem('ac-draft-ss-<?= (int)$ticket_id ?>-sent', '1'); } catch (e) {} return true;">
                <input type="hidden" name="tickets_id" value="<?=$ticket_id?>">
                <input type="hidden" name="_glpi_csrf_token" value="<?=Session::getNewCSRFToken()?>">

                <div class="reply-label">Sua resposta</div>
                <textarea id="reply-textarea" name="content" class="reply-textarea" placeholder="Responder... (ou só anexe um arquivo)"></textarea>

                <div class="file-list" id="file-list"></div>

                <div class="reply-actions">
                    <label class="btn-attach" onclick="addFileInput()">
                        <i class="fa-regular fa-file-lines"></i> Anexar arquivos
                    </label>
                    <div class="right-actions">
                        <button type="button" class="btn-cancel" onclick="clearReply()">Cancelar</button>
                        <button type="submit" name="add_reply" class="btn-send">Enviar</button>
                    </div>
                </div>

                <div id="file-inputs-container" style="display:none;"></div>
            </form>
        </div>

        <script>
            // Envia com texto ou so com arquivo; sem nenhum dos dois, avisa
            function replyHasContent(form) {
                var ed = typeof tinymce !== 'undefined' ? tinymce.get('reply-textarea') : null;
                var text = ed ? ed.getContent({ format: 'text' }).trim() : (document.getElementById('reply-textarea').value || '').trim();
                var files = Array.prototype.some.call(form.querySelectorAll('input[type=file]'), function (i) { return i.files && i.files.length > 0; });
                if (!text && !files) {
                    alert('Escreva uma resposta ou anexe um arquivo.');
                    return false;
                }
                return true;
            }
            let fileInputCounter = 0;
            
            function addFileInput() {
                const container = document.getElementById('file-inputs-container');
                const input = document.createElement('input');
                input.type = 'file';
                input.name = 'anexos[]';
                input.multiple = true;
                input.id = 'file-input-' + fileInputCounter;
                input.style.display = 'none';
                
                input.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        const fileList = document.getElementById('file-list');
                        for(let i=0; i<this.files.length; i++) {
                            const fileItem = document.createElement('div');
                            fileItem.className = 'file-item';
                            fileItem.innerHTML = '<span><i class="fa-solid fa-file" style="margin-right:8px;"></i>' + this.files[i].name + '</span> <i class="fa-solid fa-times remove-file" onclick="removeFileInput(\'' + input.id + '\', this)"></i>';
                            fileList.appendChild(fileItem);
                        }
                    }
                });
                
                container.appendChild(input);
                input.click();
                fileInputCounter++;
            }
            
            function removeFileInput(inputId, iconElement) {
                const input = document.getElementById(inputId);
                if (input) input.remove();
                iconElement.parentElement.remove();
            }
            
            // Drag & Drop e CTRL+V Globais
            const dragOverlay = document.getElementById('drag-overlay');
            let dragCounter = 0; // Para evitar piscar ao entrar em filhos
            
            document.addEventListener('dragenter', function(e) {
                e.preventDefault();
                dragCounter++;
                dragOverlay.classList.add('active');
            });
            
            document.addEventListener('dragleave', function(e) {
                e.preventDefault();
                dragCounter--;
                if (dragCounter === 0) {
                    dragOverlay.classList.remove('active');
                }
            });
            
            document.addEventListener('dragover', function(e) {
                e.preventDefault();
                e.stopPropagation();
            });
            
            document.addEventListener('drop', function(e) {
                e.preventDefault();
                e.stopPropagation();
                dragCounter = 0;
                dragOverlay.classList.remove('active');
                
                if (e.dataTransfer && e.dataTransfer.files.length > 0) {
                    handleGlobalFiles(e.dataTransfer.files);
                }
            });
            
            document.addEventListener('paste', function(e) {
                // Se o TinyMCE estiver focado num texto simples, ele vai processar,
                // mas se houver arquivos (Print Screen), nós capturamos globalmente.
                if (e.clipboardData && e.clipboardData.files.length > 0) {
                    handleGlobalFiles(e.clipboardData.files);
                }
            });
            
            function handleGlobalFiles(files) {
                const container = document.getElementById('file-inputs-container');
                const fileList = document.getElementById('file-list');
                
                const dataTransfer = new DataTransfer();
                for (let i = 0; i < files.length; i++) {
                    dataTransfer.items.add(files[i]);
                }
                
                const input = document.createElement('input');
                input.type = 'file';
                input.name = 'anexos[]';
                input.multiple = true;
                input.id = 'file-input-' + fileInputCounter;
                input.style.display = 'none';
                input.files = dataTransfer.files;
                
                for (let i=0; i<files.length; i++) {
                    const fileItem = document.createElement('div');
                    fileItem.className = 'file-item';
                    
                    // Mostra thumbnail se for imagem
                    let iconOrThumb = '<i class="fa-solid fa-file" style="margin-right:8px;"></i>';
                    if (files[i].type.startsWith('image/')) {
                        iconOrThumb = '<i class="fa-solid fa-image" style="margin-right:8px; color: #0b457e;"></i>';
                    }
                    
                    fileItem.innerHTML = '<span>' + iconOrThumb + files[i].name + '</span> <i class="fa-solid fa-times remove-file" onclick="removeFileInput(\'' + input.id + '\', this)"></i>';
                    fileList.appendChild(fileItem);
                }
                
                container.appendChild(input);
                fileInputCounter++;
                
                // Rola para a lista de arquivos para o usuário ver
                fileList.scrollIntoView({ behavior: 'smooth', block: 'end' });
            }
        </script>
        
        <!-- Editor Rich Text Nativo (TinyMCE) via CDN (mesma rede dos ícones que já funciona) -->
        <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.3/tinymce.min.js" referrerpolicy="origin"></script>
        
        <script>
            // Rascunho da resposta (localStorage): sobrevive a recarregar ou sair sem enviar.
            // Depois do envio (marca na sessionStorage) o rascunho e apagado.
            window.acDraft = function (editor, key) {
                var t = null;
                try {
                    if (sessionStorage.getItem(key + '-sent')) {
                        sessionStorage.removeItem(key + '-sent');
                        localStorage.removeItem(key);
                    }
                } catch (e) {}
                function save() {
                    clearTimeout(t);
                    t = setTimeout(function () {
                        try {
                            var txt = editor.getContent({ format: 'text' }).trim();
                            var html = editor.getContent();
                            if (txt || /<img/i.test(html)) { localStorage.setItem(key, html); } else { localStorage.removeItem(key); }
                        } catch (e) {}
                    }, 400);
                }
                editor.on('init', function () {
                    try {
                        var d = localStorage.getItem(key);
                        if (d && !editor.getContent({ format: 'text' }).trim()) {
                            editor.setContent(d);
                            editor.save();
                            var n = editor.getContainer();
                            if (n && n.parentNode) {
                                var h = document.createElement('div');
                                h.textContent = 'Rascunho recuperado: o que você escreveu antes foi mantido.';
                                h.style.cssText = 'font-size:12px;color:#0b457e;margin:0 0 6px;';
                                n.parentNode.insertBefore(h, n);
                                setTimeout(function () { h.remove(); }, 6000);
                            }
                        }
                    } catch (e) {}
                });
                editor.on('input keyup change undo redo SetContent', save);
                window.addEventListener('beforeunload', function () {
                    try { clearTimeout(t); var txt = editor.getContent({ format: 'text' }).trim(); if (txt) { localStorage.setItem(key, editor.getContent()); } } catch (e) {}
                });
            };
            window.onload = function() {
                if (typeof tinymce !== 'undefined') {
                    tinymce.init({
                        selector: '#reply-textarea',
                        plugins: 'image link lists table autolink paste',
                        toolbar: 'undo redo | bold italic underline | bullist numlist | link',
                        toolbar_location: 'bottom',
                        menubar: false,
                        statusbar: false,
                        paste_data_images: false, // Desativa imagens inline nativas
                        height: 170,
                        branding: false,
                        content_style: "html { cursor: text; } body { font-family: Inter, sans-serif; font-size: 14px; } img { max-width: 100%; max-height: 180px; object-fit: contain; border-radius: 6px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); margin: 5px 0; cursor: pointer; }",
                        setup: function (editor) {
                            editor.on('init', function() {
                                editor.getDoc().documentElement.addEventListener('click', function() {
                                    editor.focus();
                                });
                            });
                            
                            editor.on('change', function () {
                                editor.save();
                            });

                            // Rascunho: o que foi escrito fica guardado no navegador ate enviar
                            if (window.acDraft) { window.acDraft(editor, 'ac-draft-ss-<?= (int)$ticket_id ?>'); }
                            
                            // Redireciona a imagem colada no editor para a lista de anexos global
                            editor.on('paste', function (e) {
                                if (e.clipboardData && e.clipboardData.files.length > 0) {
                                    e.preventDefault();
                                    if (typeof handleGlobalFiles === 'function') {
                                        handleGlobalFiles(e.clipboardData.files);
                                    }
                                }
                            });
                            
                            // Redireciona a imagem arrastada no editor para a lista de anexos global
                            editor.on('drop', function (e) {
                                if (e.dataTransfer && e.dataTransfer.files.length > 0) {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    if (typeof handleGlobalFiles === 'function') {
                                        handleGlobalFiles(e.dataTransfer.files);
                                    }
                                }
                            });
                        }
                    });
                } else {
                    console.error("TinyMCE não conseguiu ser carregado.");
                }
            };
        </script>
        <?php elseif ($awaiting_delivery && $is_requester && $people_ok): ?>
        <?php // Aceite da entrega: compacto, embaixo da conversa ?>
        <form method="POST" class="dl-box">
            <input type="hidden" name="_glpi_csrf_token" value="<?= Session::getNewCSRFToken() ?>">
            <div class="dl-msg"><i class="fa-solid fa-clipboard-check"></i> O T.I. finalizou <?= $imp_stages !== null ? 'esta melhoria' : 'este chamado' ?>. Dê uma nota e aprove, ou recuse contando o que faltou.</div>
            <div class="dl-row">
                <div class="dl-rate">
                    <?php foreach (\GlpiPlugin\Ativacentral\ProjectClosure::RATINGS as $rn => $rr): ?>
                        <label title="<?= htmlspecialchars($rr[0]) ?>" style="--rc: <?= htmlspecialchars($rr[1]) ?>; --rb: <?= htmlspecialchars($rr[2]) ?>">
                            <input type="radio" name="delivery_rating" value="<?= (int) $rn ?>"><span><?= (int) $rn ?></span>
                        </label>
                    <?php endforeach; ?>
                    <em class="dl-lbl"></em>
                </div>
                <div class="dl-btns">
                    <button type="submit" name="refuse_delivery" value="1" class="dl-btn is-no" onclick="return dlCheck(this.form, false);"><i class="fa-solid fa-rotate-left"></i> Recusar</button>
                    <button type="submit" name="approve_delivery" value="1" class="dl-btn is-ok" onclick="return dlCheck(this.form, true);"><i class="fa-solid fa-check"></i> Aprovar</button>
                </div>
            </div>
            <textarea name="delivery_comment" rows="2" placeholder="Comentário (obrigatório para recusar ou com nota até 3)"></textarea>
        </form>
        <div class="dl-modal" id="dl-modal" hidden>
            <div class="dl-modal-card" role="alertdialog" aria-modal="true" aria-labelledby="dl-modal-t">
                <div class="dl-modal-ic"><i class="fa-solid fa-circle-exclamation"></i></div>
                <h4 id="dl-modal-t"></h4>
                <p id="dl-modal-p"></p>
                <button type="button" class="dl-btn is-ok" id="dl-modal-ok">Entendi</button>
            </div>
        </div>
        <script>
            // Aviso na tela quando falta a nota ou a justificativa
            var dlModal = document.getElementById('dl-modal'), dlAfter = null;
            function dlWarn(title, text, after) {
                document.getElementById('dl-modal-t').textContent = title;
                document.getElementById('dl-modal-p').textContent = text;
                dlAfter = after || null;
                dlModal.hidden = false;
                document.getElementById('dl-modal-ok').focus();
            }
            function dlClose() {
                dlModal.hidden = true;
                if (dlAfter) { dlAfter(); dlAfter = null; }
            }
            document.getElementById('dl-modal-ok').addEventListener('click', dlClose);
            dlModal.addEventListener('click', function (e) { if (e.target === dlModal) { dlClose(); } });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !dlModal.hidden) { dlClose(); } });
            function dlCheck(f, approve) {
                var t = f.delivery_comment, box = f.querySelector('.dl-rate');
                if (!approve) {
                    if (!t.value.trim()) {
                        dlWarn('Conte o que faltou', 'Para recusar a entrega, escreva no comentário o que ainda não foi resolvido.', function () { t.focus(); });
                        return false;
                    }
                    return true;
                }
                var p = f.querySelector('input[name=delivery_rating]:checked');
                if (!p) {
                    box.classList.add('is-need');
                    dlWarn('Escolha uma nota', 'Para aprovar a entrega, selecione uma nota de 1 a 5 de como foi o atendimento.');
                    return false;
                }
                if (+p.value <= 3 && t.value.trim().length < 5) {
                    dlWarn('Justifique a nota', 'Você deu nota ' + p.value + ' (' + p.closest('label').title + '). Conte no comentário o que pode melhorar para podermos aprovar com essa nota.', function () { t.focus(); });
                    return false;
                }
                return true;
            }
            document.querySelectorAll('.dl-rate input').forEach(function (i) {
                i.addEventListener('change', function () {
                    var box = i.closest('.dl-rate');
                    box.classList.remove('is-need');
                    box.querySelector('.dl-lbl').textContent = i.closest('label').title;
                });
            });
        </script>
        <?php else: ?>
        <div class="closed-box">
            <i class="fa-solid fa-lock"></i>
            <?php if ($awaiting_delivery): ?>
            <b>Aguardando aprovação da entrega</b>
            O T.I. finalizou <?= $imp_stages !== null ? 'a melhoria' : 'o chamado' ?> e o solicitante está conferindo a solução.
            <?php else: ?>
            <b><?= $imp_stages !== null ? 'Melhoria encerrada' : 'Chamado encerrado' ?></b>
            <?= $imp_stages !== null ? 'Esta melhoria já foi encerrada' : 'Este chamado já foi encerrado' ?> e não pode receber novas interações.
            <?php endif; ?>
        </div>
        <?php endif; ?>
        </div>

        <aside class="card info-card">
            <h3>Informações</h3>
            <div class="info-item"><small>Solicitante</small><span><?=htmlspecialchars($people_req ? $people_req[0] : '—')?></span></div>
            <div class="info-item"><small>Responsável</small><span><?=htmlspecialchars($people_resp ? $people_resp[0] : 'Aguardando atendente')?></span></div>
            <?php if ($people_view): ?><div class="info-item"><small>Visualizadores</small><span><?=htmlspecialchars(implode(', ', $people_view))?></span></div><?php endif; ?>
            <div class="info-item"><small>Departamento</small><span><?=htmlspecialchars($dept ?: 'Não informado')?></span></div>
            <?php if (class_exists(\GlpiPlugin\Ativacentral\Statuses::class)):
                $tkHasTech = countElementsInTable('glpi_tickets_users', ['tickets_id' => (int) $ticket_id, 'type' => 2]) + countElementsInTable('glpi_groups_tickets', ['tickets_id' => (int) $ticket_id, 'type' => 2]) > 0;
                $tkSit = \GlpiPlugin\Ativacentral\Statuses::SITUATIONS[\GlpiPlugin\Ativacentral\Statuses::situation((int) $ticket_data['status'], $tkHasTech)][0]; ?>
                <div class="info-item"><small>Situação</small><span><?=htmlspecialchars($tkSit)?></span></div>
            <?php endif; ?>
            <div class="info-item"><small>Categoria</small><span><?=htmlspecialchars(str_replace(' > ', ' › ', $ticket_data['category_name'] ?? '') ?: 'Sem categoria')?></span></div>
            <?php $tkModule = class_exists(\GlpiPlugin\Ativacentral\TicketCategories::class) ? \GlpiPlugin\Ativacentral\TicketCategories::module((int) $ticket_id) : ''; ?>
            <?php if ($tkModule !== ''): ?><div class="info-item"><small>Módulo</small><span><?=htmlspecialchars($tkModule)?></span></div><?php endif; ?>
            <div class="info-item"><small>Prioridade</small><span><?=htmlspecialchars(Ticket::getPriorityName((int) $ticket_data['priority']))?></span></div>
            <hr class="info-sep">
            <button type="button" class="info-toggle" aria-expanded="true" onclick="var m=document.getElementById('info-more');m.hidden=!m.hidden;this.setAttribute('aria-expanded', String(!m.hidden));">
                Mais detalhes <i class="fa-solid fa-chevron-up"></i>
            </button>
            <div class="info-more" id="info-more">
                <div class="info-item"><small><?= $imp_stages !== null ? 'Tipo:' : 'Tipo de Chamado:' ?></small><span><?=htmlspecialchars(painel_ticket_kind_label((int) $ticket_id, (int) $ticket_data['type']))?></span></div>
                <div class="info-item"><small>Aberto em</small><span><?=date('d/m/Y H:i', strtotime($ticket_data['date']))?></span></div>
            </div>
        </aside>
        </div>

    </div>
    <div class="modal-overlay" id="close-modal">
        <div class="modal-content">
            <h3>Encerrar Chamado</h3>
            <p>Você tem certeza que deseja encerrar este chamado? Esta ação não pode ser desfeita.</p>
            <div class="modal-actions">
                <button type="button" class="modal-btn modal-btn-cancel" onclick="closeCloseModal()">Não</button>
                <form method="POST" style="margin: 0;">
                    <input type="hidden" name="_glpi_csrf_token" value="<?=Session::getNewCSRFToken()?>">
                    <button type="submit" name="close_ticket" value="1" class="modal-btn modal-btn-confirm">Sim</button>
                </form>
            </div>
        </div>
    </div>
    <?php if ($imp_stages === null && $is_requester && (int) $ticket_data['status'] === 6): ?>
    <div class="modal-overlay" id="reopen-modal">
        <div class="modal-content">
            <h3>Reabrir chamado</h3>
            <p>O chamado volta para o T.I. Conte o que ainda precisa ser resolvido:</p>
            <form method="POST" style="margin: 0;">
                <input type="hidden" name="_glpi_csrf_token" value="<?=Session::getNewCSRFToken()?>">
                <textarea name="reopen_reason" class="cancel-reason" rows="3" required minlength="3" placeholder="Ex.: o problema voltou a acontecer hoje de manhã…"></textarea>
                <div class="modal-actions">
                    <button type="button" class="modal-btn modal-btn-cancel" onclick="document.getElementById('reopen-modal').classList.remove('active')">Voltar</button>
                    <button type="submit" name="reopen_ticket" value="1" class="modal-btn modal-btn-confirm">Reabrir chamado</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($imp_stages !== null && $imp_can_cancel): ?>
    <div class="modal-overlay" id="cancel-modal">
        <div class="modal-content">
            <h3>Cancelar melhoria</h3>
            <p>A melhoria fica como Cancelada e sai da fila do T.I. Conte o motivo:</p>
            <form method="POST" style="margin: 0;">
                <input type="hidden" name="_glpi_csrf_token" value="<?=Session::getNewCSRFToken()?>">
                <textarea name="cancel_reason" class="cancel-reason" rows="3" required minlength="3" placeholder="Ex.: não precisamos mais, foi resolvido de outro jeito…"></textarea>
                <div class="modal-actions">
                    <button type="button" class="modal-btn modal-btn-cancel" onclick="closeCancelModal()">Voltar</button>
                    <button type="submit" name="cancel_improvement" value="1" class="modal-btn modal-btn-confirm is-danger">Cancelar melhoria</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        function clearReply() {
            if (typeof tinymce !== 'undefined' && tinymce.get('reply-textarea')) {
                tinymce.get('reply-textarea').setContent('');
            }
            try { localStorage.removeItem('ac-draft-ss-<?= (int)$ticket_id ?>'); } catch (e) {}
            var ta = document.getElementById('reply-textarea');
            if (ta) { ta.value = ''; }
            var fl = document.getElementById('file-list');
            if (fl) { fl.innerHTML = ''; }
            var fc = document.getElementById('file-inputs-container');
            if (fc) { fc.innerHTML = ''; }
        }
        function openCloseModal() {
            document.getElementById('close-modal').classList.add('active');
        }
        function closeCloseModal() {
            document.getElementById('close-modal').classList.remove('active');
        }
        function openCancelModal() {
            document.getElementById('cancel-modal').classList.add('active');
            var ta = document.querySelector('#cancel-modal textarea');
            if (ta) { ta.focus(); }
        }
        function closeCancelModal() {
            document.getElementById('cancel-modal').classList.remove('active');
        }
    </script>
<?php include __DIR__ . '/_submit_guard.php'; ?>
</body>
</html>
