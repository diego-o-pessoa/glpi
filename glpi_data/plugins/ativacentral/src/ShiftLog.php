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

    /** Primeiro sabado com plantao (antes disso nao ha registro); muda em Config shift_start. */
    private const START = '2026-12-12';

    /** Acao automatica roda sem sessao: ai vale para todas as entidades. */
    private static bool $allEntities = false;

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

    public static function startDay(): string
    {
        $v = (string) (\Config::getConfigurationValues('plugin:ativacentral', ['shift_start'])['shift_start'] ?? '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : self::START;
    }

    /** Hoje se for sabado, senao o ultimo sabado (nunca antes do primeiro plantao). */
    public static function defaultDay(): string
    {
        $t = strtotime('today');
        return max(self::startDay(), date('Y-m-d', (int) date('w', $t) === 6 ? $t : strtotime('last saturday', $t)));
    }

    private static function cleanDay(string $day): string
    {
        $ts = strtotime($day);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $ts === false) {
            return self::defaultDay();
        }
        return max(self::startDay(), date('Y-m-d', min($ts, strtotime('today'))));
    }

    private static function entities(string $table, bool $tree = false): array
    {
        if (self::$allEntities) {
            return [];
        }
        return $tree ? getEntitiesRestrictCriteria($table, '', '', true) : getEntitiesRestrictCriteria($table);
    }

    /** Registra a acao automatica uma unica vez. */
    public static function ensureCron(): void
    {
        if (!empty(\Config::getConfigurationValues('plugin:ativacentral', ['shift_cron_v1'])['shift_cron_v1'])) {
            return;
        }
        try {
            \CronTask::register(self::class, 'ShiftLog', HOUR_TIMESTAMP, [
                'state'   => \CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - salva sozinho o Diário do plantão dos sábados',
            ]);
            \Config::setConfigurationValues('plugin:ativacentral', ['shift_cron_v1' => '1']);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Falha ao registrar o diario do plantao: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'ShiftLog' ? ['description' => 'Ativa Central: salva sozinho o Diário do plantão dos sábados'] : [];
    }

    /**
     * A cada hora: no sabado salva o andamento do dia; depois que o sabado
     * acaba salva a versao final (fica guardada mesmo se os chamados mudarem).
     */
    public static function cronShiftLog(\CronTask $task): int
    {
        $today = date('Y-m-d');
        $start = self::startDay();
        $done = 0;
        if ((int) date('w') === 6 && $today >= $start) {
            self::save($today, false);
            $done++;
        }
        $last = date('Y-m-d', strtotime('last saturday'));
        if ($last >= $start && $last < $today) {
            $row = self::row($last);
            if ($row === null || (int) ($row['final'] ?? 0) !== 1) {
                self::save($last, true);
                $done++;
            }
        }
        // Sexta: lembrete para quem esta na escala de sabado
        $done += ShiftSchedule::remind();
        $task->addVolume($done);
        return $done > 0 ? 1 : 0;
    }

    /** Salva o dia (sabado) no banco: cartoes, numeros e resumo. Nao mexe na aprovacao. */
    public static function save(string $day, bool $final): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        $old = self::$allEntities;
        self::$allEntities = true;
        try {
            $live = self::live($day);
        } finally {
            self::$allEntities = $old;
        }
        $fields = ['snapshot' => json_encode($live, JSON_UNESCAPED_UNICODE), 'saved_at' => date('Y-m-d H:i:s'), 'final' => $final ? 1 : 0];
        $before = self::row($day);
        // Sabado fechou agora (primeira versao final, ainda sem aprovacao): avisa o gestor
        if ($final && ($before === null || (int) ($before['final'] ?? 0) !== 1) && ($before['status'] ?? '') !== 'done') {
            self::notifyApprovers($day, $live['summary'] ?? []);
        }
        if ($before !== null) {
            $DB->update(self::TABLE, $fields, ['day' => $day]);
        } else {
            $DB->insert(self::TABLE, $fields + ['day' => $day, 'status' => '']);
        }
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
        if (!empty($data['not_started'])) {
            throw new \InvalidArgumentException('O plantão ainda não começou.');
        }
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

    /** Aviso ao gestor do T.I.: sino, notificacao no Windows (Guardian) e e-mail. */
    private static function notifyApprovers(string $day, array $summary): void
    {
        $base = rtrim((string) ($GLOBALS['CFG_GLPI']['url_base'] ?? ''), '/');
        $url = $base . '/plugins/ativacentral/front/shift.php?day=' . $day;
        $dayTxt = date('d/m/Y', strtotime($day));
        $title = 'Plantão de sábado ' . date('d/m', strtotime($day)) . ' para aprovar';
        $k = static fn (string $kind, string $key): int => (int) ($summary['split'][$kind][$key] ?? 0);
        $sub = sprintf('Chamados: %d abertos, %d solucionados · Melhorias: %d abertas, %d entregues',
            $k('ticket', 'opened'), $k('ticket', 'solved'), $k('improvement', 'opened'), $k('improvement', 'solved'));
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES);
        $body = '';
        foreach ((array) ($summary['text'] ?? []) as $p) {
            $body .= '<p>' . $e((string) $p) . '</p>';
        }
        foreach (Managers::improvementApprovers() as $uid) {
            try {
                NotificationsMenu::pushFeed($uid, 'shift', $title, $sub, $url);
                $email = (string) \UserEmail::getDefaultForUser($uid);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $html = Mail::layoutPublic($title, 'Diário do plantão · ' . $dayTxt, $body . '<p>Confira o dia e aprove para ficar como Concluído.</p>', 'Abrir o diário', $e($url), 'Aviso automático da Central Ativa T.I.');
                    Mail::queueSystemMail($email, $title, $html, strip_tags(str_replace('</p>', "\n", $body)) . "\n" . $url, 'ativa_shift');
                }
            } catch (\Throwable $ex) {
                \Toolbox::logInFile('ativacentral', 'Falha no aviso do plantao: ' . $ex->getMessage() . "\n");
            }
        }
    }

    /** Sabados ja fechados que esperam a aprovacao (para o sino do gestor). @return list<array{day: string, saved_at: string}> */
    public static function waitingDays(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['day', 'saved_at'], 'FROM' => self::TABLE, 'WHERE' => ['final' => 1, 'NOT' => ['status' => 'done'], 'day' => ['>=', self::startDay()]], 'ORDER' => 'day DESC']) as $r) {
            $out[] = ['day' => (string) $r['day'], 'saved_at' => (string) $r['saved_at']];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function data(array $get): array
    {
        $day = self::cleanDay((string) ($get['day'] ?? ''));
        $start = self::startDay();
        $dayInfo = [
            'day'       => $day,
            'day_txt'   => self::WEEKDAYS[(int) date('w', strtotime($day))] . ', ' . date('d/m/Y', strtotime($day)),
            'today'     => date('Y-m-d'),
            'start'     => $start,
            'start_txt' => date('d/m/Y', strtotime($start)),
        ];
        // Escala do plantao (agenda do T.I.), tambem antes do primeiro plantao
        $dayInfo += [
            'schedule'     => ShiftSchedule::upcoming(),
            'team'         => ShiftSchedule::team(),
            'can_schedule' => ShiftSchedule::canEdit(),
            'scheduled'    => array_values(ShiftSchedule::people([$day])[$day] ?? []),
        ];
        if ($start > date('Y-m-d')) {
            // Plantao ainda nao comecou: so o aviso
            return $dayInfo + ['not_started' => true, 'status' => 'waiting', 'days' => [], 'can_approve' => false];
        }
        $isSaturday = (int) date('w', strtotime($day)) === 6;
        $row = self::row($day);
        // Sabado que ja passou sem a versao final salva (acao automatica atrasada): salva agora
        if ($isSaturday && $day < date('Y-m-d') && ($row === null || (int) ($row['final'] ?? 0) !== 1)) {
            self::save($day, true);
            $row = self::row($day);
        }
        $snap = $row !== null && (int) ($row['final'] ?? 0) === 1 ? json_decode((string) ($row['snapshot'] ?? ''), true) : null;
        if (is_array($snap) && isset($snap['items'])) {
            // Links refeitos aqui (a acao automatica roda fora do navegador)
            foreach ($snap['items'] as &$it) {
                $it['url'] = $it['kind'] === 'project' ? TaskForm::editUrl((int) ($it['id'] ?? 0)) : TicketView::url((int) ($it['id'] ?? 0));
            }
            unset($it);
            // Salvo antes de separar chamados e melhorias: refaz os numeros pelos itens guardados
            if (!isset($snap['summary']['split'])) {
                $snap['summary'] = self::split($day, $snap['items'], (array) ($snap['summary']['open'] ?? []));
            }
            foreach ($snap['summary']['open'] as &$o) {
                $o['url'] = TicketView::url((int) ($o['id'] ?? 0));
            }
            unset($o);
            $live = $snap;
        } else {
            $live = self::live($day);
        }
        $status = $row !== null && $row['status'] === 'done' ? 'done' : ($day === date('Y-m-d') ? 'running' : 'waiting');
        $approver = $row !== null && (int) $row['users_id'] > 0 ? self::userName((int) $row['users_id']) : '';

        return $dayInfo + $live + [
            'status'      => $status,
            'row'         => $row === null ? null : $row + [
                'approver'     => $approver,
                'approved_txt' => $row['approved_at'] ? date('d/m/Y H:i', strtotime((string) $row['approved_at'])) : '',
            ],
            'saved_txt'   => is_array($snap) && !empty($row['saved_at']) ? date('d/m/Y H:i', strtotime((string) $row['saved_at'])) : '',
            'days'        => self::recentDays($day),
            'can_approve' => self::canApprove(),
        ];
    }

    /** O dia montado agora a partir do GLPI. */
    private static function live(string $day): array
    {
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
            'items'   => array_values($items),
            'counts'  => $counts,
            'who'     => $who,
            'summary' => $summary,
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
            'WHERE' => ['id' => array_keys($ids), 'is_deleted' => 0] + self::entities('glpi_tickets')]) as $t) {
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
                'id'     => $id,
                'kind'   => $isImp ? 'improvement' : 'ticket',
                'ref'    => $isImp ? 'M-' . $improvements[$id] : 'C-' . TicketNumbers::of((int) $id),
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
            'WHERE' => ['t.id' => array_keys($events), 'p.is_deleted' => 0, 'p.is_template' => 0] + self::entities('p', true)]) as $t) {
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
                'id'     => $id,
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
        $open = [];
        foreach ($tickets as $id => $t) {
            // Aberto no dia e nao encerrado: nem solucionado/fechado nem cancelado
            if (isset($t['_kind']) && substr((string) $t['date'], 0, 10) === $day && (int) $t['status'] < 5 && $t['_status'] !== 'cancelled') {
                $open[] = [
                    'id'     => (int) $id,
                    'kind'   => $t['_kind'],
                    'ref'    => $t['_ref'],
                    'title'  => (string) $t['name'],
                    'url'    => TicketView::url((int) $id),
                    'status' => Statuses::STATUS[$t['_status']][0] ?? '',
                    'color'  => Statuses::STATUS[$t['_status']][1] ?? 'gray',
                    'tech'   => $t['_tech'] ? $name((int) $t['_tech']) : 'Sem responsável',
                ];
            }
        }
        return self::split($day, array_values($items), $open);
    }

    /**
     * Numeros e texto do dia com chamados e melhorias separados. Sai so dos
     * itens e da lista dos abertos, por isso serve tambem para os sabados
     * salvos antes da separacao (a versao guardada nao muda).
     *
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $open
     * @return array<string, mixed>
     */
    private static function split(string $day, array $items, array $open): array
    {
        foreach ($open as &$o) {
            $o['kind'] ??= str_starts_with((string) ($o['ref'] ?? ''), 'M-') ? 'improvement' : 'ticket';
        }
        unset($o);
        $avg = self::weekdayAverage($day);
        $split = [];
        foreach (['ticket', 'improvement'] as $kind) {
            $split[$kind] = ['opened' => 0, 'moved' => 0, 'solved' => 0, 'avg' => str_replace('.', ',', (string) round($avg[$kind], 1)),
                'open' => count(array_filter($open, static fn (array $o): bool => $o['kind'] === $kind))];
        }
        $tasks = 0;
        foreach ($items as $it) {
            if (!isset($split[$it['kind']])) {
                $tasks++;
                continue;
            }
            $icons = array_column($it['events'], 'icon');
            $split[$it['kind']]['moved']++;
            $split[$it['kind']]['opened'] += in_array('ti ti-circle-plus', $icons, true) ? 1 : 0;
            $split[$it['kind']]['solved'] += in_array('ti ti-circle-check', $icons, true) ? 1 : 0;
        }
        $n = static fn (int $v, string $one, string $many): string => $v . ' ' . ($v === 1 ? $one : $many);
        $t = $split['ticket'];
        $m = $split['improvement'];
        $text = [];
        $text[] = sprintf(
            'Chamados: %s (%s) %s %s, contra a média de %s por dia útil nas últimas 8 semanas. %s com movimento, %s.',
            (in_array((int) date('w', strtotime($day)), [0, 6], true) ? 'no ' : 'na ') . mb_strtolower(self::WEEKDAYS[(int) date('w', strtotime($day))]),
            date('d/m', strtotime($day)),
            $t['opened'] === 1 ? 'entrou' : 'entraram',
            $n($t['opened'], 'chamado', 'chamados'),
            $t['avg'],
            $n($t['moved'], 'chamado', 'chamados'),
            $n($t['solved'], 'solucionado', 'solucionados')
        ) . ($t['opened'] === 0 ? '' : ($t['open'] === 0 ? ' Todos os abertos no dia foram encerrados.'
            : ' ' . $n($t['open'], 'aberto no dia ainda não foi encerrado.', 'abertos no dia ainda não foram encerrados.')));
        $text[] = $m['moved'] === 0 ? 'Melhorias: nenhuma com movimento no dia.' : sprintf(
            'Melhorias: %s %s, %s com movimento, %s.',
            $m['opened'] === 1 ? 'entrou' : 'entraram',
            $n($m['opened'], 'melhoria', 'melhorias'),
            $m['moved'],
            $n($m['solved'], 'entregue', 'entregues')
        ) . ($m['open'] > 0 ? ' ' . $n($m['open'], 'aberta no dia ainda não foi entregue.', 'abertas no dia ainda não foram entregues.') : '');
        $text[] = $tasks > 0 ? 'Projetos: ' . $n($tasks, 'tarefa', 'tarefas') . ' com andamento.' : 'Projetos: nenhuma tarefa mexida.';

        return ['split' => $split, 'tasks' => $tasks, 'open' => $open, 'text' => $text];
    }

    /** Media de abertos por dia util (seg a sex) nas 8 semanas antes do dia. @return array{ticket: float, improvement: float} */
    private static function weekdayAverage(string $day): array
    {
        global $DB;
        $start = date('Y-m-d', strtotime($day . ' -56 days'));
        $where = ['t.is_deleted' => 0, ['t.date' => ['>=', $start . ' 00:00:00']], ['t.date' => ['<', $day . ' 00:00:00']]] + self::entities('t');
        $count = static function (array $where) use ($DB): float {
            $n = 0;
            foreach ($DB->request(['SELECT' => 't.date', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where]) as $r) {
                $w = (int) date('w', strtotime((string) $r['date']));
                $n += $w >= 1 && $w <= 5 ? 1 : 0;
            }
            return $n / 40;
        };
        $tickets = $count($where + Improvements::excludeCriteria('t'));
        return ['ticket' => $tickets, 'improvement' => max(0.0, $count($where) - $tickets)];
    }

    /** Ultimos 6 sabados (e o dia escolhido, se nao for sabado) com a situacao. */
    private static function recentDays(string $current): array
    {
        global $DB;
        $days = [];
        $s = strtotime(self::defaultDay());
        $start = self::startDay();
        for ($i = 5; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime('-' . (7 * $i) . ' days', $s));
            if ($d >= $start) {
                $days[] = $d;
            }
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
                    `snapshot` longtext,
                    `saved_at` timestamp NULL DEFAULT NULL,
                    `final` tinyint NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `day` (`day`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            }
            if (!$DB->fieldExists(self::TABLE, 'snapshot')) {
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `snapshot` longtext, ADD `saved_at` timestamp NULL DEFAULT NULL, ADD `final` tinyint NOT NULL DEFAULT 0");
            }
            $ok = true;
        } catch (\Throwable $e) {
            $ok = false;
        }
        return $ok;
    }
}
