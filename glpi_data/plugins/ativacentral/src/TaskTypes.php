<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use ProjectTask;
use ProjectTaskType;
use Toolbox;

/**
 * Tipos de tarefa de projeto: so existem Fase, Tarefa, Validacao e Marco.
 *
 * - Fase: automatico na tarefa principal (nao aparece para escolher).
 * - Tarefa: padrao; encerra pela aprovacao do gestor do projeto, como antes.
 * - Validacao: tem um aprovador da tarefa e so encerra com ele (sem aprovador nao encerra).
 * - Marco: aprovador opcional; sem ele vale a aprovacao do gestor do projeto.
 *
 * O aprovador fica em glpi_plugin_ativacentral_taskapprovers e so o dono da
 * tarefa (quem a criou) define; pode ser incluido depois de criar.
 */
final class TaskTypes
{
    public const PHASE = 'Fase';
    public const TASK = 'Tarefa';
    public const VALIDATION = 'Validação';
    public const MILESTONE = 'Marco';

    public const APPROVER_TABLE = 'glpi_plugin_ativacentral_taskapprovers';
    private const MARK = 'task_types_v1';

    /** Tipos que se escolhem na tarefa (a Fase e automatica). chave => [nome, icone, ajuda] */
    public const CHOICES = [
        'task'       => [self::TASK, 'ti-checkbox', 'Atividade comum do projeto.'],
        'validation' => [self::VALIDATION, 'ti-shield-check', 'Precisa de um aprovador para encerrar.'],
        'milestone'  => [self::MILESTONE, 'ti-flag', 'Ponto importante do projeto; aprovador opcional.'],
    ];

