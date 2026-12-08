<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Pendencias por atendente: demandas em aberto de cada atendente (chamados,
 * melhorias e tarefas de projeto) e a carga dele.
 *
 * Carga: melhorias e tarefas de projeto contam as horas estimadas; chamados
 * contam as horas do SLA de encerramento. Para cada prazo, as horas que
 * precisam estar prontas ate aquele dia sao comparadas com as horas uteis de
 * hoje ate ele (8 h por dia, seg a sex; hoje conta inteiro; sem feriados).
 * Vale o prazo mais apertado. Demanda vencida conta como prazo hoje.
 * < 85% Pode receber; 85% a 100% No limite; > 100% Sobrecarregado.
 */
final class AgentLoad
{
    public const HOURS_PER_DAY = 8;
    public const TYPES = ['ticket' => 'Chamado', 'improvement' => 'Melhoria', 'project' => 'Projeto'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/pending.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('ticket', Ticket::READALL);
    }

    /** Horas uteis de hoje ate o dia $date (inclusive). */
    public static function businessHours(string $today, string $date): int
    {
        if ($date < $today) {
            $date = $today;
        }
        $n = 0;
        $d = strtotime($today);
        $end = strtotime($date);
        for ($i = 0; $d <= $end && $i < 800; $i++, $d = strtotime('+1 day', $d)) {
            if ((int) date('N', $d) <= 5) {
                $n++;
            }
        }
        // Fim de semana: ao menos o proximo dia util
        return max(1, $n) * self::HOURS_PER_DAY;
    }

    /** Sexta-feira desta semana (sabado/domingo: a proxima). */
    public static function friday(string $today): string
    {
        $dow = (int) date('N', strtotime($today));
        return date('Y-m-d', strtotime($today . ($dow <= 5 ? ' +' . (5 - $dow) . ' days' : ' +' . (12 - $dow) . ' days')));
    }

    /**
     * Carga de um atendente.
     *
     * @param list<array{hours: float, due: ?string}> $items
     * @return array{pct: int, status: string, label: string, reason: string, pending: float, free_week: float}
     */
    public static function load(array $items, string $today): array
    {
        $pending = 0.0;
        $byDue = [];
        foreach ($items as $it) {
            $h = (float) $it['hours'];
            $pending += $h;
            if ($it['due'] !== null && $h > 0) {
                $d = max($today, $it['due']);
                $byDue[$d] = ($byDue[$d] ?? 0) + $h;
            }
        }
        ksort($byDue);
        $acc = 0.0;
        $worst = null;
        $fri = self::friday($today);
        $needWeek = 0.0;
        foreach ($byDue as $d => $h) {
            $acc += $h;
            $avail = self::businessHours($today, $d);
            $ratio = $acc / $avail;
            if ($worst === null || $ratio > $worst['ratio']) {
                $worst = ['ratio' => $ratio, 'date' => $d, 'need' => $acc, 'avail' => $avail];
            }
            if ($d <= $fri) {
                $needWeek = $acc;
            }
        }
        $free = max(0.0, self::businessHours($today, $fri) - $needWeek);
        if ($worst === null) {
            return ['pct' => 0, 'status' => 'ok', 'label' => 'Pode receber', 'reason' => $pending > 0 ? 'Demandas sem prazo: ' . self::h($pending) . ' pendentes' : 'Sem demandas com prazo',
                'pending' => round($pending, 1), 'free_week' => $free];
        }
        $pct = (int) round($worst['ratio'] * 100);
        $status = $pct > 100 ? 'bad' : ($pct >= 85 ? 'warn' : 'ok');
        $reason = 'Até ' . date('d/m', strtotime($worst['date'])) . ' precisa de ' . self::h($worst['need']) . ' e tem ' . self::h($worst['avail'])
            . ($worst['need'] > $worst['avail'] ? ': faltam ' . self::h($worst['need'] - $worst['avail']) : ': sobram ' . self::h($worst['avail'] - $worst['need']));
        return ['pct' => $pct, 'status' => $status, 'label' => ['ok' => 'Pode receber', 'warn' => 'No limite', 'bad' => 'Sobrecarregado'][$status],
            'reason' => $reason, 'pending' => round($pending, 1), 'free_week' => $free];
    }

    public static function h(float $h): string
    {
        $r = round($h, 1);
        return (fmod($r, 1.0) == 0.0 ? (string) (int) $r : str_replace('.', ',', (string) $r)) . ' h';
    }

