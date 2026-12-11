<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\TicketsList;

include '../../../inc/includes.php';

// Carimbo da lista de Chamados: a tela aberta consulta a cada 15 s e se
// atualiza sozinha quando chega chamado novo ou alguma mudanca.
Session::checkCentralAccess();
// So le: solta a sessao na hora para a consulta nao segurar outras abas da pessoa
session_write_close();
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['stamp' => TicketsList::stamp()]);
