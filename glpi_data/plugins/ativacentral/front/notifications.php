<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\NotificationsMenu;

include '../../../inc/includes.php';

// Dados do mini menu do sino (barra do topo), em JSON.
Session::checkCentralAccess();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// seen=1: abriu o sino (some o numero); clear=1: botao Limpar.
$mode = isset($_GET['clear']) ? 'clear' : (isset($_GET['seen']) ? 'seen' : '');
echo json_encode(NotificationsMenu::data($mode), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
