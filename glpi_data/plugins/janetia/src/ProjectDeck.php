<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use GlpiPlugin\Ativacentral\Managers;
use GlpiPlugin\Ativacentral\ProjectClosure;
use GlpiPlugin\Ativacentral\TaskForm;
use GlpiPlugin\Ativacentral\TaskOrder;

/**
 * Status Report: o que cada slide de projeto mostra (modelo da apresentacao do T.I.
 * para a diretoria): andamento, quem faz o que, metas do mes, cronograma e marcos.
 *
 * O andamento e o mesmo de painel/inc/progress.php (media das fases, tarefa vale 0
 * ou 100). Por isso a evolucao (como estava numa data) e a meta acumulada (como
 * deveria estar no fim do mes) saem da mesma conta, so trocando quais tarefas
 * contam como prontas.
 */
final class ProjectDeck
{
    private const MONTHS = ['', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    /** @var array<string, string> nomes ja lidos */
    private static array $names = [];

    /**
     * @param list<array<string, mixed>> $projects linhas de StatusReport::projects()
     * @return array<int, array<string, mixed>> por id do projeto
     */
    public static function details(array $projects, string $from, string $to, int $me): array
    {
        global $DB;
        $ids = array_column($projects, 'id');
        if ($ids === []) {
            return [];
        }
        $info = [];
        foreach ($DB->request(['SELECT' => ['id', 'users_id', 'groups_id', 'date_creation', 'plan_start_date', 'real_start_date'], 'FROM' => 'glpi_projects', 'WHERE' => ['id' => $ids]]) as $r) {
            $info[(int) $r['id']] = $r;
        }
        $tasks = self::tasks($ids);
        $moves = self::replanned('ProjectTask', array_keys($tasks), 8);
        $starts = self::replanned('ProjectTask', array_keys($tasks), 7);
        $ends = self::replanned('Project', $ids, 8);
        $skip = [];
        if ($DB->tableExists(ProjectClosure::TABLE)) {
            foreach ($DB->request(['SELECT' => 'phase_id', 'FROM' => ProjectClosure::TABLE, 'WHERE' => ['projects_id' => $ids]]) as $c) {
                $skip[(int) $c['phase_id']] = true;
            }
        }
        $team = self::teams(array_keys($tasks), $ids);
        $before = self::reported($me, $ids);
        $ti = array_fill_keys(array_merge(Managers::improvementTeam(), Managers::improvementApprovers()), true);

        $out = [];
        foreach ($projects as $p) {
            $id = $p['id'];
            $manager = (int) ($info[$id]['users_id'] ?? 0);
            $mine = [];
            foreach ($tasks as $tid => $t) {
                if ($t['project'] === $id) {
                    $t['orig_end'] = $moves[$tid] ?? $t['end'];
                    $t['orig_start'] = $starts[$tid] ?? $t['start'];
                    [$t['who'], $t['group']] = self::owner($team['task'][$tid] ?? [], $manager, $ti);
                    $mine[$tid] = $t;
                }
            }
            $out[$id] = self::one($p, $mine, $skip, $from, $to, $before[$id] ?? [], substr((string) ($info[$id]['date_creation'] ?? ''), 0, 10))
                + ['orig_due' => ($ends[$id] ?? '') !== $p['due'] ? self::day($ends[$id] ?? '') : '',
                    'team' => implode(' · ', array_filter(array_merge([(int) ($info[$id]['groups_id'] ?? 0) > 0 ? self::label('Group', (int) $info[$id]['groups_id']) : ''], $team['project'][$id] ?? [])))];
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> tarefas que contam (sem canceladas) */
    private static function tasks(array $ids): array
    {
        global $DB;
        $states = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
            $n = mb_strtolower((string) $s['name']);
            $states[(int) $s['id']] = str_contains($n, 'cancel') ? 'cancel' : ((int) $s['is_finished'] === 1 ? 'ok' : (str_contains($n, 'aprova') ? 'wait' : (preg_match('/execu|andamento|progress|processing|fazendo/u', $n) === 1 ? 'run' : 'todo')));
        }
        $types = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projecttasktypes']) as $t) {
            $types[(int) $t['id']] = (string) $t['name'];
        }
        $day = static fn ($d): string => $d ? substr((string) $d, 0, 10) : '';
        $rows = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'projects_id', 'projecttasks_id', 'projecttasktypes_id', 'projectstates_id', 'is_milestone', 'plan_start_date', 'plan_end_date', 'real_start_date', 'real_end_date', 'date_mod'],
            'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $ids, 'is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'id']) as $r) {
            $st = $states[(int) $r['projectstates_id']] ?? 'todo';
            $type = $types[(int) $r['projecttasktypes_id']] ?? '';
            $rows[(int) $r['id']] = ['id' => (int) $r['id'], 'project' => (int) $r['projects_id'], 'parent' => (int) $r['projecttasks_id'], 'name' => (string) $r['name'], 'state' => $st,
                'mark' => $type === 'Marco' || (int) $r['is_milestone'] === 1, 'check' => $type === 'Validação', 'start' => $day($r['plan_start_date']) ?: $day($r['real_start_date']), 'end' => $day($r['plan_end_date']),
                'done' => $st === 'ok' ? ($day($r['real_end_date']) ?: $day($r['date_mod'])) : ''];
        }
        // Cancelada sai com tudo o que esta dentro dela
        do {
            $n = count($rows);
            $rows = array_filter($rows, static fn (array $t): bool => $t['state'] !== 'cancel' && !($t['parent'] > 0 && !isset($rows[$t['parent']])));
        } while (count($rows) < $n);
        // Ordem escolhida na aba Tarefas, senao a de criacao
        return TaskOrder::sort($rows);
    }

    /**
     * Data combinada no comeco, quando ela mudou depois. Acerto no mesmo dia em
     * que a data foi posta nao conta como replanejamento.
     *
     * @return array<int, string> id => data antiga
     */
    private static function replanned(string $type, array $ids, int $option): array
    {
        global $DB;
        if ($ids === []) {
            return [];
        }
        $out = [];
        $set = [];
        foreach ($DB->request(['SELECT' => ['items_id', 'old_value', 'date_mod'], 'FROM' => 'glpi_logs', 'WHERE' => ['itemtype' => $type, 'items_id' => $ids, 'id_search_option' => $option], 'ORDER' => 'id']) as $l) {
            $id = (int) $l['items_id'];
            $old = substr((string) $l['old_value'], 0, 10);
            $when = substr((string) $l['date_mod'], 0, 10);
            if (preg_match('/^\d{4}-\d\d-\d\d$/', $old) !== 1) {
                $set[$id] ??= $when;
            } elseif (!isset($out[$id]) && ($set[$id] ?? '') !== $when) {
                $out[$id] = $old;
            }
        }
        return $out;
    }

    /** Equipe das tarefas e, por projeto, os fornecedores. */
    private static function teams(array $taskIds, array $projectIds): array
    {
        global $DB;
        $out = ['task' => [], 'project' => []];
        if ($taskIds !== []) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => $taskIds], 'ORDER' => 'id']) as $m) {
                $out['task'][(int) $m['projecttasks_id']][] = [(string) $m['itemtype'], (int) $m['items_id']];
            }
        }
        foreach ($DB->request(['SELECT' => ['projects_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_projectteams', 'WHERE' => ['projects_id' => $projectIds, 'itemtype' => ['Supplier', 'Contact']], 'ORDER' => 'id']) as $m) {
            $out['project'][(int) $m['projects_id']][] = self::label((string) $m['itemtype'], (int) $m['items_id']);
        }
        return $out;
    }

    private static function label(string $type, int $id): string
    {
        return self::$names[$type . $id] ??= match ($type) {
            'User'  => $id > 0 ? Tools::personName($id) : '',
            default => (string) \Dropdown::getDropdownName(getTableForItemType($type), $id),
        };
    }

    /** Quem faz e de que lado esta: fornecedor, usuarios da Ativa ou T.I. @return array{0:string, 1:string} */
    private static function owner(array $team, int $manager, array $ti): array
    {
        $by = [];
        foreach ($team as [$type, $id]) {
            $by[$type][] = $id;
        }
        foreach (['Supplier', 'Contact'] as $k) {
            if (!empty($by[$k])) {
                return [implode(', ', array_map(static fn ($i) => self::label($k, $i), $by[$k])), self::label($k, $by[$k][0])];
            }
        }
        $users = $by['User'] ?? [];
        if ($users === [] && !empty($by['Group'])) {
            $in = in_array(Managers::improvementGroup(), $by['Group'], true);
            return [implode(', ', array_map(static fn ($i) => self::label('Group', $i), $by['Group'])), $in ? 'T.I. Ativa' : 'Usuários Ativa'];
        }
        $users = $users ?: array_filter([$manager]);
        $names = array_values(array_filter(array_map(static fn ($i) => self::label('User', $i), $users)));
        // Pessoa do T.I. junto com o usuario: a tarefa e do T.I.
        $side = $users === [] || array_intersect_key(array_flip($users), $ti) !== [] || $ti === [] ? 'T.I. Ativa' : 'Usuários Ativa';
        return [count($names) > 2 ? $names[0] . ' e mais ' . (count($names) - 1) : implode(' e ', $names), $side];
    }

    /** Andamento que ja foi mostrado nos status reports anteriores da pessoa. @return array<int, array<string, int>> */
    private static function reported(int $me, array $ids): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['data', 'date_creation'], 'FROM' => Schema::REPORTS, 'WHERE' => ['users_id' => $me, ['date_creation' => ['<', date('Y-m-d 00:00:00')]]], 'ORDER' => 'id DESC', 'LIMIT' => 12]) as $r) {
            $day = substr((string) $r['date_creation'], 0, 10);
            foreach ((json_decode((string) $r['data'], true) ?: [])['projects'] ?? [] as $p) {
                if (in_array((int) $p['id'], $ids, true)) {
                    $out[(int) $p['id']][$day] ??= (int) $p['percent'];
                }
            }
        }
        return $out;
    }

    /** Andamento com outra regra de "pronta" (mesma conta do progress.php). */
    private static function percent(array $tasks, array $kids, callable $ready): int
    {
        $value = static function (int $id) use (&$value, $tasks, $kids, $ready): float {
            $c = $kids[$id] ?? [];
            return $c === [] ? ($ready($tasks[$id]) ? 100.0 : 0.0) : array_sum(array_map($value, $c)) / count($c);
        };
        $top = $kids[0] ?? [];
        return $top === [] ? 0 : (int) round(array_sum(array_map($value, $top)) / count($top));
    }

    private static function one(array $p, array $tasks, array $skip, string $from, string $to, array $before, string $created): array
    {
        $today = date('Y-m-d');
        $kids = [];
        foreach ($tasks as $id => $t) {
            $kids[$t['parent']][] = $id;
        }
        $leaves = [];
        $inside = static function (int $id) use (&$inside, $kids): array {
            $c = $kids[$id] ?? [];
            return $c === [] ? [$id] : array_merge(...array_map($inside, $c));
        };
        // Situacao de cada tarefa sem filhas
        $row = [];
        foreach ($tasks as $id => $t) {
            if (isset($kids[$id]) || isset($skip[$id])) {
                continue;
            }
            $st = $t['done'] !== '' ? 'ok' : ($t['end'] !== '' && $t['end'] < $today ? 'late' : ($t['state'] === 'wait' ? 'wait' : ($t['state'] === 'run' ? 'run' : 'todo')));
            $row[$id] = ['name' => $t['name'], 'who' => $t['who'], 'group' => $t['group'], 'st' => $st, 'due' => $t['end'], 'due_txt' => self::day($t['end'], 'd/m'), 'done' => $t['done'], 'done_txt' => self::day($t['done'], 'd/m'),
                'late_done' => $t['done'] !== '' && $t['end'] !== '' && $t['done'] > $t['end'], 'days' => $st === 'late' ? (int) round((strtotime($today) - strtotime($t['end'])) / 86400) : 0, 'mark' => $t['mark'], 'check' => $t['check'], 'url' => TaskForm::editUrl($id)];
            $leaves[] = $id;
        }

        // A etapa de encerramento e sempre a ultima
        $kids[0] ??= [];
        usort($kids[0], static fn ($a, $b) => isset($skip[$a]) <=> isset($skip[$b]));

        // Cronograma: principais na ordem do projeto; marco de dentro da fase vira linha propria
        $phases = [];
        $columns = [];
        foreach ($kids[0] as $id) {
            $t = $tasks[$id];
            $in = array_values(array_filter($inside($id), static fn ($i) => isset($row[$i])));
            $pick = static fn (string $k): array => array_filter(array_map(static fn ($i) => $tasks[$i][$k], $in));
            $end = $pick('end') !== [] ? max($pick('end')) : $t['end'];
            $start = $t['start'] ?: ($pick('start') !== [] ? min($pick('start')) : ($pick('end') !== [] ? min($pick('end')) : ''));
            $origEnd = $pick('orig_end') !== [] ? max($pick('orig_end')) : $t['orig_end'];
            $origStart = $t['orig_start'] ?: ($pick('orig_start') !== [] ? min($pick('orig_start')) : $start);
            $done = count(array_filter($in, static fn ($i) => $row[$i]['st'] === 'ok'));
            $total = count($in);
            $busy = array_filter($in, static fn ($i) => $row[$i]['st'] !== 'todo');
            $st = $total > 0 && $done === $total ? 'ok' : ($end !== '' && $end < $today ? 'late' : ($busy !== [] || $t['state'] === 'run' ? 'run' : 'todo'));
            $move = $end !== '' && $origEnd !== '' && $origEnd !== $end;
            $sides = [];
            foreach ($in as $i) {
                if ($total > 1 || $i !== $id) {
                    $sides[$row[$i]['group']][] = $row[$i]['name'];
                }
            }
            $phases[] = ['name' => $t['name'], 'start' => $start !== '' && $end !== '' ? min($start, $end) : $start, 'end' => $end, 'span' => self::span($start, $end), 'orig' => $move ? self::span($origStart, $origEnd) : '',
                'percent' => $total > 0 ? self::percent($tasks, [0 => [$id]] + $kids, static fn (array $x): bool => $x['done'] !== '') : 0, 'done' => $done, 'total' => $total, 'st' => $st, 'mark' => $t['mark'], 'sides' => $sides, 'who' => $row[$id]['who'] ?? ''];
            foreach ($in as $i) {
                if ($i !== $id && $row[$i]['mark'] && $tasks[$i]['end'] !== '') {
                    $phases[] = ['name' => $row[$i]['name'], 'start' => $tasks[$i]['end'], 'end' => $tasks[$i]['end'], 'span' => self::day($tasks[$i]['end']), 'orig' => $tasks[$i]['orig_end'] !== $tasks[$i]['end'] ? self::day($tasks[$i]['orig_end']) : '',
                        'percent' => 0, 'done' => 0, 'total' => 0, 'st' => $row[$i]['st'], 'mark' => true, 'sides' => [], 'who' => $row[$i]['who']];
                }
            }
            if (isset($kids[$id])) {
                $columns[] = ['name' => $t['name'], 'tasks' => array_map(static fn ($i) => $row[$i], $in)];
            } elseif (isset($row[$id])) {
                $loose[] = $row[$id];
            }
        }
        if (!empty($loose)) {
            $columns[] = ['name' => $columns === [] ? 'Tarefas' : 'Outras tarefas', 'tasks' => $loose];
        }

        // Quem faz o que; com um lado so, as colunas viram as fases do projeto
        $sides = [];
        foreach ($leaves as $id) {
            $sides[$row[$id]['group']][] = $row[$id];
        }
        $by = count($sides) > 1 ? 'lado' : 'fase';
        if ($by === 'lado') {
            uksort($sides, static fn ($a, $b) => [$a !== 'T.I. Ativa', $a !== 'Usuários Ativa', $a] <=> [$b !== 'T.I. Ativa', $b !== 'Usuários Ativa', $b]);
            $columns = array_map(static fn ($k, $v) => ['name' => $k, 'tasks' => $v], array_keys($sides), $sides);
        }
        $rank = ['ok' => 0, 'late' => 1, 'wait' => 2, 'run' => 3, 'todo' => 4];
        foreach ($columns as &$c) {
            usort($c['tasks'], static fn ($a, $b) => [$rank[$a['st']], $a['st'] === 'ok' ? $a['done'] : ($a['due'] ?: '9')] <=> [$rank[$b['st']], $b['st'] === 'ok' ? $b['done'] : ($b['due'] ?: '9')]);
            $c['total'] = count($c['tasks']);
            $c['done'] = count(array_filter($c['tasks'], static fn ($t) => $t['st'] === 'ok'));
            $c['tasks'] = array_slice($c['tasks'], max(0, min($c['done'] - 3, $c['total'] - 7)), 7);
        }
        unset($c);

        // Metas: o mes do relatorio e o anterior; sem nada no anterior, o seguinte
        $months = [];
        $at = date('Y-m-01', strtotime($to));
        $month = static function (string $first) use ($leaves, $row, $tasks, $kids, $today): ?array {
            $last = date('Y-m-t', strtotime($first));
            $list = array_values(array_filter(array_map(static fn ($i) => $row[$i], $leaves), static fn ($t) => $t['due'] >= $first && $t['due'] <= $last));
            if ($list === []) {
                return null;
            }
            usort($list, static fn ($a, $b) => $a['due'] <=> $b['due']);
            return ['name' => self::MONTHS[(int) date('n', strtotime($first))], 'n' => (int) date('n', strtotime($first)), 'goal' => self::percent($tasks, $kids, static fn (array $t): bool => $t['end'] !== '' && $t['end'] <= $last),
                'real' => $last < $today ? self::percent($tasks, $kids, static fn (array $t): bool => $t['done'] !== '' && $t['done'] <= $last) : null, 'total' => count($list), 'tasks' => array_slice($list, 0, 8)];
        };
        if (!$p['closed']) {
            $prev = $month(date('Y-m-01', strtotime($at . ' -1 month')));
            $months = array_values(array_filter([$prev, $month($at), $prev === null ? $month(date('Y-m-01', strtotime($at . ' +1 month'))) : null]));
        }

        // Mes do relatorio e o seguinte: marcos e validacoes, completados com as outras entregas
        $end = date('Y-m-t', strtotime($at . ' +1 month'));
        $marks = array_values(array_filter(array_map(static fn ($i) => $row[$i], $leaves), static fn ($t) => $t['due'] !== '' && $t['due'] >= $at && $t['due'] <= $end));
        usort($marks, static fn ($a, $b) => $a['due'] <=> $b['due']);
        $flags = array_filter($marks, static fn ($t) => $t['mark'] || $t['check']);
        $marks = array_slice($flags, 0, 8, true) + array_slice(array_filter(array_diff_key($marks, $flags), static fn ($t) => $t['st'] !== 'ok'), 0, max(0, 7 - count($flags)), true);
        usort($marks, static fn ($a, $b) => $a['due'] <=> $b['due']);
        $next = array_values(array_filter(array_map(static fn ($i) => $row[$i], $leaves), static fn ($t) => $t['mark'] && $t['st'] !== 'ok' && $t['due'] !== ''));
        usort($next, static fn ($a, $b) => $a['due'] <=> $b['due']);

        // Evolucao: nos dias dos relatorios anteriores; sem dois, no fim dos periodos anteriores
        $evo = $before;
        if (!$p['closed'] && $tasks !== []) {
            foreach ([date('Y-m-d', strtotime($from . ' -1 day')), date('Y-m-d', strtotime($from . ' -1 month -1 day'))] as $d) {
                if (count($evo) < 2 && $d >= $created && $d < $today) {
                    $evo[$d] ??= self::percent($tasks, $kids, static fn (array $t): bool => $t['done'] !== '' && $t['done'] <= $d);
                }
            }
        }
        ksort($evo);
        $evo = array_slice($evo, -2, null, true);

        $prep = array_values(array_filter($phases, static fn ($f) => $f['total'] > 0 && !$f['mark'] && preg_match('/planej|prepara/iu', $f['name']) === 1))[0] ?? null;
        return [
            'owners' => array_map(static fn ($t) => $t['who'], $row),
            'evolution' => array_map(static fn ($d, $n) => ['d' => self::day((string) $d, 'd/m'), 'p' => $n], array_keys($evo), $evo),
            'prep' => $prep !== null && count($phases) > 1 ? ['name' => $prep['name'], 'percent' => $prep['percent']] : null,
            'by' => $by, 'columns' => $columns, 'phases' => $phases, 'months' => $months, 'no_due' => count(array_filter($leaves, static fn ($i) => $row[$i]['due'] === '' && $row[$i]['st'] !== 'ok')),
            'marks' => $marks, 'has_marks' => $flags !== [], 'next' => isset($next[0]) ? ['name' => $next[0]['name'], 'due_txt' => self::day($next[0]['due']), 'late' => $next[0]['st'] === 'late'] : null,
            'moved' => array_filter($phases, static fn ($f) => $f['orig'] !== '') !== [], 'notes' => self::notes(array_keys($tasks), $from, $to),
        ];
    }

    private static function span(string $a, string $b): string
    {
        return $a !== '' && $b !== '' && $a !== $b ? self::day(min($a, $b)) . ' a ' . self::day(max($a, $b)) : self::day($b ?: $a);
    }

    private static function day(string $d, string $f = 'd/m/Y'): string
    {
        return $d !== '' ? date($f, (int) strtotime($d)) : '';
    }

    /** Ultimas atualizacoes escritas nas tarefas (so para a IA entender o momento do projeto). @return list<string> */
    private static function notes(array $taskIds, string $from, string $to): array
    {
        global $DB;
        $out = [];
        if ($taskIds === []) {
            return [];
        }
        foreach ($DB->request(['SELECT' => ['n.content', 'n.date_creation', 't.name'], 'FROM' => 'glpi_notepads AS n', 'INNER JOIN' => ['glpi_projecttasks AS t' => ['ON' => ['n' => 'items_id', 't' => 'id']]],
            'WHERE' => ['n.itemtype' => 'ProjectTask', 'n.items_id' => $taskIds, ['n.date_creation' => ['>=', min($from, date('Y-m-d', strtotime($to . ' -30 days')))]], ['n.date_creation' => ['<=', $to . ' 23:59:59']]],
            'ORDER' => 'n.id DESC', 'LIMIT' => 6]) as $n) {
            $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $n['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
            if ($text !== '') {
                $out[] = self::day(substr((string) $n['date_creation'], 0, 10), 'd/m') . ' em "' . $n['name'] . '": ' . mb_substr($text, 0, 240);
            }
        }
        return $out;
    }
}
