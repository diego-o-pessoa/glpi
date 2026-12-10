<?php
// Sugestoes da base de conhecimento enquanto o usuario abre o chamado ("Isso resolve?")
if (!defined('GLPI_ROOT')) {
    include ("../../../inc/includes.php");
}
header('Content-Type: application/json');
Session::checkLoginUser();
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 600);
$items = ($q !== '' && class_exists(\GlpiPlugin\Ativacentral\KbSuggest::class)) ? \GlpiPlugin\Ativacentral\KbSuggest::search($q) : [];
echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE);
