<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Group;
use Html;
use Project;
use ProjectTask;
use ProjectTaskTeam;
use ProjectTaskType;
use Session;
use User;

/**
 * Tela simplificada de tarefa do projeto (Etapa 4): criar e editar.
 * Estado e percentual sao automaticos (botoes de status na edicao);
 * datas sem hora; equipe a partir da equipe do projeto.
 */
final class TaskForm
{
    public const STATUSES = [
        'todo'    => ['Não iniciada', 'ti-circle'],
        'running' => ['Em andamento', 'ti-circle-half-2'],
        'done'    => ['Concluída', 'ti-circle-check'],
    ];

    /** Aviso do ultimo save (ex.: "enviada para aprovacao"). */
    public static string $notice = '';

    public static function newUrl(int $projectId): string
    {
        return Shell::url('/front/task.form.php?projects_id=' . $projectId);
    }

    public static function editUrl(int $taskId): string
    {
        return Shell::url('/front/task.form.php?id=' . $taskId);
    }

    /** @return array<string, mixed> dados do template */
    public static function viewData(Project $project, ?ProjectTask $task, array $old = [], string $error = ''): array
    {
        $projectId = (int) $project->getID();
        $f = $task?->fields ?? [];
        $value = static fn (string $key, mixed $default) => $old[$key] ?? $default;
        $parent = (int) $value('projecttasks_id', $f['projecttasks_id'] ?? 0);
        $selected = self::currentTeam($task, $old);
        $phases = self::phases($projectId, $task !== null ? (int) $task->getID() : 0);

        // Pessoas e grupos da equipe do projeto (mais os que ja estao na tarefa).
        $team = self::projectTeam($project);
        foreach ($selected as $key => $member) {
            $team[$key] ??= $member;
        }
        foreach ($team as $key => &$member) {
            $member['checked'] = isset($selected[$key]);
        }
        unset($member);

        $data = [
            'is_new'       => $task === null,
            'task_id'      => $task !== null ? (int) $task->getID() : 0,
            'project_id'   => $projectId,
            'project_name' => (string) $project->fields['name'],
            'error'        => $error,
            'action'       => $task === null ? self::newUrl($projectId) : self::editUrl((int) $task->getID()),
            'back'         => ProjectPage::url($projectId, 'tasks'),
            'csrf'         => Session::getNewCSRFToken(),
            'name'         => (string) $value('name', $f['name'] ?? ''),
            'kind'         => (string) $value('task_kind', $task === null || $parent > 0 || !self::isPhase($task) ? 'task' : 'phase'),
            // Nova tarefa: se o projeto tem uma unica principal, ja vem dentro dela.
            'parent'       => $task === null && !isset($old['projecttasks_id']) && count($phases) === 1 ? (int) array_key_first($phases) : $parent,
            'phases'       => $phases,
            'start'        => (string) $value('plan_start_date', self::dateOnly((string) ($f['plan_start_date'] ?? ''))),
            'end'          => (string) $value('plan_end_date', self::dateOnly((string) ($f['plan_end_date'] ?? ''))),
            'status'       => (string) $value('status', $task !== null ? self::statusOf($task) : 'todo'),
            'approval'     => $task !== null ? TaskApproval::info($task) : ['pending' => false],
            'approval_card' => $task !== null ? TaskApproval::card((int) $task->getID()) : null,
            'notes'        => $task !== null ? self::notes((int) $task->getID()) : [],
            // Anexos da tarefa (mesmo painel da aba Documentos de qualquer item).
            'docs_panel'   => $task !== null ? DocumentsPanel::data($task) : null,
            'can_approve'  => $task !== null && TaskApproval::canApprove($project, (int) Session::getLoginUserID(), $task),
            'can_resubmit' => $task !== null && self::canResubmit($task, $project),
            'approvers'    => implode(', ', array_filter(array_map([TaskApproval::class, 'userName'], $task !== null ? TaskApproval::approversForTask($task, $project) : TaskApproval::approvers($project)))),
            // Tipo (Tarefa, Validacao, Marco; a Fase e automatica na principal) e aprovador da tarefa
            'type_key'     => (string) $value('task_type', $task !== null ? TaskTypes::keyForId((int) ($f['projecttasktypes_id'] ?? 0)) : 'task'),
            'type_options' => TaskTypes::options(),
            'approver_id'  => $approverId = (int) $value('approver_id', $task !== null ? TaskTypes::approver((int) $task->getID()) : 0),
            'approver_name' => $approverId > 0 ? TaskApproval::userName($approverId) : '',
            'can_set_approver' => $task === null || TaskTypes::isOwner($task, (int) Session::getLoginUserID()),
            'owner_name'   => $task !== null ? TaskApproval::userName((int) ($f['users_id'] ?? 0)) : '',
            'approver_html' => User::dropdown([
                'name' => 'approver_id', 'value' => $approverId, 'right' => 'all',
                'used' => PeoplePicker::hidden(), 'display' => false, 'width' => '100%', 'rand' => 'acappr',
            ]),
            'statuses'     => self::STATUSES,
            'team'         => array_values($team),
            'template_id'  => (int) $value('projecttasktemplates_id', $f['projecttasktemplates_id'] ?? 0),
            'templates'    => $task === null ? TaskTemplates::all() : [],
            'templates_url' => TaskTemplates::canManage() ? TaskTemplates::url() : '',
            // Etapa de encerramento (Finalizacao > Aceite e encerramento) nao pode ser excluida.
            'can_delete'   => $task !== null && $task->can((int) $task->getID(), DELETE) && !ProjectClosure::isStageTask((int) $task->getID()),
            'closing_task' => $task !== null && ProjectClosure::isClosingTask((int) $task->getID()),
            'css_url'      => Shell::assetUrl('css/app.css'),
            'users_html'   => User::dropdown([
                'name' => 'extra_users[]', 'value' => [], 'multiple' => true, 'right' => 'all',
                'used' => PeoplePicker::hidden(),
                'display' => false, 'width' => '100%',
            ]),
            'groups_html'  => Group::dropdown([
                'name' => 'extra_groups[]', 'values' => [], 'multiple' => true,
                'display' => false, 'width' => '100%',
            ]),
            'content_html' => Html::textarea([
                'name' => 'content', 'value' => (string) $value('content', $f['content'] ?? ''),
                'enable_richtext' => true, 'enable_images' => false, 'rows' => $task === null ? 5 : 9, 'display' => false,
                'editor_id' => 'ac_task_content',
            ]),
        ];
        return $data;
    }