    private static function norm(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = strtr($s, ['ã' => 'a', 'á' => 'a', 'â' => 'a', 'à' => 'a', 'ç' => 'c', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u']);
        return $s;
    }

    /** Chave do tipo pelo nome (fase|task|validation|milestone), '' = outro. */
    private static function keyOf(string $name): string
    {
        return match (self::norm($name)) {
            'fase'      => 'phase',
            'tarefa'    => 'task',
            'validacao' => 'validation',
            'marco'     => 'milestone',
            default     => '',
        };
    }

    /** @return array<string, int> chave => id do tipo no GLPI */
    public static function ids(bool $create = true): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null && (!$create || count($cache) === 4)) {
            return $cache;
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projecttasktypes', 'ORDER' => 'id ASC']) as $row) {
            $key = self::keyOf((string) $row['name']);
            if ($key !== '' && !isset($out[$key])) {
                $out[$key] = (int) $row['id'];
            }
        }
        if ($create) {
            $names = ['phase' => self::PHASE, 'task' => self::TASK, 'validation' => self::VALIDATION, 'milestone' => self::MILESTONE];
            foreach ($names as $key => $name) {
                if (!isset($out[$key])) {
                    $id = (int) (new ProjectTaskType())->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1]);
                    if ($id > 0) {
                        $out[$key] = $id;
                    }
                }
            }
        }
        return $cache = $out;
    }

    public static function id(string $key): int
    {
        return self::ids()[$key] ?? 0;
    }

    /** Chave do tipo de uma tarefa (fase|task|validation|milestone). */
    public static function kindOf(ProjectTask $task): string
    {
        $type = (int) ($task->fields['projecttasktypes_id'] ?? 0);
        $key = array_search($type, self::ids(false), true);
        return is_string($key) ? $key : 'task';
    }

    /** Id do tipo escolhido no formulario: so Tarefa, Validacao ou Marco (o resto vira Tarefa). */
    public static function choiceId(string $key): int
    {
        return self::id(isset(self::CHOICES[$key]) ? $key : 'task');
    }

    public static function keyForId(int $typeId): string
    {
        $key = array_search($typeId, self::ids(false), true);
        return is_string($key) && isset(self::CHOICES[$key]) ? $key : 'task';
    }

    /** Tipo que pode ter aprovador da tarefa. */
    public static function allowsApprover(string $key): bool
    {
        return $key === 'validation' || $key === 'milestone';
    }

    // ------------------------------------------------------------------
    // Aprovador da tarefa
    // ------------------------------------------------------------------

    public static function approver(int $taskId): int
    {
        global $DB;
        if ($taskId <= 0 || !self::ensureTable()) {
            return 0;
        }
        $row = $DB->request(['SELECT' => ['users_id'], 'FROM' => self::APPROVER_TABLE, 'WHERE' => ['projecttasks_id' => $taskId], 'LIMIT' => 1])->current();
        return $row ? (int) $row['users_id'] : 0;
    }

    /** Aprovador que vale para a tarefa (so em Validacao/Marco). */
    public static function approverFor(ProjectTask $task): int
    {
        return self::allowsApprover(self::kindOf($task)) ? self::approver((int) $task->getID()) : 0;
    }

    /** Dono da tarefa: quem a criou (sem criador, o gerente do projeto). */
    public static function isOwner(ProjectTask $task, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $owner = (int) ($task->fields['users_id'] ?? 0);
        if ($owner > 0) {
            return $owner === $userId;
        }
        $project = new \Project();
        return $project->getFromDB((int) $task->fields['projects_id']) && (int) $project->fields['users_id'] === $userId;
    }

    /** @throws \InvalidArgumentException */
    public static function setApprover(ProjectTask $task, int $userId, int $by): void
    {
        global $DB;
        $taskId = (int) $task->getID();
        if ($taskId <= 0 || !self::ensureTable() || self::approver($taskId) === $userId) {
            return;
        }
        if (!self::isOwner($task, $by)) {
            throw new \InvalidArgumentException('Só o dono da tarefa (quem a criou) define o aprovador.');
        }
        $DB->delete(self::APPROVER_TABLE, ['projecttasks_id' => $taskId]);
        if ($userId > 0) {
            $DB->insert(self::APPROVER_TABLE, [
                'projecttasks_id' => $taskId,
                'users_id'        => $userId,
                'set_by'          => $by,
                'date_mod'        => date('Y-m-d H:i:s'),
            ]);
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
            if (!$DB->tableExists(self::APPROVER_TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::APPROVER_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `projecttasks_id` int unsigned NOT NULL,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `set_by` int unsigned NOT NULL DEFAULT 0,
                    `date_mod` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `projecttasks_id` (`projecttasks_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de aprovadores das tarefas: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    // ------------------------------------------------------------------
    // Correcao unica dos tipos
    // ------------------------------------------------------------------

    /**
     * Uma vez: deixa so Fase, Tarefa, Validacao e Marco. Principal (sem pai, com
     * subtarefas ou ja do tipo Fase) vira Fase; qualquer outro tipo vira Tarefa,
     * nas tarefas e nos modelos; depois os tipos antigos saem.
     */
    public static function migrateOnce(): void
    {
        global $DB;
        $cfg = Config::getConfigurationValues('plugin:ativacentral', [self::MARK]);
        if (!empty($cfg[self::MARK])) {
            return;
        }
        Config::setConfigurationValues('plugin:ativacentral', [self::MARK => date('Y-m-d H:i:s')]);
        try {
            $ids = self::ids(true);
            if (count($ids) < 4) {
                return;
            }
            $keep = array_values($ids);
            $parents = [];
            foreach ($DB->request(['SELECT' => 'projecttasks_id', 'DISTINCT' => true, 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projecttasks_id' => ['>', 0]]]) as $r) {
                $parents[(int) $r['projecttasks_id']] = true;
            }
            foreach ($DB->request(['SELECT' => ['id', 'projecttasks_id', 'projecttasktypes_id'], 'FROM' => 'glpi_projecttasks']) as $r) {
                $id = (int) $r['id'];
                $type = (int) $r['projecttasktypes_id'];
                $principal = (int) $r['projecttasks_id'] === 0 && (isset($parents[$id]) || $type === $ids['phase']);
                if ($principal) {
                    $new = $ids['phase'];
                } elseif (in_array($type, [$ids['task'], $ids['validation'], $ids['milestone']], true)) {
                    $new = $type;
                } else {
                    $new = $ids['task'];
                }
                if ($new !== $type) {
                    $DB->update('glpi_projecttasks', ['projecttasktypes_id' => $new], ['id' => $id]);
                }
            }
            $DB->update('glpi_projecttasktemplates', ['projecttasktypes_id' => $ids['task']], [
                'NOT' => ['projecttasktypes_id' => $keep],
            ]);
            // Nomes padronizados e tipos antigos fora
            $names = ['phase' => self::PHASE, 'task' => self::TASK, 'validation' => self::VALIDATION, 'milestone' => self::MILESTONE];
            foreach ($ids as $key => $id) {
                $DB->update('glpi_projecttasktypes', ['name' => $names[$key]], ['id' => $id]);
            }
            $DB->delete('glpi_projecttasktypes', ['NOT' => ['id' => $keep]]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Tipos de tarefa: ' . $e->getMessage() . "\n");
        }
    }

    /** Opcoes do combo de tipo (sem a Fase). */
    public static function options(): array
    {
        $out = [];
        foreach (self::CHOICES as $key => [$name, $icon, $help]) {
            $out[] = ['key' => $key, 'name' => $name, 'icon' => $icon, 'help' => $help, 'approver' => self::allowsApprover($key)];
        }
        return $out;
    }
}
