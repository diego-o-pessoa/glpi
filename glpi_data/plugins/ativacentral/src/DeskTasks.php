<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Project;
use ProjectTask;
use Session;

/**
 * Tarefa de projeto no programa Ativa Atendimento: dados da tela e acoes
 * (iniciar, voltar, finalizar, aprovar/reprovar, atualizacoes e anexos), com as
 * mesmas regras da tela da tarefa e do Self-Service.
 */
final class DeskTasks
{
    /** @return array{0: ProjectTask, 1: Project}|null */
    public static function load(int $id): ?array
    {
        $task = new ProjectTask();
        $project = new Project();
        if ($id <= 0 || !$task->getFromDB($id) || !$task->can($id, READ) || !$project->getFromDB((int) $task->fields['projects_id'])) {
            return null;
        }
        return [$task, $project];
    }

    public static function data(ProjectTask $task, Project $project): array
    {
        global $DB;
        $id = (int) $task->getID();
        $f = $task->fields;
        $uid = (int) Session::getLoginUserID();
        $status = TaskForm::statusOf($task);
        $children = countElementsInTable('glpi_projecttasks', ['projecttasks_id' => $id, 'is_deleted' => 0]) > 0;
        $closing = ProjectClosure::isClosingTask($id);
        $canEdit = $task->can($id, UPDATE);
        $team = [];
        foreach ($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => $id]]) as $m) {
            $name = $m['itemtype'] === 'User' ? TaskApproval::userName((int) $m['items_id'])
                : (string) \Dropdown::getDropdownName(getTableForItemType((string) $m['itemtype']), (int) $m['items_id']);
            if ($name !== '' && $name !== '&nbsp;') {
                $team[] = $name;
            }
        }
        $parent = '';
        if ((int) $f['projecttasks_id'] > 0) {
            $p = new ProjectTask();
            if ($p->getFromDB((int) $f['projecttasks_id'])) {
                $parent = (string) $p->fields['name'];
            }
        }
        $date = static fn ($v) => !empty($v) && !str_starts_with((string) $v, '0000') ? date('d/m/Y', strtotime((string) $v)) : '';
        $end = substr((string) ($f['plan_end_date'] ?? ''), 0, 10);
        $due = $end !== '' && !in_array($status, ['done'], true) ? ($end < date('Y-m-d') ? 'late' : ($end <= date('Y-m-d', strtotime('+2 days')) ? 'soon' : '')) : '';
        $labels = ['todo' => 'Não iniciada', 'running' => 'Em andamento', 'approval' => 'Aguardando aprovação', 'done' => 'Concluída'];
        $docs = [];
        foreach (DocumentsPanel::data($task)['docs'] ?? [] as $d) {
            $docs[] = ['link_id' => (int) $d['link_id'], 'name' => (string) $d['name'], 'size' => (string) $d['size'], 'date' => (string) $d['date'], 'author' => (string) $d['author'], 'url' => (string) $d['download']];
        }
        $notes = [];
        foreach (TaskForm::notes($id) as $n) {
            $notes[] = ['author' => (string) $n['author'], 'initials' => (string) $n['initials'], 'date' => (string) $n['date'],
                'text' => trim(html_entity_decode(strip_tags(str_replace('<br />', '', (string) $n['html'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
        }
        $card = TaskApproval::card($id);
        $canApprove = $status === 'approval' && TaskApproval::canApprove($project, $uid, $task);
        return [
            'id'          => $id,
            'name'        => (string) $f['name'],
            'project_id'  => (int) $project->getID(),
            'project_number' => Desk::projectNumber((int) $project->getID()),
            'project'     => (string) $project->fields['name'],
            'phase'       => $parent,
            'status'      => $status,
            'status_label' => $labels[$status] ?? $status,
            'is_phase'    => $children,
            'start'       => $date($f['plan_start_date']),
            'end'         => $date($f['plan_end_date']),
            'real_start'  => $date($f['real_start_date']),
            'real_end'    => $date($f['real_end_date']),
            'due'         => $due,
            'team'        => $team,
            'content'     => trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", html_entity_decode((string) $f['content']))))),
            'notes'       => $notes,
            'docs'        => $docs,
            'approval'    => $card === null ? null : ['state' => $card['state'], 'label' => $card['label'], 'by' => $card['by'], 'at' => $card['at'], 'reason' => $card['reason']],
            // Botoes
            'can_edit'    => $canEdit,
            'can_start'   => $canEdit && !$children && $status === 'todo',
            'can_stop'    => $canEdit && !$children && $status === 'running',
            'can_finish'  => $canEdit && !$children && !$closing && in_array($status, ['todo', 'running'], true),
            'can_resubmit' => $canEdit && $card !== null && $card['state'] === 'rejected' && TaskForm::canResubmit($task, $project),
            'can_approve' => $canApprove,
            'can_note'    => $canEdit,
            'can_attach'  => $canEdit && \Document::canCreate(),
            'closing'     => $closing,
            'url'         => self::abs(TaskForm::editUrl($id)),
        ];
    }

    /** Acao vinda do programa. Retorna a mensagem; erro = InvalidArgumentException. */
    public static function act(ProjectTask $task, Project $project, array $post, array $files): string
    {
        $id = (int) $task->getID();
        $uid = (int) Session::getLoginUserID();
        $action = (string) ($post['task_action'] ?? '');
        if (in_array($action, ['approve', 'reject'], true)) {
            if ($action === 'approve') {
                TaskApproval::approve($task, $project, $uid);
                $msg = 'Tarefa aprovada e concluída.';
            } else {
                TaskApproval::reject($task, $project, $uid, (string) ($post['reason'] ?? ''));
                $msg = 'Tarefa reprovada: voltou para "Em andamento".';
            }
            self::recalc($project);
            return $msg;
        }
        if (!$task->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Sem permissão para alterar esta tarefa.');
        }
        switch ($action) {
            case 'note':
                TaskForm::addNote($task, (string) ($post['content'] ?? ''));
                return 'Atualização registrada.';
            case 'upload':
                return DocumentsPanel::handle(['itemtype' => 'ProjectTask', 'items_id' => $id, 'doc_action' => 'upload'], $files);
            case 'unlink':
                return DocumentsPanel::handle(['itemtype' => 'ProjectTask', 'items_id' => $id, 'doc_action' => 'unlink', 'link_id' => (int) ($post['link_id'] ?? 0)], []);
            case 'resubmit':
                if (!TaskForm::canResubmit($task, $project)) {
                    throw new \InvalidArgumentException('Só quem fez a tarefa pede a aprovação de novo.');
                }
                $done = TaskApproval::finish($task, $project, $uid);
                self::recalc($project);
                return $done ? 'Tarefa concluída.' : 'Aprovação pedida de novo.';
            case 'start':
            case 'todo':
            case 'finish':
                return self::setStatus($task, $project, $action === 'start' ? 'running' : ($action === 'todo' ? 'todo' : 'done'));
        }
        throw new \InvalidArgumentException('Ação inválida.');
    }

    /** Mesmas regras do Self-Service (project_task_action.php, set_status). */
    private static function setStatus(ProjectTask $task, Project $project, string $status): string
    {
        $id = (int) $task->getID();
        $uid = (int) Session::getLoginUserID();
        if (countElementsInTable('glpi_projecttasks', ['projecttasks_id' => $id, 'is_deleted' => 0]) > 0) {
            throw new \InvalidArgumentException('O andamento desta fase é calculado pelas tarefas dela.');
        }
        if ($status === 'done') {
            if (ProjectClosure::isClosingTask($id)) {
                throw new \InvalidArgumentException('Esta tarefa é concluída quando o solicitante avalia o projeto e o gerente o encerra.');
            }
            if (TaskApproval::isPending($task)) {
                throw new \InvalidArgumentException('Esta tarefa já está aguardando a aprovação do gestor.');
            }
            $finished = TaskApproval::finish($task, $project, $uid);
            self::recalc($project);
            return $finished ? 'Tarefa concluída!' : 'Tarefa finalizada! Ela fica aguardando a aprovação.';
        }
        // Mesmo estado que o Self-Service usa em cada botao
        $state = function_exists('painel_state_for_kind') ? (int) (painel_state_for_kind($status) ?? -1) : -1;
        if ($state < 0 && $status === 'running') {
            $state = TaskApproval::stateFor('running');
        }
        if ($state < 0 && $status === 'todo') {
            // Nao iniciada: estado sem "andamento" e sem fim (ou nenhum)
            $state = 0;
            global $DB;
            foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'ORDER' => 'id ASC']) as $row) {
                $name = mb_strtolower((string) $row['name']);
                if ((int) $row['is_finished'] === 0 && preg_match('/execu|andamento|progress|cancel|aprova|aguard/u', $name) !== 1) {
                    $state = (int) $row['id'];
                    break;
                }
            }
        }
        if ($status === 'running' && $state <= 0) {
            throw new \InvalidArgumentException('O status "Em andamento" não está cadastrado nos estados de projeto do GLPI.');
        }
        $fields = ['id' => $id, 'projectstates_id' => $state, 'percent_done' => 0];
        if ($status === 'running' && empty($task->fields['real_start_date'])) {
            $fields['real_start_date'] = date('Y-m-d H:i:s');
        }
        if (TaskApproval::isPending($task)) {
            $fields['real_end_date'] = 'NULL';
        }
        if (!$task->update($fields)) {
            throw new \InvalidArgumentException('Não foi possível salvar o status.');
        }
        self::recalc($project);
        return $status === 'running' ? trim('Tarefa iniciada. ' . ProjectClosure::$notice) : 'Tarefa voltou para "Não iniciada".';
    }

    private static function recalc(Project $project): void
    {
        if (function_exists('painel_project_recalc')) {
            try {
                painel_project_recalc((int) $project->getID());
            } catch (\Throwable $e) {
                // o andamento se acerta na proxima alteracao
            }
        }
    }

    private static function abs(string $url): string
    {
        global $CFG_GLPI;
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $root = (string) ($CFG_GLPI['root_doc'] ?? '');
        if ($root !== '' && str_starts_with($url, $root)) {
            $url = substr($url, strlen($root));
        }
        return $base . $url;
    }
}
