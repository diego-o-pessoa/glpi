<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use CronTask;
use Project;
use ProjectTask;
use Session;
use Toolbox;

/**
 * Encerramento do projeto com aceite do solicitante.
 *
 * - Cada projeto tem um solicitante (so um).
 * - Todo projeto tem a etapa obrigatoria "Finalizacao > Aceite e encerramento",
 *   sempre a ultima e sem poder ser excluida.
 * - Quando a tarefa de aceite vai para "Em andamento" (ou o gerente pede),
 *   o solicitante recebe o pedido e tem 2 semanas para aprovar: nota de 1 a 5
 *   e observacao (obrigatoria com nota 3 ou menor). Lembrete 1x por dia.
 * - Aprovado: a tarefa de aceite fica com o status "Aprovado" e o gerente e
 *   avisado para encerrar o projeto (botao na tela).
 * - Sem resposta em 2 semanas: o solicitante e avisado que o projeto sera
 *   encerrado e o gerente e notificado para encerrar.
 */
final class ProjectClosure
{
    public const TABLE = 'glpi_plugin_ativacentral_projectclosures';
    public const PHASE_NAME = 'Finalização';
    public const TASK_NAME = 'Aceite e encerramento';
    public const REMIND_DAYS = 14;
    private const CRON_KEY = 'closure_cron';
    public const APPROVED_STATE = 'Aprovado';

    /** nota => [rotulo, cor, fundo] */
    public const RATINGS = [
        1 => ['Ruim', '#dc2626', '#fee2e2'],
        2 => ['Regular', '#ea580c', '#ffedd5'],
        3 => ['Bom', '#ca8a04', '#fef9c3'],
        4 => ['Muito bom', '#65a30d', '#ecfccb'],
        5 => ['Excelente', '#15803d', '#dcfce7'],
    ];

    /** O que aconteceu com o pedido de aprovacao nesta requisicao (para mostrar na tela). */
    public static string $notice = '';
    /** Liga a conclusao da tarefa de aceite (so pelo fluxo daqui). */
    private static bool $finishing = false;
    /** Projeto sendo apagado de vez: as tarefas dele podem sair. */
    private static int $purgingProject = 0;

    // ------------------------------------------------------------------
    // Dados
    // ------------------------------------------------------------------

