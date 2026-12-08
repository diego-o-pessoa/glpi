<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;

/**
 * Relatorio "Entregas no prazo": projetos e melhorias entregues no periodo,
 * comparando a data de entrega com o prazo, mais o que esta em aberto e ja
 * passou do prazo.
 *
 * - Projeto: prazo = fim planejado (plan_end_date); entrega = fim real
 *   (real_end_date) ou, sem ele, a ultima alteracao do projeto concluido.
 * - Tarefa do projeto (sem fases e sem o aceite): prazo = fim planejado da
 *   tarefa; entrega = fim real ou a ultima alteracao da tarefa concluida.
 *   Aparece dentro do projeto e conta a parte nos indicadores.
 * - Melhoria aprovada: prazo = Previsao T.I. (it_due_date) ou o "tempo para
 *   resolver" do chamado; entrega = data em que o T.I. finalizou (solvedate,
 *   senao closedate). Canceladas ficam de fora.
 */
final class DeliveryReport
{
    public const PRESETS = [
        'month'   => 'Este mês',
        'last'    => 'Mês passado',
        '3m'      => 'Últimos 3 meses',
        '6m'      => 'Últimos 6 meses',
        'year'    => 'Este ano',
        'custom'  => 'Período',
    ];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/reports.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canProjects(): bool
    {
        return (bool) Session::haveRightsOr('project', [\Project::READALL, \Project::READMY]);
    }

    public static function canImprovements(): bool
    {
        return (bool) Session::haveRight('ticket', \Ticket::READALL);
    }