    /** @return array<string, mixed> dados da tela */
    public static function data(array $get): array
    {
        $today = date('Y-m-d');
        $type = isset(self::TYPES[$get['type'] ?? '']) ? (string) $get['type'] : '';
        $agent = (int) ($get['agent'] ?? 0);

        $items = array_merge(self::tickets(), self::projectTasks());
        $names = [];
        $agents = [];
        foreach (Managers::improvementTeam() as $u) {
            $agents[$u] = [];
        }
        foreach ($items as $it) {
            foreach ($it['agents'] as $u) {
                $agents[$u][] = $it;
            }
        }
        unset($agents[0]);
        foreach (array_keys($agents) as $u) {
            $names[$u] = self::name($u);
        }

        $cards = [];
        foreach ($agents as $u => $list) {
            $load = self::load($list, $today);
            $cards[] = ['id' => $u, 'name' => $names[$u], 'count' => count($list)] + $load;
        }
        usort($cards, static fn ($a, $b) => [$b['pct'], $a['name']] <=> [$a['pct'], $b['name']]);

        // Lista e numeros do topo seguem os filtros
        $rows = [];
        $kpi = ['total' => 0, 'ticket' => 0, 'improvement' => 0, 'project' => 0, 'overdue' => 0, 'hours' => 0.0, 'unassigned' => 0];
        foreach ($items as $it) {
            if ($type !== '' && $it['type'] !== $type) {
                continue;
            }
            if ($agent > 0 && !in_array($agent, $it['agents'], true)) {
                continue;
            }
            $kpi['total']++;
            $kpi[$it['type']]++;
            $kpi['hours'] += $it['hours'];
            $late = $it['due'] !== null && $it['due'] < $today;
            $kpi['overdue'] += $late ? 1 : 0;
            $kpi['unassigned'] += $it['agents'] === [] ? 1 : 0;
            $it['late'] = $late;
            $it['due_txt'] = $it['due'] !== null ? date('d/m', strtotime($it['due'])) : '';
            $it['who'] = implode(', ', array_map(static fn (int $u) => $names[$u] ?? self::name($u), $it['agents']));
            $rows[] = $it;
        }
        usort($rows, static fn ($a, $b) => [$a['due'] === null, $a['due'] ?? '', $a['type'], $a['id']] <=> [$b['due'] === null, $b['due'] ?? '', $b['type'], $b['id']]);
        $kpi['hours_txt'] = self::h($kpi['hours']);

        $agentOpts = [];
        foreach ($cards as $c) {
            $agentOpts[$c['id']] = $c['name'];
        }
        asort($agentOpts);
        return ['cards' => $cards, 'rows' => $rows, 'kpi' => $kpi, 'type' => $type, 'agent' => $agent, 'types' => self::TYPES,
            'agents' => $agentOpts, 'friday' => date('d/m', strtotime(self::friday($today))), 'h' => self::HOURS_PER_DAY];
    }

