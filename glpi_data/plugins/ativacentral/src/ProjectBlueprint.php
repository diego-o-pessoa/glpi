<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Project;
use ProjectTask;
use ProjectTaskType;
use Session;

/**
 * Modelo de projeto padrao da Ativa: fases (tarefas principais, tipo "Fase")
 * com as tarefas de cada uma, tipo e descricao ja preenchidos. Usado ao criar
 * o projeto (completo ou so algumas fases) e no botao "Adicionar do modelo"
 * da aba Tarefas de um projeto existente.
 */
final class ProjectBlueprint
{
    /** fase => [nome, [[tarefa, tipo, [itens da descricao]], ...]] */
    public const PHASES = [
        'preparacao' => ['Preparação', [
            ['Reunião de entendimento com o solicitante', 'Reunião', [
                'Entender o problema atual',
                'Definir o objetivo do projeto',
                'Identificar as áreas envolvidas',
            ]],
            ['Definir escopo, responsáveis, prazo e custo', 'Levantamento', [
                'Escopo: o que entra e o que não entra',
                'Responsáveis: TI, usuário-chave e fornecedor',
                'Prazo previsto',
                'Custo estimado',
            ]],
            ['Obter aprovação para iniciar', 'Tarefa', [
                'Apresentar o escopo, o prazo e o custo ao solicitante ou à diretoria',
                'Registrar a aprovação (e-mail ou comentário na tarefa)',
            ]],
        ]],
        'execucao' => ['Execução', [
            ['Testes e homologação com o usuário', 'Teste / Homologação', [
                'Testes internos do TI',
                'Testes do usuário-chave',
                'Corrigir os ajustes apontados',
                'Registrar a homologação aprovada',
            ]],
            ['Publicar em produção (go-live)', 'Tarefa', [
                'Definir a data e avisar os usuários',
                'Fazer backup ou ter um plano de retorno',
                'Publicar em produção',
                'Validar o funcionamento após a publicação',
            ]],
        ]],
        'finalizacao' => ['Finalização', [
            ['Entrega e acompanhamento', 'Tarefa', [
                'Treinar os usuários',
                'Acompanhar a primeira semana após a publicação',
                'Documentar o que foi feito, as configurações e os acessos',
            ]],
            ['Aceite e encerramento', 'Tarefa', [
                'Obter o aceite final do solicitante',
                'Registrar as lições aprendidas',
                'Encerrar o projeto',
            ]],
        ]],
    ];

    /** Para as telas: [chave, nome, tarefas, ja existe no projeto]. */
    public static function phases(?Project $project = null): array
    {
        global $DB;
        $existing = [];
        if ($project !== null) {
            foreach ($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => (int) $project->getID(), 'projecttasks_id' => 0, 'is_deleted' => 0]]) as $row) {
                $existing[mb_strtolower(trim((string) $row['name']))] = true;
            }
        }
        $out = [];
        foreach (self::PHASES as $key => [$name, $tasks]) {
            $out[] = [
                'key'    => $key,
                'name'   => $name,
                'tasks'  => array_map(static fn (array $t): string => $t[0], $tasks),
                'exists' => isset($existing[mb_strtolower($name)]),
            ];
        }
        return $out;
    }

    /**
     * Cria as fases escolhidas (com as tarefas) no projeto. Fase que ja existe
     * no projeto com o mesmo nome nao e criada de novo.
     *
     * @param list<string> $keys
     * @return int quantas fases foram criadas
     */
    public static function apply(Project $project, array $keys): int
    {
        global $DB;
        $projectId = (int) $project->getID();
        $existing = [];
        foreach ($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $projectId, 'projecttasks_id' => 0, 'is_deleted' => 0]]) as $row) {
            $existing[mb_strtolower(trim((string) $row['name']))] = true;
        }
        $base = [
            'projects_id'  => $projectId,
            'entities_id'  => (int) $project->fields['entities_id'],
            'is_recursive' => (int) $project->fields['is_recursive'],
            'users_id'     => (int) Session::getLoginUserID(),
            'percent_done' => 0,
            'is_milestone' => 0,
        ];
        $created = 0;
        foreach (self::PHASES as $key => [$phaseName, $tasks]) {
            if (!in_array($key, $keys, true) || isset($existing[mb_strtolower($phaseName)])) {
                continue;
            }
            $phase = new ProjectTask();
            $phaseId = (int) $phase->add($base + [
                'name'                => $phaseName,
                'projecttasks_id'     => 0,
                'projecttasktypes_id' => TaskTemplates::phaseTypeId(true),
            ]);
            if ($phaseId <= 0) {
                continue;
            }
            $created++;
            foreach ($tasks as [$taskName, $type, $items]) {
                (new ProjectTask())->add($base + [
                    'name'                => $taskName,
                    'projecttasks_id'     => $phaseId,
                    'projecttasktypes_id' => self::typeId($type),
                    'content'             => '<ul><li>' . implode('</li><li>', array_map(static fn (string $i): string => htmlspecialchars($i, ENT_QUOTES, 'UTF-8'), $items)) . '</li></ul>',
                ]);
            }
        }
        return $created;
    }

    /** @return list<string> fases validas vindas do formulario */
    public static function keysFrom(array $input): array
    {
        $mode = (string) ($input['blueprint'] ?? 'none');
        if ($mode === 'full') {
            return array_keys(self::PHASES);
        }
        if ($mode === 'custom') {
            return array_values(array_intersect(array_keys(self::PHASES), array_map('strval', (array) ($input['blueprint_phases'] ?? []))));
        }
        return [];
    }

    /** Tipo de tarefa do GLPI pelo nome (criado se ainda nao existir). */
    private static function typeId(string $name): int
    {
        global $DB;
        static $cache = [];
        if (isset($cache[$name])) {
            return $cache[$name];
        }
        $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_projecttasktypes', 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
        $id = $row ? (int) $row['id'] : (int) (new ProjectTaskType())->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1]);
        return $cache[$name] = $id;
    }
}