    /**
     * Cria ou atualiza a tarefa e a equipe dela.
     *
     * @throws \InvalidArgumentException
     */
    public static function save(Project $project, ?ProjectTask $task, array $input): int
    {
        $projectId = (int) $project->getID();
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Dê um nome à tarefa.');
        }
        $start = self::validDate((string) ($input['plan_start_date'] ?? ''));
        $end = self::validDate((string) ($input['plan_end_date'] ?? ''));
        if ($start !== null && $end !== null && $end < $start) {
            throw new \InvalidArgumentException('A data de fim não pode ser antes da data de início.');
        }

        $parent = 0;
        if (($input['task_kind'] ?? 'task') === 'task') {
            $parent = (int) ($input['projecttasks_id'] ?? 0);
            // 0 = tarefa solta no projeto (sem fase).
            if ($parent > 0 && !isset(self::phases($projectId, $task !== null ? (int) $task->getID() : 0)[$parent])) {
                throw new \InvalidArgumentException('A fase escolhida não existe mais neste projeto.');
            }
        }

        // Aviso nativo "usuario ocupado" e confuso: troca pelo nosso no fim.
        $warningsBefore = count($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING] ?? []);

        $current = $task === null ? 'todo' : self::statusOf($task);
        $status = $task === null ? 'todo' : (string) ($input['status'] ?? $current);
        if (!isset(self::STATUSES[$status])) {
            $status = $current === 'approval' ? 'approval' : 'todo';
        }
        // Ja aguardando aprovacao e marcada de novo como concluida: nada muda.
        if ($current === 'approval' && $status === 'done') {
            $status = 'approval';
        }
        // Encerrar tarefa comum passa pela aprovacao do gestor (TaskApproval).
        $needsApproval = $task !== null && $status === 'done' && $current !== 'done' && !self::hasChildren((int) $task->getID());
        // Tarefa de aceite do projeto: so conclui pela avaliacao do solicitante.
        if ($needsApproval) {
            ProjectClosure::guardFinish($task);
        }
        self::$notice = '';
        $typeKey = ($input['task_kind'] ?? 'task') === 'phase' ? 'phase' : (isset(TaskTypes::CHOICES[(string) ($input['task_type'] ?? '')]) ? (string) $input['task_type'] : 'task');
        $newApprover = TaskTypes::allowsApprover($typeKey) && array_key_exists('approver_id', $input) ? max(0, (int) $input['approver_id']) : null;
        if ($needsApproval && $typeKey === 'validation' && ($newApprover ?? TaskTypes::approver((int) $task->getID())) <= 0) {
            throw new \InvalidArgumentException('Esta tarefa é de Validação: defina o aprovador (em Equipe da tarefa) antes de encerrar.');
        }

        $fields = [
            'name'                    => $name,
            'projects_id'             => $projectId,
            'projecttasks_id'         => $parent,
            // Principal sempre fica com o tipo "Fase": e o que a identifica como
            // principal mesmo antes de ter tarefas dentro (outro tipo a fazia
            // voltar a ser tarefa comum).
            'projecttasktypes_id'     => ($input['task_kind'] ?? 'task') === 'phase'
                ? TaskTypes::id('phase')
                : TaskTypes::choiceId((string) ($input['task_type'] ?? (isset($input['projecttasktypes_id']) ? TaskTypes::keyForId((int) $input['projecttasktypes_id']) : 'task'))),
            'content'                 => (string) ($input['content'] ?? ''),
            'plan_start_date'         => $start !== null ? $start . ' 00:00:00' : 'NULL',
            'plan_end_date'           => $end !== null ? $end . ' 00:00:00' : 'NULL',
            'is_milestone'            => 0,
        ];
        $stateId = self::stateFor($status);
        if (!$needsApproval && $status !== 'approval' && ($task === null || $status !== $current)) {
            $fields['projectstates_id'] = $stateId;
            // Saiu da aprovacao sem ser concluida: a data de fim volta a ficar vazia.
            if ($current === 'approval') {
                $fields['real_end_date'] = 'NULL';
            }
            // So tarefas sem subtarefas: a fase e calculada pelas tarefas dela.
            if ($task === null || !self::hasChildren((int) $task->getID())) {
                $fields['percent_done'] = $status === 'done' ? 100 : 0;
            }
        }

        if ($task === null) {
            $templateId = (int) ($input['projecttasktemplates_id'] ?? 0);
            if ($templateId > 0) {
                $fields['projecttasktemplates_id'] = $templateId;
            }
            $fields['entities_id'] = (int) $project->fields['entities_id'];
            $fields['is_recursive'] = (int) $project->fields['is_recursive'];
            $fields['users_id'] = (int) Session::getLoginUserID();
            if ($start === null) {
                unset($fields['plan_start_date']);
            }
            if ($end === null) {
                unset($fields['plan_end_date']);
            }
            $task = new ProjectTask();
            $id = (int) $task->add($fields);
            if ($id <= 0) {
                throw new \InvalidArgumentException('Não foi possível criar a tarefa. Confira os campos e tente de novo.');
            }
            // Criada a mao: aparece no topo da principal (as do modelo seguem a ordem dele).
            $task->getFromDB($id);
        } else {
            $id = (int) $task->getID();
            if (!$task->update(['id' => $id] + $fields)) {
                throw new \InvalidArgumentException('Não foi possível salvar a tarefa.');
            }
        }

        self::saveTeam($id, $input);
        // Aprovador da tarefa (Validacao/Marco): so o dono muda; quem nao e dono nao manda o campo
        if ($newApprover !== null) {
            $task->getFromDB($id);
            if (TaskTypes::isOwner($task, (int) Session::getLoginUserID())) {
                TaskTypes::setApprover($task, $newApprover, (int) Session::getLoginUserID());
            }
        }
        self::replaceBusyWarnings($id, $warningsBefore);
        if ($needsApproval) {
            $task->getFromDB($id);
            $done = TaskApproval::finish($task, $project, (int) Session::getLoginUserID());
            $who = TaskTypes::approverFor($task) > 0 ? TaskApproval::userName(TaskTypes::approverFor($task)) . ' (aprovador da tarefa)' : 'do gestor';
            self::$notice = $done ? 'Tarefa concluída.' : 'Tarefa encerrada e enviada para aprovação ' . (str_starts_with($who, 'do ') ? $who : 'de ' . $who) . '. Ela fica "Aguardando aprovação" até ser aprovada.';
        }
        return $id;
    }

    /** Fases do projeto: tarefas de primeiro nivel (menos a propria tarefa). */
    public static function phases(int $projectId, int $exceptId = 0): array
    {
        global $DB;
        $phases = [];
        $phaseType = TaskTemplates::phaseTypeId(false);
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'projecttasktypes_id'],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['projects_id' => $projectId, 'projecttasks_id' => 0, 'is_deleted' => 0, 'is_template' => 0],
            'ORDER'  => ['id ASC'],
        ]) as $row) {
            $id = (int) $row['id'];
            // Fase = tipo "Fase" ou ja tem subtarefas (tarefa solta nao entra).
            $isPhase = ($phaseType > 0 && (int) $row['projecttasktypes_id'] === $phaseType) || self::hasChildren($id);
            if ($id !== $exceptId && $isPhase) {
                $phases[$id] = (string) $row['name'];
            }
        }
        return $phases;
    }

    /** @return array<string, array{type: string, id: int, name: string, initials: string}> */
    private static function projectTeam(Project $project): array
    {
        global $DB;
        $team = [];
        $add = static function (string $type, int $id) use (&$team): void {
            if ($id > 0 && !isset($team[$type . ':' . $id])) {
                $team[$type . ':' . $id] = self::member($type, $id);
            }
        };
        $add('User', (int) $project->fields['users_id']);
        $add('Group', (int) $project->fields['groups_id']);
        foreach ($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_projectteams',
            'WHERE'  => ['projects_id' => (int) $project->getID(), 'itemtype' => ['User', 'Group']],
        ]) as $row) {
            $add((string) $row['itemtype'], (int) $row['items_id']);
        }
        return array_filter($team, static fn (array $m): bool => $m['name'] !== '');
    }

    /** Membros marcados: do POST (quando volta com erro) ou da tarefa. */
    private static function currentTeam(?ProjectTask $task, array $old): array
    {
        global $DB;
        $selected = [];
        if ($old !== []) {
            foreach ((array) ($old['team'] ?? []) as $key) {
                [$type, $id] = array_pad(explode(':', (string) $key), 2, 0);
                if (in_array($type, ['User', 'Group'], true) && (int) $id > 0) {
                    $selected[$type . ':' . (int) $id] = self::member($type, (int) $id);
                }
            }
            return $selected;
        }
        if ($task === null) {
            return [];
        }
        foreach ($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_projecttaskteams',
            'WHERE'  => ['projecttasks_id' => (int) $task->getID(), 'itemtype' => ['User', 'Group']],
        ]) as $row) {
            $selected[$row['itemtype'] . ':' . (int) $row['items_id']] = self::member((string) $row['itemtype'], (int) $row['items_id']);
        }
        return $selected;
    }

    /** Sincroniza a equipe da tarefa: marcados + adicionados - desmarcados. */
    private static function saveTeam(int $taskId, array $input): void
    {
        global $DB;
        $wanted = [];
        foreach ((array) ($input['team'] ?? []) as $key) {
            [$type, $id] = array_pad(explode(':', (string) $key), 2, 0);
            if (in_array($type, ['User', 'Group'], true) && (int) $id > 0) {
                $wanted[$type . ':' . (int) $id] = [$type, (int) $id];
            }
        }
        foreach (['User' => 'extra_users', 'Group' => 'extra_groups'] as $type => $field) {
            foreach ((array) ($input[$field] ?? []) as $id) {
                if ((int) $id > 0) {
                    $wanted[$type . ':' . (int) $id] = [$type, (int) $id];
                }
            }
        }

        $link = new ProjectTaskTeam();
        foreach ($DB->request([
            'SELECT' => ['id', 'itemtype', 'items_id'],
            'FROM'   => 'glpi_projecttaskteams',
            'WHERE'  => ['projecttasks_id' => $taskId, 'itemtype' => ['User', 'Group']],
        ]) as $row) {
            $key = $row['itemtype'] . ':' . (int) $row['items_id'];
            if (isset($wanted[$key])) {
                unset($wanted[$key]);
            } else {
                $link->delete(['id' => (int) $row['id']]);
            }
        }
        foreach ($wanted as [$type, $id]) {
            $link->add(['projecttasks_id' => $taskId, 'itemtype' => $type, 'items_id' => $id]);
        }
    }

    /**
     * Troca os avisos nativos "O usuario X esta ocupado..." (texto corrido,
     * horas sem sentido e que listam ate a tarefa principal do proprio
     * projeto) por um resumo: por pessoa, as outras tarefas no mesmo periodo.
     */
    private static function replaceBusyWarnings(int $taskId, int $warningsBefore): void
    {
        global $DB;

        // So mexe se ja existir: a referencia (&) criaria um aviso vazio na tela.
        if (isset($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING]) && is_array($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING])) {
            $list = &$_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING];
            foreach (array_keys($list) as $i) {
                if ($i >= $warningsBefore && str_contains((string) $list[$i], 'user.form.php')) {
                    unset($list[$i]);
                }
            }
            $list = array_values($list);
            unset($list);
            if ($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING] === []) {
                unset($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING]);
            }
        }

        $task = new ProjectTask();
        if (!$task->getFromDB($taskId) || empty($task->fields['plan_start_date']) || empty($task->fields['plan_end_date'])) {
            return;
        }
        $start = substr((string) $task->fields['plan_start_date'], 0, 10);
        $end = substr((string) $task->fields['plan_end_date'], 0, 10);

        // Pessoas da tarefa (diretas e de grupos).
        $users = [];
        foreach ($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => $taskId]]) as $row) {
            if ($row['itemtype'] === 'User') {
                $users[(int) $row['items_id']] = true;
            } elseif ($row['itemtype'] === 'Group') {
                foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['groups_id' => (int) $row['items_id']]]) as $gu) {
                    $users[(int) $gu['users_id']] = true;
                }
            }
        }
        if ($users === []) {
            return;
        }

        $closed = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $st) {
            if ((int) $st['is_finished'] === 1 || str_contains(mb_strtolower((string) $st['name']), 'cancel')) {
                $closed[] = (int) $st['id'];
            }
        }

        $lines = [];
        foreach (array_keys($users) as $userId) {
            $groups = array_map(static fn ($r) => (int) $r['groups_id'], iterator_to_array($DB->request(['SELECT' => ['groups_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $userId]])));
            $memberOf = [['glpi_projecttaskteams.itemtype' => 'User', 'glpi_projecttaskteams.items_id' => $userId]];
            if ($groups !== []) {
                $memberOf[] = ['glpi_projecttaskteams.itemtype' => 'Group', 'glpi_projecttaskteams.items_id' => $groups];
            }
            $where = [
                'glpi_projecttasks.id'              => ['<>', $taskId],
                'glpi_projecttasks.is_deleted'      => 0,
                'glpi_projecttasks.is_template'     => 0,
                'glpi_projecttasks.plan_start_date' => ['<=', $end . ' 23:59:59'],
                'glpi_projecttasks.plan_end_date'   => ['>=', $start . ' 00:00:00'],
                // Tarefa principal (tem subtarefas) nao conta: ela so agrupa.
                'NOT' => ['glpi_projecttasks.id' => new \QuerySubQuery([
                    'SELECT' => 'projecttasks_id', 'DISTINCT' => true, 'FROM' => 'glpi_projecttasks',
                    'WHERE'  => ['is_deleted' => 0, 'projecttasks_id' => ['>', 0]],
                ])],
                'OR' => $memberOf,
            ];
            if ($closed !== []) {
                $where[] = ['NOT' => ['glpi_projecttasks.projectstates_id' => $closed]];
            }
            $tasks = [];
            foreach ($DB->request([
                'SELECT'    => ['glpi_projecttasks.id', 'glpi_projecttasks.name', 'glpi_projecttasks.plan_start_date', 'glpi_projecttasks.plan_end_date', 'glpi_projects.name AS project'],
                'DISTINCT'  => true,
                'FROM'      => 'glpi_projecttasks',
                'INNER JOIN' => [
                    'glpi_projecttaskteams' => ['ON' => ['glpi_projecttaskteams' => 'projecttasks_id', 'glpi_projecttasks' => 'id']],
                    'glpi_projects'         => ['ON' => ['glpi_projects' => 'id', 'glpi_projecttasks' => 'projects_id']],
                ],
                'WHERE'     => $where,
                'ORDER'     => 'glpi_projecttasks.plan_start_date ASC',
            ]) as $row) {
                $tasks[(int) $row['id']] = sprintf(
                    '<li><a href="%s">%s</a> <span style="opacity:.7">· %s · %s a %s</span></li>',
                    htmlescape(self::editUrl((int) $row['id'])),
                    htmlescape((string) $row['name']),
                    htmlescape((string) $row['project']),
                    date('d/m', strtotime((string) $row['plan_start_date'])),
                    date('d/m', strtotime((string) $row['plan_end_date']))
                );
            }
            if ($tasks === []) {
                continue;
            }
            $member = self::member('User', $userId);
            $shown = array_slice($tasks, 0, 3);
            $more = count($tasks) - count($shown);
            $lines[] = '<b>' . htmlescape($member['name']) . '</b> — '
                . count($tasks) . (count($tasks) === 1 ? ' outra tarefa' : ' outras tarefas')
                . '<ul style="margin:4px 0 10px;padding-left:18px">' . implode('', $shown)
                . ($more > 0 ? '<li style="opacity:.7">e mais ' . $more . '</li>' : '') . '</ul>';
        }
        if ($lines !== []) {
            Session::addMessageAfterRedirect(
                '<b>Agenda cheia de ' . date('d/m', strtotime($start)) . ' a ' . date('d/m', strtotime($end)) . '</b><br>'
                . '<span style="opacity:.8">A tarefa foi salva. Só um aviso: estas pessoas já têm tarefas nesse período.</span><br><br>'
                . implode('', $lines),
                false,
                WARNING
            );
        }
    }

    /** @return array{type: string, id: int, key: string, name: string, initials: string} */
    private static function member(string $type, int $id): array
    {
        $name = '';
        if ($type === 'User') {
            $user = new User();
            if ($user->getFromDB($id)) {
                $name = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
                $name = $name !== '' ? $name : (string) $user->fields['name'];
                $name = trim((string) preg_replace('/\s+-\s+.*$|\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu', '', $name)) ?: $name;
            }
        } else {
            $name = (string) Group::getFriendlyNameById($id);
        }
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $initials = mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));
        return ['type' => $type, 'id' => $id, 'key' => $type . ':' . $id, 'name' => $name, 'initials' => $initials ?: '?'];
    }

    /**
     * Atualizacoes da tarefa (as mesmas que o usuario escreve no Self-Service), mais novas primeiro.
     *
     * @return list<array{author: string, initials: string, date: string, html: string, tone: string}>
     */
    /**
     * Pedir a aprovacao de novo e de quem fez a tarefa (quem pediu antes ou
     * alguem da equipe da tarefa), nunca de quem aprova/reprovou.
     */
    public static function canResubmit(ProjectTask $task, Project $project): bool
    {
        global $DB;
        $uid = (int) Session::getLoginUserID();
        if ($uid <= 0 || TaskApproval::canApprove($project, $uid, $task)) {
            return false;
        }
        $last = $DB->request(['FROM' => 'glpi_plugin_ativacentral_taskapprovals', 'WHERE' => ['projecttasks_id' => (int) $task->getID()], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
        if (!$last || (int) $last['decided_by'] === $uid) {
            return false;
        }
        if ((int) $last['requested_by'] === $uid) {
            return true;
        }
        return countElementsInTable('glpi_projecttaskteams', ['projecttasks_id' => (int) $task->getID(), 'itemtype' => 'User', 'items_id' => $uid]) > 0;
    }

    public static function notes(int $taskId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => 'glpi_notepads', 'WHERE' => ['itemtype' => 'ProjectTask', 'items_id' => $taskId], 'ORDER' => ['date_creation ASC', 'id ASC'], 'LIMIT' => 100]) as $n) {
            $author = TaskApproval::userName((int) $n['users_id']);
            $text = trim((string) $n['content']);
            $plain = trim(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            // Recados de aprovacao/reprovacao ficam so no card Aprovacao
            if (preg_match('/^(Reprovad|Aprovad)[ao] por /iu', $plain) === 1) {
                continue;
            }
            $tone = '';
            $words = preg_split('/\s+/u', $author !== '' ? $author : '?') ?: ['?'];
            $out[] = [
                'author'   => $author !== '' ? $author : 'Sistema',
                'initials' => mb_strtoupper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr((string) end($words), 0, 1) : '')),
                'date'     => $n['date_creation'] ? date('d/m/Y H:i', strtotime((string) $n['date_creation'])) : '',
                'html'     => nl2br(htmlspecialchars($plain, ENT_QUOTES, 'UTF-8')),
                'tone'     => $tone,
            ];
        }
        return $out;
    }

    /** Nova atualizacao escrita na tela da tarefa (Super-Admin). */
    public static function addNote(ProjectTask $task, string $content): void
    {
        $content = trim(strip_tags($content));
        if (mb_strlen($content) < 2) {
            throw new \InvalidArgumentException('Escreva a atualização antes de enviar.');
        }
        if (!(new \Notepad())->add(['itemtype' => 'ProjectTask', 'items_id' => (int) $task->getID(), 'content' => $content])) {
            throw new \InvalidArgumentException('Não foi possível registrar a atualização.');
        }
    }

    public static function isDone(ProjectTask $task): bool
    {
        return self::statusOf($task) === 'done';
    }

    public static function statusOf(ProjectTask $task): string
    {
        global $DB;
        $state = (int) $task->fields['projectstates_id'];
        if ($state <= 0) {
            return 'todo';
        }
        if (TaskApproval::isPending($task)) {
            return 'approval';
        }
        $row = $DB->request(['SELECT' => ['name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'WHERE' => ['id' => $state]])->current();
        $name = mb_strtolower((string) ($row['name'] ?? ''));
        if ((int) ($row['is_finished'] ?? 0) === 1) {
            return 'done';
        }
        return preg_match('/execu|andamento|progress/u', $name) === 1 ? 'running' : 'todo';
    }

    /** Estado do GLPI para cada botao (Backlog / Em Execucao / Concluido). */
    private static function stateFor(string $status): int
    {
        global $DB;
        $fallback = 0;
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'ORDER' => 'id ASC']) as $row) {
            $name = mb_strtolower((string) $row['name']);
            $finished = (int) $row['is_finished'] === 1;
            if (str_contains($name, 'cancel')) {
                continue;
            }
            $match = match ($status) {
                'done'    => $finished,
                'running' => !$finished && preg_match('/execu|andamento|progress/u', $name) === 1,
                default   => !$finished && preg_match('/backlog|planej|n[aã]o inici|novo/u', $name) === 1,
            };
            if ($match) {
                if ($status !== 'done' || preg_match('/conclu|finaliz/u', $name) === 1) {
                    return (int) $row['id'];
                }
                $fallback = $fallback ?: (int) $row['id'];
            }
        }
        return $fallback;
    }

    /** Fase = tem subtarefas ou o tipo e "Fase" (tarefa solta nao e fase). */
    private static function isPhase(ProjectTask $task): bool
    {
        $phaseType = TaskTemplates::phaseTypeId(false);
        return self::hasChildren((int) $task->getID())
            || ($phaseType > 0 && (int) $task->fields['projecttasktypes_id'] === $phaseType);
    }

    /** Tarefa comum nao pode ficar com o tipo "Fase" (senao vira principal). */
    private static function nonPhaseType(int $typeId): int
    {
        $phaseType = TaskTemplates::phaseTypeId(false);
        return $typeId > 0 && $typeId !== $phaseType ? $typeId : 0;
    }

    private static function hasChildren(int $taskId): bool
    {
        return countElementsInTable('glpi_projecttasks', ['projecttasks_id' => $taskId, 'is_deleted' => 0]) > 0;
    }

    private static function dateOnly(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : '';
    }

    private static function validDate(string $value): ?string
    {
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? $value : null;
    }

    /**
     * Exclui a tarefa de vez, com as subtarefas (fases). Antes ia para a
     * lixeira do GLPI e continuava aparecendo nos relatorios.
     */
    public static function purge(ProjectTask $task): void
    {
        global $DB;
        $id = (int) $task->getID();
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projecttasks_id' => $id]]) as $child) {
            $sub = new ProjectTask();
            if ($sub->getFromDB((int) $child['id'])) {
                self::purge($sub);
            }
        }
        $task->delete(['id' => $id], true);
    }

    /**
     * Apaga de vez (1x) os projetos que estavam na lixeira: antes o Excluir
     * da tela do projeto so mandava para a lixeira e eles continuavam
     * aparecendo em consultas. Tarefas e equipe vao junto (cleanDBonPurge).
     */
    public static function purgeTrashedProjectsOnce(): void
    {
        global $DB;
        $mark = 'projects_trash_purge_v1';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark])) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            $names = [];
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projects', 'WHERE' => ['is_deleted' => 1, 'is_template' => 0]]) as $r) {
                $project = new Project();
                if ($project->getFromDB((int) $r['id']) && $project->delete(['id' => (int) $r['id']], true)) {
                    $names[] = '#' . $r['id'] . ' ' . $r['name'];
                }
            }
            if ($names !== []) {
                \Toolbox::logInFile('ativacentral', 'Projetos da lixeira apagados de vez: ' . implode('; ', $names) . "\n");
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'purgeTrashedProjectsOnce: ' . $e->getMessage() . "\n");
        }
    }
}
