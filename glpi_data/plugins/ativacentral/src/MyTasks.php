<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use ProjectTask;
use Session;

/**
 * "Minhas tarefas" no Super-Admin: tarefas de projeto em que a pessoa (ou um
 * grupo dela) esta na equipe, ou e a responsavel. Substitui a busca nativa.
 */
final class MyTasks
{
    private const KIND_LABELS = [
        'todo'      => 'Não iniciada',
        'running'   => 'Em andamento',
        'done'      => 'Concluída',
        'approval'  => 'Aguardando aprovação',
        'cancelled' => 'Cancelada',
    ];

    public static function url(): string
    {
        return Shell::url('/front/my_tasks.php');
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        global $DB;

        $me = (int) Session::getLoginUserID();
        $myGroups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        $teamMatch = [['itemtype' => 'User', 'items_id' => $me]];
        if ($myGroups !== []) {
            $teamMatch[] = ['itemtype' => 'Group', 'items_id' => $myGroups];
        }

        $states = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $row) {
            $states[(int) $row['id']] = ['name' => (string) $row['name'], 'finished' => (int) $row['is_finished'] === 1];
        }

        $mineIds = [];
        foreach ($DB->request(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['OR' => $teamMatch]]) as $r) {
            $mineIds[(int) $r['projecttasks_id']] = true;
        }

        // Minha tarefa = estou na equipe dela (eu ou um grupo meu). Quem so criou
        // a tarefa (o gestor, ao montar o projeto) nao a recebe como dele.
        // Projetos em que sou o responsavel entram na visao "Sou responsavel".
        $where = [
            't.is_deleted'  => 0,
            't.is_template' => 0,
            'p.is_deleted'  => 0,
            'OR'            => array_filter([
                ['p.users_id' => $me],
                $mineIds !== [] ? ['t.id' => array_keys($mineIds)] : null,
            ]),
        ];
        $entities = getEntitiesRestrictCriteria('t', '', '', true);
        if ($entities !== []) {
            $where = [$where, $entities];
        }

        $rows = iterator_to_array($DB->request([
            'SELECT'     => [
                't.id', 't.name', 't.projects_id', 't.projectstates_id', 't.percent_done',
                't.plan_start_date', 't.plan_end_date', 't.real_end_date', 'p.name AS project', 'p.users_id AS manager',
            ],
            'FROM'       => 'glpi_projecttasks AS t',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['t' => 'projects_id', 'p' => 'id']]],
            'WHERE'      => $where,
        ]), false);

        // Tarefas principais (com filhas) sao so agrupadoras: ficam de fora.
        $parents = [];
        if ($rows !== []) {
            foreach ($DB->request([
                'SELECT'   => 'projecttasks_id',
                'DISTINCT' => true,
                'FROM'     => 'glpi_projecttasks',
                'WHERE'    => ['projecttasks_id' => array_column($rows, 'id'), 'is_deleted' => 0],
            ]) as $r) {
                $parents[(int) $r['projecttasks_id']] = true;
            }
        }

        // Quem esta em cada tarefa (para a visao do gestor).
        $people = [];
        if ($rows !== []) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => array_column($rows, 'id')]]) as $m) {
                $name = $m['itemtype'] === 'User' ? TaskApproval::userName((int) $m['items_id'])
                    : ($m['itemtype'] === 'Group' ? (string) \Group::getFriendlyNameById((int) $m['items_id']) : '');
                if ($name !== '') {
                    $people[(int) $m['projecttasks_id']][] = $name;
                }
            }
        }

        $today = date('Y-m-d');
        $soon = date('Y-m-d', strtotime('+3 days'));
        $tasks = [];
        $counts = ['open' => 0, 'late' => 0, 'done' => 0, 'all' => 0];
        $managedCount = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($parents[$id])) {
                continue;
            }
            $state = $states[(int) $row['projectstates_id']] ?? null;
            $kind = self::kind($state, (int) $row['percent_done']);
            $open = $kind === 'todo' || $kind === 'running' || $kind === 'approval';
            $end = substr((string) ($row['plan_end_date'] ?? ''), 0, 10);
            $due = '';
            if ($open && $end !== '') {
                $due = $end < $today ? 'late' : ($end <= $soon ? 'soon' : '');
            }
            $mine = isset($mineIds[$id]);
            $managed = (int) $row['manager'] === $me;
            $managedCount += $managed ? 1 : 0;
            if ($mine) {
                $counts['all']++;
                $counts['open'] += $open ? 1 : 0;
                $counts['late'] += $due === 'late' ? 1 : 0;
                $counts['done'] += $kind === 'done' ? 1 : 0;
            }
            $tasks[] = [
                'mine'        => $mine,
                'managed'     => $managed,
                'people'      => implode(', ', array_unique($people[$id] ?? [])),
                'id'          => $id,
                'name'        => (string) ($row['name'] ?: 'Tarefa #' . $id),
                'project'     => (string) ($row['project'] ?: 'Projeto #' . $row['projects_id']),
                'url'         => TaskForm::editUrl($id),
                'kind'        => $kind,
                'state'       => $kind === 'done' && $state !== null && mb_strtolower(trim($state['name'])) === 'aprovado' ? 'Aprovado' : self::KIND_LABELS[$kind],
                'open'        => $open,
                'percent'     => max(0, min(100, (int) $row['percent_done'])),
                'start'       => self::date((string) ($row['plan_start_date'] ?? '')),
                'end'         => self::date($end),
                'end_raw'     => $end,
                'finished'    => self::date((string) ($row['real_end_date'] ?? '')),
                'due'         => $due,
            ];
        }

        // Atrasadas primeiro, depois pelo prazo mais proximo; sem prazo e concluidas no fim.
        usort($tasks, static fn (array $a, array $b): int => [
            $a['open'] ? 0 : 1, $a['due'] === 'late' ? 0 : 1, $a['end_raw'] === '' ? 1 : 0, $a['end_raw'], $a['name'],
        ] <=> [
            $b['open'] ? 0 : 1, $b['due'] === 'late' ? 0 : 1, $b['end_raw'] === '' ? 1 : 0, $b['end_raw'], $b['name'],
        ]);

        return [
            'css_url' => Shell::assetUrl('css/app.css'),
            'back'    => Shell::url('/front/projects.php'),
            'tasks'   => $tasks,
            'counts'  => $counts,
            'managed_count' => $managedCount,
        ];
    }

    private static function kind(?array $state, int $percent): string
    {
        if ($state === null) {
            return $percent >= 100 ? 'done' : ($percent > 0 ? 'running' : 'todo');
        }
        $name = mb_strtolower($state['name']);
        if (str_contains($name, 'cancel')) {
            return 'cancelled';
        }
        if ($state['finished'] || $percent >= 100) {
            return 'done';
        }
        if (str_contains($name, 'aprova')) {
            return 'approval';
        }
        return preg_match('/execu|andamento|progress|fazendo/u', $name) === 1 ? 'running' : 'todo';
    }

    private static function date(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? date('d/m/Y', strtotime(substr($value, 0, 10))) : '';
    }
}
