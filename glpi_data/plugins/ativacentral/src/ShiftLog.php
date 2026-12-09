<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;

/**
 * Relatorios > Diario do plantao: o que foi feito num dia (pensado para o
 * sabado), montado sozinho pelo Jarbas a partir do que ficou no GLPI:
 * chamados e melhorias (abertos, respondidos, solucionados) e tarefas de
 * projeto (criadas, atualizacoes, concluidas). Sem horas e sem registro manual.
 * O gestor do T.I. aprova o dia com observacoes e o dia fica Concluido
 * (o resumo do momento da aprovacao fica guardado).
 */
final class ShiftLog
{
    public const TABLE = 'glpi_plugin_ativacentral_shiftdays';

    private const WEEKDAYS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/shift.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return AgentLoad::canView();
    }

    /** Gestor do T.I. (aprova melhorias); sem gestor cadastrado, quem tem config UPDATE. */
    public static function canApprove(): bool
    {
        $approvers = Managers::improvementApprovers();
        if ($approvers !== []) {
            return in_array((int) Session::getLoginUserID(), $approvers, true);
        }
        return (bool) Session::haveRight('config', UPDATE);
    }

    /** Hoje se for sabado, senao o ultimo sabado. */
    public static function defaultDay(): string
    {
        $t = strtotime('today');
        return date('Y-m-d', (int) date('w', $t) === 6 ? $t : strtotime('last saturday', $t));
    }

    private static function cleanDay(string $day): string
    {
        $ts = strtotime($day);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $ts === false) {
            return self::defaultDay();
        }
        return date('Y-m-d', min($ts, strtotime('today')));
    }

    /** @throws \InvalidArgumentException */
    public static function approve(string $day, string $notes): void
    {
        global $DB;
        if (!self::canApprove()) {
            throw new \InvalidArgumentException('Só o gestor do T.I. aprova o plantão.');
        }
        $day = self::cleanDay($day);
        if (!self::ensureTable()) {
            throw new \InvalidArgumentException('Não foi possível gravar a aprovação.');
        }
        $data = self::data(['day' => $day]);
        $fields = [
            'status'      => 'done',
            'notes'       => mb_substr(trim($notes), 0, 5000),
            'users_id'    => (int) Session::getLoginUserID(),
            'approved_at' => date('Y-m-d H:i:s'),
            'summary'     => implode("\n\n", $data['summary']['text']),
        ];
        if (self::row($day) !== null) {
            $DB->update(self::TABLE, $fields, ['day' => $day]);
        } else {
            $DB->insert(self::TABLE, $fields + ['day' => $day]);
        }
    }

    /** @return array<string, mixed> */
    public static function data(array $get): array
    {
        $day = self::cleanDay((string) ($get['day'] ?? ''));
        $from = $day . ' 00:00:00';
        $to = $day . ' 23:59:59';
        $names = [];
        $name = static function (int $id) use (&$names): string {
            if ($id <= 0) {
                return '';
            }
            return $names[$id] ??= self::userName($id);
        };

        [$items, $tickets, $actors] = self::ticketItems($from, $to, $name);
        foreach (self::projectItems($from, $to, $name, $actors) as $k => $it) {
            $items[$k] = $it;
        }
        uasort($items, static fn (array $a, array $b): int => strcmp($a['first'], $b['first']));

        $summary = self::summary($day, $tickets, $items, $name);
        $row = self::row($day);
        $status = $row !== null && $row['status'] === 'done' ? 'done' : ($day === date('Y-m-d') ? 'running' : 'waiting');

        $counts = ['ticket' => 0, 'improvement' => 0, 'project' => 0];
        foreach ($items as $it) {
            $counts[$it['kind']]++;
        }
        $team = array_flip(array_merge(Managers::improvementTeam(), Managers::improvementApprovers()));
        $who = [];
        foreach (array_keys($actors) as $u) {
            if ($team === [] || isset($team[$u])) {
                $who[] = $name($u);
            }
        }
        sort($who);

        return [
            'day'          => $day,
            'day_txt'      => self::WEEKDAYS[(int) date('w', strtotime($day))] . ', ' . date('d/m/Y', strtotime($day)),
            'today'        => date('Y-m-d'),
            'status'       => $status,
            'row'          => $row === null ? null : $row + [
                'approver'    => $name((int) $row['users_id']),
                'approved_txt' => $row['approved_at'] ? date('d/m/Y H:i', strtotime((string) $row['approved_at'])) : '',
            ],
            'items'        => array_values($items),
            'counts'       => $counts,
            'who'          => $who,
            'summary'      => $summary,
            'days'         => self::recentDays($day),
            'can_approve'  => self::canApprove(),
        ];
    }

    /** Chamados e melhorias com alguma acao no dia. */
    private static function ticketItems(string $from, string $to, callable $name): array
    {
        global $DB;
        $range = ['>=', $from];
        $ids = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0, ['date' => $range], ['date' => ['<=', $to]]]]) as $r) {
            $ids[(int) $r['id']] = true;
        }
        $events = [];
        $sources = [
            ['glpi_itilfollowups', 'items_id', 'followup'],
            ['glpi_itilsolutions', 'items_id', 'solution'],
            ['glpi_tickettasks', 'tickets_id', 'task'],
        ];
        foreach ($sources as [$table, $col, $type]) {
            $where = [['date_creation' => $range], ['date_creation' => ['<=', $to]]];
            if ($col === 'items_id') {
                $where['itemtype'] = 'Ticket';
            }
            $select = [$col . ' AS tid', 'date_creation', 'users_id', 'content'];
            if ($type !== 'solution') {
                $select[] = 'is_private';
            }
            foreach ($DB->request(['SELECT' => $select, 'FROM' => $table, 'WHERE' => $where]) as $r) {
                $tid = (int) $r['tid'];
                $ids[$tid] = true;
                $events[$tid][] = ['at' => (string) $r['date_creation'], 'type' => $type, 'user' => (int) $r['users_id'],
                    'text' => self::excerpt((string) $r['content']), 'private' => (int) ($r['is_private'] ?? 0) === 1];
            }
        }
        if ($ids === []) {
            return [[], [], []];
        }
        $tickets = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'date', 'status', 'closedate', 'users_id_recipient', 'entities_id'], 'FROM' => 'glpi_tickets',
            'WHERE' => ['id' => array_keys($ids), 'is_deleted' => 0] + getEntitiesRestrictCriteria('glpi_tickets')]) as $t) {
            $tickets[(int) $t['id']] = $t;
        }
        if ($tickets === []) {
            return [[], [], []];
        }
        $tids = array_keys($tickets);
        $people = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $tids, 'type' => [1, 2]]]) as $r) {
            $people[(int) $r['tickets_id']][(int) $r['type']][] = (int) $r['users_id'];
        }
        $improvements = [];
        try {
            foreach ($DB->request(['SELECT' => ['i.tickets_id', 'i.number'], 'FROM' => Improvements::TABLE . ' AS i',
                'INNER JOIN' => ['glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 'i' => 'tickets_id']]],
                'WHERE' => ['i.tickets_id' => $tids, 'k.kind' => 'improvement']]) as $r) {
                $improvements[(int) $r['tickets_id']] = (int) $r['number'];
            }
        } catch (\Throwable $e) {
            $improvements = [];
        }
        $cancelled = Statuses::cancelled($tids);
        $items = [];
        $actors = [];
        foreach ($tickets as $id => $t) {
            $requesters = $people[$id][1] ?? [];
            $requester = $requesters[0] ?? (int) $t['users_id_recipient'];
            $list = [];
            if ((string) $t['date'] >= $from && (string) $t['date'] <= $to) {
                $list[] = ['at' => (string) $t['date'], 'icon' => 'ti ti-circle-plus', 'text' => 'Aberto por ' . ($name($requester) ?: 'alguém'), 'note' => ''];
            }
            foreach ($events[$id] ?? [] as $e) {
                $who = $name($e['user']) ?: 'Jarbas';
                if ($e['user'] > 0 && !in_array($e['user'], $requesters, true)) {
                    $actors[$e['user']] = true;
                }
                $verb = match ($e['type']) {
                    'solution' => [' solucionou', 'ti ti-circle-check'],
                    'task'     => [' registrou uma tarefa', 'ti ti-checklist'],
                    default    => [in_array($e['user'], $requesters, true) ? ' (solicitante) escreveu' : ' respondeu', 'ti ti-message'],
                };
                $list[] = ['at' => $e['at'], 'icon' => $verb[1], 'text' => $who . $verb[0] . ($e['private'] ? ' (interno)' : ''), 'note' => $e['text']];
            }
            if ($t['closedate'] && (string) $t['closedate'] >= $from && (string) $t['closedate'] <= $to) {
                $list[] = ['at' => (string) $t['closedate'], 'icon' => 'ti ti-lock', 'text' => 'Encerrado', 'note' => ''];
            }
            if ($list === []) {
                continue;
            }
            usort($list, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
            foreach ($list as &$l) {
                $l['time'] = substr($l['at'], 11, 5);
            }
            unset($l);
            $isImp = isset($improvements[$id]);
            $key = Statuses::status((int) $t['status'], '', in_array($id, $cancelled, true));
            $tech = $people[$id][2][0] ?? 0;
            $items['t' . $id] = [
                'kind'   => $isImp ? 'improvement' : 'ticket',
                'ref'    => $isImp ? 'M-' . $improvements[$id] : 'C-' . $id,
                'title'  => (string) $t['name'],
                'url'    => TicketView::url($id),
                'sub'    => trim(($name($requester) ? 'Solicitante: ' . $name($requester) : '') . ($tech ? ' · Responsável: ' . $name($tech) : ''), ' ·'),
                'status' => Statuses::STATUS[$key][0] ?? '',
                'color'  => Statuses::STATUS[$key][1] ?? 'gray',
                'events' => $list,
                'first'  => $list[0]['at'],
            ];
            $tickets[$id]['_kind'] = $items['t' . $id]['kind'];
            $tickets[$id]['_ref'] = $items['t' . $id]['ref'];
            $tickets[$id]['_status'] = $key;
            $tickets[$id]['_tech'] = $tech;
            $tickets[$id]['_solved'] = in_array('solution', array_column($events[$id] ?? [], 'type'), true);
        }
        return [$items, $tickets, $actors];
    }

    /** Tarefas de projeto criadas, atualizadas (Atualizacoes) ou concluidas no dia. */
    private static function projectItems(string $from, string $to, callable $name, array &$actors): array
    {
        global $DB;
        $events = [];
        $range = static fn (string $col): array => [[$col => ['>=', $from]], [$col => ['<=', $to]]];
        foreach ($DB->request(['SELECT' => ['id', 'date_creation', 'real_end_date', 'users_id'], 'FROM' => 'glpi_projecttasks',
            'WHERE' => ['is_template' => 0, 'OR' => [['AND' => $range('date_creation')], ['AND' => $range('real_end_date')]]]]) as $r) {
            $id = (int) $r['id'];
            if ((string) $r['date_creation'] >= $from && (string) $r['date_creation'] <= $to) {
                $events[$id][] = ['at' => (string) $r['date_creation'], 'icon' => 'ti ti-circle-plus', 'user' => (int) $r['users_id'], 'text' => ' criou a tarefa', 'note' => ''];
            }
            if ($r['real_end_date'] && (string) $r['real_end_date'] >= $from && (string) $r['real_end_date'] <= $to) {
                $events[$id][] = ['at' => (string) $r['real_end_date'], 'icon' => 'ti ti-circle-check', 'user' => 0, 'text' => 'Tarefa concluída', 'note' => ''];
            }
        }
        foreach ($DB->request(['SELECT' => ['items_id', 'date_creation', 'users_id', 'content'], 'FROM' => 'glpi_notepads',
            'WHERE' => ['itemtype' => 'ProjectTask'] + ['AND' => $range('date_creation')]]) as $r) {
            $events[(int) $r['items_id']][] = ['at' => (string) $r['date_creation'], 'icon' => 'ti ti-notes', 'user' => (int) $r['users_id'],
                'text' => ' escreveu uma atualização', 'note' => self::excerpt((string) $r['content'])];
        }
        if ($events === []) {
            return [];
        }
        $items = [];
        foreach ($DB->request(['SELECT' => ['t.id', 't.name', 't.percent_done', 't.projects_id', 'p.name AS project'], 'FROM' => 'glpi_projecttasks AS t',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['t' => 'projects_id', 'p' => 'id']]],
            'WHERE' => ['t.id' => array_keys($events), 'p.is_deleted' => 0, 'p.is_template' => 0] + getEntitiesRestrictCriteria('p', '', '', true)]) as $t) {
            $id = (int) $t['id'];
            $list = [];
            foreach ($events[$id] as $e) {
                if ($e['user'] > 0) {
                    $actors[$e['user']] = true;
                }
                $list[] = ['at' => $e['at'], 'time' => substr($e['at'], 11, 5), 'icon' => $e['icon'],
                    'text' => $e['user'] > 0 ? $name($e['user']) . $e['text'] : ltrim($e['text']), 'note' => $e['note']];
            }
            usort($list, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
            $items['p' . $id] = [
                'kind'   => 'project',
                'ref'    => 'P-' . (int) $t['projects_id'],
                'title'  => (string) $t['name'],
                'url'    => TaskForm::editUrl($id),
                'sub'    => 'Projeto: ' . $t['project'],
                'status' => (int) $t['percent_done'] . '% feito',
                'color'  => (int) $t['percent_done'] >= 100 ? 'green' : 'cyan',
                'events' => $list,
                'first'  => $list[0]['at'],
            ];
        }
        return $items;
    }

    /** Resumo do Jarbas: numeros do dia, comparacao com os dias uteis e o que ficou em aberto. */
    private static function summary(string $day, array $tickets, array $items, callable $name): array
    {
        $opened = ['ticket' => 0, 'improvement' => 0];
        $solved = 0;
        $open = [];
        foreach ($tickets as $id => $t) {
            if (!isset($t['_kind'])) {
                continue;
            }
            if (substr((string) $t['date'], 0, 10) === $day) {
                $opened[$t['_kind']]++;
                // Nao encerrado: nem solucionado/fechado nem cancelado
                if ((int) $t['status'] < 5 && $t['_status'] !== 'cancelled') {
                    $open[] = [
                        'ref'    => $t['_ref'],
                        'title'  => (string) $t['name'],
                        'url'    => TicketView::url((int) $id),
                        'status' => Statuses::STATUS[$t['_status']][0] ?? '',
                        'color'  => Statuses::STATUS[$t['_status']][1] ?? 'gray',
                        'tech'   => $t['_tech'] ? $name((int) $t['_tech']) : 'Sem responsável',
                    ];
                }
            }
            if ($t['_solved']) {
                $solved++;
            }
        }
        $tasks = 0;
        foreach ($items as $it) {
            if ($it['kind'] === 'project') {
                $tasks++;
            }
        }
        $avg = self::weekdayAverage($day);
        $total = $opened['ticket'] + $opened['improvement'];
        $dayName = mb_strtolower(self::WEEKDAYS[(int) date('w', strtotime($day))]);
        $text = [];
        $text[] = sprintf(
            'No %s (%s) entraram %s%s, contra a média de %s por dia útil nas últimas 8 semanas.',
            $dayName,
            date('d/m', strtotime($day)),
            $total === 1 ? '1 chamado' : $total . ' chamados',
            $opened['improvement'] > 0 ? ' (' . $opened['improvement'] . ($opened['improvement'] === 1 ? ' melhoria' : ' melhorias') . ')' : '',
            str_replace('.', ',', (string) round($avg, 1))
        );
        $text[] = sprintf(
            '%s com movimento no dia, %s. %s',
            count(array_filter($tickets, static fn ($t) => isset($t['_kind']))) === 1 ? '1 chamado' : count(array_filter($tickets, static fn ($t) => isset($t['_kind']))) . ' chamados',
            $solved === 1 ? '1 solucionado' : $solved . ' solucionados',
            $tasks > 0 ? ($tasks === 1 ? '1 tarefa de projeto' : $tasks . ' tarefas de projeto') . ' com andamento.' : 'Nenhuma tarefa de projeto mexida.'
        );
        $text[] = $open === []
            ? 'Todos os chamados abertos no dia foram encerrados.'
            : (count($open) === 1 ? '1 chamado aberto no dia ainda não foi encerrado.' : count($open) . ' chamados abertos no dia ainda não foram encerrados.');

        return [
            'opened'   => $total,
            'opened_imp' => $opened['improvement'],
            'avg'      => str_replace('.', ',', (string) round($avg, 1)),
            'solved'   => $solved,
            'moved'    => count(array_filter($tickets, static fn ($t) => isset($t['_kind']))),
            'tasks'    => $tasks,
            'open'     => $open,
            'text'     => $text,
        ];
    }

    /** Media de chamados abertos por dia util (seg a sex) nas 8 semanas antes do dia. */
    private static function weekdayAverage(string $day): float
    {
        global $DB;
        $start = date('Y-m-d', strtotime($day . ' -56 days'));
        $n = 0;
        foreach ($DB->request(['SELECT' => 'date', 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0, ['date' => ['>=', $start . ' 00:00:00']], ['date' => ['<', $day . ' 00:00:00']]] + getEntitiesRestrictCriteria('glpi_tickets')]) as $r) {
            $w = (int) date('w', strtotime((string) $r['date']));
            if ($w >= 1 && $w <= 5) {
                $n++;
            }
        }
        return $n / 40;
    }

    /** Ultimos 6 sabados (e o dia escolhido, se nao for sabado) com a situacao. */
    private static function recentDays(string $current): array
    {
        global $DB;
        $days = [];
        $s = strtotime(self::defaultDay());
        for ($i = 5; $i >= 0; $i--) {
            $days[] = date('Y-m-d', strtotime('-' . (7 * $i) . ' days', $s));
        }
        if (!in_array($current, $days, true)) {
            $days[] = $current;
            sort($days);
        }
        $done = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['SELECT' => ['day', 'status'], 'FROM' => self::TABLE, 'WHERE' => ['day' => $days]]) as $r) {
                $done[(string) $r['day']] = $r['status'] === 'done';
            }
        }
        $today = date('Y-m-d');
        return array_map(static fn (string $d): array => [
            'day'    => $d,
            'label'  => mb_substr(self::WEEKDAYS[(int) date('w', strtotime($d))], 0, 3) . ' ' . date('d/m', strtotime($d)),
            'status' => !empty($done[$d]) ? 'done' : ($d === $today ? 'running' : 'waiting'),
            'on'     => $d === $current,
        ], $days);
    }

    private static function row(string $day): ?array
    {
        global $DB;
        if (!self::ensureTable()) {
            return null;
        }
        $r = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['day' => $day]])->current();
        return $r ?: null;
    }

    private static function excerpt(string $html): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>'], [' <br', ' </p>'], html_entity_decode($html))), ENT_QUOTES)));
        return mb_strlen($t) > 160 ? mb_substr($t, 0, 157) . '…' : $t;
    }

    private static function userName(int $id): string
    {
        global $DB;
        $u = $DB->request(['SELECT' => ['name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $id]])->current();
        if (!$u) {
            return 'Usuário #' . $id;
        }
        $full = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', trim($u['firstname'] . ' ' . $u['realname'])));
        return $full !== '' ? $full : (string) $u['name'];
    }

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `day` date NOT NULL,
                    `status` varchar(16) NOT NULL DEFAULT '',
                    `notes` text,
                    `summary` text,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `approved_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `day` (`day`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            }
            $ok = true;
        } catch (\Throwable $e) {
            $ok = false;
        }
        return $ok;
    }
}