    /** Chamados e melhorias em aberto. @return list<array<string, mixed>> */
    private static function tickets(): array
    {
        global $DB;
        $impr = [];
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']]) as $r) {
                $impr[(int) $r['tickets_id']] = ['hours' => null, 'due' => null, 'status' => '', 'number' => 0];
            }
        }
        if ($impr !== [] && $DB->tableExists(Improvements::TABLE)) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'hours', 'it_due_date', 'status', 'number'], 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => array_keys($impr)]]) as $r) {
                $impr[(int) $r['tickets_id']] = ['hours' => $r['hours'], 'due' => $r['it_due_date'], 'status' => (string) $r['status'], 'number' => (int) $r['number']];
            }
        }
        $rows = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'status', 'priority', 'itilcategories_id', 'time_to_resolve'], 'FROM' => 'glpi_tickets',
            'WHERE' => ['is_deleted' => 0, 'status' => [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED, Ticket::WAITING]]]) as $t) {
            $rows[(int) $t['id']] = $t;
        }
        if ($rows === []) {
            return [];
        }
        $techs = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => 2, 'tickets_id' => array_keys($rows)]]) as $r) {
            $techs[(int) $r['tickets_id']][] = (int) $r['users_id'];
        }
        $slaCache = [];
        $out = [];
        foreach ($rows as $id => $t) {
            $isImp = isset($impr[$id]);
            if ($isImp && $impr[$id]['status'] !== 'approved') {
                continue; // melhoria ainda nao aprovada (ou recusada) nao e demanda do T.I.
            }
            if ($isImp) {
                $hours = (float) ($impr[$id]['hours'] ?? 0);
                $due = $impr[$id]['due'] ?: ($t['time_to_resolve'] ?: null);
                $hLabel = $impr[$id]['hours'] !== null ? self::h($hours) . ' est.' : 'sem estimativa';
            } else {
                $k = (int) $t['itilcategories_id'] . '-' . (int) $t['priority'];
                $slaCache[$k] ??= Sla::hoursFor((int) $t['itilcategories_id'], (int) $t['priority'])['ttr'];
                $hours = (float) ($slaCache[$k] ?? 0);
                $due = $t['time_to_resolve'] ?: null;
                $hLabel = $slaCache[$k] !== null ? 'SLA ' . self::h($hours) : 'sem SLA';
            }
            $out[] = [
                'type'   => $isImp ? 'improvement' : 'ticket',
                'id'     => $id,
                'ref'    => $isImp ? 'Melhoria #' . ($impr[$id]['number'] ?: $id) : 'Chamado #' . $id,
                'title'  => (string) $t['name'],
                'agents' => array_values(array_unique($techs[$id] ?? [])),
                'hours'  => $hours,
                'hours_txt' => $hLabel,
                'due'    => $due ? substr((string) $due, 0, 10) : null,
                'url'    => TicketView::url($id),
            ];
        }
        return $out;
    }

    /** Tarefas de projeto em aberto (sem fases), com quem esta na equipe da tarefa. @return list<array<string, mixed>> */
    private static function projectTasks(): array
    {
        global $DB;
        $tasks = [];
        $parents = [];
        foreach ($DB->request(['SELECT' => ['t.id', 't.name', 't.projecttasks_id', 't.planned_duration', 't.plan_end_date', 't.percent_done', 't.real_end_date', 'p.name AS project', 'p.users_id AS manager'],
            'FROM' => 'glpi_projecttasks AS t', 'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['t' => 'projects_id', 'p' => 'id']]],
            'WHERE' => ['p.is_deleted' => 0, 'p.is_template' => 0, 't.is_template' => 0]]) as $r) {
            $parents[(int) $r['projecttasks_id']] = true;
            if ((int) $r['percent_done'] >= 100 || !empty($r['real_end_date'])) {
                continue;
            }
            $tasks[(int) $r['id']] = $r;
        }
        foreach (array_keys($parents) as $p) {
            unset($tasks[$p]); // fase (tarefa com filhas) nao conta
        }
        if ($tasks === []) {
            return [];
        }
        $team = [];
        foreach ($DB->request(['SELECT' => ['projecttasks_id', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'projecttasks_id' => array_keys($tasks)]]) as $r) {
            $team[(int) $r['projecttasks_id']][] = (int) $r['items_id'];
        }
        $out = [];
        foreach ($tasks as $id => $r) {
            $hours = round(((int) $r['planned_duration']) / 3600, 1);
            $agents = $team[$id] ?? ((int) $r['manager'] > 0 ? [(int) $r['manager']] : []);
            $out[] = [
                'type'   => 'project',
                'id'     => $id,
                'ref'    => (string) $r['project'],
                'title'  => (string) $r['name'],
                'agents' => array_values(array_unique($agents)),
                'hours'  => $hours,
                'hours_txt' => $hours > 0 ? self::h($hours) . ' est.' : 'sem estimativa',
                'due'    => $r['plan_end_date'] ? substr((string) $r['plan_end_date'], 0, 10) : null,
                'url'    => Shell::url('/front/task.form.php?id=' . $id),
            ];
        }
        return $out;
    }

    /** "Diego Oliveira Pessoa - Ativa Locacao" -> "Diego Pessoa". */
    private static function name(int $id): string
    {
        global $DB;
        $u = $DB->request(['SELECT' => ['name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $id]])->current();
        if (!$u) {
            return 'Usuário #' . $id;
        }
        $full = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', trim($u['firstname'] . ' ' . $u['realname'])));
        if ($full === '') {
            $full = (string) $u['name'];
        }
        $p = preg_split('/\s+/u', $full) ?: [$full];
        return count($p) > 1 ? $p[0] . ' ' . end($p) : $full;
    }
}
