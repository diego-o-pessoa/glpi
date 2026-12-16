<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Group_User;
use Project;
use ProjectState;
use ProjectTask;
use Session;
use Toolbox;

/**
 * Aprovacao das tarefas de projeto pelo gestor.
 *
 * Quem esta na equipe "encerra" a tarefa: ela fica "Aguardando aprovacao"
 * (com a data de fim real preenchida) e o gestor recebe um e-mail. So vira
 * "Concluida" quando o gestor aprova; se ele reprovar, volta para "Em
 * andamento" e a data de fim e limpa. Quando o proprio gestor encerra, ja
 * conclui direto. Usado pelo Super-Admin (TaskForm) e pelo Self-Service.
 *
 * Gestor = responsavel do projeto; sem responsavel, o grupo gestor do
 * projeto; sem nenhum dos dois, quem pode editar o projeto.
 */
final class TaskApproval
{
    public const TABLE = 'glpi_plugin_ativacentral_taskapprovals';
    public const STATE_NAME = 'Aguardando aprovação';

    /** Estado do GLPI "Aguardando aprovacao" (criado na primeira vez). */
    public static function stateId(): int
    {
        global $DB;
        static $id = null;
        if ($id !== null) {
            return $id;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $row) {
            if ((int) $row['is_finished'] === 0 && preg_match('/aprova/iu', (string) $row['name']) === 1) {
                return $id = (int) $row['id'];
            }
        }
        $state = new ProjectState();
        $id = (int) $state->add(['name' => self::STATE_NAME, 'color' => '#8b5cf6', 'is_finished' => 0]);
        return $id;
    }

    public static function isPending(ProjectTask $task): bool
    {
        $state = (int) $task->fields['projectstates_id'];
        return $state > 0 && $state === self::stateId();
    }

    /** @return list<int> ids dos gestores que recebem o pedido */
    public static function approvers(Project $project): array
    {
        $owner = (int) $project->fields['users_id'];
        if ($owner > 0) {
            return [$owner];
        }
        $group = (int) ($project->fields['groups_id'] ?? 0);
        if ($group > 0) {
            return array_values(array_unique(array_map(static fn (array $u): int => (int) $u['id'], Group_User::getGroupUsers($group))));
        }
        return [];
    }

    /** Quem decide a tarefa: o aprovador dela (Validacao/Marco) ou o gestor do projeto. */
    public static function approversForTask(ProjectTask $task, Project $project): array
    {
        $own = TaskTypes::approverFor($task);
        return $own > 0 ? [$own] : self::approvers($project);
    }

    public static function canApprove(Project $project, int $userId, ?ProjectTask $task = null): bool
    {
        if ($task !== null && ($own = TaskTypes::approverFor($task)) > 0) {
            return $userId > 0 && $userId === $own;
        }
        $approvers = self::approvers($project);
        if ($approvers !== []) {
            return in_array($userId, $approvers, true);
        }
        // Projeto sem gestor: quem pode editar o projeto decide.
        return Session::getLoginUserID() === $userId && $project->can((int) $project->getID(), UPDATE);
    }

    /**
     * Pessoa da equipe encerrou a tarefa. Retorna true se ja ficou concluida
     * (quem encerrou e o gestor) ou false se foi para aprovacao.
     */
    public static function finish(ProjectTask $task, Project $project, int $userId): bool
    {
        // Tarefa de aceite do projeto: so pelo fluxo do solicitante (ProjectClosure).
        ProjectClosure::guardFinish($task);
        // Validacao so encerra com o aprovador da tarefa definido
        if (TaskTypes::kindOf($task) === 'validation' && TaskTypes::approver((int) $task->getID()) <= 0) {
            throw new \InvalidArgumentException('Esta tarefa é de Validação: defina o aprovador (em Equipe da tarefa) antes de encerrar.');
        }
        if (self::canApprove($project, $userId, $task)) {
            self::markDone($task);
            self::record((int) $task->getID(), $userId, 'approved', $userId, TaskTypes::approverFor($task) > 0 ? 'Concluída pelo aprovador.' : 'Concluída pelo gestor.');
            return true;
        }
        $now = date('Y-m-d H:i:s');
        $fields = [
            'id'               => (int) $task->getID(),
            'projectstates_id' => self::stateId(),
            'percent_done'     => 0,
            'real_end_date'    => $now,
        ];
        if (empty($task->fields['real_start_date'])) {
            $fields['real_start_date'] = $now;
        }
        $task->update($fields);
        self::record((int) $task->getID(), $userId, 'pending');
        foreach (self::approversForTask($task, $project) as $approver) {
            if ($approver !== $userId) {
                Mail::taskNotice($project, $task, $approver, 'request', self::userName($userId));
                DesktopAlerts::taskRequested($task, $project, $approver, $userId);
            }
        }
        return false;
    }

