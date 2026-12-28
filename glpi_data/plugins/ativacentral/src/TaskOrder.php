<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Project;
use ProjectTask;
use Toolbox;

/**
 * Ordem das tarefas do projeto nas listas (Super-Admin e Self-Service).
 *
 * Padrao: ordem de criacao (a nova fica por ultimo dentro da principal dela).
 * O gestor pode arrastar na aba Tarefas: a posicao manual fica gravada aqui e
 * vale primeiro; tarefa criada depois, sem posicao, vai para o fim. A etapa de
 * encerramento continua sempre por ultimo (tratada por quem monta a lista).
 */
final class TaskOrder
{
    public const TABLE = 'glpi_plugin_ativacentral_taskorder';

    /** Mantido por compatibilidade: tarefa nova nao precisa de marca (vai para o fim). */
    public static function markNew(int $taskId): void
    {
    }

    /**
     * Reordena as linhas (chave = id da tarefa): com posicao manual primeiro,
     * pela posicao; depois as demais por ordem de criacao. A arvore e montada
     * nessa ordem, entao vale dentro de cada principal.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function sort(array $rows): array
    {
        global $DB;
        if ($rows === []) {
            return $rows;
        }
        $pos = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'position'], 'FROM' => self::TABLE, 'WHERE' => ['projecttasks_id' => array_keys($rows)]]) as $r) {
                $pos[(int) $r['projecttasks_id']] = (int) $r['position'];
            }
        }
        uksort($rows, static fn (int $a, int $b): int => [isset($pos[$a]) ? 0 : 1, $pos[$a] ?? 0, $a] <=> [isset($pos[$b]) ? 0 : 1, $pos[$b] ?? 0, $b]);
        return $rows;
    }

    /**
     * Arrastar e soltar: a tarefa vai para a principal $parentId (0 = raiz) e
     * os irmaos ficam na ordem $order (ids).
     *
     * @param list<int> $order
     * @throws \InvalidArgumentException
     */
    public static function move(Project $project, int $taskId, int $parentId, array $order): void
    {
        global $DB;
        $projectId = (int) $project->getID();
        if (!$project->can($projectId, UPDATE)) {
            throw new \InvalidArgumentException('Você não pode alterar este projeto.');
        }
        $parents = [];
        foreach ($DB->request(['SELECT' => ['id', 'projecttasks_id'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $projectId, 'is_deleted' => 0]]) as $r) {
            $parents[(int) $r['id']] = (int) $r['projecttasks_id'];
        }
        if (!isset($parents[$taskId]) || ($parentId !== 0 && !isset($parents[$parentId]))) {
            throw new \InvalidArgumentException('Tarefa não encontrada neste projeto.');
        }
        $stage = ProjectClosure::stageIds($projectId);
        if (in_array($taskId, $stage, true)) {
            throw new \InvalidArgumentException('A etapa de encerramento é fixa: não pode ser movida.');
        }
        // A fase Finalizacao recebe tarefas (o aceite segue por ultimo); o aceite nao
        if (ProjectClosure::isClosingTask($parentId)) {
            throw new \InvalidArgumentException('A tarefa de aceite não pode receber outras tarefas. Solte na fase Finalização.');
        }
        // Nao pode virar filha de si mesma nem de uma descendente.
        for ($p = $parentId, $guard = 0; $p > 0 && $guard < 100; $p = $parents[$p] ?? 0, $guard++) {
            if ($p === $taskId) {
                throw new \InvalidArgumentException('Não dá para colocar a tarefa dentro dela mesma.');
            }
        }
        if ($parents[$taskId] !== $parentId) {
            $task = new ProjectTask();
            if (!$task->getFromDB($taskId) || !$task->update(['id' => $taskId, 'projecttasks_id' => $parentId])) {
                throw new \InvalidArgumentException('Não foi possível mudar a tarefa de principal.');
            }
        }
        if (!self::ensureTable()) {
            return;
        }
        $i = 0;
        foreach (array_values(array_unique(array_map('intval', $order))) as $id) {
            if (!isset($parents[$id]) || in_array($id, $stage, true)) {
                continue;
            }
            $DB->updateOrInsert(self::TABLE, ['position' => ++$i], ['projecttasks_id' => $id]);
        }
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
                    `projecttasks_id` int unsigned NOT NULL,
                    `position` int NOT NULL DEFAULT 0,
                    PRIMARY KEY (`projecttasks_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de ordem das tarefas: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    /**
     * Copia a tarefa (sem filhas) para a mesma principal, logo abaixo da
     * original: nome, descricao, tipo, prazos, duracao e equipe. A copia
     * comeca do zero (sem status, andamento, datas reais nem aprovacao).
     *
     * @throws \InvalidArgumentException
     */
    public static function copy(Project $project, int $taskId): int
    {
        global $DB;
        $projectId = (int) $project->getID();
        if (!$project->can($projectId, UPDATE) || !ProjectTask::canCreate()) {
            throw new \InvalidArgumentException('Você não pode criar tarefas neste projeto.');
        }
        $task = new ProjectTask();
        if (!$task->getFromDB($taskId) || (int) $task->fields['projects_id'] !== $projectId || (int) $task->fields['is_deleted'] === 1) {
            throw new \InvalidArgumentException('Tarefa não encontrada neste projeto.');
        }
        $parentId = (int) $task->fields['projecttasks_id'];
        $stage = ProjectClosure::stageIds($projectId);
        if (in_array($taskId, $stage, true) || ProjectClosure::isClosingTask($parentId)) {
            throw new \InvalidArgumentException('A etapa de encerramento é fixa: não pode ser copiada.');
        }
        if (countElementsInTable('glpi_projecttasks', ['projecttasks_id' => $taskId, 'is_deleted' => 0]) > 0) {
            throw new \InvalidArgumentException('Só dá para copiar tarefa sem subtarefas.');
        }
        $f = $task->fields;
        $input = [
            'name'                => (string) $f['name'],
            'content'             => (string) ($f['content'] ?? ''),
            'projects_id'         => $projectId,
            'projecttasks_id'     => $parentId,
            'projecttasktypes_id' => (int) ($f['projecttasktypes_id'] ?? 0),
            'planned_duration'    => (int) ($f['planned_duration'] ?? 0),
            'entities_id'         => (int) $f['entities_id'],
            'is_recursive'        => (int) $f['is_recursive'],
            'users_id'            => (int) \Session::getLoginUserID(),
            'percent_done'        => 0,
        ];
        foreach (['plan_start_date', 'plan_end_date'] as $k) {
            if (!empty($f[$k])) {
                $input[$k] = $f[$k];
            }
        }
        // O GLPI avisa a agenda de cada pessoa da equipe com a lista de todas as
        // tarefas dela no periodo (texto enorme): na copia esses avisos saem.
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        $copy = new ProjectTask();
        $newId = (int) $copy->add($input);
        if ($newId <= 0) {
            $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
            throw new \InvalidArgumentException('Não foi possível copiar a tarefa.');
        }
        // Mesma equipe da original
        foreach ($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => $taskId]]) as $m) {
            (new \ProjectTaskTeam())->add(['projecttasks_id' => $newId, 'itemtype' => (string) $m['itemtype'], 'items_id' => (int) $m['items_id']]);
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
        // Posicao: logo abaixo da original, entre os irmaos
        $siblings = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $projectId, 'projecttasks_id' => $parentId, 'is_deleted' => 0, 'NOT' => ['id' => $newId]]]) as $r) {
            $siblings[(int) $r['id']] = [];
        }
        $order = [];
        foreach (array_keys(self::sort($siblings)) as $sid) {
            $order[] = $sid;
            if ($sid === $taskId) {
                $order[] = $newId;
            }
        }
        try {
            self::move($project, $newId, $parentId, $order);
        } catch (\InvalidArgumentException $e) {
            // sem a posicao, a copia fica no fim da principal
        }
        return $newId;
    }
}