    /** @return array{0: string, 1: string, 2: string} [preset, de, ate] em Y-m-d */
    public static function period(array $get): array
    {
        $preset = (string) ($get['p'] ?? '3m');
        $preset = isset(self::PRESETS[$preset]) ? $preset : '3m';
        $today = date('Y-m-d');
        $ok = static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1;
        switch ($preset) {
            case 'month':
                return [$preset, date('Y-m-01'), $today];
            case 'last':
                return [$preset, date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))];
            case '6m':
                return [$preset, date('Y-m-01', strtotime('-5 months')), $today];
            case 'year':
                return [$preset, date('Y-01-01'), $today];
            case 'custom':
                $from = (string) ($get['from'] ?? '');
                $to = (string) ($get['to'] ?? '');
                $from = $ok($from) ? $from : date('Y-m-01', strtotime('-2 months'));
                $to = $ok($to) ? $to : $today;
                return $from <= $to ? [$preset, $from, $to] : [$preset, $to, $from];
            default:
                return ['3m', date('Y-m-01', strtotime('-2 months')), $today];
        }
    }

    /**
     * Todos os itens (projetos e melhorias) com prazo e entrega.
     *
     * @return list<array<string, mixed>>
     */
    private static function items(string $kind): array
    {
        global $DB;
        $out = [];
        $names = [];
        $name = static function (int $id) use (&$names): string {
            return $id > 0 ? ($names[$id] ??= TaskApproval::userName($id)) : '';
        };

        if ($kind !== 'improvement' && self::canProjects()) {
            $states = [];
            foreach ($DB->request(['SELECT' => ['id', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
                $states[(int) $s['id']] = (bool) $s['is_finished'];
            }
            $where = ['p.is_deleted' => 0, 'p.is_template' => 0] + getEntitiesRestrictCriteria('p', '', '', true);
            if (!Session::haveRight('project', \Project::READALL)) {
                $where['p.users_id'] = (int) Session::getLoginUserID();
            }
            foreach ($DB->request([
                'SELECT' => ['p.id', 'p.name', 'p.code', 'p.users_id', 'p.plan_end_date', 'p.real_start_date', 'p.real_end_date', 'p.projectstates_id', 'p.percent_done', 'p.date_mod'],
                'FROM'   => 'glpi_projects AS p',
                'WHERE'  => $where,
            ]) as $r) {
                $finished = ($states[(int) $r['projectstates_id']] ?? false) || (int) $r['percent_done'] >= 100;
                $delivered = !empty($r['real_end_date']) ? substr((string) $r['real_end_date'], 0, 10) : ($finished ? substr((string) $r['date_mod'], 0, 10) : '');
                $out[] = [
                    'type'      => 'project',
                    'id'        => (int) $r['id'],
                    'ref'       => '#' . (int) $r['id'],
                    'name'      => (string) $r['name'],
                    'who'       => $name((int) $r['users_id']),
                    'due'       => !empty($r['plan_end_date']) ? substr((string) $r['plan_end_date'], 0, 10) : '',
                    'delivered' => $delivered,
                    'started'   => $delivered !== '' || !empty($r['real_start_date']) || (int) $r['percent_done'] > 0,
                    'url'       => ProjectPage::url((int) $r['id']),
                ];
            }
        }

        if ($kind !== 'project' && self::canImprovements() && $DB->tableExists(Improvements::TABLE) && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            $rows = [];
            foreach ($DB->request([
                'SELECT'     => ['t.id', 't.name', 't.status', 't.solvedate', 't.closedate', 't.time_to_resolve', 't.takeintoaccountdate', 'i.number', 'i.it_due_date'],
                'FROM'       => Improvements::TABLE . ' AS i',
                'INNER JOIN' => [
                    'glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']],
                    'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
                ],
                'WHERE'      => ['i.status' => 'approved', 'k.kind' => 'improvement', 't.is_deleted' => 0] + getEntitiesRestrictCriteria('t'),
            ]) as $r) {
                $rows[(int) $r['id']] = $r;
            }
            $ids = array_keys($rows);
            $cancelled = Statuses::cancelled($ids);
            $techs = [];
            if ($ids !== []) {
                foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids, 'type' => 2], 'ORDER' => 'id']) as $a) {
                    $techs[(int) $a['tickets_id']] ??= (int) $a['users_id'];
                }
            }
            foreach ($rows as $id => $r) {
                if (isset($cancelled[$id])) {
                    continue;
                }
                $due = !empty($r['it_due_date']) ? substr((string) $r['it_due_date'], 0, 10) : (!empty($r['time_to_resolve']) ? substr((string) $r['time_to_resolve'], 0, 10) : '');
                $done = (int) $r['status'] >= \Ticket::SOLVED ? (string) ($r['solvedate'] ?: $r['closedate']) : '';
                $out[] = [
                    'type'      => 'improvement',
                    'id'        => $id,
                    'ref'       => '#' . ((int) $r['number'] ?: $id),
                    'name'      => (string) $r['name'],
                    'who'       => $name($techs[$id] ?? 0),
                    'due'       => $due,
                    'delivered' => $done !== '' ? substr($done, 0, 10) : '',
                    'started'   => $done !== '' || !empty($r['takeintoaccountdate']),
                    'url'       => TicketView::url($id),
                ];
            }
        }
        return $out;
    }

    private static function days(string $a, string $b): int
    {
        return (int) round((strtotime($b) - strtotime($a)) / 86400);
    }

    /**
     * Tarefas dos projetos que fazem trabalho de fato: sem as fases (tarefa com
     * filhas). A tarefa de aceite e encerramento conta. Tarefa sem equipe fica
     * com o gerente do projeto.
     *
     * @param list<int> $projectIds
     * @return array<int, list<array<string, mixed>>> tarefas por projeto
     */
    private static function tasks(array $projectIds, array $managers = []): array
    {
        global $DB;
        if ($projectIds === []) {
            return [];
        }
        $states = [];
        foreach ($DB->request(['SELECT' => ['id', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
            $states[(int) $s['id']] = (bool) $s['is_finished'];
        }
        $rows = [];
        $parents = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'projects_id', 'projecttasks_id', 'plan_end_date', 'real_start_date', 'real_end_date', 'projectstates_id', 'percent_done', 'date_mod'],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['projects_id' => $projectIds, 'is_deleted' => 0, 'is_template' => 0],
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
            if ((int) $r['projecttasks_id'] > 0) {
                $parents[(int) $r['projecttasks_id']] = true;
            }
        }
        $skip = $parents;
        if ($DB->tableExists(ProjectClosure::TABLE)) {
            foreach ($DB->request(['SELECT' => ['phase_id', 'task_id'], 'FROM' => ProjectClosure::TABLE, 'WHERE' => ['projects_id' => $projectIds]]) as $c) {
                $skip[(int) $c['phase_id']] = true;
            }
        }
        $rows = array_diff_key($rows, $skip);
        if ($rows === []) {
            return [];
        }

        // Equipe da tarefa: pessoas e, sem pessoa, o grupo
        $team = [];
        $names = [];
        foreach ($DB->request(['SELECT' => ['projecttasks_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => array_keys($rows)], 'ORDER' => 'id']) as $m) {
            $id = (int) $m['items_id'];
            if ($m['itemtype'] === 'User') {
                $team[(int) $m['projecttasks_id']]['u'][] = $names['u' . $id] ??= TaskApproval::userName($id);
            } elseif ($m['itemtype'] === 'Group') {
                $team[(int) $m['projecttasks_id']]['g'][] = $names['g' . $id] ??= (string) \Dropdown::getDropdownName('glpi_groups', $id);
            }
        }

        $out = [];
        foreach ($rows as $id => $r) {
            $finished = ($states[(int) $r['projectstates_id']] ?? false) || (int) $r['percent_done'] >= 100;
            $who = array_values(array_filter($team[$id]['u'] ?? ($team[$id]['g'] ?? [])));
            if ($who === [] && ($managers[(int) $r['projects_id']] ?? '') !== '') {
                $who = [$managers[(int) $r['projects_id']]];
            }
            $done = !empty($r['real_end_date']) ? substr((string) $r['real_end_date'], 0, 10) : ($finished ? substr((string) $r['date_mod'], 0, 10) : '');
            $out[(int) $r['projects_id']][] = [
                'type'      => 'task',
                'started'   => $done !== '' || !empty($r['real_start_date']) || (int) $r['percent_done'] > 0,
                'id'        => $id,
                'name'      => (string) $r['name'],
                'who'       => implode(', ', $who),
                'whos'      => $who,
                'due'       => !empty($r['plan_end_date']) ? substr((string) $r['plan_end_date'], 0, 10) : '',
                'delivered' => $done,
                'url'       => TaskForm::editUrl($id),
            ];
        }
        return $out;
    }

    /** Ordem: no prazo, vence em breve, atrasados (menor atraso primeiro), so tarefas no periodo, sem prazo. */
    private static function sortRows(array &$rows): void
    {
        $rank = ['on_time' => 0, 'due_soon' => 1, 'late' => 2, 'overdue' => 2, 'open' => 3, 'not_started' => 4, 'no_due' => 5];
        usort($rows, static function (array $a, array $b) use ($rank): int {
            $ra = $rank[$a['result']] ?? 9;
            $rb = $rank[$b['result']] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            if ($ra === 3 || $ra === 4) {
                // Nao iniciados: prazo mais proximo primeiro, sem prazo no fim
                return [$a['due'] === '', (string) $a['due']] <=> [$b['due'] === '', (string) $b['due']];
            }
            if ($ra === 1 || $ra === 2) {
                return [$a['late'], (string) $b['sort']] <=> [$b['late'], (string) $a['sort']];
            }
            return strcmp((string) $b['sort'], (string) $a['sort']);
        });
    }

    /** @return array<string, mixed> dados da tela */
    public static function data(array $get): array
    {
        [$preset, $from, $to] = self::period($get);
        $kind = in_array($get['kind'] ?? '', ['project', 'improvement'], true) ? (string) $get['kind'] : 'all';
        $today = date('Y-m-d');
        $soon = date('Y-m-d', strtotime('+7 days'));

        $zero = ['delivered' => 0, 'on_time' => 0, 'late' => 0, 'no_due' => 0, 'late_days' => 0, 'overdue' => 0, 'due_soon' => 0, 'not_started' => 0, 'open' => 0];
        $k = $zero;
        $kt = $zero;
        // No prazo / com atraso por tipo (card principal)
        $byType = ['project' => ['on_time' => 0, 'late' => 0], 'improvement' => ['on_time' => 0, 'late' => 0]];
        $months = [];
        $people = [];

        // Resultado de um item no periodo (null = fora do relatorio)
        // $open = itens em aberto entram mesmo sem prazo perto (projeto/melhoria e tarefas deles)
        $classify = static function (array $it, bool $open = true) use ($from, $to, $today, $soon): ?array {
            $due = (string) $it['due'];
            $done = (string) $it['delivered'];
            if ($done !== '') {
                if ($done < $from || $done > $to) {
                    return null;
                }
                $result = $due === '' ? 'no_due' : ($done <= $due ? 'on_time' : 'late');
                return [$result, $result === 'late' ? self::days($due, $done) : 0];
            }
            // Em aberto: entra se ja passou do prazo, vence em ate 7 dias ou nem comecou
            if ($due === '' || $due > $soon) {
                // Projeto/melhoria em aberto: em andamento ou ainda nao iniciado
                return $open ? [empty($it['started']) ? 'not_started' : 'open', 0] : null;
            }
            $result = $due < $today ? 'overdue' : 'due_soon';
            return [$result, $result === 'overdue' ? self::days($due, $today) : self::days($today, $due)];
        };
        $row = static fn (array $it, string $result, int $late): array => $it + [
            'result'  => $result,
            'late'    => $late,
            'due_br'  => $it['due'] !== '' ? date('d/m/Y', strtotime((string) $it['due'])) : '',
            'done_br' => $it['delivered'] !== '' ? date('d/m/Y', strtotime((string) $it['delivered'])) : '',
            'sort'    => $it['delivered'] !== '' ? $it['delivered'] : $it['due'],
        ];
        // Soma no grafico e na tabela por responsavel
        $count = static function (string $done, string $result, int $late, array $whos, bool $task) use (&$months, &$people): void {
            if ($done === '') {
                // Em aberto (atrasado, vencendo ou nao iniciado): pessoa aparece para filtrar
                foreach ($whos ?: ['Sem responsável'] as $who) {
                    $people[$who] ??= ['name' => $who, 'delivered' => 0, 'on_time' => 0, 'late' => 0, 'late_days' => 0, 't_done' => 0, 't_on_time' => 0, 't_late' => 0, 'pending' => 0];
                    $people[$who]['pending']++;
                }
                return;
            }
            $m = substr($done, 0, 7);
            $months[$m] ??= ['on_time' => 0, 'late' => 0, 'no_due' => 0];
            $months[$m][$result]++;
            foreach ($whos ?: ['Sem responsável'] as $who) {
                $people[$who] ??= ['name' => $who, 'delivered' => 0, 'on_time' => 0, 'late' => 0, 'late_days' => 0, 't_done' => 0, 't_on_time' => 0, 't_late' => 0, 'pending' => 0];
                if ($task) {
                    $people[$who]['t_done']++;
                    if ($result !== 'no_due') {
                        $people[$who]['t_' . $result]++;
                    }
                    continue;
                }
                $people[$who]['delivered']++;
                if ($result !== 'no_due') {
                    $people[$who][$result]++;
                }
                $people[$who]['late_days'] += $late;
            }
        };

        $items = self::items($kind);
        $projectIds = [];
        $managers = [];
        foreach ($items as $it) {
            if ($it['type'] === 'project') {
                $projectIds[] = (int) $it['id'];
                $managers[(int) $it['id']] = (string) $it['who'];
            }
        }
        $tasksBy = self::tasks($projectIds, $managers);

        $rows = [];
        foreach ($items as $it) {
            $own = $classify($it);
            $taskRows = [];
            $summary = null;
            if ($it['type'] === 'project') {
                $summary = ['total' => 0, 'done' => 0, 'on_time' => 0, 'late' => 0, 'overdue' => 0];
                foreach ($tasksBy[(int) $it['id']] ?? [] as $t) {
                    // Resumo do projeto: todas as tarefas, de qualquer periodo
                    $summary['total']++;
                    if ($t['delivered'] !== '') {
                        $summary['done']++;
                        if ($t['due'] !== '') {
                            $summary[$t['delivered'] <= $t['due'] ? 'on_time' : 'late']++;
                        }
                    } elseif ($t['due'] !== '' && $t['due'] < $today) {
                        $summary['overdue']++;
                    }
                    $c = $classify($t);
                    if ($c === null) {
                        continue;
                    }
                    [$tr, $tl] = $c;
                    $kt[$tr]++;
                    if ($t['delivered'] !== '') {
                        $kt['delivered']++;
                        $kt['late_days'] += $tl;
                        $count((string) $t['delivered'], $tr, $tl, $t['whos'], true);
                    } else {
                        $count('', $tr, $tl, $t['whos'], true);
                    }
                    $taskRows[] = $row($t, $tr, $tl);
                }
                self::sortRows($taskRows);
                $summary['pct'] = $summary['total'] > 0 ? (int) round($summary['done'] * 100 / $summary['total']) : 0;
            }
            if ($own === null && $taskRows === []) {
                continue;
            }
            if ($own !== null) {
                [$result, $late] = $own;
                $k[$result]++;
                if (isset($byType[$it['type']][$result])) {
                    $byType[$it['type']][$result]++;
                }
                if ($it['delivered'] !== '') {
                    $k['delivered']++;
                    $k['late_days'] += $late;
                    $count((string) $it['delivered'], $result, $late, $it['who'] !== '' ? [$it['who']] : [], false);
                } else {
                    $count('', $result, $late, $it['who'] !== '' ? [$it['who']] : [], false);
                }
            } else {
                // Projeto sem entrega no periodo, mas com tarefas
                [$result, $late] = ['open', 0];
            }
            $rows[] = $row($it, $result, $late) + ['tasks' => $taskRows, 'summary' => $summary];
        }
        self::sortRows($rows);

        // Meses do periodo (mesmo os sem entrega), no maximo 24
        $chart = [];
        $cursor = strtotime(substr($from, 0, 7) . '-01');
        $end = strtotime(substr($to, 0, 7) . '-01');
        $labels = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
        while ($cursor <= $end && count($chart) < 24) {
            $m = date('Y-m', $cursor);
            $c = $months[$m] ?? ['on_time' => 0, 'late' => 0, 'no_due' => 0];
            $chart[] = ['label' => $labels[(int) date('n', $cursor) - 1] . '/' . date('y', $cursor)] + $c + ['total' => $c['on_time'] + $c['late'] + $c['no_due']];
            $cursor = strtotime('+1 month', $cursor);
        }
        $max = max(1, ...array_map(static fn (array $c): int => $c['total'], $chart ?: [['total' => 1]]));

        foreach ($people as &$p) {
            $d = $p['on_time'] + $p['late'];
            $p['pct'] = $d > 0 ? (int) round($p['on_time'] * 100 / $d) : null;
            $p['avg_late'] = $p['late'] > 0 ? round($p['late_days'] / $p['late'], 1) : 0;
            $p['t_due'] = $p['t_on_time'] + $p['t_late'];
            // Totais da pessoa: projetos, melhorias e tarefas juntos
            $p['all_done'] = $p['delivered'] + $p['t_done'];
            $p['all_on'] = $p['on_time'] + $p['t_on_time'];
            $p['all_late'] = $p['late'] + $p['t_late'];
            $p['all_pct'] = ($p['all_on'] + $p['all_late']) > 0 ? (int) round($p['all_on'] * 100 / ($p['all_on'] + $p['all_late'])) : null;
        }
        unset($p);
        // Mais entregas primeiro; "Sem responsavel" sempre por ultimo
        usort($people, static fn (array $a, array $b): int => [$a['name'] === 'Sem responsável', $b['all_done'], $b['pending'], $a['name']] <=> [$b['name'] === 'Sem responsável', $a['all_done'], $a['pending'], $b['name']]);

        $pct = static fn (array $x): ?int => ($x['on_time'] + $x['late']) > 0 ? (int) round($x['on_time'] * 100 / ($x['on_time'] + $x['late'])) : null;
        $avg = static fn (array $x): float => $x['late'] > 0 ? round($x['late_days'] / $x['late'], 1) : 0;

        return [
            'preset'   => $preset,
            'presets'  => self::PRESETS,
            'from'     => $from,
            'to'       => $to,
            'from_br'  => date('d/m/Y', strtotime($from)),
            'to_br'    => date('d/m/Y', strtotime($to)),
            'kind'     => $kind,
            'can_projects' => self::canProjects(),
            'can_improvements' => self::canImprovements(),
            'kpi'      => $k + ['pct' => $pct($k), 'avg_late' => $avg($k)],
            'tkpi'     => $kt + ['pct' => $pct($kt), 'avg_late' => $avg($kt)],
            'ontime'   => self::ontimeRows($kind, $byType, $kt, $k),
            'show_tasks' => $kind !== 'improvement' && self::canProjects(),
            'main_label' => $kind === 'project' ? 'Projetos' : ($kind === 'improvement' ? 'Melhorias' : 'Proj. e melhorias'),
            'chart'    => $chart,
            'chart_max' => $max,
            'people'   => $people,
            'rows'     => $rows,
            'export_url' => self::url(['p' => $preset, 'from' => $from, 'to' => $to, 'kind' => $kind, 'export' => 'csv']),
        ];
    }

    /**
     * Linhas do card "Entregues no prazo": total somado e uma linha por tipo
     * (Projetos e Tarefas com o filtro Projetos; so Melhorias com Melhorias).
     *
     * @return array{total: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    private static function ontimeRows(string $kind, array $byType, array $kt, array $k): array
    {
        $line = static function (string $key, string $label, int $on, int $late): array {
            $d = $on + $late;
            return ['key' => $key, 'label' => $label, 'on' => $on, 'due' => $d, 'pct' => $d > 0 ? (int) round($on * 100 / $d) : null];
        };
        $rows = [];
        if ($kind !== 'improvement' && self::canProjects()) {
            $rows[] = $line('project', 'Projetos', $byType['project']['on_time'], $byType['project']['late']);
            $rows[] = $line('task', 'Tarefas', $kt['on_time'], $kt['late']);
        }
        if ($kind !== 'project' && self::canImprovements()) {
            $rows[] = $line('improvement', 'Melhorias', $byType['improvement']['on_time'], $byType['improvement']['late']);
        }
        $on = array_sum(array_column($rows, 'on'));
        $due = array_sum(array_column($rows, 'due'));
        return ['total' => ['on' => $on, 'due' => $due, 'pct' => $due > 0 ? (int) round($on * 100 / $due) : null], 'rows' => $rows];
    }

    /** CSV (Excel) com as linhas do relatorio. */
    public static function csv(array $data): void
    {
        $labels = ['on_time' => 'No prazo', 'late' => 'Com atraso', 'no_due' => 'Sem prazo', 'overdue' => 'Em aberto atrasado', 'due_soon' => 'Vence em breve', 'not_started' => 'Não iniciado'];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="entregas-no-prazo-' . $data['from'] . '-a-' . $data['to'] . '.csv"');
        $f = fopen('php://output', 'w');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['Tipo', 'Número', 'Nome', 'Responsável', 'Prazo', 'Entregue em', 'Resultado', 'Dias'], ';');
        $labels['open'] = 'Em andamento';
        foreach ($data['rows'] as $r) {
            fputcsv($f, [
                $r['type'] === 'project' ? 'Projeto' : 'Melhoria', $r['ref'], $r['name'], $r['who'],
                $r['due_br'], $r['done_br'], $labels[$r['result']] ?? $r['result'], $r['late'] ?: '',
            ], ';');
            foreach ($r['tasks'] ?? [] as $t) {
                fputcsv($f, [
                    'Tarefa', $r['ref'], $r['name'] . ' › ' . $t['name'], $t['who'],
                    $t['due_br'], $t['done_br'], $labels[$t['result']] ?? $t['result'], $t['late'] ?: '',
                ], ';');
            }
        }
        fclose($f);
    }
}
