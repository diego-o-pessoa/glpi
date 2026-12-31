<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\Desk;
use GlpiPlugin\Ativacentral\DeskApi;
use GlpiPlugin\Ativacentral\DeskClients;
use GlpiPlugin\Ativacentral\DeskJanet;
use GlpiPlugin\Ativacentral\DeskRelease;
use GlpiPlugin\Ativacentral\DeskTasks;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativacentral\TicketView;

include '../../../inc/includes.php';

// API JSON do programa Ativa Atendimento (sessao do GLPI, so para o T.I.).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$csrf = null;
$out = static function (int $code, array $data) use (&$csrf): void {
    http_response_code($code);
    $data['csrf'] = $csrf ?? (Session::getLoginUserID() ? Session::getNewCSRFToken() : '');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

if (!Session::getLoginUserID()) {
    $out(401, ['ok' => false, 'error' => 'login']);
    return;
}
Desk::useCentralProfile();
if (Session::getCurrentInterface() !== 'central' || !Desk::allowed()) {
    $out(403, ['ok' => false, 'error' => 'O Ativa Atendimento é só para o T.I.', 'name' => DeskApi::me()['name']]);
    return;
}
Desk::touchApp();
DeskClients::touch();

$a = (string) ($_GET['a'] ?? '');
// Leitura (lista, carimbo, avisos, chamado, download...) solta a sessao ja:
// o PHP trava o arquivo da sessao durante a requisicao inteira, e o programa
// consulta a cada 5 s. Uma requisicao lenta (ex.: download do instalador numa
// rede ruim) fazia as seguintes esperarem a trava por minutos, cada uma
// prendendo um processo do Apache, ate esgotar todos e o GLPI cair para todos.
if (!in_array($a, ['act', 'task_act', 'project_act', 'delete', 'remote_act', 'janet_ask', 'janet_action', 'janet_cancel'], true)) {
    $csrf = Session::getNewCSRFToken();
    session_write_close();
}
try {
    switch ($a) {
        case 'me':
            $out(200, ['ok' => true] + DeskApi::me());
            return;
        case 'list':
            $out(200, ['ok' => true, 'rows' => Desk::rows()]);
            return;
        case 'overview':
            $out(200, ['ok' => true, 'overview' => GlpiPlugin\Ativacentral\DeskOverview::data((int) ($_GET['days'] ?? 7))]);
            return;
        case 'stamp':
            $out(200, ['ok' => true, 'stamp' => Desk::stamp()]);
            return;
        case 'notif':
            $out(200, ['ok' => true, 'update_now' => DeskClients::takeRequest()] + Desk::notices());
            return;
        case 'remote':
        case 'remote_act':
            // Acesso remoto pelo chamado (Ativa Remote): pedir, acompanhar e abrir o RustDesk
            $out(200, GlpiPlugin\Ativacentral\RemoteAccess::api($a === 'remote_act' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : null, $_GET));
            return;
        case 'project_act':
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $out(405, ['ok' => false, 'error' => 'Use POST.']);
                return;
            }
            $pid = (int) ($_POST['id'] ?? 0);
            try {
                $msg = Desk::projectAct($pid, $_POST);
            } catch (InvalidArgumentException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
                return;
            }
            $out(200, ['ok' => true, 'message' => $msg, 'project' => Desk::project($pid)]);
            return;
        case 'project':
            $proj = Desk::project((int) ($_GET['id'] ?? 0));
            $out($proj === null ? 404 : 200, $proj === null ? ['ok' => false, 'error' => 'Projeto não encontrado.'] : ['ok' => true, 'project' => $proj]);
            return;
        case 'task':
        case 'task_act':
            $loaded = DeskTasks::load((int) ($_GET['id'] ?? $_POST['id'] ?? 0));
            if ($loaded === null) {
                $out(404, ['ok' => false, 'error' => 'Tarefa não encontrada.']);
                return;
            }
            [$task, $proj] = $loaded;
            $msg = '';
            if ($a === 'task_act') {
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    $out(405, ['ok' => false, 'error' => 'Use POST.']);
                    return;
                }
                try {
                    $msg = DeskTasks::act($task, $proj, $_POST, $_FILES);
                } catch (InvalidArgumentException $e) {
                    $out(200, ['ok' => false, 'error' => $e->getMessage()]);
                    return;
                }
                $task->getFromDB((int) $task->getID());
            }
            $out(200, ['ok' => true, 'message' => $msg, 'task' => DeskTasks::data($task, $proj)]);
            return;
        case 'janet_ask':
        case 'janet_action':
        case 'janet_cancel':
            // Janet IA no programa (mesmas conversas e regras do navegador)
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $out(405, ['ok' => false, 'error' => 'Use POST.']);
                return;
            }
            try {
                if ($a === 'janet_ask') {
                    $out(200, ['ok' => true, 'janet' => DeskJanet::ask($_POST, (array) ($_FILES['files'] ?? []))]);
                } elseif ($a === 'janet_action') {
                    $out(200, ['ok' => true, 'janet' => ['action' => DeskJanet::action((int) ($_POST['action_id'] ?? 0), (string) ($_POST['do'] ?? ''))]]);
                } else {
                    DeskJanet::cancel((int) ($_POST['job'] ?? 0));
                    $out(200, ['ok' => true]);
                }
            } catch (InvalidArgumentException | RuntimeException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
            }
            return;
        case 'janet_poll':
            try {
                $out(200, ['ok' => true, 'janet' => DeskJanet::poll((int) ($_GET['job'] ?? 0))]);
            } catch (InvalidArgumentException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
            }
            return;
        case 'janet_refs':
            try {
                $out(200, ['ok' => true, 'janet' => ['refs' => DeskJanet::refs((string) ($_GET['q'] ?? ''), (string) ($_GET['kind'] ?? ''))]]);
            } catch (InvalidArgumentException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
            }
            return;
        case 'janet_stamp':
            try {
                $out(200, ['ok' => true, 'janet' => ['stamp' => DeskJanet::stamp((int) ($_GET['c'] ?? 0))]]);
            } catch (InvalidArgumentException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
            }
            return;
        case 'janet_load':
            try {
                $c = (int) ($_GET['c'] ?? 0);
                $conv = $c > 0 ? DeskJanet::load($c) : null;
                $out(200, ['ok' => true, 'janet' => ['conversation' => $conv, 'list' => DeskJanet::conversations()]]);
            } catch (InvalidArgumentException $e) {
                $out(200, ['ok' => false, 'error' => $e->getMessage()]);
            }
            return;
        case 'update':
            $out(200, ['ok' => true, 'update' => DeskRelease::info()]);
            return;
        case 'update_report':
            DeskClients::report((string) ($_GET['state'] ?? ''), (string) ($_GET['note'] ?? ''));
            $out(200, ['ok' => true]);
            return;
        case 'update_get':
            header_remove('Content-Type');
            if (!DeskRelease::send()) {
                $out(404, ['ok' => false, 'error' => 'Nenhuma versão publicada.']);
            }
            return;
        case 'log':
            // Log de alteracoes do chamado/melhoria (historico do GLPI + campos da melhoria)
            $tk = new Ticket();
            if (!$tk->getFromDB((int) ($_GET['id'] ?? 0)) || !$tk->canViewItem()) {
                $out(404, ['ok' => false, 'error' => 'Chamado não encontrado.']);
                return;
            }
            $out(200, ['ok' => true, 'log' => GlpiPlugin\Ativacentral\ImprovementLog::entries($tk)]);
            return;
        case 'account':
        case 'account_act':
            // Acesso Microsoft do onboarding (Ativa Usuarios); criar demora, por isso a sessao ja foi solta
            $tk = new Ticket();
            if (!$tk->getFromDB((int) ($_GET['id'] ?? $_POST['id'] ?? 0)) || !$tk->canViewItem()) {
                $out(404, ['ok' => false, 'error' => 'Chamado não encontrado.']);
                return;
            }
            $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
            $res = DeskApi::account($tk, $a === 'account_act' && $post ? $_POST : null);
            $out(200, $res);
            return;
        case 'delete':
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                $out(405, ['ok' => false, 'error' => 'Use POST.']);
                return;
            }
            $res = Desk::purge(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))));
            $msg = $res['done'] === 1 ? 'Chamado excluído.' : $res['done'] . ' chamados excluídos.';
            if ($res['denied'] > 0) {
                $msg .= ' ' . $res['denied'] . ' sem permissão para excluir.';
            }
            $out(200, ['ok' => $res['done'] > 0, 'message' => $msg, 'error' => $res['done'] > 0 ? '' : $msg, 'rows' => Desk::rows()]);
            return;
        case 'reply_check':
            // Confere a 1a resposta antes do envio (so avalia; a sessao ja foi solta)
            $tk = new Ticket();
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !$tk->getFromDB((int) ($_POST['id'] ?? 0)) || !$tk->canViewItem()) {
                $out(404, ['ok' => false, 'error' => 'Chamado não encontrado.']);
                return;
            }
            $out(200, ['ok' => true, 'check' => GlpiPlugin\Ativacentral\FirstReply::check($tk, (string) ($_POST['content'] ?? ''), !empty($_POST['files']))]);
            return;
        case 'ticket':
        case 'act':
            $ticket = new Ticket();
            $id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
            if ($id <= 0 || !$ticket->getFromDB($id) || !$ticket->canViewItem()) {
                $out(404, ['ok' => false, 'error' => 'Chamado não encontrado.']);
                return;
            }
            if ($a === 'act') {
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                    $out(405, ['ok' => false, 'error' => 'Use POST.']);
                    return;
                }
                // Versao antiga nao confere a 1a resposta antes: segura uma vez aqui, antes de guardar os arquivos
                $act = (string) ($_POST['ticket_action'] ?? '');
                if (($act === 'solve' || ($act === 'reply' && empty($_POST['is_private']))) && !DeskClients::atLeast('1.11.18')) {
                    $why = GlpiPlugin\Ativacentral\FirstReply::hold($ticket, (string) ($_POST[$act === 'solve' ? 'solution' : 'content'] ?? ''), !empty($_FILES['files']['name'][0]));
                    if ($why !== '') {
                        $out(200, ['ok' => false, 'error' => $why]);
                        return;
                    }
                }
                // Arquivos enviados pelo programa (Ctrl+V de print, arrastar, clipe): viram anexos da resposta
                if (!empty($_FILES['files']['name']) && is_array($_FILES['files']['name'])) {
                    foreach ($_FILES['files']['name'] as $i => $fname) {
                        if ((int) ($_FILES['files']['error'][$i] ?? 1) !== UPLOAD_ERR_OK || (string) $fname === '') {
                            continue;
                        }
                        $prefix = uniqid('desk_') . '_';
                        $tmp = $prefix . preg_replace('/[^\w.\-]+/u', '_', basename((string) $fname));
                        if (move_uploaded_file((string) $_FILES['files']['tmp_name'][$i], GLPI_TMP_DIR . '/' . $tmp)) {
                            $_POST['_filename'][] = $tmp;
                            $_POST['_prefix_filename'][] = $prefix;
                        }
                    }
                }
                try {
                    $msg = TicketView::handle($ticket, DeskApi::keepBlankLines($_POST));
                } catch (InvalidArgumentException $e) {
                    $out(200, ['ok' => false, 'error' => $e->getMessage()]);
                    return;
                }
                $ticket->getFromDB($id);
                $out(200, ['ok' => true, 'message' => $msg, 'ticket' => DeskApi::ticket($ticket)]);
                return;
            }
            $out(200, ['ok' => true, 'ticket' => DeskApi::ticket($ticket)]);
            return;
    }
    $out(400, ['ok' => false, 'error' => 'Ação inválida.']);
} catch (Throwable $e) {
    Toolbox::logInFile('ativacentral', 'desk.api: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $out(500, ['ok' => false, 'error' => 'Erro no GLPI: ' . $e->getMessage()]);
}
