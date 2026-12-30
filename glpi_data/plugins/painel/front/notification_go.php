<?php
// Sino do Self-Service: abre o aviso (marca como visto e segue para o link)
// ou, com act=, marca tudo como visto / apaga um / apaga todos (JSON).
if (!defined('GLPI_ROOT')) {
    include("../../../inc/includes.php");
}
Session::checkLoginUser();

global $DB, $CFG_GLPI;
$uid = (int) Session::getLoginUserID();
$id = (int) ($_GET['id'] ?? 0);
$root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
// Sem aviso (ex.: "mais N novidades" da notificacao do Windows): pagina inicial de cada interface.
$target = Session::getCurrentInterface() === 'helpdesk'
    ? $root . '/plugins/painel/front/overview.php'
    : $root . '/plugins/ativacentral/front/home.php';
$table = 'glpi_plugin_ativacentral_notifications';
$has = $DB->tableExists($table);

$act = (string) ($_GET['act'] ?? '');
if ($act !== '') {
    // So mexe nos avisos da propria pessoa
    if ($has) {
        if ($act === 'seen') {
            $DB->update($table, ['seen_at' => date('Y-m-d H:i:s')], ['users_id' => $uid, 'seen_at' => null]);
        } elseif ($act === 'remove' && $id > 0) {
            $DB->delete($table, ['id' => $id, 'users_id' => $uid]);
        } elseif ($act === 'clear') {
            $DB->delete($table, ['users_id' => $uid]);
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true]);
    return;
}

/**
 * Os avisos apontam para as telas do Super-Admin (Ativa Central); no
 * Self-Service leva para a tela equivalente do portal.
 */
$portalUrl = static function (string $url, string $kind) use ($root): string {
    if (Session::getCurrentInterface() !== 'helpdesk') {
        return $url;
    }
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $qid = (int) ($q['id'] ?? 0);
    $project = static fn (int $pid, int $tid = 0): string => $root . '/front/helpdesk.public.php?project_id=' . $pid . ($tid > 0 ? '&task=' . $tid : '');
    if (str_ends_with($path, '/plugins/ativacentral/front/task.form.php') && $qid > 0) {
        $task = new ProjectTask();
        if ($task->getFromDB($qid)) {
            return $project((int) $task->fields['projects_id'], $qid);
        }
    }
    if ($qid > 0 && (str_ends_with($path, '/plugins/ativacentral/front/project.view.php') || str_ends_with($path, '/front/project.form.php'))) {
        // Quem encerra o projeto vai para a tela do Super-Admin, onde fica o botao
        $proj = new Project();
        if ($kind === 'project_close' && $proj->getFromDB($qid) && Session::haveAccessToEntity((int) $proj->fields['entities_id'], true)) {
            foreach (Profile_User::getUserProfiles((int) Session::getLoginUserID()) as $pid) {
                $profile = new Profile();
                if ($profile->getFromDB((int) $pid) && $profile->fields['interface'] === 'central') {
                    return $url;
                }
            }
        }
        return $project($qid);
    }
    // Aprovacao de melhoria: no portal fica em Minhas aprovacoes (Visao Geral).
    if (str_ends_with($path, '/plugins/ativacentral/front/improvement.approve.php')) {
        return $root . '/plugins/painel/front/overview.php';
    }
    if (str_ends_with($path, '/plugins/ativacentral/front/my_tasks.php')) {
        return $root . '/front/helpdesk.public.php?projects=1';
    }
    return $url;
};

if ($id > 0 && $has) {
    $row = $DB->request(['FROM' => $table, 'WHERE' => ['id' => $id, 'users_id' => $uid], 'LIMIT' => 1])->current();
    if ($row) {
        if ($row['seen_at'] === null) {
            $DB->update($table, ['seen_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        }
        $url = $portalUrl((string) $row['url'], (string) $row['kind']);
        // So segue links do proprio GLPI (relativos ou do mesmo host).
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $local = str_starts_with($url, '/') && !str_starts_with($url, '//');
        if ($url !== '' && ($local || ($base !== '' && str_starts_with($url, $base . '/')))) {
            $target = $url;
        }
    }
}

// Aviso do T.I. (tela do Super-Admin) aberto no Self-Service: a pagina nao existe
// na interface helpdesk (dava erro 500). Quem tem perfil central troca para ele
// e segue; quem nao tem vai para o chamado no portal.
$tpath = (string) parse_url($target, PHP_URL_PATH);
if (
    Session::getCurrentInterface() === 'helpdesk'
    // Nota do projeto: pagina propria, abre igual nos dois perfis
    && !str_ends_with($tpath, '/plugins/ativacentral/front/project.rate.php')
    && (str_contains($tpath, '/plugins/ativacentral/front/') || str_ends_with($tpath, '/front/ticket.form.php'))
) {
    parse_str((string) parse_url($target, PHP_URL_QUERY), $tq);
    $tid = (int) ($tq['id'] ?? 0);
    \GlpiPlugin\Ativacentral\Desk::useCentralProfile();
    if (Session::getCurrentInterface() !== 'central') {
        $isTicket = str_ends_with($tpath, '/ticket.view.php') || str_ends_with($tpath, '/ticket.form.php');
        $target = $isTicket && $tid > 0
            ? $root . '/plugins/painel/front/ticket.php?id=' . $tid
            : $root . '/plugins/painel/front/overview.php';
    }
}
Html::redirect($target);
