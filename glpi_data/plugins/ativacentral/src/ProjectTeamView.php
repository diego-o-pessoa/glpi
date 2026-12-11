<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Group;
use Project;
use ProjectTeam;
use Session;
use User;

/**
 * Aba "Equipe" do projeto no estilo novo: lista quem esta na equipe
 * (pessoas e grupos), com botao para remover e campos para adicionar.
 * Substitui a aba nativa do GLPI (que so removia por "acoes em massa").
 */
final class ProjectTeamView
{
    private const TYPES = [
        'User'     => ['Pessoa', 'ti-user'],
        'Group'    => ['Grupo', 'ti-users-group'],
        'Supplier' => ['Fornecedor', 'ti-building-store'],
        'Contact'  => ['Contato', 'ti-address-book'],
    ];

    /** @return array<string, mixed> */
    public static function data(Project $project): array
    {
        global $DB;

        $id = (int) $project->getID();
        $canEdit = $project->can($id, UPDATE);
        $members = [];
        foreach ($DB->request(['FROM' => 'glpi_projectteams', 'WHERE' => ['projects_id' => $id], 'ORDER' => 'id ASC']) as $row) {
            $type = (string) $row['itemtype'];
            if (!isset(self::TYPES[$type])) {
                continue;
            }
            $itemId = (int) $row['items_id'];
            $name = self::name($type, $itemId);
            $members[] = [
                'link_id'    => (int) $row['id'],
                'type'       => $type,
                'type_label' => self::TYPES[$type][0],
                'icon'       => self::TYPES[$type][1],
                'name'       => $name !== '' ? $name : self::TYPES[$type][0] . ' #' . $itemId,
                'initials'   => self::initials($name),
                'tasks'      => self::taskCount($id, $type, $itemId),
                'is_owner'   => $type === 'User' && $itemId === (int) $project->fields['users_id'],
            ];
        }
        usort($members, static fn (array $a, array $b): int => [$a['type'] !== 'User', $a['name']] <=> [$b['type'] !== 'User', $b['name']]);

        $data = [
            'team_members'  => $members,
            'team_can_edit' => $canEdit,
            'team_action'   => ProjectPage::url($id, 'team'),
            'team_csrf'     => Session::getNewCSRFToken(),
        ];
        if ($canEdit) {
            $entity = (int) $project->fields['entities_id'];
            $data['team_user_html'] = User::dropdown([
                'name' => 'team_user', 'right' => 'all', 'entity' => $entity, 'entity_sons' => true,
                'used' => PeoplePicker::hidden(),
                'display' => false, 'width' => '100%', 'comments' => false,
            ]);
            $data['team_group_html'] = Group::dropdown([
                'name' => 'team_group', 'entity' => $entity, 'entity_sons' => true,
                'display' => false, 'width' => '100%', 'comments' => false,
            ]);
        }
        return $data;
    }

    /**
     * Acoes da aba (adicionar/remover). Remover alguem da equipe do projeto
     * nao mexe nas tarefas em que a pessoa ja esta (o GLPI trata separado).
     *
     * @throws \InvalidArgumentException
     */
    public static function handle(Project $project, array $post): string
    {
        $id = (int) $project->getID();
        if (!$project->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Você não tem permissão para alterar a equipe deste projeto.');
        }
        $action = (string) ($post['team_action'] ?? '');
        if ($action === 'remove') {
            $link = new ProjectTeam();
            if (!$link->getFromDB((int) ($post['link_id'] ?? 0)) || (int) $link->fields['projects_id'] !== $id) {
                throw new \InvalidArgumentException('Membro não encontrado na equipe.');
            }
            $name = self::name((string) $link->fields['itemtype'], (int) $link->fields['items_id']);
            if (!$link->delete(['id' => $link->getID()], true)) {
                throw new \InvalidArgumentException('Não foi possível remover da equipe.');
            }
            return ($name !== '' ? $name : 'Membro') . ' removido da equipe.';
        }
        if ($action === 'add') {
            $added = 0;
            $tasks = 0;
            foreach (['User' => (int) ($post['team_user'] ?? 0), 'Group' => (int) ($post['team_group'] ?? 0)] as $type => $itemId) {
                if ($itemId <= 0) {
                    continue;
                }
                $exists = countElementsInTable('glpi_projectteams', ['projects_id' => $id, 'itemtype' => $type, 'items_id' => $itemId]) > 0;
                if (!$exists && (new ProjectTeam())->add(['projects_id' => $id, 'itemtype' => $type, 'items_id' => $itemId])) {
                    $added++;
                    if (!empty($post['team_all_tasks'])) {
                        $tasks += self::addToTasks($id, $type, $itemId, true);
                    }
                }
            }
            if ($added === 0) {
                throw new \InvalidArgumentException('Escolha uma pessoa ou um grupo que ainda não esteja na equipe.');
            }
            return ($added === 1 ? 'Adicionado à equipe' : 'Adicionados à equipe')
                . ($tasks > 0 ? ' e colocado em ' . $tasks . ($tasks === 1 ? ' tarefa.' : ' tarefas.') : '.');
        }
        throw new \InvalidArgumentException('Ação inválida.');
    }

