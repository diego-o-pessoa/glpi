<?php
// Abre o aviso do sino: marca como visto e segue para o link.
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}
Session::checkLoginUser();

global $DB, $CFG_GLPI;
$uid = (int) Session::getLoginUserID();
$id = (int) ($_GET['id'] ?? 0);
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$target = $root . '/plugins/painel/front/overview.php';
$table = 'glpi_plugin_ativacentral_notifications';

if ($id > 0 && $DB->tableExists($table)) {
    $row = $DB->request(['FROM' => $table, 'WHERE' => ['id' => $id, 'users_id' => $uid], 'LIMIT' => 1])->current();
    if ($row) {
        if ($row['seen_at'] === null) {
            $DB->update($table, ['seen_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        }
        $url = (string) $row['url'];
        // So segue links do proprio GLPI (relativos ou do mesmo host).
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $local = str_starts_with($url, '/') && !str_starts_with($url, '//');
        if ($url !== '' && ($local || ($base !== '' && str_starts_with($url, $base . '/')))) {
            $target = $url;
        }
    }
}
Html::redirect($target);
