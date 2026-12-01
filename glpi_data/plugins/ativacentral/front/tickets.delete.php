<?php

declare(strict_types=1);

include '../../../inc/includes.php';

// Exclui de vez (sem lixeira) um ou varios chamados/melhorias.
Session::checkCentralAccess();

$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
$back = (string) ($_POST['back'] ?? '');
if ($back === '' || !str_starts_with($back, '/') || str_starts_with($back, '//')) {
    $back = GlpiPlugin\Ativacentral\TicketsList::url();
}

global $DB;
$done = 0;
$denied = 0;
foreach ($ids as $id) {
    $ticket = new Ticket();
    if (!$ticket->getFromDB($id) || !$ticket->canPurgeItem()) {
        $denied++;
        continue;
    }
    if ($ticket->delete(['id' => $id], true)) {
        $done++;
        // Limpa os dados do Ativa Central ligados ao chamado
        foreach (['glpi_plugin_ativacentral_improvements', 'glpi_plugin_ativacentral_ticketkinds', 'glpi_plugin_ativacentral_ticketevents'] as $table) {
            if ($DB->tableExists($table) && $DB->fieldExists($table, 'tickets_id')) {
                $DB->delete($table, ['tickets_id' => $id]);
            }
        }
    }
}

if ($done > 0) {
    Session::addMessageAfterRedirect(htmlescape($done === 1 ? 'Chamado excluído.' : $done . ' chamados excluídos.'));
}
if ($denied > 0) {
    Session::addMessageAfterRedirect(htmlescape($denied . ' sem permissão para excluir.'), false, ERROR);
}
if ($ids === []) {
    Session::addMessageAfterRedirect(htmlescape('Nenhum chamado selecionado.'), false, ERROR);
}
Html::redirect($back);
