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

$res = GlpiPlugin\Ativacentral\Desk::purge($ids);
$done = $res['done'];
$denied = $res['denied'];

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
