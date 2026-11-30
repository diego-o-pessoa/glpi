<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\NotificationsMenu;

include '../../../inc/includes.php';

// Dados do mini menu do sino (barra do topo), em JSON.
Session::checkCentralAccess();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$data = NotificationsMenu::data();
// Abriu o sino: os avisos "voce foi adicionado" deixam de contar na bolinha.
if (isset($_GET['seen'])) {
    NotificationsMenu::markSeen();
}
echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
