<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\NotificationsMenu;

include '../../../inc/includes.php';

// Dados do mini menu do sino (barra do topo), em JSON.
Session::checkCentralAccess();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(NotificationsMenu::data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
