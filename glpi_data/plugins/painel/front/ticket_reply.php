<?php
if (!defined('GLPI_ROOT')) {
    include ("../../../inc/includes.php");
}
Session::checkLoginUser();

// Arquivo sozinho tambem vale: a mensagem vira a lista dos arquivos enviados
$reply_files = [];
foreach ((array) ($_FILES['anexos']['name'] ?? []) as $i => $fname) {
    if ((string) $fname !== '' && (int) ($_FILES['anexos']['error'][$i] ?? 1) === UPLOAD_ERR_OK) {
        $reply_files[] = (string) $fname;
    }
}
$reply_text = trim(strip_tags((string) ($_POST['content'] ?? '')));
if (isset($_POST['add_reply']) && isset($_POST['tickets_id']) && ($reply_text !== '' || $reply_files !== [])) {
    
    $ticket_id = intval($_POST['tickets_id']);
    $content = $reply_text !== '' ? $_POST['content']
        : (count($reply_files) === 1 ? 'Arquivo enviado: ' : 'Arquivos enviados: ') . htmlescape(implode(', ', $reply_files));
    $uid = Session::getLoginUserID();

    // Visualizador so acompanha: responde so o solicitante
    if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket_id, 'users_id' => $uid, 'type' => 1]) === 0) {
        global $CFG_GLPI;
        Html::redirect($CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . $ticket_id);
    }
    
    // Mesma mensagem mandada de novo logo depois (ex.: rascunho recuperado): ja esta na conversa
    if ($reply_files === []) {
        global $DB, $CFG_GLPI;
        $plain = static fn (string $h): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach ($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket_id, 'is_private' => 0], 'ORDER' => 'id DESC', 'LIMIT' => 1]) as $last) {
            if ((int) $last['users_id'] === (int) $uid && strtotime((string) $last['date_creation']) > strtotime((string) $_SESSION['glpi_currenttime']) - 120
                && $plain((string) $last['content']) === $plain((string) $content)) {
                header('Location: ' . $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . $ticket_id);
                exit;
            }
        }
    }

    // Identifica qual o perfil ativo NO MOMENTO do envio (para separar Atendente e Usuário na mesma conta)
    if (isset($_SESSION['glpiactiveprofile']) && $_SESSION['glpiactiveprofile']['interface'] == 'central') {
        $content .= "\n<!-- ATENDENTE_REPLY -->";
    } else {
        $content .= "\n<!-- USER_REPLY -->";
    }
    
    // 1. Adiciona o Followup
    $fup = new ITILFollowup();
    $fup_id = $fup->add([
        'itemtype' => 'Ticket',
        'items_id' => $ticket_id,
        'content'  => $content,
        'users_id' => $uid,
        'is_private' => 0,
        'requesttypes_id' => 1 // Helpdesk
    ]);
    
    // 2. Processa os Anexos (se houver)
    if ($fup_id && isset($_FILES['anexos']) && !empty($_FILES['anexos']['name'][0])) {
        $doc = new Document();
        $docitem = new Document_Item();
        
        $files = $_FILES['anexos'];
        $count = count($files['name']);
        
        for ($i = 0; $i < $count; $i++) {
            if ($files['error'][$i] == UPLOAD_ERR_OK) {
                $tmp_name = $files['tmp_name'][$i];
                $original_name = $files['name'][$i];
                
                // Gera nome único para evitar colisão na pasta temporária
                $unique_name = uniqid('anexo_') . '_' . $original_name;
                $glpi_tmp_path = GLPI_TMP_DIR . '/' . $unique_name;
                
                // Move o arquivo PHP temporário para a pasta temporária do GLPI
                if (move_uploaded_file($tmp_name, $glpi_tmp_path)) {
                    // Adiciona o documento no GLPI
                    $doc_input = [
                        'name' => $original_name, // Nome real para exibir no painel
                        'documentcategories_id' => 0,
                        'entities_id' => 0,
                        '_filename' => [$unique_name] // GLPI vai buscar em GLPI_TMP_DIR/unique_name
                    ];
                    
                    $new_doc_id = $doc->add($doc_input);
                    
                    // Vincula o documento ao Followup
                    if ($new_doc_id) {
                        $docitem->add([
                            'documents_id' => $new_doc_id,
                            'itemtype' => 'ITILFollowup',
                            'items_id' => $fup_id,
                            'users_id' => $uid,
                            'entities_id' => 0
                        ]);
                    }
                }
            }
        }
    }
    
    // Redireciona de volta para o chamado
    global $CFG_GLPI;
    header("Location: " . $CFG_GLPI['root_doc'] . "/front/ticket.form.php?id=" . $ticket_id);
    exit;
} else {
    global $CFG_GLPI;
    header("Location: " . $CFG_GLPI['root_doc'] . "/?chamados=1");
    exit;
}