    /** @throws \InvalidArgumentException */
    public static function approve(ProjectTask $task, Project $project, int $userId): void
    {
        self::guard($task, $project, $userId);
        self::markDone($task);
        $pending = self::pending((int) $task->getID());
        self::decide((int) $task->getID(), 'approved', $userId, '');
        if ($pending !== null && (int) $pending['requested_by'] !== $userId) {
            Mail::taskNotice($project, $task, (int) $pending['requested_by'], 'approved', self::userName($userId));
            DesktopAlerts::taskDecided($task, $project, (int) $pending['requested_by'], true, $userId);
        }
    }

    /** @throws \InvalidArgumentException */
    public static function reject(ProjectTask $task, Project $project, int $userId, string $reason): void
    {
        self::guard($task, $project, $userId);
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Diga o motivo da reprovação, para quem fez a tarefa saber o que ajustar.');
        }
        $running = self::stateFor('running');
        $task->update([
            'id'               => (int) $task->getID(),
            'projectstates_id' => $running,
            'percent_done'     => 0,
        ]);
        // Reprovada: a data de fim volta a ficar em branco. Direto no banco: o
        // GLPI calcula a duracao com new DateTime('NULL') e quebra.
        global $DB;
        $DB->update('glpi_projecttasks', ['real_end_date' => null, 'effective_duration' => 0], ['id' => (int) $task->getID()]);
        $task->getFromDB((int) $task->getID());
        $pending = self::pending((int) $task->getID());
        self::decide((int) $task->getID(), 'rejected', $userId, $reason);
        // O motivo fica so no card Aprovacao (nao vai para as atualizacoes).
        if ($pending !== null && (int) $pending['requested_by'] !== $userId) {
            Mail::taskNotice($project, $task, (int) $pending['requested_by'], 'rejected', self::userName($userId), $reason);
            DesktopAlerts::taskDecided($task, $project, (int) $pending['requested_by'], false, $userId);
        }
    }

    /** Pedido em aberto da tarefa (quem pediu e quando). */
    public static function pending(int $taskId): ?array
    {
        global $DB;
        if (!self::ensureTable()) {
            return null;
        }
        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['projecttasks_id' => $taskId, 'status' => 'pending'],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();
        return $row ?: null;
    }

    /** Resumo para as telas: [pendente, quem pediu, quando]. */
    public static function info(ProjectTask $task): array
    {
        if (!self::isPending($task)) {
            return ['pending' => false, 'requested_by' => '', 'requested_at' => ''];
        }
        $row = self::pending((int) $task->getID());
        return [
            'pending'      => true,
            'requested_by' => $row ? self::userName((int) $row['requested_by']) : '',
            'requested_at' => $row && $row['requested_at'] ? date('d/m/Y H:i', strtotime((string) $row['requested_at'])) : '',
        ];
    }

    /**
     * Card Aprovacao da tela da tarefa: situacao do ultimo pedido, motivo e
     * historico (quem pediu, quem aprovou/reprovou). Vazio se nunca pediu.
     *
     * @return array{state: string, label: string, by: string, at: string, reason: string, events: list<array{tone: string, at: string, text: string}>}|null
     */
    public static function card(int $taskId): ?array
    {
        global $DB;
        if (!self::ensureTable()) {
            return null;
        }
        $rows = iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['projecttasks_id' => $taskId], 'ORDER' => 'id ASC']), false);
        if ($rows === []) {
            return null;
        }
        $fmt = static fn ($d): string => $d ? date('d/m/Y H:i', strtotime((string) $d)) : '';
        $events = [];
        foreach ($rows as $r) {
            $decided = in_array($r['status'], ['approved', 'rejected'], true) && (int) $r['decided_by'] > 0;
            // Concluida direto pelo gestor nao tem "pedido"
            if ((int) $r['requested_by'] > 0 && $r['requested_at'] && !($decided && (int) $r['requested_by'] === (int) $r['decided_by'])) {
                $events[] = ['tone' => 'wait', 'at' => $fmt($r['requested_at']), 'text' => self::userName((int) $r['requested_by']) . ' pediu aprovação'];
            }
            if ($decided) {
                $events[] = ['tone' => $r['status'] === 'approved' ? 'ok' : 'no', 'at' => $fmt($r['decided_at']),
                    'text' => self::userName((int) $r['decided_by']) . ($r['status'] === 'approved' ? ' aprovou' : ' reprovou')];
            }
        }
        $last = end($rows);
        $state = match ((string) $last['status']) { 'approved' => 'approved', 'rejected' => 'rejected', default => 'pending' };
        return [
            'state'  => $state,
            'label'  => ['approved' => 'Aprovada', 'rejected' => 'Reprovada', 'pending' => 'Aguardando aprovação'][$state],
            'by'     => $state === 'pending' ? self::userName((int) $last['requested_by']) : self::userName((int) $last['decided_by']),
            'at'     => $fmt($state === 'pending' ? $last['requested_at'] : $last['decided_at']),
            'reason' => $state === 'rejected' ? (string) $last['comment'] : '',
            'events' => array_slice($events, -6),
        ];
    }

    public static function userName(int $id): string
    {
        $user = new \User();
        if ($id <= 0 || !$user->getFromDB($id)) {
            return '';
        }
        $name = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
        $name = $name !== '' ? $name : (string) $user->fields['name'];
        return trim((string) preg_replace('/\s+-\s+.*$|\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu', '', $name)) ?: $name;
    }

    private static function guard(ProjectTask $task, Project $project, int $userId): void
    {
        if (!self::canApprove($project, $userId, $task)) {
            throw new \InvalidArgumentException(TaskTypes::approverFor($task) > 0
                ? 'Só o aprovador desta tarefa (' . self::userName(TaskTypes::approverFor($task)) . ') pode aprovar ou reprovar.'
                : 'Só o gestor do projeto pode aprovar ou reprovar tarefas.');
        }
        if (!self::isPending($task)) {
            throw new \InvalidArgumentException('Esta tarefa não está aguardando aprovação.');
        }
    }

    private static function markDone(ProjectTask $task): void
    {
        $fields = [
            'id'               => (int) $task->getID(),
            'projectstates_id' => self::stateFor('done'),
            'percent_done'     => 100,
        ];
        $now = date('Y-m-d H:i:s');
        if (empty($task->fields['real_end_date'])) {
            $fields['real_end_date'] = $now;
        }
        if (empty($task->fields['real_start_date'])) {
            $fields['real_start_date'] = $now;
        }
        $task->update($fields);
    }

    /** Estado do GLPI para Concluida / Em andamento. */
    public static function stateFor(string $kind): int
    {
        global $DB;
        $fallback = 0;
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates', 'ORDER' => 'id ASC']) as $row) {
            $name = mb_strtolower((string) $row['name']);
            $finished = (int) $row['is_finished'] === 1;
            if (str_contains($name, 'cancel') || str_contains($name, 'aprova')) {
                continue;
            }
            if ($kind === 'done' && $finished) {
                if (preg_match('/conclu|finaliz/u', $name) === 1) {
                    return (int) $row['id'];
                }
                $fallback = $fallback ?: (int) $row['id'];
            }
            if ($kind === 'running' && !$finished && preg_match('/execu|andamento|progress/u', $name) === 1) {
                return (int) $row['id'];
            }
        }
        return $fallback;
    }

    private static function record(int $taskId, int $requestedBy, string $status, int $decidedBy = 0, string $comment = ''): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        // Um pedido em aberto por tarefa: o novo substitui o anterior.
        $DB->update(self::TABLE, ['status' => 'replaced'], ['projecttasks_id' => $taskId, 'status' => 'pending']);
        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'projecttasks_id' => $taskId,
            'requested_by'    => $requestedBy,
            'requested_at'    => $now,
            'status'          => $status,
            'decided_by'      => $decidedBy,
            'decided_at'      => $decidedBy > 0 ? $now : null,
            'comment'         => mb_substr($comment, 0, 1000),
        ]);
    }

    private static function decide(int $taskId, string $status, int $userId, string $comment): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        $row = self::pending($taskId);
        if ($row === null) {
            self::record($taskId, 0, $status, $userId, $comment);
            return;
        }
        $DB->update(self::TABLE, [
            'status'     => $status,
            'decided_by' => $userId,
            'decided_at' => date('Y-m-d H:i:s'),
            'comment'    => mb_substr($comment, 0, 1000),
        ], ['id' => (int) $row['id']]);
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
                    `projecttasks_id` int unsigned NOT NULL,
                    `requested_by` int unsigned NOT NULL DEFAULT 0,
                    `requested_at` timestamp NULL DEFAULT NULL,
                    `status` varchar(20) NOT NULL DEFAULT 'pending',
                    `decided_by` int unsigned NOT NULL DEFAULT 0,
                    `decided_at` timestamp NULL DEFAULT NULL,
                    `comment` text,
                    PRIMARY KEY (`id`),
                    KEY `task_status` (`projecttasks_id`, `status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de aprovacoes: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
