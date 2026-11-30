<?php

declare(strict_types=1);

/**
 * Andamento automatico dos projetos (regra da Ativa):
 * - tarefa sem subtarefas: 100% se o estado e "finalizado", senao 0%;
 * - fase (tarefa com subtarefas): media das subtarefas, ou seja,
 *   concluidas / total (cada tarefa vale 100 / numero de tarefas);
 * - projeto: media das fases/tarefas de primeiro nivel;
 * - tarefas canceladas nao entram na conta.
 * O resultado e gravado em percent_done, entao a tela do GLPI e a do
 * Super-Admin mostram o mesmo numero.
 */

if (!function_exists('painel_state_kind')) {
    /** Tipo do estado: todo, running, done ou cancelled. */
    function painel_state_kind(string $name, bool $isFinished): string
    {
        $lower = mb_strtolower(trim($name));
        if ($lower !== '' && preg_match('/cancel/u', $lower) === 1) {
            return 'cancelled';
        }
        if ($isFinished) {
            return 'done';
        }
        // Encerrada pela equipe, esperando o gestor (Ativa Central TaskApproval).
        if ($lower !== '' && preg_match('/aprova/u', $lower) === 1) {
            return 'approval';
        }
        if ($lower !== '' && preg_match('/execu|andamento|progress|fazendo/u', $lower) === 1) {
            return 'running';
        }
        return 'todo';
    }
}

if (!function_exists('painel_state_kinds')) {
    /** @return array<int, string> id do estado => tipo */
    function painel_state_kinds(): array
    {
        global $DB;
        $kinds = [];
        try {
            foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $row) {
                $kinds[(int) $row['id']] = painel_state_kind((string) ($row['name'] ?? ''), (int) ($row['is_finished'] ?? 0) === 1);
            }
        } catch (Throwable $e) {
            // Sem tabela de estados: tudo conta como "nao iniciada".
        }
        return $kinds;
    }
}

if (!function_exists('painel_state_for_kind')) {
    /** Estado do GLPI usado para cada botao (0 = sem estado). */
    function painel_state_for_kind(string $kind): ?int
    {
        global $DB;
        $preferred = [
            'todo'    => '/backlog|n[aã]o inici|a fazer|novo|planej/u',
            'running' => '/execu|andamento/u',
            'done'    => '/conclu|finaliz|feito/u',
        ];
        if (!isset($preferred[$kind])) {
            return null;
        }
        $fallback = null;
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'ORDER' => 'id ASC']) as $row) {
            $name = mb_strtolower((string) ($row['name'] ?? ''));
            if (painel_state_kind($name, (int) ($row['is_finished'] ?? 0) === 1) !== $kind) {
                continue;
            }
            if (preg_match($preferred[$kind], $name) === 1) {
                return (int) $row['id'];
            }
            $fallback ??= (int) $row['id'];
        }
        if ($fallback === null && $kind === 'todo') {
            return 0;
        }
        return $fallback;
    }
}

