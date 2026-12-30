<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Group_User;
use Project;
use ProjectTask;
use ProjectTaskTeam;
use ProjectTeam;
use Session;
use Ticket;
use Toolbox;

/**
 * Mini menu do sino (barra do topo): o que pede atencao de quem esta logado.
 * O GLPI nao tem caixa de notificacoes propria (avisa por e-mail), entao o
 * sino junta aqui chamados novos, respostas novas, aprovacoes de chamado e
 * tarefas de projeto aguardando aprovacao.
 */
final class NotificationsMenu
{
    private const LIMIT = 5;
    public const FEED_TABLE = 'glpi_plugin_ativacentral_notifications';

    public static function url(): string
    {
        return Shell::url('/front/notifications.php');
    }

    public const STATE_TABLE = 'glpi_plugin_ativacentral_notifstate';

    /**
     * $mode: '' so le; 'seen' marca tudo o que aparece como visto (some o
     * numero do sino); 'clear' limpa (somem da lista ate algo mudar).
     *
     * @return array{total: int, pending: int, groups: list<array<string, mixed>>}
     */
    public static function data(string $mode = ''): array
    {
        $me = (int) Session::getLoginUserID();
        $groups = [];
        foreach ([
            static fn () => self::taskApprovals($me),
            static fn () => self::projectsToRate($me),
            static fn () => self::projectsToClose($me),
            static fn () => self::ticketApprovals($me, false),
            static fn () => self::ticketApprovals($me, true),
            static fn () => self::improvementsWaiting($me),
            static fn () => self::shiftsToApprove($me),
            static fn () => self::certificatesToApprove($me),
            static fn () => self::lateTickets($me, false),
            static fn () => self::lateTickets($me, true),
            static fn () => self::myTasksDue($me),
            static fn () => self::approvedTasks($me),
            static fn () => self::newReplies($me, false),
            static fn () => self::newReplies($me, true),
            static fn () => self::feed($me, 'ticket'),
            static fn () => self::feed($me, 'improvement'),
            static fn () => self::feed($me, ''),
            static fn () => self::machineAlerts(),
            static fn () => self::newTickets(),
        ] as $build) {
            try {
                $group = $build();
            } catch (\Throwable $e) {
                $group = null; // um grupo com problema nao derruba o menu
            }
            if ($group !== null && $group['items'] !== []) {
                $groups[] = $group;
            }
        }
        return self::applyState($me, $groups, $mode);
    }

