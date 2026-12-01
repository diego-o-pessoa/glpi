<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Toolbox;

/**
 * Ordem das tarefas do projeto nas listas.
 *
 * As do projeto padrao (modelo) ficam na ordem do modelo. Tarefa criada a
 * mao (Nova tarefa) vai para o topo da principal dela (ou do projeto), a
 * mais nova primeiro. A etapa de encerramento continua sempre por ultimo.
 */
final class TaskOrder
{
    public const TABLE = 'glpi_plugin_ativacentral_newtasks';

    /** Marca a tarefa como criada a mao. */
    public static function markNew(int $taskId): void
    {
        global $DB;
        if ($taskId > 0 && self::ensureTable() && countElementsInTable(self::TABLE, ['projecttasks_id' => $taskId]) === 0) {
            $DB->insert(self::TABLE, ['projecttasks_id' => $taskId]);
        }
    }

    /**
     * Reordena as linhas (chave = id da tarefa): criadas a mao primeiro (mais
     * nova em cima), depois as do modelo na ordem de criacao. A arvore e
     * montada nessa ordem, entao vale dentro de cada principal.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function sort(array $rows): array
    {
        global $DB;
        if ($rows === [] || !self::ensureTable()) {
            return $rows;
        }
        $manual = [];
        foreach ($DB->request(['SELECT' => 'projecttasks_id', 'FROM' => self::TABLE, 'WHERE' => ['projecttasks_id' => array_keys($rows)]]) as $r) {
            $manual[(int) $r['projecttasks_id']] = true;
        }
        if ($manual === []) {
            return $rows;
        }
        uksort($rows, static fn (int $a, int $b): int => [isset($manual[$a]) ? 0 : 1, isset($manual[$a]) ? -$a : $a]
            <=> [isset($manual[$b]) ? 0 : 1, isset($manual[$b]) ? -$b : $b]);
        return $rows;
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
                    PRIMARY KEY (`projecttasks_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de ordem das tarefas: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