    /** @return array<string, mixed> linha do projeto (vazia se ainda nao existe) */
    public static function row(int $projectId): array
    {
        global $DB;
        $empty = ['id' => 0, 'projects_id' => $projectId, 'requester_id' => 0, 'phase_id' => 0, 'task_id' => 0,
            'status' => '', 'rating' => 0, 'comment' => '', 'requested_at' => null, 'reminders' => 0,
            'last_reminder_at' => null, 'rated_at' => null, 'closed_at' => null, 'closed_by' => 0, 'requested_by' => 0, 'summary' => '', 'summary_by' => 0, 'summary_at' => null];
        if ($projectId <= 0 || !self::ensureTable()) {
            return $empty;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['projects_id' => $projectId], 'LIMIT' => 1])->current();
        return $row ? $row + $empty : $empty;
    }

    private static function save(int $projectId, array $fields): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        if ((int) self::row($projectId)['id'] > 0) {
            $DB->update(self::TABLE, $fields, ['projects_id' => $projectId]);
        } else {
            $DB->insert(self::TABLE, $fields + ['projects_id' => $projectId]);
        }
    }

    /**
     * Etapa do encerramento de cada projeto, para as listas.
     * @param list<int> $projectIds
     * @return array<int, string> projeto => status ('' | pending | expired | rated | closed)
     */
    public static function statuses(array $projectIds): array
    {
        global $DB;
        $out = [];
        if ($projectIds !== [] && self::ensureTable()) {
            foreach ($DB->request(['SELECT' => ['projects_id', 'status'], 'FROM' => self::TABLE, 'WHERE' => ['projects_id' => $projectIds]]) as $r) {
                $out[(int) $r['projects_id']] = (string) $r['status'];
            }
        }
        return $out;
    }

    /** O que falta para encerrar, em uma frase curta ('' quando nao ha o que dizer). */
    public static function hint(string $status): string
    {
        return match ($status) {
            'pending' => 'Aguardando a aprovação do solicitante',
            'expired' => 'Solicitante não respondeu: falta o gerente encerrar',
            'rated'   => 'Falta o gerente analisar e encerrar',
            default   => '',
        };
    }

    /**
     * O que foi feito no projeto, escrito pelo responsavel (equipe) ou pelo gerente, ate encerrar.
     * @throws \InvalidArgumentException
     */
    public static function saveSummary(Project $project, int $userId, string $text): void
    {
        $id = (int) $project->getID();
        if (!self::canWrite($project, $userId)) {
            throw new \InvalidArgumentException('Só o responsável pelo projeto (equipe) ou o gerente pode escrever o que foi feito.');
        }
        $row = self::row($id);
        if ($row['status'] === 'closed') {
            throw new \InvalidArgumentException('Este projeto já foi encerrado.');
        }
        $text = mb_substr(trim(str_replace("\r\n", "\n", $text)), 0, 10000);
        if ($text === (string) $row['summary']) {
            return;
        }
        self::save($id, ['summary' => $text, 'summary_by' => $userId, 'summary_at' => date('Y-m-d H:i:s')]);
        // Escrito pela 1a vez com o projeto ja aprovado: o gerente pode analisar e encerrar
        if ((string) $row['summary'] === '' && in_array($row['status'], ['rated', 'expired'], true)) {
            foreach (array_diff(TaskApproval::approvers($project), [$userId]) as $manager) {
                NotificationsMenu::pushFeed($manager, 'project_close', 'Pronto para encerrar: ' . $project->fields['name'],
                    TaskApproval::userName($userId) . ' escreveu o que foi feito', Shell::url('/front/project.view.php?id=' . $id));
            }
        }
    }

    /**
     * Quem escreve o que foi feito: a equipe do projeto; sem ela, a equipe das
     * tarefas; sem ninguem, o gerente. O solicitante nunca.
     * @return list<int>
     */
    public static function responsibles(Project $project): array
    {
        global $DB;
        $id = (int) $project->getID();
        $requester = self::requester($id);
        $collect = static function (iterable $rows) use ($requester): array {
            $ids = [];
            foreach ($rows as $r) {
                if ($r['itemtype'] === 'User') {
                    $ids[] = (int) $r['items_id'];
                } elseif ($r['itemtype'] === 'Group') {
                    foreach (\Group_User::getGroupUsers((int) $r['items_id']) as $u) {
                        $ids[] = (int) $u['id'];
                    }
                }
            }
            return array_values(array_diff(array_unique($ids), [$requester, 0]));
        };
        $ids = $collect($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_projectteams', 'WHERE' => ['projects_id' => $id]]));
        if ($ids === []) {
            $ids = $collect($DB->request([
                'SELECT'     => ['m.itemtype', 'm.items_id'],
                'FROM'       => 'glpi_projecttaskteams AS m',
                'INNER JOIN' => ['glpi_projecttasks AS t' => ['ON' => ['m' => 'projecttasks_id', 't' => 'id']]],
                'WHERE'      => ['t.projects_id' => $id, 't.is_deleted' => 0],
            ]));
        }
        return $ids !== [] ? $ids : TaskApproval::approvers($project);
    }

    public static function canWrite(Project $project, int $userId): bool
    {
        return $userId > 0 && (in_array($userId, self::responsibles($project), true) || TaskApproval::canApprove($project, $userId));
    }

    public static function requester(int $projectId): int
    {
        return (int) self::row($projectId)['requester_id'];
    }

    /** Troca o solicitante. Se o pedido ja estava aberto, vai para o novo. */
    public static function setRequester(Project $project, int $userId): void
    {
        $id = (int) $project->getID();
        $row = self::row($id);
        if ((int) $row['requester_id'] === $userId) {
            return;
        }
        self::save($id, ['requester_id' => max(0, $userId)]);
        if ($userId > 0 && (in_array($row['status'], ['pending', 'expired'], true)
            || ($row['status'] === '' && self::taskKind((int) $row['task_id']) === 'running'))) {
            self::request($project, (int) Session::getLoginUserID(), true);
        }
    }

    public static function isStageTask(int $taskId): bool
    {
        global $DB;
        if ($taskId <= 0 || !self::ensureTable()) {
            return false;
        }
        return countElementsInTable(self::TABLE, ['OR' => [['phase_id' => $taskId], ['task_id' => $taskId]]]) > 0;
    }

    /** So a tarefa "Aceite e encerramento" (nao a fase). */
    public static function isClosingTask(int $taskId): bool
    {
        return $taskId > 0 && self::ensureTable() && countElementsInTable(self::TABLE, ['task_id' => $taskId]) > 0;
    }

    /** @return list<int> ids da etapa (fase e tarefa) do projeto, para ordenar por ultimo */
    public static function stageIds(int $projectId): array
    {
        $row = self::row($projectId);
        return array_values(array_filter([(int) $row['phase_id'], (int) $row['task_id']]));
    }

    // ------------------------------------------------------------------
    // Etapa obrigatoria
    // ------------------------------------------------------------------

    /**
     * Garante a fase "Finalizacao" com a tarefa "Aceite e encerramento".
     * Projeto ja concluido ou cancelado nao ganha a etapa (nao reabre nada).
     */
    public static function ensureStage(Project $project): void
    {
        global $DB;
        $id = (int) $project->getID();
        if ($id <= 0 || !empty($project->fields['is_template']) || !empty($project->fields['is_deleted']) || !self::ensureTable()) {
            return;
        }
        $row = self::row($id);
        $alive = static fn (int $taskId): bool => $taskId > 0
            && countElementsInTable('glpi_projecttasks', ['id' => $taskId, 'projects_id' => $id, 'is_deleted' => 0]) > 0;
        if ($alive((int) $row['phase_id']) && $alive((int) $row['task_id'])) {
            return;
        }
        if ($row['status'] === 'closed' || self::projectFinished($project)) {
            return;
        }

        // Procura pelo nome (projeto criado com o modelo padrao).
        $phaseId = $alive((int) $row['phase_id']) ? (int) $row['phase_id'] : 0;
        if ($phaseId === 0) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $id, 'projecttasks_id' => 0, 'is_deleted' => 0], 'ORDER' => 'id ASC']) as $t) {
                if (self::same((string) $t['name'], self::PHASE_NAME)) {
                    $phaseId = (int) $t['id'];
                    break;
                }
            }
        }
        $base = [
            'projects_id'  => $id,
            'entities_id'  => (int) $project->fields['entities_id'],
            'is_recursive' => (int) $project->fields['is_recursive'],
            // Criada pelo sistema: fica no nome do gerente, nao de quem abriu a tela.
            'users_id'     => (int) $project->fields['users_id'],
            'percent_done' => 0,
            'is_milestone' => 0,
        ];
        if ($phaseId === 0) {
            $phaseId = (int) (new ProjectTask())->add($base + [
                'name'                => self::PHASE_NAME,
                'projecttasks_id'     => 0,
                'projecttasktypes_id' => TaskTemplates::phaseTypeId(true),
            ]);
        }
        if ($phaseId <= 0) {
            return;
        }
        $taskId = $alive((int) $row['task_id']) ? (int) $row['task_id'] : 0;
        if ($taskId === 0) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $id, 'projecttasks_id' => $phaseId, 'is_deleted' => 0], 'ORDER' => 'id ASC']) as $t) {
                if (self::same((string) $t['name'], self::TASK_NAME)) {
                    $taskId = (int) $t['id'];
                    break;
                }
            }
        }
        if ($taskId === 0) {
            $items = ['Receber a avaliação do solicitante (nota de 1 a 5)', 'Registrar as lições aprendidas', 'Encerrar o projeto'];
            $taskId = (int) (new ProjectTask())->add($base + [
                'name'            => self::TASK_NAME,
                'projecttasks_id' => $phaseId,
                'content'         => '<ul><li>' . implode('</li><li>', array_map(static fn (string $i): string => htmlspecialchars($i, ENT_QUOTES, 'UTF-8'), $items)) . '</li></ul>',
            ]);
        }
        if ($taskId > 0) {
            self::save($id, ['phase_id' => $phaseId, 'task_id' => $taskId]);
        }
    }

    private static function same(string $a, string $b): bool
    {
        $norm = static fn (string $s): string => mb_strtolower(trim((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s)));
        return $norm($a) === $norm($b);
    }

    private static function projectFinished(Project $project, bool $byPercent = true): bool
    {
        global $DB;
        // Projeto ja em 100% nao ganha tarefa nova (o andamento voltaria a cair).
        if ($byPercent && (int) ($project->fields['percent_done'] ?? 0) >= 100) {
            return true;
        }
        $state = (int) $project->fields['projectstates_id'];
        if ($state <= 0) {
            return false;
        }
        $row = $DB->request(['SELECT' => ['name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'WHERE' => ['id' => $state]])->current();
        return $row && ((int) $row['is_finished'] === 1 || str_contains(mb_strtolower((string) $row['name']), 'cancel'));
    }

    // ------------------------------------------------------------------
    // Ganchos
    // ------------------------------------------------------------------

    /** Projeto sendo apagado de vez: libera a exclusao das tarefas dele. */
    public static function beforeProjectPurge(Project $project): void
    {
        self::$purgingProject = (int) $project->getID();
    }

    /** A etapa de encerramento nao pode ser excluida (nem ir para a lixeira). */
    public static function beforeTaskDelete(ProjectTask $task): void
    {
        $id = (int) $task->getID();
        if ((int) ($task->fields['projects_id'] ?? 0) === self::$purgingProject || !self::isStageTask($id)) {
            return;
        }
        $task->input = false;
        Session::addMessageAfterRedirect('A etapa de encerramento (' . self::PHASE_NAME . ' › ' . self::TASK_NAME . ') é obrigatória em todos os projetos e não pode ser excluída.', false, ERROR);
    }

    /** Nao deixa tirar a etapa do lugar nem concluir o aceite por fora do fluxo. */
    public static function beforeTaskUpdate(ProjectTask $task): void
    {
        if (!is_array($task->input)) {
            return;
        }
        $id = (int) $task->getID();
        if (!self::isStageTask($id)) {
            return;
        }
        $row = self::row((int) $task->fields['projects_id']);
        if (isset($task->input['projecttasks_id'])) {
            $expected = $id === (int) $row['phase_id'] ? 0 : (int) $row['phase_id'];
            if ((int) $task->input['projecttasks_id'] !== $expected) {
                $task->input['projecttasks_id'] = $expected;
            }
        }
        if ($id === (int) $row['task_id'] && !self::$finishing && self::finishes($task->input)) {
            unset($task->input['percent_done'], $task->input['projectstates_id'], $task->input['real_end_date']);
            Session::addMessageAfterRedirect('A tarefa "' . self::TASK_NAME . '" é concluída pelo botão "Encerrar projeto", depois da avaliação do solicitante.', false, WARNING);
        }
    }

    private static function finishes(array $input): bool
    {
        global $DB;
        if (isset($input['percent_done']) && (int) $input['percent_done'] >= 100) {
            return true;
        }
        $state = (int) ($input['projectstates_id'] ?? 0);
        if ($state <= 0) {
            return false;
        }
        $row = $DB->request(['SELECT' => 'is_finished', 'FROM' => 'glpi_projectstates', 'WHERE' => ['id' => $state]])->current();
        return $row && (int) $row['is_finished'] === 1;
    }

    /** @throws \InvalidArgumentException ao tentar encerrar a tarefa de aceite como tarefa comum */
    public static function guardFinish(ProjectTask $task): void
    {
        if (self::isClosingTask((int) $task->getID())) {
            throw new \InvalidArgumentException('A tarefa "' . self::TASK_NAME . '" fica concluída quando o solicitante aprova o projeto. Coloque-a "Em andamento" para pedir a aprovação.');
        }
    }

    /**
     * Tarefa de aceite mudou de status: "Em andamento" abre o prazo de 2
     * semanas do solicitante; voltar para "Nao iniciada" cancela o pedido.
     */
    public static function onTaskChange(ProjectTask $task): void
    {
        try {
            $projectId = (int) ($task->fields['projects_id'] ?? 0);
            if ($projectId <= 0) {
                return;
            }
            // Projeto que ainda nao foi aberto na tela: liga a etapa pelo nome da tarefa.
            if (!self::isClosingTask((int) $task->getID()) && (int) ($task->fields['projecttasks_id'] ?? 0) > 0
                && self::same((string) $task->fields['name'], self::TASK_NAME) && (int) self::row($projectId)['task_id'] === 0) {
                $project = new Project();
                if ($project->getFromDB($projectId)) {
                    self::ensureStage($project);
                }
            }
            if (!self::isClosingTask((int) $task->getID())) {
                return;
            }
            self::check($projectId);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no aceite do projeto: ' . $e->getMessage() . "\n");
        }
    }

    public static function check(int $projectId): void
    {
        $row = self::row($projectId);
        if ((int) $row['task_id'] <= 0) {
            return;
        }
        $kind = self::taskKind((int) $row['task_id']);
        // Aceite de volta para "Em andamento" depois de aprovado ou encerrado: pede de novo.
        if ($kind === 'running' && in_array($row['status'], ['rated', 'closed'], true)) {
            $project = new Project();
            if (!$project->getFromDB($projectId) || self::projectFinished($project)) {
                return;
            }
            self::save($projectId, ['status' => '', 'closed_at' => null, 'closed_by' => 0]);
            $row['status'] = '';
        }
        if ($kind === 'running' && $row['status'] === '' && (int) $row['requester_id'] <= 0) {
            self::$notice = 'O pedido de aprovação não foi enviado: escolha o solicitante do projeto.';
        } elseif ($kind === 'running' && $row['status'] === '') {
            $project = new Project();
            if ($project->getFromDB($projectId) && empty($project->fields['is_deleted'])) {
                self::request($project, (int) Session::getLoginUserID());
            }
        } elseif ($kind === 'todo' && in_array($row['status'], ['pending', 'expired'], true)) {
            self::save($projectId, ['status' => '', 'requested_at' => null, 'reminders' => 0]);
        }
    }

    /**
     * Aceite "Em andamento" sem pedido aberto (qualquer que tenha sido o motivo): abre.
     * $requester > 0 olha so os projetos em que a pessoa e a solicitante.
     */
    public static function openWaiting(int $requester = 0): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        $rows = iterator_to_array($DB->request([
            'SELECT'     => ['c.projects_id', 'c.task_id'],
            'FROM'       => self::TABLE . ' AS c',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['c' => 'projects_id', 'p' => 'id']]],
            'WHERE'      => ['c.status' => ['', 'rated', 'closed'], 'c.requester_id' => $requester > 0 ? $requester : ['>', 0], 'p.is_deleted' => 0, 'p.percent_done' => ['<', 100]],
        ]), false);
        foreach ($rows as $r) {
            try {
                $project = new Project();
                if ($project->getFromDB((int) $r['projects_id'])) {
                    // Liga (ou religa) a etapa quando a tarefa gravada nao existe mais
                    self::ensureStage($project);
                    self::check((int) $r['projects_id']);
                }
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Aceite do projeto ' . (int) $r['projects_id'] . ': ' . $e->getMessage() . "\n");
            }
        }
    }

    /** todo | running | done | cancelled | approval da tarefa pelo status dela. */
    public static function taskKind(int $taskId): string
    {
        global $DB;
        if ($taskId <= 0) {
            return '';
        }
        $row = $DB->request([
            'SELECT'    => ['s.name', 's.is_finished', 't.percent_done'],
            'FROM'      => 'glpi_projecttasks AS t',
            'LEFT JOIN' => ['glpi_projectstates AS s' => ['ON' => ['t' => 'projectstates_id', 's' => 'id']]],
            'WHERE'     => ['t.id' => $taskId],
        ])->current();
        if (!$row) {
            return '';
        }
        $name = mb_strtolower((string) ($row['name'] ?? ''));
        return match (true) {
            str_contains($name, 'cancel') => 'cancelled',
            (int) ($row['is_finished'] ?? 0) === 1 || (int) $row['percent_done'] >= 100 => 'done',
            str_contains($name, 'aprova') => 'approval',
            preg_match('/execu|andamento|progress|fazendo/u', $name) === 1 => 'running',
            default => 'todo',
        };
    }

    /** Status "Aprovado" do GLPI (concluido), criado na primeira vez. */
    public static function approvedStateId(): int
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_projectstates']) as $row) {
            if (mb_strtolower(trim((string) $row['name'])) === mb_strtolower(self::APPROVED_STATE)) {
                return (int) $row['id'];
            }
        }
        return (int) (new \ProjectState())->add(['name' => self::APPROVED_STATE, 'color' => '#16a34a', 'is_finished' => 1]);
    }

    // ------------------------------------------------------------------
    // Fluxo
    // ------------------------------------------------------------------

    /** Pede o aceite ao solicitante (ou reenvia ao novo solicitante). */
    public static function request(Project $project, int $byUser, bool $resend = false): void
    {
        $id = (int) $project->getID();
        $row = self::row($id);
        $requester = (int) $row['requester_id'];
        if ($requester <= 0) {
            throw new \InvalidArgumentException('Escolha o solicitante do projeto antes de pedir a avaliação.');
        }
        if ($row['status'] === 'closed') {
            throw new \InvalidArgumentException('Este projeto já foi encerrado.');
        }
        if ($row['status'] === 'rated' && !$resend) {
            throw new \InvalidArgumentException('O solicitante já avaliou o projeto: agora é só encerrar.');
        }
        $now = date('Y-m-d H:i:s');
        self::save($id, [
            'status' => 'pending', 'requested_at' => $now, 'requested_by' => $byUser,
            'reminders' => 0, 'last_reminder_at' => $now, 'rating' => 0, 'comment' => '', 'rated_at' => null,
        ]);
        // Tarefa de aceite: em andamento enquanto espera o solicitante.
        $task = new ProjectTask();
        if ((int) $row['task_id'] > 0 && $task->getFromDB((int) $row['task_id']) && (int) $task->fields['percent_done'] < 100) {
            $running = TaskApproval::stateFor('running');
            $fields = ['id' => (int) $row['task_id']];
            if ($running > 0) {
                $fields['projectstates_id'] = $running;
            }
            if (empty($task->fields['real_start_date'])) {
                $fields['real_start_date'] = $now;
            }
            if (count($fields) > 1) {
                $task->update($fields);
            }
        }
        self::mailRequester($project, $requester, 'request');
        // Sino e notificacao do Windows (nao depende do e-mail)
        NotificationsMenu::pushFeed($requester, 'approval', 'Aprove o projeto ' . $project->fields['name'],
            'O projeto está pronto: dê a sua nota de 1 a 5', Shell::url('/front/project.rate.php?id=' . $id));
        self::$notice = self::sentNotice($requester);
    }

    /** "Pedido enviado para fulano" ou por que o e-mail nao sai. */
    private static function sentNotice(int $requester): string
    {
        global $CFG_GLPI;
        $who = TaskApproval::userName($requester);
        if (empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing'])) {
            return 'Pedido de aprovação aberto, mas o envio de e-mails está desligado no GLPI: avise ' . $who . '.';
        }
        $email = Mail::emailOf($requester);
        return $email !== ''
            ? 'Pedido de aprovação enviado para ' . $who . ' (' . $email . ').'
            : 'Pedido de aprovação aberto, mas o e-mail não foi enviado: ' . $who . ' está sem e-mail no cadastro (ou desativado). Preencha o e-mail em Usuários; o pedido sai sozinho em até 1 hora.';
    }

    /** O pedido aberto em $since chegou a entrar na fila de e-mails? */
    private static function mailQueued(int $projectId, int $since): bool
    {
        // Margem: a fila grava a hora em que a requisicao comecou
        return countElementsInTable('glpi_queuednotifications', [
            'itemtype' => 'Project', 'items_id' => $projectId,
            'event' => ['ativa_project_request', 'ativa_project_reminder'],
            'create_time' => ['>=', date('Y-m-d H:i:s', $since - 300)],
        ]) > 0;
    }

    /** @throws \InvalidArgumentException */
    public static function rate(Project $project, int $userId, int $rating, string $comment): void
    {
        $id = (int) $project->getID();
        $row = self::row($id);
        if ((int) $row['requester_id'] !== $userId) {
            throw new \InvalidArgumentException('Só o solicitante do projeto pode avaliá-lo.');
        }
        if (!in_array($row['status'], ['pending', 'expired'], true)) {
            throw new \InvalidArgumentException($row['status'] === 'closed' ? 'Este projeto já foi encerrado.' : 'Este projeto não está aguardando a sua avaliação.');
        }
        if (!isset(self::RATINGS[$rating])) {
            throw new \InvalidArgumentException('Escolha uma nota de 1 a 5.');
        }
        $comment = trim(strip_tags($comment));
        if ($rating <= 3 && mb_strlen($comment) < 5) {
            throw new \InvalidArgumentException('Com nota ' . $rating . ' (' . self::RATINGS[$rating][0] . '), conte na observação o que pode melhorar.');
        }
        $now = date('Y-m-d H:i:s');
        self::save($id, ['status' => 'rated', 'rating' => $rating, 'comment' => mb_substr($comment, 0, 2000), 'rated_at' => $now]);
        // Tarefa de aceite fica "Aprovado" (status concluido do GLPI).
        $task = new ProjectTask();
        if ((int) $row['task_id'] > 0 && $task->getFromDB((int) $row['task_id'])) {
            self::$finishing = true;
            try {
                $fields = ['id' => (int) $row['task_id'], 'projectstates_id' => self::approvedStateId(), 'percent_done' => 100, 'real_end_date' => $now];
                if (empty($task->fields['real_start_date'])) {
                    $fields['real_start_date'] = $now;
                }
                $task->update($fields);
            } finally {
                self::$finishing = false;
            }
        }
        $label = $rating . ' - ' . self::RATINGS[$rating][0];
        foreach (TaskApproval::approvers($project) as $manager) {
            self::mail($project, $manager, 'Projeto aprovado: ' . $project->fields['name'] . ' (nota ' . $label . ')',
                'Projeto aprovado pelo solicitante',
                '<b>' . self::e(TaskApproval::userName($userId)) . '</b> aprovou o projeto. Agora é só encerrá-lo pelo botão <b>Encerrar projeto</b>. Antes, confira o que o responsável escreveu em <b>O que foi feito</b>.',
                ['Status' => '<b style="color:#15803d">Aprovado</b>', 'Nota' => self::badge($rating), 'Observação' => $comment !== '' ? nl2br(self::e($comment)) : '—'],
                'Encerrar projeto', self::absolute('/front/project.view.php?id=' . $id), 'ativa_project_rated');
            // Sino e notificacao do Windows (nao depende do e-mail)
            NotificationsMenu::pushFeed($manager, 'project_close', 'Projeto aprovado: ' . $project->fields['name'],
                'Nota ' . $label . ' · falta você analisar e encerrar', Shell::url('/front/project.view.php?id=' . $id));
        }
        // Responsavel ainda nao contou o que foi feito: pede (o gerente ja foi avisado acima)
        if (trim((string) $row['summary']) === '') {
            foreach (array_diff(self::responsibles($project), TaskApproval::approvers($project)) as $person) {
                NotificationsMenu::pushFeed($person, 'project', 'Conte o que foi feito: ' . $project->fields['name'],
                    'O solicitante aprovou; escreva antes de o gerente encerrar', Shell::url('/front/project.rate.php?id=' . $id));
            }
        }
    }

    /**
     * Gerente encerra: tarefa de aceite e projeto concluidos.
     * $summary = o que foi feito (null = fica o que ja estava gravado).
     * @throws \InvalidArgumentException
     */
    public static function close(Project $project, int $userId, ?string $summary = null): void
    {
        $id = (int) $project->getID();
        $row = self::row($id);
        if (!TaskApproval::canApprove($project, $userId)) {
            throw new \InvalidArgumentException('Só o gerente do projeto pode encerrá-lo.');
        }
        if (!in_array($row['status'], ['rated', 'expired'], true)) {
            throw new \InvalidArgumentException('O projeto só pode ser encerrado depois da aprovação do solicitante (ou do prazo de ' . self::REMIND_DAYS . ' dias sem resposta).');
        }
        if ($summary !== null) {
            self::saveSummary($project, $userId, $summary);
            $row = self::row($id);
        }
        $now = date('Y-m-d H:i:s');
        $done = TaskApproval::stateFor('done');
        self::$finishing = true;
        try {
            $task = new ProjectTask();
            // Ja aprovada pelo solicitante: fica como esta ("Aprovado").
            if ((int) $row['task_id'] > 0 && $task->getFromDB((int) $row['task_id']) && self::taskKind((int) $row['task_id']) !== 'done') {
                $fields = ['id' => (int) $row['task_id'], 'percent_done' => 100, 'real_end_date' => $now];
                if ($done > 0) {
                    $fields['projectstates_id'] = $done;
                }
                if (empty($task->fields['real_start_date'])) {
                    $fields['real_start_date'] = $now;
                }
                $task->update($fields);
            }
        } finally {
            self::$finishing = false;
        }
        $fields = ['id' => $id, 'percent_done' => 100, 'real_end_date' => $now];
        if ($done > 0) {
            $fields['projectstates_id'] = $done;
        }
        $project->update($fields);
        self::save($id, ['status' => 'closed', 'closed_at' => $now, 'closed_by' => $userId]);
        $requester = (int) $row['requester_id'];
        if ($requester > 0 && $requester !== $userId) {
            self::mail($project, $requester, 'Projeto encerrado: ' . $project->fields['name'], 'Projeto encerrado',
                'O projeto foi encerrado por <b>' . self::e(TaskApproval::userName($userId)) . '</b>. Obrigado pela participação!',
                ($row['status'] === 'rated' ? ['Sua nota' => self::badge((int) $row['rating'])] : [])
                    + (trim((string) $row['summary']) !== '' ? ['O que foi feito' => nl2br(self::e($row['summary']))] : []),
                'Abrir projeto', self::absolute('/front/project.rate.php?id=' . $id), 'ativa_project_closed');
        }
    }

    // ------------------------------------------------------------------
    // Acao automatica: lembrete diario e prazo de 2 semanas
    // ------------------------------------------------------------------

    public static function ensureCron(): void
    {
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::CRON_KEY]);
        if (!empty($config[self::CRON_KEY])) {
            return;
        }
        try {
            CronTask::register(self::class, 'ProjectClosure', HOUR_TIMESTAMP, [
                'state'   => CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - lembrete diário do aceite do projeto e prazo de 2 semanas',
            ]);
            Config::setConfigurationValues(Settings::CONTEXT, [self::CRON_KEY => '1']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao registrar o aceite de projetos: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'ProjectClosure'
            ? ['description' => 'Ativa Central: lembra o solicitante 1x por dia de avaliar o projeto e avisa o gerente após 2 semanas']
            : [];
    }

    /** Roda de hora em hora; cada solicitante recebe no maximo 1 lembrete por dia. */
    public static function cronProjectClosure(CronTask $task): int
    {
        global $DB;
        if (!self::ensureTable()) {
            return 0;
        }
        $sent = 0;
        $now = time();
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['status' => 'pending']]) as $row) {
            $project = new Project();
            if (!$project->getFromDB((int) $row['projects_id']) || !empty($project->fields['is_deleted'])) {
                continue;
            }
            $requested = strtotime((string) $row['requested_at']) ?: $now;
            $last = strtotime((string) $row['last_reminder_at']) ?: $requested;
            $days = intdiv($now - $requested, 86400);
            if ($days >= self::REMIND_DAYS) {
                // Fim do prazo: avisa o solicitante e o gerente.
                $DB->update(self::TABLE, ['status' => 'expired', 'last_reminder_at' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
                self::mailRequester($project, (int) $row['requester_id'], 'expired');
                $who = TaskApproval::userName((int) $row['requester_id']);
                foreach (TaskApproval::approvers($project) as $manager) {
                    self::mail($project, $manager, 'Sem aprovação: encerre o projeto ' . $project->fields['name'],
                        'O solicitante não aprovou o projeto',
                        '<b>' . self::e($who) . '</b> não respondeu ao pedido de aprovação em ' . self::REMIND_DAYS . ' dias. Ele foi avisado que o projeto será encerrado. Encerre pelo botão <b>Encerrar projeto</b>.',
                        ['Pedido em' => date('d/m/Y', $requested), 'Lembretes' => (int) $row['reminders']],
                        'Encerrar projeto', self::absolute('/front/project.view.php?id=' . (int) $row['projects_id']), 'ativa_project_expired');
                    NotificationsMenu::pushFeed($manager, 'project_close', 'Encerre o projeto ' . $project->fields['name'],
                        $who . ' não respondeu em ' . self::REMIND_DAYS . ' dias', Shell::url('/front/project.view.php?id=' . (int) $row['projects_id']));
                }
                $sent++;
                continue;
            }
            // Pedido aberto sem o e-mail ter saido (solicitante estava sem e-mail): envia agora.
            if (!self::mailQueued((int) $row['projects_id'], $requested)) {
                if (Mail::emailOf((int) $row['requester_id']) !== '') {
                    $DB->update(self::TABLE, ['last_reminder_at' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
                    self::mailRequester($project, (int) $row['requester_id'], 'request');
                    $sent++;
                }
                continue;
            }
            if ($now - $last >= 20 * 3600) {
                $DB->update(self::TABLE, ['reminders' => (int) $row['reminders'] + 1, 'last_reminder_at' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
                self::mailRequester($project, (int) $row['requester_id'], 'reminder', self::REMIND_DAYS - $days);
                $sent++;
            }
        }
        // Pedido que ainda nao saiu (ex.: tarefa em andamento antes de existir o solicitante).
        self::openWaiting();
        if ($sent > 0) {
            $task->addVolume($sent);
        }
        return $sent > 0 ? 1 : 0;
    }

    // ------------------------------------------------------------------
    // E-mails
    // ------------------------------------------------------------------

    private static function mailRequester(Project $project, int $userId, string $kind, int $daysLeft = 0): void
    {
        $id = (int) $project->getID();
        $manager = TaskApproval::userName((int) $project->fields['users_id']);
        $url = self::absolute('/front/project.rate.php?id=' . $id);
        $rows = ['Projeto' => self::e($project->fields['name'])];
        if ($manager !== '') {
            $rows['Gerente'] = self::e($manager);
        }
        $scale = '<p style="margin:14px 0 4px;color:#6b7280;font-size:13px">Notas: ' . implode(' ', array_map([self::class, 'badge'], array_keys(self::RATINGS))) . '</p>';
        switch ($kind) {
            case 'reminder':
                $subject = 'Lembrete: aprove o projeto ' . $project->fields['name'];
                $title = 'O projeto aguarda a sua aprovação';
                $intro = 'O projeto está na etapa de aceite e aguarda a sua aprovação. Leva menos de um minuto: dê uma nota de 1 a 5 e, se precisar, uma observação.'
                    . '<br><br>Faltam <b>' . max(1, $daysLeft) . ' ' . ($daysLeft === 1 ? 'dia' : 'dias') . '</b>; depois disso o projeto será encerrado.';
                break;
            case 'expired':
                $subject = 'O projeto ' . $project->fields['name'] . ' será encerrado';
                $title = 'O projeto será encerrado';
                $intro = 'Não recebemos a sua aprovação em ' . self::REMIND_DAYS . ' dias. O gerente do projeto foi avisado e o projeto será encerrado. Se ainda quiser, você pode aprovar até o encerramento.';
                $scale = '';
                break;
            default:
                $subject = 'Aprove o projeto ' . $project->fields['name'];
                $title = 'O projeto está pronto para a sua aprovação';
                $intro = 'O projeto chegou à etapa de aceite. Como solicitante, aprove a entrega dando uma nota de <b>1 a 5</b>. Com nota 3 ou menor, conte na observação o que pode melhorar.'
                    . '<br><br>Você tem <b>' . self::REMIND_DAYS . ' dias</b> para aprovar; até lá enviamos um lembrete por dia.';
        }
        self::mail($project, $userId, $subject, $title, $intro . $scale, $rows, $kind === 'expired' ? 'Aprovar mesmo assim' : 'Aprovar o projeto', $url, 'ativa_project_' . $kind);
    }

    private static function mail(Project $project, int $userId, string $subject, string $title, string $intro, array $rows, string $button, string $url, string $event): void
    {
        try {
            Mail::projectNotice($project, $userId, $subject, $title, $intro, $rows, $button, $url, $event);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no e-mail de aceite do projeto: ' . $e->getMessage() . "\n");
        }
    }

    public static function badge(int $rating): string
    {
        [$label, $color, $bg] = self::RATINGS[$rating] ?? ['—', '#6b7280', '#f3f4f6'];
        return '<span style="display:inline-block;padding:2px 9px;border-radius:999px;background:' . $bg . ';color:' . $color . ';font-weight:600;font-size:13px;border:1px solid ' . $color . '33">' . $rating . ' · ' . $label . '</span>';
    }

    private static function absolute(string $path): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/ativacentral' . $path;
    }

    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    // ------------------------------------------------------------------
    // Telas
    // ------------------------------------------------------------------

    /** Situacao do encerramento para as telas. */
    public static function view(Project $project, int $me): array
    {
        $id = (int) $project->getID();
        $row = self::row($id);
        $rating = (int) $row['rating'];
        $date = static fn ($v): string => !empty($v) ? date('d/m/Y', strtotime((string) $v)) : '';
        $responsibles = self::responsibles($project);
        $isWriter = in_array($me, $responsibles, true);
        $open = $row['status'] !== 'closed' && !self::projectFinished($project, false);
        $requested = !empty($row['requested_at']) ? (int) strtotime((string) $row['requested_at']) : 0;
        return [
            'status'        => (string) $row['status'],
            'requester_id'  => (int) $row['requester_id'],
            'requester'     => (int) $row['requester_id'] > 0 ? TaskApproval::userName((int) $row['requester_id']) : '',
            'is_requester'  => (int) $row['requester_id'] === $me,
            'is_manager'    => TaskApproval::canApprove($project, $me),
            'rating'        => $rating,
            'rating_label'  => self::RATINGS[$rating][0] ?? '',
            'rating_color'  => self::RATINGS[$rating][1] ?? '',
            'rating_bg'     => self::RATINGS[$rating][2] ?? '',
            'comment'       => (string) $row['comment'],
            // O que foi feito, escrito pelo responsavel (equipe); o gerente le e encerra
            'summary'       => (string) ($row['summary'] ?? ''),
            'summary_by'    => (int) $row['summary_by'] > 0 ? TaskApproval::userName((int) $row['summary_by']) : '',
            'summary_at'    => $date($row['summary_at']),
            'can_summary'   => $open && ($isWriter || TaskApproval::canApprove($project, $me)),
            'is_writer'     => $isWriter,
            'writers'       => self::names($responsibles),
            'managers'      => implode(', ', array_filter(array_map([TaskApproval::class, 'userName'], TaskApproval::approvers($project)))),
            'requested_at'  => $date($row['requested_at']),
            'rated_at'      => $date($row['rated_at']),
            'closed_at'     => $date($row['closed_at']),
            'closed_by'     => (int) $row['closed_by'] > 0 ? TaskApproval::userName((int) $row['closed_by']) : '',
            'reminders'     => (int) $row['reminders'],
            'days_left'     => $requested > 0 ? max(0, self::REMIND_DAYS - intdiv(time() - $requested, 86400)) : self::REMIND_DAYS,
            'task_running'  => self::taskKind((int) $row['task_id']) === 'running',
            'rate_url'      => Shell::url('/front/project.rate.php?id=' . $id),
            'ratings'       => array_map(static fn (int $n, array $r): array => ['value' => $n, 'label' => $r[0], 'color' => $r[1], 'bg' => $r[2]], array_keys(self::RATINGS), self::RATINGS),
        ];
    }

    /** "Ana, Bruno e mais 2" */
    private static function names(array $ids): string
    {
        $names = array_values(array_filter(array_map([TaskApproval::class, 'userName'], $ids)));
        $more = count($names) - 3;
        return implode(', ', array_slice($names, 0, 3)) . ($more > 0 ? ' e mais ' . $more : '');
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
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `projects_id` int unsigned NOT NULL,
                    `requester_id` int unsigned NOT NULL DEFAULT 0,
                    `phase_id` int unsigned NOT NULL DEFAULT 0,
                    `task_id` int unsigned NOT NULL DEFAULT 0,
                    `status` varchar(20) NOT NULL DEFAULT '',
                    `rating` tinyint unsigned NOT NULL DEFAULT 0,
                    `comment` text,
                    `summary` text,
                    `summary_by` int unsigned NOT NULL DEFAULT 0,
                    `summary_at` timestamp NULL DEFAULT NULL,
                    `requested_by` int unsigned NOT NULL DEFAULT 0,
                    `requested_at` timestamp NULL DEFAULT NULL,
                    `reminders` int unsigned NOT NULL DEFAULT 0,
                    `last_reminder_at` timestamp NULL DEFAULT NULL,
                    `rated_at` timestamp NULL DEFAULT NULL,
                    `closed_at` timestamp NULL DEFAULT NULL,
                    `closed_by` int unsigned NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `projects_id` (`projects_id`),
                    KEY `status` (`status`),
                    KEY `requester_id` (`requester_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->fieldExists(self::TABLE, 'summary')) {
                $DB->doQuery('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `summary` text');
            }
            if (!$DB->fieldExists(self::TABLE, 'summary_by')) {
                $DB->doQuery('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `summary_by` int unsigned NOT NULL DEFAULT 0, ADD COLUMN `summary_at` timestamp NULL DEFAULT NULL');
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de aceite de projetos: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