    /**
     * Coloca a pessoa/grupo na equipe de todas as tarefas do projeto (so as
     * tarefas finais: fases sao agrupadoras). $openOnly pula as concluidas e
     * canceladas. Sem e-mail por tarefa: um unico aviso no sino.
     *
     * @return int em quantas tarefas entrou
     */
    public static function addToTasks(int $projectId, string $type, int $itemId, bool $openOnly): int
    {
        global $DB;
        if ($itemId <= 0 || !in_array($type, ['User', 'Group'], true)) {
            return 0;
        }
        $closed = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
            $closed[(int) $s['id']] = (int) $s['is_finished'] === 1 || str_contains(mb_strtolower((string) $s['name']), 'cancel');
        }
        $tasks = [];
        $parents = [];
        foreach ($DB->request(['SELECT' => ['id', 'projecttasks_id', 'projectstates_id', 'percent_done'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $projectId, 'is_deleted' => 0, 'is_template' => 0]]) as $t) {
            $tasks[(int) $t['id']] = $t;
            $parents[(int) $t['projecttasks_id']] = true;
        }
        $already = [];
        if ($tasks !== []) {
            foreach ($DB->request(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => array_keys($tasks), 'itemtype' => $type, 'items_id' => $itemId]]) as $r) {
                $already[(int) $r['projecttasks_id']] = true;
            }
        }
        $count = 0;
        NotificationsMenu::$quiet = true;
        try {
            foreach ($tasks as $taskId => $t) {
                if (isset($parents[$taskId]) || isset($already[$taskId])) {
                    continue;
                }
                if ($openOnly && ((int) $t['percent_done'] >= 100 || !empty($closed[(int) $t['projectstates_id']]))) {
                    continue;
                }
                if ((new \ProjectTaskTeam())->add(['projecttasks_id' => $taskId, 'itemtype' => $type, 'items_id' => $itemId, '_disablenotif' => true])) {
                    $count++;
                }
            }
        } finally {
            NotificationsMenu::$quiet = false;
        }
        if ($count > 0) {
            NotificationsMenu::tasksAdded($projectId, $type, $itemId, $count);
        }
        return $count;
    }

    private static function taskCount(int $projectId, string $type, int $itemId): int
    {
        global $DB;
        $row = $DB->request([
            'COUNT'      => 'c',
            'FROM'       => 'glpi_projecttaskteams AS tt',
            'INNER JOIN' => ['glpi_projecttasks AS t' => ['ON' => ['tt' => 'projecttasks_id', 't' => 'id']]],
            'WHERE'      => ['t.projects_id' => $projectId, 't.is_deleted' => 0, 'tt.itemtype' => $type, 'tt.items_id' => $itemId],
        ])->current();
        return (int) ($row['c'] ?? 0);
    }

    private static function name(string $type, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        if ($type === 'User') {
            $user = new User();
            if (!$user->getFromDB($id)) {
                return '';
            }
            $name = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
            $name = $name !== '' ? $name : (string) $user->fields['name'];
            // "Diego Pessoa - Ativa Locacao" -> "Diego Pessoa"
            return trim((string) preg_replace('/\s+-\s+.*$|\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu', '', $name)) ?: $name;
        }
        return class_exists($type) ? (string) $type::getFriendlyNameById($id) : '';
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
        return mb_strtoupper($first . $last) ?: '?';
    }
}
