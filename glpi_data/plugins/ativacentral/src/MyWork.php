<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Project;
use ProjectTask;
use Session;
use Ticket;

/**
 * Tela "Minhas tarefas": tudo o que esta pendente para a pessoa (tarefas de
 * projeto, chamados e melhorias em que ela e a responsavel e o que espera a
 * aprovacao dela). Cada tipo fica no seu bloco, com a sua contagem: chamados e
 * melhorias nunca sao somados. As acoes seguem as mesmas regras das telas de
 * tarefa e de chamado (DeskTasks, TicketView, MyApprovals, People).
 */
final class MyWork
{
    /** tipo => [titulo do bloco, icone, singular, plural] */
    public const TYPES = [
        'project'     => ['Projetos', 'ti-layout-kanban', 'tarefa', 'tarefas'],
        'ticket'      => ['Chamados', 'ti-ticket', 'chamado', 'chamados'],
        'improvement' => ['Melhorias', 'ti-bulb', 'melhoria', 'melhorias'],
    ];

    private const APPROVAL_LABELS = ['delivery' => 'Esperando seu aceite', '' => 'Esperando sua aprovação'];

    public static function canView(): bool
    {
        return ProjectTask::canView() || Ticket::canView();
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        $me = (int) Session::getLoginUserID();
        $items = [];
        $errors = [];
        foreach (['approvals', 'tasks', 'tickets'] as $part) {
            try {
                foreach (self::{$part}($me) as $it) {
                    // O que espera a decisao da pessoa vem antes e nao se repete
                    $items[$it['key']] ??= $it;
                }
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Minhas tarefas (' . $part . '): ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
                $errors[] = ['approvals' => 'aprovações', 'tasks' => 'tarefas dos projetos', 'tickets' => 'chamados e melhorias'][$part];
            }
        }
        $projects = self::projects($items);
        $groups = [];
        $managed = 0;
        foreach (self::TYPES as $type => [$title, $icon, $one, $many]) {
            $rows = array_values(array_filter($items, static fn (array $i): bool => $i['type'] === $type));
            // Esperando a pessoa, atrasadas (mais antiga antes), pelo prazo, sem prazo; as que ainda
            // vao comecar pela data de inicio; o que espera outros no fim
            $rank = static fn (array $i): array => [
                $i['state'] === 'waiting' ? 3 : ($i['future'] ? 2 : ($i['state'] === 'approve' ? 0 : 1)),
                $i['future'] ? $i['start'] : '', $i['due'] === '' ? 1 : 0, $i['due'], $i['id'],
            ];
            usort($rows, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));
            $mine = array_filter($rows, static fn (array $i): bool => !$i['managed']);
            $managed += count($rows) - count($mine);
            $groups[$type] = ['title' => $title, 'icon' => $icon, 'one' => $one, 'many' => $many, 'blocks' => self::blocks($type, $title, $rows, $projects),
                'count' => count($mine), 'late' => count(array_filter($mine, static fn (array $i): bool => $i['late']))];
        }
        return ['groups' => $groups, 'managed' => $managed, 'errors' => $errors];
    }

    /**
     * Tarefas juntas por projeto (o projeto entra pela tarefa mais urgente);
     * chamados e melhorias ficam num bloco so.
     *
     * @return list<array<string, mixed>>
     */
    private static function blocks(string $type, string $title, array $rows, array $projects): array
    {
        $blocks = [];
        foreach ($rows as $i) {
            $pid = $type === 'project' ? (int) ($i['project_id'] ?? 0) : 0;
            $blocks[$pid] ??= ['title' => $pid > 0 ? (string) $projects[$pid]['name'] : $title,
                'done' => $projects[$pid]['done'] ?? 0, 'total' => $projects[$pid]['total'] ?? 0, 'rows' => []];
            $blocks[$pid]['rows'][] = $i;
        }
        return array_values($blocks);
    }

    /**
     * Projeto e fase de cada tarefa da lista, e o andamento do projeto (tarefas
     * concluidas, sem fases nem canceladas).
     *
     * @param array<string, array<string, mixed>> $items
     * @return array<int, array{name: string, done: int, total: int}>
     */
    private static function projects(array &$items): array
    {
        global $DB;
        $ids = array_column(array_filter($items, static fn (array $i): bool => $i['type'] === 'project'), 'id');
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.projects_id', 'p.name AS project', 'f.name AS phase'],
            'FROM'       => 'glpi_projecttasks AS t',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['t' => 'projects_id', 'p' => 'id']]],
            'LEFT JOIN'  => ['glpi_projecttasks AS f' => ['ON' => ['t' => 'projecttasks_id', 'f' => 'id']]],
            'WHERE'      => ['t.id' => $ids],
        ]) as $r) {
            $key = 'project:' . (int) $r['id'];
            $pid = (int) $r['projects_id'];
            $items[$key]['project_id'] = $pid;
            $items[$key]['search'] = (string) $r['project'];
            $items[$key]['sub'] = implode(' · ', array_filter([(string) $r['phase'], (string) $items[$key]['sub']]));
            $out[$pid] = ['name' => (string) ($r['project'] ?: 'Projeto #' . $pid), 'done' => 0, 'total' => 0];
        }
        $rows = iterator_to_array($DB->request([
            'SELECT'    => ['t.id', 't.projects_id', 't.projecttasks_id', 't.percent_done', 's.name AS state', 's.is_finished'],
            'FROM'      => 'glpi_projecttasks AS t',
            'LEFT JOIN' => ['glpi_projectstates AS s' => ['ON' => ['t' => 'projectstates_id', 's' => 'id']]],
            'WHERE'     => ['t.projects_id' => array_keys($out), 't.is_deleted' => 0, 't.is_template' => 0],
        ]), false);
        $phases = array_flip(array_map('intval', array_column($rows, 'projecttasks_id')));
        foreach ($rows as $r) {
            if (isset($phases[(int) $r['id']]) || str_contains(mb_strtolower((string) $r['state']), 'cancel')) {
                continue;
            }
            $out[(int) $r['projects_id']]['total']++;
            $out[(int) $r['projects_id']]['done'] += (int) $r['is_finished'] === 1 || (int) $r['percent_done'] >= 100 ? 1 : 0;
        }
        return $out;
    }

    /** @param array<string, mixed> $x */
    private static function item(string $type, int $id, array $x): array
    {
        $today = date('Y-m-d');
        $due = (string) ($x['due'] ?? '');
        $day = substr($due, 0, 10);
        $late = $soon = false;
        $when = '';
        if ($day !== '') {
            $days = (int) round((strtotime($day) - strtotime($today)) / 86400);
            $late = $days < 0;
            $soon = !$late && $days <= 3;
            $when = $late ? 'Atrasada há ' . -$days . ($days === -1 ? ' dia' : ' dias')
                : ($days === 0 ? 'Vence hoje' : ($days === 1 ? 'Vence amanhã' : ($days <= 3 ? 'Vence em ' . $days . ' dias' : 'Até ' . self::day($day))));
        }
        // Ainda nao chegou o inicio previsto: vale a data de inicio, nao o prazo
        $start = substr((string) ($x['start'] ?? ''), 0, 10);
        $future = !$late && ($x['state'] ?? '') === 'todo' && $start > $today;
        if ($future) {
            $when = 'Inicia em ' . self::day($start);
        }
        return $x + [
            'key' => $type . ':' . $id, 'type' => $type, 'id' => $id, 'ref' => '', 'title' => '', 'sub' => '', 'state' => 'todo',
            'status' => '', 'tone' => 'gray', 'due' => $due, 'when' => $when, 'late' => $late, 'soon' => $soon,
            'start' => $start, 'future' => $future, 'project_id' => 0, 'search' => '',
            'managed' => false, 'can_start' => false,
        ];
    }

    /** Dia e mes; o ano so aparece em data longe (mais de 6 meses). */
    private static function day(string $date): string
    {
        $ts = (int) strtotime($date);
        return date(abs($ts - time()) < 180 * 86400 ? 'd/m' : 'd/m/Y', $ts);
    }

    /** @return list<array<string, mixed>> o que espera a decisao da pessoa */
    private static function approvals(int $me): array
    {
        $out = [];
        $groups = array_values(array_map('intval', (array) ($_SESSION['glpigroups'] ?? [])));
        foreach (MyApprovals::pending($me, $groups) as $a) {
            $label = self::APPROVAL_LABELS[$a['type']] ?? self::APPROVAL_LABELS[''];
            $id = (int) $a['id'];
            $type = 'project';
            $ref = '';
            $title = (string) $a['title'];
            $sub = '';
            // Aceite do projeto tem tela propria (sino e Visao Geral do Self-Service)
            if (in_array($a['type'], ['cert', 'project'], true)) {
                continue;
            }
            if ($a['type'] !== 'task') {
                $tid = $a['type'] === 'validation' ? self::ticketOf($id) : $id;
                $ticket = new Ticket();
                if ($tid <= 0 || !$ticket->getFromDB($tid)) {
                    continue;
                }
                $id = $tid;
                $type = Improvements::isImprovement($tid) ? 'improvement' : 'ticket';
                $ref = TicketNumbers::label($tid);
                $title = self::short($ticket->fields);
                $sub = (string) $a['kind'];
            }
            $out[] = self::item($type, $id, [
                'ref' => $ref, 'title' => $title, 'sub' => trim($sub . ($a['who'] !== '' ? ' · ' . $a['who'] : ''), ' ·'),
                'state' => 'approve', 'status' => $label, 'tone' => 'purple',
            ]);
        }
        return $out;
    }

    /** Assunto sem repetir a categoria, que ja aparece embaixo. */
    private static function short(array $t): string
    {
        [$cat, $sub] = TicketCategories::split((int) $t['itilcategories_id']) + ['', ''];
        return TicketsList::shortTitle((string) $t['name'], implode(' > ', array_filter([$cat, $sub, 'Melhoria', 'Melhorias'])), TicketCategories::module((int) $t['id']));
    }

    private static function ticketOf(int $validationId): int
    {
        global $DB;
        return (int) ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['id' => $validationId]])->current()['tickets_id'] ?? 0);
    }

    /** @return list<array<string, mixed>> tarefas de projeto em aberto */
    private static function tasks(int $me): array
    {
        global $DB;
        if (!ProjectTask::canView()) {
            return [];
        }
        // Projeto encerrado nao tem mais nada pendente
        $closed = [];
        foreach ($DB->request(['SELECT' => 'p.id', 'FROM' => 'glpi_projects AS p', 'INNER JOIN' => ['glpi_projectstates AS s' => ['ON' => ['p' => 'projectstates_id', 's' => 'id']]], 'WHERE' => ['s.is_finished' => 1]]) as $r) {
            $closed[(int) $r['id']] = true;
        }
        $rows = array_filter(MyTasks::data()['tasks'], static fn (array $t): bool => $t['open'] && ($t['mine'] || $t['managed']));
        if ($rows === []) {
            return [];
        }
        $info = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'projects_id', 'plan_start_date'],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['id' => array_column($rows, 'id')],
        ]) as $r) {
            $info[(int) $r['id']] = $r;
        }
        $out = [];
        foreach ($rows as $t) {
            $id = (int) $t['id'];
            if (isset($closed[(int) ($info[$id]['projects_id'] ?? 0)])) {
                continue;
            }
            $managed = !$t['mine'];
            $wait = $t['kind'] === 'approval';
            $out[] = self::item('project', $id, [
                'title'   => (string) $t['name'],
                'sub'     => $managed ? ($t['people'] !== '' ? $t['people'] : 'Ninguém na tarefa') : '',
                'state'   => $wait ? 'waiting' : (string) $t['kind'],
                'status'  => $wait ? 'Aguardando aprovação' : ($t['kind'] === 'running' ? 'Em andamento' : 'Não iniciada'),
                'tone'    => $wait ? 'purple' : ($t['kind'] === 'running' ? 'cyan' : 'gray'),
                'due'     => (string) $t['end_raw'],
                'start'   => (string) ($info[$id]['plan_start_date'] ?? ''),
                'managed' => $managed,
                'can_start' => !$managed && $t['kind'] === 'todo' && !ProjectClosure::isClosingTask($id),
            ]);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> chamados e melhorias em que a pessoa e a responsavel */
    private static function tickets(int $me): array
    {
        global $DB;
        if (!Ticket::canView()) {
            return [];
        }
        $where = ['tu.users_id' => $me, 'tu.type' => 2, 't.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED]];
        $entities = getEntitiesRestrictCriteria('t', '', '', true);
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 't.status', 't.date', 't.time_to_own', 't.time_to_resolve', 't.takeintoaccountdate', 't.solvedate', 't.closedate', 't.itilcategories_id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => $entities !== [] ? [$where, $entities] : $where,
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        if ($rows === []) {
            return [];
        }
        $ids = array_keys($rows);
        $reasons = [];
        foreach ($DB->request([
            'SELECT'     => ['pi.items_id', 'r.name'],
            'FROM'       => 'glpi_pendingreasons_items AS pi',
            'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
            'WHERE'      => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ids],
        ]) as $r) {
            $reasons[(int) $r['items_id']] = (string) $r['name'];
        }
        $asked = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids, 'type' => 1]]) as $r) {
            $asked[(int) $r['tickets_id']] ??= TaskApproval::userName((int) $r['users_id']);
        }
        $imps = [];
        if ($DB->tableExists(Improvements::TABLE)) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'status', 'tool', 'module', 'it_due_date'], 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
                $imps[(int) $r['tickets_id']] = $r;
            }
        }
        $cancelled = Statuses::cancelled($ids);
        $sla = Sla::states($ids);
        $out = [];
        foreach ($rows as $id => $r) {
            if (isset($cancelled[$id])) {
                continue;
            }
            $st = Statuses::status((int) $r['status'], $reasons[$id] ?? '');
            [$label, $tone] = Statuses::STATUS[$st];
            $who = $asked[$id] ?? '';
            $x = [
                'ref'    => TicketNumbers::label($id),
                'title'  => self::short($r),
                'state'  => str_starts_with($st, 'waiting_') ? 'waiting' : ($st === 'running' ? 'running' : 'todo'),
                'status' => $label,
                'tone'   => $tone,
            ];
            if (Improvements::isImprovement($id)) {
                $imp = $imps[$id] ?? [];
                if (($imp['status'] ?? '') === 'refused') {
                    continue;
                }
                if (($imp['status'] ?? '') === 'pending') {
                    $x = ['state' => 'waiting', 'status' => 'Aguardando aprovação', 'tone' => 'purple'] + $x;
                }
                $x['sub'] = implode(' · ', array_filter([(string) ($imp['tool'] ?? ''), (string) ($imp['module'] ?? ''), $who]));
                $x['due'] = (string) (($imp['it_due_date'] ?? '') ?: ($r['time_to_resolve'] ?? ''));
                $x['can_start'] = $x['state'] === 'todo';
                $out[] = self::item('improvement', $id, $x);
                continue;
            }
            [$cat, $sub] = TicketCategories::split((int) $r['itilcategories_id']) + ['', ''];
            $x['sub'] = implode(' · ', array_filter([implode(' › ', array_filter([$cat, $sub])), $who]));
            $x['can_start'] = $x['state'] === 'todo';
            // Prazo do chamado = o do SLA que vale agora, em horas uteis
            $main = Sla::info($r, $sla[$id] ?? null)['main'] ?? null;
            if ($main !== null && in_array($main['key'], ['late', 'soon', 'ok', 'paused'], true)) {
                $x['due'] = (string) $main['due'];
                $x['late'] = $main['key'] === 'late';
                $x['soon'] = $main['key'] === 'soon';
                $x['when'] = match ($main['key']) {
                    'late'   => 'SLA estourou ' . $main['big'],
                    'paused' => 'SLA pausado',
                    default  => 'Faltam ' . $main['big'],
                };
            }
            $out[] = self::item('ticket', $id, $x);
        }
        return $out;
    }

    /** Painel da direita. null = nao existe ou sem acesso. */
    public static function detail(string $type, int $id): ?array
    {
        $me = (int) Session::getLoginUserID();
        if ($type === 'project') {
            $loaded = DeskTasks::load($id);
            if ($loaded === null) {
                return null;
            }
            $task = DeskTasks::data(...$loaded);
            return ['type' => $type, 'id' => $id, 'task' => $task, 'project' => Desk::project((int) $task['project_id']), 'url' => TaskForm::editUrl($id)];
        }
        $ticket = new Ticket();
        if (!isset(self::TYPES[$type]) || $id <= 0 || !$ticket->getFromDB($id) || !$ticket->canViewItem()) {
            return null;
        }
        $t = DeskApi::ticket($ticket);
        $msgs = array_values(array_filter($t['messages'], static fn (array $m): bool => $m['kind'] === 'msg'));
        $first = null;
        foreach ($msgs as $i => $m) {
            if ($m['type'] === 'Ticket') {
                $first = $m;
                unset($msgs[$i]);
                break;
            }
        }
        $imp = $type === 'improvement' ? Improvements::row($id) : null;
        if ($imp !== null) {
            $imp['hours'] = $imp['hours'] !== null ? rtrim(rtrim(number_format((float) $imp['hours'], 2, ',', ''), '0'), ',') . ' h' : '';
        }
        $t['prio_label'] = TicketForm::PRIORITIES[(int) $t['priority']] ?? '';
        $validation = 0;
        foreach (MyApprovals::pending($me, array_values(array_map('intval', (array) ($_SESSION['glpigroups'] ?? [])))) as $a) {
            if ($a['type'] === 'validation' && self::ticketOf((int) $a['id']) === $id) {
                $validation = (int) $a['id'];
            }
        }
        $pending = $imp !== null && ($imp['status'] ?? '') === 'pending';
        $can = $t['can_update'] && $t['locked_by'] === '' && $t['is_open'] && !$t['is_solved'] && !$pending && $validation === 0;
        return [
            'type' => $type, 'id' => $id, 'ticket' => $t, 'first' => $first, 'messages' => array_values($msgs), 'imp' => $imp,
            'imp_due' => $imp !== null && !empty($imp['it_due_date']) ? date('d/m/Y', strtotime((string) $imp['it_due_date'])) : '',
            'imp_pending' => $pending,
            'approve_url' => $pending && Improvements::canDecide($id, $me) ? Improvements::approveUrl($id) : '',
            'validation' => $validation,
            'accept'     => $t['is_solved'] && countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $me, 'type' => 1]) > 0,
            'ratings'    => ProjectClosure::RATINGS,
            'can_start'  => $can && !in_array($t['status_key'], ['running', 'waiting_approval'], true),
            'can_stop'   => $can && $t['status_key'] === 'running',
            'url'        => TicketView::url($id),
        ];
    }

    /** Acao de um botao da tela. Erro = InvalidArgumentException. */
    public static function act(string $type, int $id, string $do, array $post): string
    {
        $me = (int) Session::getLoginUserID();
        if ($type === 'project') {
            $loaded = DeskTasks::load($id);
            if ($loaded === null || !in_array($do, ['start', 'todo', 'finish', 'note', 'approve', 'reject', 'resubmit'], true)) {
                throw new \InvalidArgumentException('Tarefa não encontrada.');
            }
            return DeskTasks::act($loaded[0], $loaded[1], ['task_action' => $do, 'content' => (string) ($post['text'] ?? ''), 'reason' => (string) ($post['text'] ?? '')], []);
        }
        $ticket = new Ticket();
        if (!isset(self::TYPES[$type]) || $id <= 0 || !$ticket->getFromDB($id) || !$ticket->canViewItem()) {
            throw new \InvalidArgumentException('Chamado não encontrado.');
        }
        switch ($do) {
            case 'start':
            case 'todo':
                if (($by = TicketView::lockedBy($id)) !== '') {
                    throw new \InvalidArgumentException('Este chamado está com ' . $by . '.');
                }
                if ((int) $ticket->fields['status'] >= Ticket::SOLVED || ($type === 'improvement' && (Improvements::row($id)['status'] ?? '') === 'pending')) {
                    throw new \InvalidArgumentException('A situação mudou: atualize a tela.');
                }
                TicketView::handle($ticket, ['ticket_action' => 'status', 'status' => $do === 'start' ? 'running' : '']);
                return ($type === 'improvement' ? 'Melhoria' : 'Chamado') . ($do === 'start' ? ' em execução.' : ' de volta para Backlog.');
            case 'accept':
            case 'refuse':
                return People::answerDelivery($id, $me, $do === 'accept', (string) ($post['text'] ?? ''), (int) ($post['rating'] ?? 0));
            case 'approve':
            case 'reject':
                return MyApprovals::decide('validation', (int) ($post['validation'] ?? 0), $do === 'approve', (string) ($post['text'] ?? ''), $me,
                    array_values(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        }
        throw new \InvalidArgumentException('Ação inválida.');
    }
}