    /** Tira o que foi limpo, conta o que nao foi visto e grava a acao do usuario. */
    private static function applyState(int $me, array $groups, string $mode): array
    {
        global $DB;
        $state = [];
        $hasState = self::ensureState();
        $keys = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $it) {
                $keys[] = $it['key'];
            }
        }
        if ($hasState && $keys !== []) {
            foreach ($DB->request(['FROM' => self::STATE_TABLE, 'WHERE' => ['users_id' => $me, 'item_key' => array_values(array_unique($keys))]]) as $r) {
                $state[(string) $r['item_key']] = $r;
            }
        }
        $out = [];
        $unseenTotal = 0;
        $pendingTotal = 0;
        $visible = [];
        foreach ($groups as $g) {
            $items = [];
            $unseen = 0;
            foreach ($g['items'] as $it) {
                $row = $state[$it['key']] ?? null;
                if ($row !== null && (int) $row['dismissed'] === 1) {
                    continue;
                }
                $it['unseen'] = $row === null || (int) $row['seen'] === 0;
                $unseen += $it['unseen'] ? 1 : 0;
                $items[] = $it;
                $visible[] = $it['key'];
            }
            if ($items === []) {
                continue;
            }
            $g['count'] = count($items);
            $g['unseen'] = $unseen;
            $g['items'] = array_slice($items, 0, self::LIMIT);
            $out[] = $g;
            $unseenTotal += $unseen;
            $pendingTotal += count($items);
        }

        if ($hasState && $mode !== '' && $visible !== []) {
            $now = date('Y-m-d H:i:s');
            foreach (array_unique($visible) as $key) {
                if ($mode === 'seen' && isset($state[$key]) && (int) $state[$key]['seen'] === 1) {
                    continue; // ja estava visto
                }
                $values = $mode === 'clear' ? ['seen' => 1, 'dismissed' => 1, 'date_mod' => $now] : ['seen' => 1, 'date_mod' => $now];
                $DB->updateOrInsert(self::STATE_TABLE, $values, ['users_id' => $me, 'item_key' => $key]);
            }
            if ($mode === 'clear') {
                $out = [];
                $pendingTotal = 0;
            }
            $unseenTotal = 0;
            // Limpeza: marcas antigas nao servem mais.
            if (random_int(1, 50) === 1) {
                $DB->delete(self::STATE_TABLE, ['date_mod' => ['<', date('Y-m-d H:i:s', strtotime('-60 days'))]]);
            }
        }
        return ['total' => $unseenTotal, 'pending' => $pendingTotal, 'groups' => $out];
    }

    private static function ensureState(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::STATE_TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::STATE_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `users_id` int unsigned NOT NULL,
                    `item_key` varchar(190) NOT NULL,
                    `seen` tinyint NOT NULL DEFAULT 0,
                    `dismissed` tinyint NOT NULL DEFAULT 0,
                    `date_mod` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `user_item` (`users_id`, `item_key`),
                    KEY `date_mod` (`date_mod`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            return $ok = false;
        }
    }

    // ------------------------------------------------------------------
    // Ganchos: guardam o aviso "voce foi adicionado".
    // ------------------------------------------------------------------

    public static function onProjectTeamAdd(ProjectTeam $team): void
    {
        Mail::onTeamAdd($team);
        try {
            $project = new Project();
            if (!$project->getFromDB((int) $team->fields['projects_id'])) {
                return;
            }
            $by = TaskApproval::userName((int) Session::getLoginUserID());
            foreach (self::usersOf((string) $team->fields['itemtype'], (int) $team->fields['items_id']) as $uid) {
                self::push($uid, 'project', 'Projeto: ' . $project->fields['name'], ($by !== '' ? $by . ' adicionou você à equipe' : 'Você entrou na equipe'), ProjectPage::url((int) $project->getID()));
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no aviso de equipe: ' . $e->getMessage() . "\n");
        }
    }

    /** Ligado ao colocar alguem em varias tarefas de uma vez (um aviso so). */
    public static bool $quiet = false;

    /** Um aviso no sino: "voce entrou em N tarefas do projeto". */
    public static function tasksAdded(int $projectId, string $itemtype, int $itemId, int $count): void
    {
        try {
            $project = new Project();
            if (!$project->getFromDB($projectId)) {
                return;
            }
            $by = TaskApproval::userName((int) Session::getLoginUserID());
            foreach (self::usersOf($itemtype, $itemId) as $uid) {
                self::push($uid, 'task', 'Projeto: ' . $project->fields['name'], 'Você entrou em ' . $count . ($count === 1 ? ' tarefa' : ' tarefas') . ($by !== '' ? ' · por ' . $by : ''), MyTasks::url());
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no aviso de tarefas: ' . $e->getMessage() . "\n");
        }
    }

    public static function onTaskTeamAdd(ProjectTaskTeam $team): void
    {
        if (self::$quiet) {
            return;
        }
        try {
            $task = new ProjectTask();
            if (!$task->getFromDB((int) $team->fields['projecttasks_id'])) {
                return;
            }
            $project = new Project();
            $project->getFromDB((int) $task->fields['projects_id']);
            $by = TaskApproval::userName((int) Session::getLoginUserID());
            foreach (self::usersOf((string) $team->fields['itemtype'], (int) $team->fields['items_id']) as $uid) {
                self::push($uid, 'task', 'Tarefa: ' . $task->fields['name'], ($project->fields['name'] ?? '') . ($by !== '' ? ' · ' . $by . ' te colocou na equipe' : ''), TaskForm::editUrl((int) $task->getID()));
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no aviso de tarefa: ' . $e->getMessage() . "\n");
        }
    }

    /** @return list<int> pessoas de um membro de equipe (o grupo vira seus usuarios), sem quem fez. */
    private static function usersOf(string $itemtype, int $id): array
    {
        $users = [];
        if ($itemtype === 'User') {
            $users[] = $id;
        } elseif ($itemtype === 'Group') {
            foreach (Group_User::getGroupUsers($id) as $u) {
                $users[] = (int) $u['id'];
            }
        }
        $me = (int) Session::getLoginUserID();
        return array_values(array_filter(array_unique($users), static fn (int $u): bool => $u > 0 && $u !== $me));
    }

    /** Aviso solto no sino (ex.: atualizacao do que a pessoa acompanha). */
    public static function pushFeed(int $userId, string $kind, string $title, string $sub, string $url): void
    {
        if ($userId > 0) {
            self::push($userId, $kind, $title, $sub, $url);
        }
    }

    /**
     * Avisos ja no sino acompanham a troca dos numeros ("Chamado #12" vira o novo).
     * @param array<int, array{old:int, new:int}> $moved id do GLPI => numeros
     */
    public static function renumberFeed(array $moved): void
    {
        global $DB;
        if ($moved === [] || !$DB->tableExists(self::FEED_TABLE)) {
            return;
        }
        $rows = iterator_to_array($DB->request(['SELECT' => ['id', 'title', 'sub', 'url'], 'FROM' => self::FEED_TABLE,
            'WHERE' => ['OR' => [['title' => ['LIKE', '%hamado #%']], ['sub' => ['LIKE', '%hamado #%']]]]]), false);
        foreach ($rows as $r) {
            $m = preg_match('/[?&]id=(\d+)/', (string) $r['url'], $x) === 1 ? ($moved[(int) $x[1]] ?? null) : null;
            if ($m === null) {
                continue;
            }
            $fix = static fn (string $t): string => (string) preg_replace('/(chamado #)' . $m['old'] . '(?!\d)/iu', '${1}' . $m['new'], $t);
            $new = ['title' => $fix((string) $r['title']), 'sub' => $fix((string) $r['sub'])];
            if ($new['title'] !== $r['title'] || $new['sub'] !== $r['sub']) {
                $DB->update(self::FEED_TABLE, $new, ['id' => (int) $r['id']]);
            }
        }
    }

    private static function push(int $userId, string $kind, string $title, string $sub, string $url): void
    {
        global $DB;
        if (!self::ensureFeed()) {
            return;
        }
        $DB->insert(self::FEED_TABLE, [
            'users_id' => $userId, 'kind' => $kind, 'title' => mb_substr($title, 0, 255),
            'sub' => mb_substr($sub, 0, 255), 'url' => mb_substr($url, 0, 500), 'date' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function ensureFeed(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::FEED_TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::FEED_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `users_id` int unsigned NOT NULL,
                    `kind` varchar(20) NOT NULL DEFAULT '',
                    `title` varchar(255) NOT NULL DEFAULT '',
                    `sub` varchar(255) NOT NULL DEFAULT '',
                    `url` varchar(500) NOT NULL DEFAULT '',
                    `date` timestamp NULL DEFAULT NULL,
                    `seen_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `users_date` (`users_id`, `date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            return $ok = false;
        }
    }

    // ------------------------------------------------------------------
    // Grupos do menu
    // ------------------------------------------------------------------

    /**
     * De que o aviso fala: 'ticket', 'improvement' ou '' (projetos, tarefas e o
     * resto). Os avisos antigos das melhorias foram gravados como 'ticket'.
     */
    public static function feedPart(string $kind, string $title): string
    {
        if ($kind === 'improvement' || str_starts_with($title, 'Melhoria #')) {
            return 'improvement';
        }
        return $kind === 'ticket' || str_starts_with($title, 'Chamado #') ? 'ticket' : '';
    }

    /** Avisos dos ultimos 7 dias: chamados, melhorias e o resto em grupos separados. */
    private static function feed(int $me, string $part): ?array
    {
        global $DB;
        if (!$DB->tableExists(self::FEED_TABLE)) {
            return null;
        }
        $items = [];
        foreach ($DB->request([
            'FROM'  => self::FEED_TABLE,
            'WHERE' => ['users_id' => $me, 'date' => ['>=', date('Y-m-d H:i:s', strtotime('-7 days'))]],
            'ORDER' => 'id DESC',
            'LIMIT' => 60,
        ]) as $r) {
            // Projeto para encerrar ja aparece no grupo "Projetos para encerrar"
            if ($r['kind'] === 'project_close') {
                continue;
            }
            if (self::feedPart((string) $r['kind'], (string) $r['title']) === $part && count($items) < 20) {
                $items[] = self::item('feed:' . $r['id'], (string) $r['title'], trim($r['sub'] . ' · ' . self::ago((string) $r['date']), ' ·'), (string) $r['url']);
            }
        }
        [$key, $title, $icon, $tone] = match ($part) {
            'ticket'      => ['feed_ticket', 'Novidades nos chamados', 'ti-ticket', 'blue'],
            'improvement' => ['feed_improvement', 'Novidades nas melhorias', 'ti-bulb', 'purple'],
            default       => ['feed', 'Novidades para você', 'ti-user-plus', 'green'],
        };
        return ['key' => $key, 'title' => $title, 'icon' => $icon, 'tone' => $tone, 'count' => count($items), 'items' => $items, 'more' => ''];
    }

    /** Chamados (ou melhorias) meus atrasados (passou do prazo) ou parados ha 3 dias ou mais. */
    private static function lateTickets(int $me, bool $improvements): ?array
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $stale = date('Y-m-d H:i:s', strtotime('-3 days'));
        $items = [];
        $count = 0;
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 't.time_to_resolve', 't.date_mod'],
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => [
                'tu.type' => 2, 'tu.users_id' => $me, 't.is_deleted' => 0,
                // Aguardando (4) nao conta como parado: depende de outra pessoa.
                't.status' => [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED],
                'OR' => [['t.time_to_resolve' => ['<', $now]], ['t.date_mod' => ['<', $stale]]],
            ],
            'ORDER'      => 't.date_mod ASC',
        ]) as $r) {
            // Melhorias num grupo proprio, com o numero delas
            if (Improvements::isImprovement((int) $r['id']) !== $improvements) {
                continue;
            }
            $num = $improvements ? (int) (Improvements::row((int) $r['id'])['number'] ?? 0) : 0;
            $count++;
            $late = !empty($r['time_to_resolve']) && $r['time_to_resolve'] < $now;
            $sub = $late ? 'Prazo venceu em ' . date('d/m H:i', strtotime((string) $r['time_to_resolve'])) : 'Sem movimento ' . self::ago((string) $r['date_mod']);
            $ref = $improvements && $num > 0 ? 'Melhoria #' . $num : TicketNumbers::label((int) $r['id']);
            $items[] = self::item('late:' . $r['id'] . ':' . date('Y-m-d'), $ref . ' ' . $r['name'], $sub, TicketView::url((int) $r['id']));
        }
        if ($improvements) {
            return ['key' => 'lateimp', 'title' => 'Suas melhorias atrasadas ou paradas', 'icon' => 'ti-bulb', 'tone' => 'red', 'count' => $count, 'items' => $items, 'more' => Improvements::url()];
        }
        return ['key' => 'late', 'title' => 'Seus chamados atrasados ou parados', 'icon' => 'ti-alarm', 'tone' => 'red', 'count' => $count, 'items' => $items, 'more' => TicketsList::url()];
    }

    /** Minhas tarefas de projeto vencidas ou vencendo em 2 dias, e as reprovadas pelo gestor. */
    private static function myTasksDue(int $me): ?array
    {
        global $DB;
        $myGroups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        $match = [['itemtype' => 'User', 'items_id' => $me]];
        if ($myGroups !== []) {
            $match[] = ['itemtype' => 'Group', 'items_id' => $myGroups];
        }
        $ids = [];
        foreach ($DB->request(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['OR' => $match]]) as $r) {
            $ids[(int) $r['projecttasks_id']] = true;
        }
        $open = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
            $name = mb_strtolower((string) $s['name']);
            $open[(int) $s['id']] = (int) $s['is_finished'] === 0 && !str_contains($name, 'cancel') && !str_contains($name, 'aprova');
        }
        $items = [];
        $count = 0;

        // Reprovadas pelo gestor nos ultimos 7 dias (ainda nao concluidas).
        if ($DB->tableExists(TaskApproval::TABLE)) {
            foreach ($DB->request([
                'SELECT'     => ['t.id', 't.name', 't.projectstates_id', 'a.decided_by', 'a.decided_at', 'a.comment'],
                'FROM'       => TaskApproval::TABLE . ' AS a',
                'INNER JOIN' => ['glpi_projecttasks AS t' => ['ON' => ['a' => 'projecttasks_id', 't' => 'id']]],
                'WHERE'      => ['a.status' => 'rejected', 'a.requested_by' => $me, 'a.decided_at' => ['>=', date('Y-m-d H:i:s', strtotime('-7 days'))], 't.is_deleted' => 0],
                'ORDER'      => 'a.decided_at DESC',
            ]) as $r) {
                if (!($open[(int) $r['projectstates_id']] ?? true)) {
                    continue;
                }
                $count++;
                {
                    $items[] = self::item('rej:' . $r['id'] . ':' . $r['decided_at'], (string) $r['name'], 'Reprovada por ' . TaskApproval::userName((int) $r['decided_by']) . ': ' . mb_substr((string) $r['comment'], 0, 80), TaskForm::editUrl((int) $r['id']));
                }
            }
        }

        $where = [
            'is_deleted' => 0, 'is_template' => 0,
            'plan_end_date' => ['<', date('Y-m-d', strtotime('+3 days')) . ' 00:00:00'],
            'NOT' => ['plan_end_date' => null],
            // So tarefas em que a pessoa esta na equipe (quem criou nao conta).
            'id' => $ids !== [] ? array_keys($ids) : [0],
        ];
        $parents = [];
        foreach ($DB->request(['SELECT' => 'projecttasks_id', 'DISTINCT' => true, 'FROM' => 'glpi_projecttasks', 'WHERE' => ['is_deleted' => 0, 'projecttasks_id' => ['>', 0]]]) as $r) {
            $parents[(int) $r['projecttasks_id']] = true;
        }
        $today = date('Y-m-d');
        foreach ($DB->request(['SELECT' => ['id', 'name', 'plan_end_date', 'projectstates_id'], 'FROM' => 'glpi_projecttasks', 'WHERE' => $where, 'ORDER' => 'plan_end_date ASC']) as $r) {
            if (isset($parents[(int) $r['id']]) || !($open[(int) $r['projectstates_id']] ?? true)) {
                continue;
            }
            $count++;
            {
                $end = substr((string) $r['plan_end_date'], 0, 10);
                $sub = $end < $today ? 'Atrasada desde ' . date('d/m', strtotime($end)) : ($end === $today ? 'Vence hoje' : 'Vence em ' . date('d/m', strtotime($end)));
                $items[] = self::item('due:' . $r['id'] . ':' . date('Y-m-d'), (string) $r['name'], $sub, TaskForm::editUrl((int) $r['id']));
            }
        }
        return ['key' => 'tasks_due', 'title' => 'Suas tarefas para resolver', 'icon' => 'ti-calendar-due', 'tone' => 'orange', 'count' => $count, 'items' => $items, 'more' => MyTasks::url()];
    }

    /** Minhas tarefas aprovadas pelo gerente nos ultimos 7 dias. */
    private static function approvedTasks(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(TaskApproval::TABLE)) {
            return null;
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['a.id AS aid', 't.id', 't.name', 'p.name AS project', 'a.decided_by', 'a.decided_at'],
            'FROM'       => TaskApproval::TABLE . ' AS a',
            'INNER JOIN' => [
                'glpi_projecttasks AS t' => ['ON' => ['a' => 'projecttasks_id', 't' => 'id']],
                'glpi_projects AS p'     => ['ON' => ['t' => 'projects_id', 'p' => 'id']],
            ],
            'WHERE'      => [
                'a.status' => 'approved', 'a.requested_by' => $me, 'NOT' => ['a.decided_by' => $me],
                'a.decided_at' => ['>=', date('Y-m-d H:i:s', strtotime('-7 days'))], 't.is_deleted' => 0,
            ],
            'ORDER'      => 'a.decided_at DESC',
        ]) as $r) {
            $items[] = self::item('apr:' . $r['aid'], (string) $r['name'], $r['project'] . ' · aprovada por ' . TaskApproval::userName((int) $r['decided_by']) . ' ' . self::ago((string) $r['decided_at']), TaskForm::editUrl((int) $r['id']));
        }
        return ['key' => 'approved', 'title' => 'Suas tarefas aprovadas', 'icon' => 'ti-circle-check', 'tone' => 'green', 'count' => count($items), 'items' => $items, 'more' => MyTasks::url()];
    }

    /** Alertas das maquinas (so para quem ve os paineis do Guardian/Updater). */
    private static function machineAlerts(): ?array
    {
        global $DB, $CFG_GLPI;
        $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
        $items = [];
        $count = 0;

        if (class_exists(\GlpiPlugin\Ativaguardian\MachineRepository::class) && class_exists('PluginAtivaguardianProfile')
            && Session::haveRight(\PluginAtivaguardianProfile::RIGHT_VIEW, READ)) {
            $labels = ['error' => 'Com falha', 'service_stopped' => 'Serviço parado', 'process_stopped' => 'Processo parado', 'file_missing' => 'Arquivo ausente'];
            foreach (\GlpiPlugin\Ativaguardian\MachineRepository::loadAll() as $m) {
                $status = (string) ($m['effective_status'] ?? '');
                if (!isset($labels[$status])) {
                    continue; // offline e normal (maquina desligada)
                }
                $count++;
                {
                    $items[] = self::item('mg:' . $m['hostname'] . ':' . $status . ':' . date('Y-m-d'), (string) $m['hostname'], 'Guardian: ' . $labels[$status], $root . '/plugins/ativaguardian/front/dashboard.php');
                }
            }
        }

        if (class_exists('PluginAtivaupdaterProfile')
            && (Session::haveRight(\PluginAtivaupdaterProfile::RIGHT_VIEW, READ) || Session::haveRight('config', UPDATE))
            && $DB->tableExists('glpi_plugin_ativaupdater_clients')) {
            foreach ($DB->request([
                'SELECT' => ['hostname', 'status', 'last_check'],
                'FROM'   => 'glpi_plugin_ativaupdater_clients',
                'WHERE'  => ['status' => ['error', 'install_failed'], 'last_check' => ['>=', date('Y-m-d H:i:s', strtotime('-2 days'))]],
                'ORDER'  => 'last_check DESC',
            ]) as $r) {
                $count++;
                {
                    $items[] = self::item('mu:' . $r['hostname'] . ':' . $r['status'] . ':' . substr((string) $r['last_check'], 0, 10), (string) $r['hostname'], $r['status'] === 'install_failed' ? 'Updater: instalação falhou' : 'Updater: erro na atualização', $root . '/plugins/ativaupdater/front/dashboard.php');
                }
            }
        }

        // Servidor do GLPI acima do limite (alerta por e-mail ativo), para quem configura.
        if (Session::haveRight('config', UPDATE)) {
            $health = ServerHealth::status();
            foreach ($health['alerting'] as $key) {
                $count++;
                $items[] = self::item('srv:' . $key . ':' . date('Y-m-d'), 'Servidor do GLPI', ServerHealth::LABELS[$key] . ' em ' . ($health['now'][$key] ?? '?') . '% (limite ' . $health['limits'][$key] . '%)', Shell::url('/front/config.php'));
            }
        }

        if ($count === 0 && $items === []) {
            return null;
        }
        return ['key' => 'machines', 'title' => 'Alertas das máquinas', 'icon' => 'ti-device-desktop-exclamation', 'tone' => 'red', 'count' => $count, 'items' => $items, 'more' => ''];
    }

    /** Chamados novos, ainda sem atendente. */
    private static function newTickets(): ?array
    {
        global $DB;
        if (!Session::haveRight('ticket', Ticket::READALL)) {
            return null;
        }
        $where = ['t.status' => Ticket::INCOMING, 't.is_deleted' => 0] + getEntitiesRestrictCriteria('t');
        $noImprovements = Improvements::excludeCriteria('t');
        if ($noImprovements !== []) {
            $where[] = $noImprovements;
        }
        $count = (int) ($DB->request(['COUNT' => 'c', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where])->current()['c'] ?? 0);
        $items = [];
        foreach ($DB->request(['SELECT' => ['t.id', 't.name', 't.date'], 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where, 'ORDER' => 't.date DESC', 'LIMIT' => 200]) as $r) {
            $items[] = self::item('new:' . $r['id'], TicketNumbers::label((int) $r['id']) . ' ' . $r['name'], 'Aberto ' . self::ago((string) $r['date']), TicketView::url((int) $r['id']));
        }
        return ['key' => 'new', 'title' => 'Chamados novos sem atendente', 'icon' => 'ti-inbox', 'tone' => 'blue', 'count' => $count, 'items' => $items, 'more' => TicketsList::url()];
    }

    /** Respostas de outras pessoas, depois da minha, nos chamados (ou melhorias) em que sou atendente. */
    private static function newReplies(int $me, bool $improvements): ?array
    {
        global $DB;
        $since = date('Y-m-d H:i:s', strtotime('-14 days'));
        $rows = $DB->request([
            'SELECT'     => ['t.id', 't.name', 'f.users_id', 'f.date'],
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => [
                'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']],
                'glpi_itilfollowups AS f'  => ['ON' => ['f' => 'items_id', 't' => 'id']],
            ],
            'WHERE'      => [
                'tu.type' => 2, 'tu.users_id' => $me, 't.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED],
                'f.itemtype' => 'Ticket', 'f.date' => ['>=', $since],
            ],
            'ORDER'      => 'f.date ASC',
        ]);
        $last = [];
        foreach ($rows as $r) {
            // Fica so a ultima mensagem de cada chamado.
            $last[(int) $r['id']] = $r;
        }
        $items = [];
        foreach (array_reverse($last, true) as $id => $r) {
            if ((int) $r['users_id'] === $me || Improvements::isImprovement((int) $id) !== $improvements) {
                continue;
            }
            $items[] = self::item('r:' . $id . ':' . $r['date'], TicketNumbers::label((int) $id) . ' ' . $r['name'], TaskApproval::userName((int) $r['users_id']) . ' respondeu ' . self::ago((string) $r['date']), TicketView::url($id));
        }
        return ['key' => $improvements ? 'replies_improvement' : 'replies', 'title' => 'Respostas novas ' . ($improvements ? 'nas suas melhorias' : 'nos seus chamados'), 'icon' => 'ti-message-dots', 'tone' => 'violet', 'count' => count($items), 'items' => $items, 'more' => ''];
    }

    /** Plantoes de sabado fechados esperando a aprovacao do gestor do T.I. */
    private static function shiftsToApprove(int $me): ?array
    {
        if (!in_array($me, Managers::improvementApprovers(), true)) {
            return null;
        }
        $items = [];
        foreach (ShiftLog::waitingDays() as $d) {
            $items[] = self::item('shift:' . $d['day'], 'Plantão de sábado ' . date('d/m/Y', strtotime($d['day'])), 'Aguardando sua aprovação · ' . self::ago($d['saved_at']), ShiftLog::url(['day' => $d['day']]));
        }
        return ['key' => 'shifts', 'title' => 'Plantões para aprovar', 'icon' => 'ti-notebook', 'tone' => 'orange', 'count' => count($items), 'items' => $items, 'more' => ''];
    }

    /** Melhorias novas aguardando o gestor (para quem e do setor de T.I., menos o proprio gestor). */
    private static function improvementsWaiting(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(Improvements::TABLE) || !in_array($me, Managers::improvementTeam(), true) || in_array($me, Improvements::approvers(), true)) {
            return null;
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['i.number', 'i.requested_at', 't.id', 't.name'],
            'FROM'       => Improvements::TABLE . ' AS i',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => ['i.status' => 'pending', 't.is_deleted' => 0],
            'ORDER'      => 'i.requested_at DESC',
        ]) as $r) {
            $items[] = self::item('imp:' . $r['id'] . ':' . $r['requested_at'], '#' . $r['number'] . ' ' . $r['name'], 'Melhoria nova · aguardando o gestor · ' . self::ago((string) $r['requested_at']), Improvements::approveUrl((int) $r['id']));
        }
        return ['key' => 'improvements', 'title' => 'Melhorias aguardando o gestor', 'icon' => 'ti-bulb', 'tone' => 'purple', 'count' => count($items), 'items' => $items, 'more' => Improvements::url() . '?tab=pending'];
    }

    /** Pedidos de instalacao de certificado aguardando a minha aprovacao. */
    private static function certificatesToApprove(int $me): ?array
    {
        global $DB;
        if (!Certificates::canDecide($me) || !CertRequests::ensureTable()) {
            return null;
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['r.id', 'r.users_id', 'r.date_creation', 'c.name'],
            'FROM'       => CertRequests::TABLE . ' AS r',
            'INNER JOIN' => ['glpi_certificates AS c' => ['ON' => ['r' => 'certificates_id', 'c' => 'id']]],
            'WHERE'      => ['r.status' => 'pending'],
            'ORDER'      => 'r.id DESC',
        ]) as $r) {
            $items[] = self::item('certreq:' . $r['id'], CertRequests::splitName((string) $r['name'])[0], 'Pedido de certificado · ' . TaskApproval::userName((int) $r['users_id']) . ' ' . self::ago((string) $r['date_creation']), Certificates::listUrl());
        }
        return ['key' => 'certificates', 'title' => 'Certificados para aprovar', 'icon' => 'ti-certificate', 'tone' => 'purple', 'count' => count($items), 'items' => $items, 'more' => Certificates::listUrl()];
    }

    /** Aprovacoes de chamado (ou de melhoria) pedidas para mim. */
    private static function ticketApprovals(int $me, bool $improvements): ?array
    {
        global $DB;
        $where = [
            'v.status' => 2, // aguardando
            'OR'       => [['v.itemtype_target' => 'User', 'v.items_id_target' => $me], ['v.users_id_validate' => $me]],
        ];
        $items = [];
        $count = 0;
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 'v.id AS vid', 'v.submission_date', 'v.users_id'],
            'FROM'       => 'glpi_ticketvalidations AS v',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['v' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => $where + ['t.is_deleted' => 0],
            'ORDER'      => 'v.submission_date DESC',
        ]) as $r) {
            // Melhoria tem grupo proprio e abre a tela de aprovacao (com horas, prioridade, ferramenta e modulo).
            if (Improvements::isImprovement((int) $r['id']) !== $improvements) {
                continue;
            }
            $count++;
            $items[] = self::item('tv:' . $r['vid'], TicketNumbers::label((int) $r['id']) . ' ' . $r['name'], 'Pedida por ' . TaskApproval::userName((int) $r['users_id']) . ' ' . self::ago((string) $r['submission_date']), $improvements ? Improvements::approveUrl((int) $r['id']) : TicketView::url((int) $r['id']));
        }
        return ['key' => $improvements ? 'improvement_approvals' : 'ticket_approvals', 'title' => ($improvements ? 'Melhorias' : 'Chamados') . ' aguardando sua aprovação', 'icon' => $improvements ? 'ti-bulb' : 'ti-thumb-up', 'tone' => 'orange', 'count' => $count, 'items' => $items, 'more' => ''];
    }

    /** Tarefas de projeto encerradas esperando a minha aprovacao (sou o gestor). */
    private static function taskApprovals(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(TaskApproval::TABLE)) {
            return null;
        }
        $myGroups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        $mine = [['p.users_id' => $me]];
        if ($myGroups !== []) {
            $mine[] = ['p.users_id' => 0, 'p.groups_id' => $myGroups];
        }
        $items = [];
        $count = 0;
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 'p.name AS project', 'a.id AS aid', 'a.requested_by', 'a.requested_at'],
            'FROM'       => TaskApproval::TABLE . ' AS a',
            'INNER JOIN' => [
                'glpi_projecttasks AS t' => ['ON' => ['a' => 'projecttasks_id', 't' => 'id']],
                'glpi_projects AS p'     => ['ON' => ['t' => 'projects_id', 'p' => 'id']],
            ],
            'WHERE'      => ['a.status' => 'pending', 't.is_deleted' => 0, 't.projectstates_id' => TaskApproval::stateId(), 'OR' => $mine],
            'ORDER'      => 'a.requested_at DESC',
        ]) as $r) {
            $count++;
            {
                $items[] = self::item('ta:' . $r['aid'], (string) $r['name'], $r['project'] . ' · encerrada por ' . TaskApproval::userName((int) $r['requested_by']) . ' ' . self::ago((string) $r['requested_at']), TaskForm::editUrl((int) $r['id']));
            }
        }
        return ['key' => 'task_approvals', 'title' => 'Tarefas aguardando sua aprovação', 'icon' => 'ti-hourglass', 'tone' => 'purple', 'count' => $count, 'items' => $items, 'more' => MyTasks::url()];
    }

    /** Projetos esperando a minha avaliacao (sou o solicitante). */
    private static function projectsToRate(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(ProjectClosure::TABLE)) {
            return null;
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['c.id AS cid', 'c.status', 'c.requested_at', 'p.id', 'p.name'],
            'FROM'       => ProjectClosure::TABLE . ' AS c',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['c' => 'projects_id', 'p' => 'id']]],
            'WHERE'      => ['c.requester_id' => $me, 'c.status' => ['pending', 'expired'], 'p.is_deleted' => 0],
            'ORDER'      => 'c.requested_at ASC',
        ]) as $r) {
            $items[] = self::item('pr:' . $r['cid'] . ':' . $r['requested_at'], (string) $r['name'], ($r['status'] === 'expired' ? 'Prazo encerrado, ainda dá para aprovar' : 'Aprove com uma nota de 1 a 5') . ' · pedido ' . self::ago((string) $r['requested_at']), Shell::url('/front/project.rate.php?id=' . (int) $r['id']));
        }
        return ['key' => 'projects_rate', 'title' => 'Projetos para você aprovar', 'icon' => 'ti-circle-check', 'tone' => 'orange', 'count' => count($items), 'items' => $items, 'more' => ''];
    }

    /** Projetos meus (sou o gerente) avaliados ou sem resposta: falta encerrar. */
    private static function projectsToClose(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(ProjectClosure::TABLE)) {
            return null;
        }
        $mine = [['p.users_id' => $me]];
        $groups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        if ($groups !== []) {
            // Sem gerente definido, quem encerra e o grupo gerente
            $mine[] = ['p.users_id' => 0, 'p.groups_id' => $groups];
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['c.id AS cid', 'c.status', 'c.rating', 'c.rated_at', 'c.last_reminder_at', 'c.requester_id', 'p.id', 'p.name'],
            'FROM'       => ProjectClosure::TABLE . ' AS c',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['c' => 'projects_id', 'p' => 'id']]],
            'WHERE'      => ['OR' => $mine, 'c.status' => ['rated', 'expired'], 'p.is_deleted' => 0],
            'ORDER'      => 'c.id DESC',
        ]) as $r) {
            $rated = $r['status'] === 'rated';
            $sub = $rated
                ? 'Aprovado · nota ' . (int) $r['rating'] . ' (' . (ProjectClosure::RATINGS[(int) $r['rating']][0] ?? '') . ') de ' . TaskApproval::userName((int) $r['requester_id']) . ' ' . self::ago((string) $r['rated_at'])
                : TaskApproval::userName((int) $r['requester_id']) . ' não aprovou em 2 semanas';
            $items[] = self::item('pc:' . $r['cid'] . ':' . $r['status'], (string) $r['name'], $sub . ' · encerre o projeto', ProjectPage::url((int) $r['id']));
        }
        return ['key' => 'projects_close', 'title' => 'Projetos para encerrar', 'icon' => 'ti-flag-check', 'tone' => 'green', 'count' => count($items), 'items' => $items, 'more' => ''];
    }

    private static function item(string $key, string $title, string $sub, string $url): array
    {
        return ['key' => mb_substr($key, 0, 190), 'title' => $title, 'sub' => $sub, 'url' => $url];
    }

    private static function ago(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false || $date === '') {
            return '';
        }
        $diff = max(0, time() - $ts);
        if ($diff < 3600) {
            return 'há ' . max(1, intdiv($diff, 60)) . ' min';
        }
        if ($diff < 86400) {
            return 'há ' . intdiv($diff, 3600) . ' h';
        }
        $days = intdiv($diff, 86400);
        return $days === 1 ? 'ontem' : 'há ' . $days . ' dias';
    }
}