if (!function_exists('painel_project_recalc')) {
    /**
     * Recalcula e grava o andamento do projeto e das tarefas.
     *
     * @return array{percent: int|null, tasks_total: int, tasks_done: int, nodes: array<int, array{kind: string, percent: int|null, leaf_total: int, leaf_done: int}>, parents: array<int, bool>}
     */
    function painel_project_recalc(int $projectId): array
    {
        global $DB;

        $result = ['percent' => null, 'tasks_total' => 0, 'tasks_done' => 0, 'nodes' => [], 'parents' => []];
        if ($projectId <= 0) {
            return $result;
        }

        $kinds = painel_state_kinds();
        $tasks = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'projecttasks_id', 'projectstates_id', 'percent_done', 'real_start_date'],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['projects_id' => $projectId, 'is_deleted' => 0, 'is_template' => 0],
        ]) as $row) {
            $tasks[(int) $row['id']] = $row;
        }

        $children = [];
        $roots = [];
        foreach ($tasks as $tid => $t) {
            $parent = (int) $t['projecttasks_id'];
            if ($parent > 0 && $parent !== $tid && isset($tasks[$parent])) {
                $children[$parent][] = $tid;
            } else {
                $roots[] = $tid;
            }
        }

        $nodes = [];
        $compute = static function (int $tid, int $depth) use (&$compute, &$nodes, $tasks, $children, $kinds): ?float {
            $kind = $kinds[(int) $tasks[$tid]['projectstates_id']] ?? 'todo';
            $values = [];
            $leafTotal = 0;
            $leafDone = 0;
            if ($depth < 20) {
                foreach ($children[$tid] ?? [] as $cid) {
                    $value = $compute($cid, $depth + 1);
                    if ($value !== null) {
                        $values[] = $value;
                    }
                    $leafTotal += $nodes[$cid]['leaf_total'];
                    $leafDone += $nodes[$cid]['leaf_done'];
                }
            }
            if ($kind === 'cancelled') {
                $nodes[$tid] = ['kind' => $kind, 'percent' => null, 'leaf_total' => 0, 'leaf_done' => 0];
                return null;
            }
            if ($values === []) {
                $value = $kind === 'done' ? 100.0 : 0.0;
                $leafTotal = 1;
                $leafDone = $kind === 'done' ? 1 : 0;
            } else {
                $value = array_sum($values) / count($values);
            }
            $nodes[$tid] = ['kind' => $kind, 'percent' => (int) round($value), 'leaf_total' => $leafTotal, 'leaf_done' => $leafDone];
            return $value;
        };

        $rootValues = [];
        foreach ($roots as $tid) {
            $value = $compute($tid, 0);
            if ($value !== null) {
                $rootValues[] = $value;
            }
            $result['tasks_total'] += $nodes[$tid]['leaf_total'];
            $result['tasks_done'] += $nodes[$tid]['leaf_done'];
        }

        foreach ($nodes as $tid => $node) {
            if ($node['percent'] !== null && $node['percent'] !== (int) $tasks[$tid]['percent_done']) {
                $DB->update('glpi_projecttasks', ['percent_done' => $node['percent']], ['id' => $tid]);
            }
        }

        // Tarefa principal: com todas as filhas concluidas (aprovadas) fica
        // concluida sozinha; se uma filha reabrir, volta para em andamento.
        painel_close_parents($tasks, $children, $nodes, $kinds);

        // Sem tarefas validas: mantem o percentual que o dono definiu.
        if ($rootValues !== []) {
            $percent = (int) round(array_sum($rootValues) / count($rootValues));
            $before = (int) ($DB->request(['SELECT' => ['percent_done'], 'FROM' => 'glpi_projects', 'WHERE' => ['id' => $projectId]])->current()['percent_done'] ?? 0);
            $DB->update('glpi_projects', ['percent_done' => $percent], ['id' => $projectId]);
            $result['percent'] = $percent;
            painel_project_real_dates($projectId, $before, $percent, array_keys(array_filter($nodes, static fn ($n) => $n['percent'] !== null)));
        }

        $result['nodes'] = $nodes;
        $result['parents'] = array_fill_keys(array_keys($children), true);
        return $result;
    }
}

if (!function_exists('painel_close_parents')) {
    /**
     * @param array<int, array<string, mixed>> $tasks
     * @param array<int, list<int>> $children
     * @param array<int, array{kind: string, percent: int|null, leaf_total: int, leaf_done: int}> $nodes
     * @param array<int, string> $kinds
     */
    function painel_close_parents(array $tasks, array $children, array &$nodes, array $kinds): void
    {
        global $DB;
        $done = painel_state_for_kind('done');
        $running = painel_state_for_kind('running');
        foreach (array_keys($children) as $pid) {
            $node = $nodes[$pid] ?? null;
            if ($node === null || $node['kind'] === 'cancelled' || $node['leaf_total'] <= 0) {
                continue;
            }
            $allDone = $node['leaf_done'] >= $node['leaf_total'];
            if ($allDone && $node['kind'] !== 'done' && $done) {
                $last = $DB->request([
                    'SELECT' => [new \Glpi\DBAL\QueryExpression('MAX(real_end_date) AS last_end')],
                    'FROM'   => 'glpi_projecttasks',
                    'WHERE'  => ['projecttasks_id' => $pid, 'is_deleted' => 0],
                ])->current();
                $update = ['projectstates_id' => $done, 'percent_done' => 100, 'real_end_date' => $last['last_end'] ?: date('Y-m-d H:i:s')];
                if (empty($tasks[$pid]['real_start_date'] ?? null)) {
                    $first = $DB->request([
                        'SELECT' => [new \Glpi\DBAL\QueryExpression('MIN(real_start_date) AS first_start')],
                        'FROM'   => 'glpi_projecttasks',
                        'WHERE'  => ['projecttasks_id' => $pid, 'is_deleted' => 0],
                    ])->current();
                    if (!empty($first['first_start'])) {
                        $update['real_start_date'] = $first['first_start'];
                    }
                }
                $DB->update('glpi_projecttasks', $update, ['id' => $pid]);
                $nodes[$pid]['kind'] = 'done';
            } elseif (!$allDone && $node['kind'] === 'done' && $running) {
                $DB->update('glpi_projecttasks', ['projectstates_id' => $running, 'real_end_date' => null], ['id' => $pid]);
                $nodes[$pid]['kind'] = 'running';
            }
        }
    }
}

if (!function_exists('painel_project_real_dates')) {
    /**
     * Datas reais do projeto, sozinhas: inicio = primeira tarefa iniciada;
     * fim = quando tudo fica concluido (some se alguma tarefa reabrir).
     * O gerente pode ajustar depois na tela do projeto.
     *
     * @param list<int> $taskIds tarefas que contam (sem canceladas)
     */
    function painel_project_real_dates(int $projectId, int $before, int $percent, array $taskIds): void
    {
        global $DB;
        $project = $DB->request(['SELECT' => ['real_start_date', 'real_end_date'], 'FROM' => 'glpi_projects', 'WHERE' => ['id' => $projectId]])->current();
        if ($project === null || $taskIds === []) {
            return;
        }
        $dates = $DB->request([
            'SELECT' => [new \Glpi\DBAL\QueryExpression('MIN(real_start_date) AS first_start'), new \Glpi\DBAL\QueryExpression('MAX(real_end_date) AS last_end')],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['id' => $taskIds],
        ])->current();
        $update = [];
        if (empty($project['real_start_date']) && !empty($dates['first_start'])) {
            $update['real_start_date'] = $dates['first_start'];
        }
        if ($percent >= 100 && empty($project['real_end_date'])) {
            $update['real_end_date'] = !empty($dates['last_end']) ? $dates['last_end'] : date('Y-m-d H:i:s');
        } elseif ($before >= 100 && $percent < 100 && !empty($project['real_end_date'])) {
            // So quando deixa de estar concluido (tarefa reaberta); ajuste manual do gerente fica.
            $update['real_end_date'] = null;
        }
        if ($update !== []) {
            $DB->update('glpi_projects', $update, ['id' => $projectId]);
        }
    }
}

if (!function_exists('painel_task_extend_parents')) {
    /**
     * Data fim das tarefas principais = a data fim mais distante entre as
     * tarefas filho (aumenta e diminui junto), subindo pelos niveis acima.
     * Recebe o id da principal da tarefa alterada.
     */
    function painel_task_extend_parents(int $parentId): void
    {
        global $DB;
        $seen = [];
        while ($parentId > 0 && !isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $max = $DB->request([
                'SELECT' => ['MAX' => 'plan_end_date AS e'],
                'FROM'   => 'glpi_projecttasks',
                'WHERE'  => ['projecttasks_id' => $parentId, 'is_deleted' => 0, 'NOT' => ['plan_end_date' => null]],
            ])->current();
            $parent = $DB->request(['SELECT' => ['plan_end_date', 'projecttasks_id'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['id' => $parentId]])->current();
            if (!$parent) {
                return;
            }
            $childEnd = (string) ($max['e'] ?? '');
            if ($childEnd !== '' && $childEnd !== (string) $parent['plan_end_date']) {
                $DB->update('glpi_projecttasks', ['plan_end_date' => $childEnd], ['id' => $parentId]);
            }
            $parentId = (int) $parent['projecttasks_id'];
        }
    }
}
