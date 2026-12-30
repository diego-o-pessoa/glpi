<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Glpi\DBAL\QuerySubQuery;
use Project;
use ProjectTask;
use Ticket;
use TicketValidation;
use Toolbox;

/**
 * "Minhas aprovacoes" da Visao Geral do Self-Service: tudo que espera a
 * decisao do gestor (certificados, melhorias, tarefas de projeto e
 * aprovacoes de chamado do GLPI), com aprovar/recusar e o historico.
 */
final class MyApprovals
{
    /** O card so aparece para quem aprova alguma coisa. */
    public static function isApprover(int $uid, array $pending): bool
    {
        // So quem tem algo para decidir agora ou e aprovador fixo (certificados, melhorias,
        // gestor de modulo do Protheus): sem pendentes continua com as abas e o historico
        return $pending !== [] || Certificates::canDecide($uid) || in_array($uid, Managers::improvementApprovers(), true)
            || Managers::isModuleApprover($uid);
    }

    /** @return list<array<string, mixed>> pendentes, mais novos primeiro */
    public static function pending(int $uid, array $myGroups): array
    {
        $out = [];
        foreach (['certs', 'improvements', 'tasks', 'validations', 'deliveries', 'projects'] as $part) {
            try {
                $out = array_merge($out, self::{$part}($uid, $myGroups));
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Minhas aprovacoes (' . $part . '): ' . $e->getMessage() . "\n");
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));
        return $out;
    }

    private static function item(string $type, int $id, string $kind, string $title, string $who, string $at, string $url, bool $inline = true, string $extra = ''): array
    {
        return [
            'type' => $type, 'id' => $id, 'kind' => $kind, 'title' => $title, 'who' => $who,
            'at' => $at, 'when' => self::when($at), 'url' => $url, 'inline' => $inline, 'extra' => $extra,
        ];
    }

    private static function certs(int $uid, array $myGroups): array
    {
        global $DB;
        if (!Certificates::canDecide($uid) || !$DB->tableExists(CertRequests::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['r.id', 'r.users_id', 'r.date_creation', 'c.name AS cert_name'],
            'FROM'      => CertRequests::TABLE . ' AS r',
            'LEFT JOIN' => ['glpi_certificates AS c' => ['ON' => ['c' => 'id', 'r' => 'certificates_id']]],
            'WHERE'     => ['r.status' => 'pending'],
        ]) as $r) {
            $out[] = self::item('cert', (int) $r['id'], 'Certificado', self::certTitle((string) ($r['cert_name'] ?? 'Certificado')),
                TaskApproval::userName((int) $r['users_id']), (string) $r['date_creation'], self::portal('/plugins/painel/front/certificates.php'));
        }
        return $out;
    }

    private static function improvements(int $uid, array $myGroups): array
    {
        global $DB;
        if (!$DB->tableExists(Improvements::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['i.tickets_id', 'i.number', 'i.requested_at', 't.name', 't.date'],
            'FROM'       => Improvements::TABLE . ' AS i',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'i' => 'tickets_id']]],
            'WHERE'      => ['i.status' => 'pending', 't.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED]],
        ]) as $r) {
            $tid = (int) $r['tickets_id'];
            if (!Improvements::canDecide($tid, $uid)) {
                continue;
            }
            // Aprovar pede horas, prioridade e ferramenta: vai para a tela da melhoria
            $out[] = self::item('improvement', $tid, 'Melhoria', '#' . ((int) $r['number'] ?: $tid) . ' ' . $r['name'],
                self::requester($tid), (string) ($r['requested_at'] ?: $r['date']), Improvements::approveUrl($tid), false);
        }
        return $out;
    }

    private static function tasks(int $uid, array $myGroups): array
    {
        global $DB;
        if (!$DB->tableExists(TaskApproval::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['a.projecttasks_id', 'a.requested_by', 'a.requested_at', 'pt.name AS task', 'pt.projects_id', 'p.name AS project'],
            'FROM'       => TaskApproval::TABLE . ' AS a',
            'INNER JOIN' => [
                'glpi_projecttasks AS pt' => ['ON' => ['pt' => 'id', 'a' => 'projecttasks_id']],
                'glpi_projects AS p'      => ['ON' => ['p' => 'id', 'pt' => 'projects_id']],
            ],
            'WHERE'      => ['a.status' => 'pending', 'p.is_deleted' => 0, 'pt.projectstates_id' => TaskApproval::stateId()],
        ]) as $r) {
            $project = new Project();
            $ptask = new \ProjectTask();
            if (!$project->getFromDB((int) $r['projects_id']) || !$ptask->getFromDB((int) $r['projecttasks_id'])
                || !TaskApproval::canApprove($project, $uid, $ptask)) {
                continue;
            }
            $out[] = self::item('task', (int) $r['projecttasks_id'], 'Projeto', (string) $r['task'],
                TaskApproval::userName((int) $r['requested_by']), (string) $r['requested_at'],
                self::portal('/plugins/painel/front/project_view.php?id=' . (int) $r['projects_id']), true, (string) $r['project']);
        }
        return $out;
    }

    private static function validations(int $uid, array $myGroups): array
    {
        global $DB;
        $target = [['users_id_validate' => $uid], ['itemtype_target' => 'User', 'items_id_target' => $uid]];
        if ($myGroups !== []) {
            $target[] = ['itemtype_target' => 'Group', 'items_id_target' => $myGroups];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['v.id', 'v.tickets_id', 'v.users_id', 'v.submission_date', 't.name', 't.itilcategories_id'],
            'FROM'       => 'glpi_ticketvalidations AS v',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'v' => 'tickets_id']]],
            'WHERE'      => array_merge(['v.status' => TicketValidation::WAITING, 't.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED], 'OR' => self::prefix($target, 'v.')], Improvements::excludeCriteria('t')),
        ]) as $r) {
            [, $sub] = TicketCategories::split((int) $r['itilcategories_id']);
            $kind = ['Onboarding de Colaborador' => 'Onboarding', 'Solicitar certificado' => 'Certificado'][$sub] ?? ($sub !== '' ? $sub : 'Chamado');
            $out[] = self::item('validation', (int) $r['id'], $kind, TicketNumbers::label((int) $r['tickets_id']) . ' ' . $r['name'],
                self::requester((int) $r['tickets_id']), (string) $r['submission_date'], self::portal('/front/ticket.form.php?id=' . (int) $r['tickets_id']));
        }
        return $out;
    }

    /**
     * Chamados e melhorias finalizados pelo T.I. em que a pessoa e o solicitante:
     * aprovar a entrega pede a nota de 1 a 5, por isso abre a tela do chamado.
     */
    private static function deliveries(int $uid, array $myGroups): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 't.solvedate', 't.date_mod'],
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => ['tu.users_id' => $uid, 'tu.type' => 1, 't.status' => Ticket::SOLVED, 't.is_deleted' => 0],
            'ORDER'      => 't.solvedate DESC',
        ]) as $r) {
            $tid = (int) $r['id'];
            $num = Improvements::number($tid);
            $tech = $DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $tid, 'type' => 2], 'LIMIT' => 1])->current();
            $out[] = self::item('delivery', $tid, $num > 0 ? 'Entrega da melhoria' : 'Entrega do chamado', TicketNumbers::label($tid) . ' ' . $r['name'],
                $tech ? TaskApproval::userName((int) $tech['users_id']) : '', (string) ($r['solvedate'] ?: $r['date_mod']),
                self::portal('/plugins/painel/front/ticket.php?id=' . $tid), false);
        }
        return $out;
    }

    /** Projetos na etapa de aceite em que a pessoa e o solicitante: aprovar pede a nota de 1 a 5. */
    private static function projects(int $uid, array $myGroups): array
    {
        global $DB;
        // Aceite "Em andamento" cujo pedido nao abriu na hora: abre agora
        ProjectClosure::openWaiting($uid);
        if (!$DB->tableExists(ProjectClosure::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['c.projects_id', 'c.requested_at', 'p.name', 'p.users_id'],
            'FROM'       => ProjectClosure::TABLE . ' AS c',
            'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['c' => 'projects_id', 'p' => 'id']]],
            'WHERE'      => ['c.requester_id' => $uid, 'c.status' => ['pending', 'expired'], 'p.is_deleted' => 0],
        ]) as $r) {
            $out[] = self::item('project', (int) $r['projects_id'], 'Aceite do projeto', (string) $r['name'],
                TaskApproval::userName((int) $r['users_id']), (string) $r['requested_at'],
                self::portal('/plugins/ativacentral/front/project.rate.php?id=' . (int) $r['projects_id']), false);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> ultimas decisoes de quem esta logado */
    public static function history(int $uid, int $limit = 15): array
    {
        global $DB;
        $out = [];
        $label = static fn (bool $ok): string => $ok ? 'Aprovado' : 'Recusado';
        try {
            if ($DB->tableExists(CertRequests::TABLE)) {
                foreach ($DB->request(['SELECT' => ['r.id', 'r.users_id', 'r.status', 'r.decided_at', 'c.name AS cert_name'], 'FROM' => CertRequests::TABLE . ' AS r',
                    'LEFT JOIN' => ['glpi_certificates AS c' => ['ON' => ['c' => 'id', 'r' => 'certificates_id']]],
                    'WHERE' => ['r.decided_by' => $uid, 'r.status' => ['approved', 'refused']], 'ORDER' => 'r.decided_at DESC', 'LIMIT' => $limit]) as $r) {
                    $out[] = self::item('cert', (int) $r['id'], 'Certificado', self::certTitle((string) ($r['cert_name'] ?? 'Certificado')), TaskApproval::userName((int) $r['users_id']),
                        (string) $r['decided_at'], self::portal('/plugins/painel/front/certificates.php'), false, $label($r['status'] === 'approved'));
                }
            }
            if ($DB->tableExists(Improvements::TABLE)) {
                foreach ($DB->request(['SELECT' => ['i.tickets_id', 'i.number', 'i.status', 'i.decided_at', 't.name'], 'FROM' => Improvements::TABLE . ' AS i',
                    'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'i' => 'tickets_id']]],
                    'WHERE' => ['i.approver_id' => $uid, 'i.status' => ['approved', 'refused'], 'NOT' => ['i.decided_at' => null]], 'ORDER' => 'i.decided_at DESC', 'LIMIT' => $limit]) as $r) {
                    $tid = (int) $r['tickets_id'];
                    $out[] = self::item('improvement', $tid, 'Melhoria', '#' . ((int) $r['number'] ?: $tid) . ' ' . $r['name'], self::requester($tid),
                        (string) $r['decided_at'], self::portal('/front/ticket.form.php?id=' . $tid), false, $label($r['status'] === 'approved'));
                }
            }
            if ($DB->tableExists(TaskApproval::TABLE)) {
                foreach ($DB->request(['SELECT' => ['a.projecttasks_id', 'a.requested_by', 'a.status', 'a.decided_at', 'pt.name AS task', 'pt.projects_id'], 'FROM' => TaskApproval::TABLE . ' AS a',
                    'INNER JOIN' => ['glpi_projecttasks AS pt' => ['ON' => ['pt' => 'id', 'a' => 'projecttasks_id']]],
                    'WHERE' => ['a.decided_by' => $uid, 'a.status' => ['approved', 'rejected']], 'ORDER' => 'a.decided_at DESC', 'LIMIT' => $limit]) as $r) {
                    $out[] = self::item('task', (int) $r['projecttasks_id'], 'Projeto', (string) $r['task'], TaskApproval::userName((int) $r['requested_by']),
                        (string) $r['decided_at'], self::portal('/plugins/painel/front/project_view.php?id=' . (int) $r['projects_id']), false, $label($r['status'] === 'approved'));
                }
            }
            if ($DB->tableExists(ProjectClosure::TABLE)) {
                foreach ($DB->request(['SELECT' => ['c.projects_id', 'c.rated_at', 'p.name', 'p.users_id'], 'FROM' => ProjectClosure::TABLE . ' AS c',
                    'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['c' => 'projects_id', 'p' => 'id']]],
                    'WHERE' => ['c.requester_id' => $uid, 'c.rating' => ['>', 0], 'p.is_deleted' => 0], 'ORDER' => 'c.rated_at DESC', 'LIMIT' => $limit]) as $r) {
                    $out[] = self::item('project', (int) $r['projects_id'], 'Aceite do projeto', (string) $r['name'], TaskApproval::userName((int) $r['users_id']),
                        (string) $r['rated_at'], self::portal('/plugins/ativacentral/front/project.rate.php?id=' . (int) $r['projects_id']), false, $label(true));
                }
            }
            foreach ($DB->request(['SELECT' => ['v.id', 'v.tickets_id', 'v.status', 'v.validation_date', 't.name'], 'FROM' => 'glpi_ticketvalidations AS v',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'v' => 'tickets_id']]],
                'WHERE' => array_merge(['v.users_id_validate' => $uid, 'v.status' => [TicketValidation::ACCEPTED, TicketValidation::REFUSED]], Improvements::excludeCriteria('t')),
                'ORDER' => 'v.validation_date DESC', 'LIMIT' => $limit]) as $r) {
                $out[] = self::item('validation', (int) $r['id'], 'Chamado', TicketNumbers::label((int) $r['tickets_id']) . ' ' . $r['name'], self::requester((int) $r['tickets_id']),
                    (string) $r['validation_date'], self::portal('/front/ticket.form.php?id=' . (int) $r['tickets_id']), false, $label((int) $r['status'] === TicketValidation::ACCEPTED));
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Historico de aprovacoes: ' . $e->getMessage() . "\n");
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));
        return array_slice($out, 0, $limit);
    }

    /**
     * Pedidos de quem esta logado que passam por aprovacao: os que aguardam
     * e os decididos nos ultimos 30 dias (extra = Aguardando/Aprovado/Recusado).
     *
     * @return list<array<string, mixed>>
     */
    public static function myRequests(int $uid, int $limit = 6): array
    {
        global $DB;
        $out = [];
        $since = date('Y-m-d H:i:s', strtotime('-30 days'));
        $state = static fn (string $st): string => match ($st) {
            'approved', 'accepted' => 'Aprovado',
            'refused', 'rejected'  => 'Recusado',
            'cancelled'            => 'Cancelado',
            default                => 'Aguardando aprovação',
        };
        $add = static function (array $it, string $st, int $by) use (&$out, $state): void {
            $it['extra'] = $state($st);
            $it['by'] = $by > 0 && $it['extra'] !== 'Aguardando aprovação' ? TaskApproval::userName($by) : '';
            $out[] = $it;
        };
        $recent = static fn (string $prefix): array => ['OR' => [[$prefix . 'status' => 'pending'], [$prefix . 'decided_at' => ['>=', $since]]]];
        try {
            if ($DB->tableExists(CertRequests::TABLE)) {
                foreach ($DB->request(['SELECT' => ['r.id', 'r.status', 'r.decided_by', 'r.date_creation', 'r.decided_at', 'c.name AS cert_name'], 'FROM' => CertRequests::TABLE . ' AS r',
                    'LEFT JOIN' => ['glpi_certificates AS c' => ['ON' => ['c' => 'id', 'r' => 'certificates_id']]],
                    'WHERE' => ['r.users_id' => $uid] + $recent('r.'), 'ORDER' => 'r.id DESC', 'LIMIT' => $limit]) as $r) {
                    $add(self::item('cert', (int) $r['id'], 'Certificado', self::certTitle((string) ($r['cert_name'] ?? 'Certificado')), '',
                        (string) ($r['decided_at'] ?: $r['date_creation']), self::portal('/plugins/painel/front/certificates.php'), false), (string) $r['status'], (int) $r['decided_by']);
                }
            }
            if ($DB->tableExists(Improvements::TABLE)) {
                foreach ($DB->request(['SELECT' => ['i.tickets_id', 'i.number', 'i.status', 'i.approver_id', 'i.requested_at', 'i.decided_at', 't.name'], 'FROM' => Improvements::TABLE . ' AS i',
                    'INNER JOIN' => [
                        'glpi_tickets AS t'       => ['ON' => ['t' => 'id', 'i' => 'tickets_id']],
                        'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 'i' => 'tickets_id']],
                    ],
                    'WHERE' => ['tu.users_id' => $uid, 'tu.type' => 1, 't.is_deleted' => 0, 'i.status' => ['pending', 'approved', 'refused']] + $recent('i.'),
                    'ORDER' => 'i.id DESC', 'LIMIT' => $limit]) as $r) {
                    $tid = (int) $r['tickets_id'];
                    $add(self::item('improvement', $tid, 'Melhoria', '#' . ((int) $r['number'] ?: $tid) . ' ' . $r['name'], '',
                        (string) ($r['decided_at'] ?: $r['requested_at']), self::portal('/front/ticket.form.php?id=' . $tid), false), (string) $r['status'], (int) $r['approver_id']);
                }
            }
            if ($DB->tableExists(TaskApproval::TABLE)) {
                foreach ($DB->request(['SELECT' => ['a.projecttasks_id', 'a.status', 'a.decided_by', 'a.requested_at', 'a.decided_at', 'pt.name AS task', 'pt.projects_id'], 'FROM' => TaskApproval::TABLE . ' AS a',
                    'INNER JOIN' => ['glpi_projecttasks AS pt' => ['ON' => ['pt' => 'id', 'a' => 'projecttasks_id']]],
                    'WHERE' => ['a.requested_by' => $uid] + $recent('a.'), 'ORDER' => 'a.id DESC', 'LIMIT' => $limit]) as $r) {
                    $add(self::item('task', (int) $r['projecttasks_id'], 'Projeto', (string) $r['task'], '',
                        (string) ($r['decided_at'] ?: $r['requested_at']), self::portal('/plugins/painel/front/project_view.php?id=' . (int) $r['projects_id']), false), (string) $r['status'], (int) $r['decided_by']);
                }
            }
            // Aprovacoes de chamado do GLPI nos chamados em que a pessoa e o solicitante
            foreach ($DB->request(['SELECT' => ['v.id', 'v.tickets_id', 'v.status', 'v.users_id_validate', 'v.items_id_target', 'v.itemtype_target', 'v.submission_date', 'v.validation_date', 't.name', 't.itilcategories_id', 't.status AS ticket_status'],
                'FROM' => 'glpi_ticketvalidations AS v',
                'INNER JOIN' => [
                    'glpi_tickets AS t'       => ['ON' => ['t' => 'id', 'v' => 'tickets_id']],
                    'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 'v' => 'tickets_id']],
                ],
                'WHERE' => array_merge(['tu.users_id' => $uid, 'tu.type' => 1, 't.is_deleted' => 0, 'OR' => [['v.status' => TicketValidation::WAITING], ['v.validation_date' => ['>=', $since]]]], Improvements::excludeCriteria('t')),
                'ORDER' => 'v.id DESC', 'LIMIT' => $limit]) as $r) {
                [, $sub] = TicketCategories::split((int) $r['itilcategories_id']);
                $kind = ['Onboarding de Colaborador' => 'Onboarding', 'Solicitar certificado' => 'Certificado'][$sub] ?? ($sub !== '' ? $sub : 'Chamado');
                $st = match ((int) $r['status']) { TicketValidation::ACCEPTED => 'approved', TicketValidation::REFUSED => 'refused', default => 'pending' };
                // Chamado encerrado antes da decisao: nao fica "Aguardando" para sempre
                if ($st === 'pending' && (int) $r['ticket_status'] >= Ticket::SOLVED) {
                    $st = 'cancelled';
                }
                $by = (int) $r['users_id_validate'] ?: ($r['itemtype_target'] === 'User' ? (int) $r['items_id_target'] : 0);
                $add(self::item('validation', (int) $r['id'], $kind, TicketNumbers::label((int) $r['tickets_id']) . ' ' . $r['name'], '',
                    (string) ($r['validation_date'] ?: $r['submission_date']), self::portal('/front/ticket.form.php?id=' . (int) $r['tickets_id']), false), $st, $by);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Meus pedidos com aprovacao: ' . $e->getMessage() . "\n");
        }
        // Aguardando primeiro, depois os mais recentes
        usort($out, static fn (array $a, array $b): int => [(int) ($b['extra'] === 'Aguardando aprovação'), (string) $b['at']] <=> [(int) ($a['extra'] === 'Aguardando aprovação'), (string) $a['at']]);
        return array_slice($out, 0, $limit);
    }

    /**
     * Aprovar ou recusar direto da Visao Geral.
     *
     * @throws \InvalidArgumentException
     */
    public static function decide(string $type, int $id, bool $approve, string $reason, int $uid, array $myGroups): string
    {
        global $DB;
        $reason = trim(strip_tags($reason));
        switch ($type) {
            case 'cert':
                return CertRequests::decide($id, $approve, $reason, $uid);
            case 'delivery':
                // Aprovar pede a nota: so pela tela do chamado. Recusar reabre com o motivo.
                if ($approve) {
                    throw new \InvalidArgumentException('Para aprovar a entrega, abra a tela dela e dê uma nota de 1 a 5.');
                }
                return People::answerDelivery($id, $uid, false, $reason);
            case 'project':
                throw new \InvalidArgumentException('Para aprovar o projeto, abra a tela dele e dê uma nota de 1 a 5.');
            case 'improvement':
                if ($approve) {
                    throw new \InvalidArgumentException('Para aprovar a melhoria, abra a tela dela e defina as horas e a prioridade.');
                }
                Improvements::refuse($id, $uid, $reason);
                return 'Melhoria recusada.';
            case 'task':
                $task = new ProjectTask();
                $project = new Project();
                if (!$task->getFromDB($id) || !$project->getFromDB((int) $task->fields['projects_id'])) {
                    throw new \InvalidArgumentException('Tarefa não encontrada.');
                }
                if ($approve) {
                    TaskApproval::approve($task, $project, $uid);
                    return 'Tarefa aprovada.';
                }
                TaskApproval::reject($task, $project, $uid, $reason);
                return 'Tarefa reprovada.';
            case 'validation':
                $mine = array_filter(self::validations($uid, $myGroups), static fn (array $v): bool => $v['id'] === $id);
                if ($mine === []) {
                    throw new \InvalidArgumentException('Esta aprovação não está aguardando você.');
                }
                if (!$approve && mb_strlen($reason) < 3) {
                    throw new \InvalidArgumentException('Explique o motivo da recusa.');
                }
                $val = new TicketValidation();
                if (!$val->getFromDB($id)) {
                    throw new \InvalidArgumentException('Aprovação não encontrada.');
                }
                $status = $approve ? TicketValidation::ACCEPTED : TicketValidation::REFUSED;
                $input = ['id' => $id, 'status' => $status, 'comment_validation' => $reason !== '' ? $reason : ($approve ? '' : '-')];
                // O GLPI so aceita a resposta de quem e o alvo (ou substituto); sem isso some o status
                $ok = $val->canAnswer() ? $val->update($input) : false;
                $val->getFromDB($id);
                if (!$ok || (int) $val->fields['status'] !== $status) {
                    // Pedido feito a ele (lista acima): grava direto, como o GLPI faria
                    if ((int) $val->fields['status'] === TicketValidation::WAITING) {
                        $DB->update('glpi_ticketvalidations', [
                            'status' => $status, 'comment_validation' => $input['comment_validation'],
                            'users_id_validate' => $uid, 'validation_date' => date('Y-m-d H:i:s'),
                        ], ['id' => $id]);
                        self::refreshTicketValidation((int) $val->fields['tickets_id']);
                    }
                    $val->getFromDB($id);
                    if ((int) $val->fields['status'] !== $status) {
                        throw new \InvalidArgumentException('Não foi possível registrar a decisão' . self::glpiErrors() . '.');
                    }
                }
                // Aprovacao antes do atendimento: libera para o T.I. ou cancela
                OpenApproval::sync((int) $val->fields['tickets_id']);
                return $approve ? 'Chamado aprovado.' : 'Chamado recusado.';
        }
        throw new \InvalidArgumentException('Aprovação desconhecida.');
    }

    /**
     * Detalhes de um pedido pendente para a janela "Detalhes" (so de quem pode decidir).
     *
     * @return array<string, mixed>|null
     */
    public static function details(string $type, int $id, int $uid, array $myGroups): ?array
    {
        $item = null;
        foreach (self::pending($uid, $myGroups) as $p) {
            if ($p['type'] === $type && $p['id'] === $id) {
                $item = $p;
                break;
            }
        }
        if ($item === null) {
            return null;
        }
        $d = [
            'type' => $type, 'id' => $id, 'inline' => $item['inline'], 'kind' => $item['kind'], 'title' => $item['title'],
            'sub' => 'Pedido por ' . ($item['who'] !== '' ? $item['who'] : '—') . ' · ' . $item['when'] . ' · aguardando você',
            'fields' => [], 'sections' => [], 'alerts' => [], 'link' => $item['url'], 'link_label' => 'Abrir tela completa',
        ];
        try {
            return match ($type) {
                'cert'        => self::certDetails($d, $id),
                'task'        => self::taskDetails($d, $id),
                'improvement' => self::ticketDetails($d, $id, true),
                'validation'  => self::validationDetails($d, $id),
                default       => $d,
            };
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Detalhes da aprovacao: ' . $e->getMessage() . "\n");
            return $d;
        }
    }

    private static function certDetails(array $d, int $id): array
    {
        global $DB;
        $row = null;
        foreach (CertRequests::pending() as $r) {
            if ((int) $r['id'] === $id) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            return $d;
        }
        $req = $DB->request(['SELECT' => ['certificates_id'], 'FROM' => CertRequests::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        $certId = (int) ($req['certificates_id'] ?? 0);
        $exp = $certId > 0 ? $DB->request(['SELECT' => ['date_expiration'], 'FROM' => 'glpi_certificates', 'WHERE' => ['id' => $certId], 'LIMIT' => 1])->current() : null;
        $expDate = (string) ($exp['date_expiration'] ?? '');
        $valid = $expDate === '' ? '—' : date('d/m/Y', (int) strtotime($expDate)) . (strtotime($expDate) < time() ? ' (vencido)' : ' (vigente)');
        [$holder, $doc] = CertRequests::splitName((string) $row['cert_name']);
        $d['kind'] = 'Certificado · Pedido de instalação';
        $d['sub'] = 'Pedido por ' . $row['user'] . ($row['sector'] !== '' ? ' (' . $row['sector'] . ')' : '') . ' · ' . $row['date'] . ' · aguardando você';
        $d['fields'] = [
            ['Titular', $holder], ['Documento', $doc !== '' ? $doc : '—'],
            ['Validade', $valid], ['Solicitante', $row['user'] . ($row['sector'] !== '' ? ' · ' . $row['sector'] : '')],
            ['Máquina', $row['computer'] !== '' ? $row['computer'] : 'ainda não identificada'], ['Usuário da VPN', $row['vpn_user'] !== '' ? $row['vpn_user'] : '—'],
        ];
        if ((string) $row['comment'] !== '') {
            $d['sections'][] = ['title' => 'Motivo do pedido', 'text' => (string) $row['comment']];
        }
        if ($certId > 0 && $DB->tableExists(Certificates::INSTALLS)) {
            $names = [];
            foreach ($DB->request(['SELECT' => ['users_id'], 'DISTINCT' => true, 'FROM' => Certificates::INSTALLS, 'WHERE' => ['certificates_id' => $certId, 'users_id' => ['>', 0]]]) as $r) {
                $names[] = TaskApproval::userName((int) $r['users_id']);
            }
            $d['sections'][] = ['title' => 'Quem já tem instalado', 'chips' => $names !== [] ? array_slice($names, 0, 8) : ['Ninguém ainda'], 'more' => max(0, count($names) - 8)];
        }
        $checks = (array) $row['checks'];
        $d['sections'][] = ['title' => 'Conferência para instalação automática', 'checks' => [
            ['IP da máquina', !empty($checks['ip'])], ['Usuário da VPN', !empty($checks['vpn'])],
        ]];
        if (!$row['checks_ok']) {
            $d['alerts'][] = 'As conferências ainda não bateram: depois de aprovado, pode precisar do T.I. para instalar.';
        }
        $d['link'] = (string) $row['cert_url'];
        $d['link_label'] = 'Abrir certificado';
        return $d;
    }

    private static function taskDetails(array $d, int $id): array
    {
        global $DB;
        $task = new ProjectTask();
        $project = new Project();
        if (!$task->getFromDB($id) || !$project->getFromDB((int) $task->fields['projects_id'])) {
            return $d;
        }
        $parent = (int) $task->fields['projecttasks_id'];
        $phase = $parent > 0 ? (string) $DB->request(['SELECT' => 'name', 'FROM' => 'glpi_projecttasks', 'WHERE' => ['id' => $parent], 'LIMIT' => 1])->current()['name'] : '';
        $pending = TaskApproval::pending($id);
        $d['kind'] = 'Projeto · Tarefa concluída';
        $d['fields'] = [
            ['Projeto', (string) $project->fields['name']], ['Fase', $phase !== '' ? $phase : '—'],
            ['Concluída por', $pending ? TaskApproval::userName((int) $pending['requested_by']) : '—'], ['Andamento', (int) $task->fields['percent_done'] . '%'],
            ['Início previsto', self::day((string) $task->fields['plan_start_date'])], ['Fim previsto', self::day((string) $task->fields['plan_end_date'])],
        ];
        if (trim((string) $task->fields['content']) !== '') {
            $d['sections'][] = ['title' => 'Descrição da tarefa', 'rich' => (string) $task->fields['content']];
        }
        $docs = [];
        foreach (self::documents('ProjectTask', $id) as $doc) {
            $docs[] = [$doc['name'], self::portal('/plugins/painel/front/task_doc.php?task=' . $id . '&doc=' . $doc['id'])];
        }
        if ($docs !== []) {
            $d['sections'][] = ['title' => 'Anexos', 'links' => $docs];
        }
        $d['link_label'] = 'Abrir projeto';
        return $d;
    }

    private static function validationDetails(array $d, int $id): array
    {
        global $DB;
        $v = $DB->request(['SELECT' => ['tickets_id', 'comment_submission'], 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!$v) {
            return $d;
        }
        $d = self::ticketDetails($d, (int) $v['tickets_id'], false);
        if (trim(strip_tags((string) $v['comment_submission'])) !== '') {
            array_unshift($d['sections'], ['title' => 'Pedido de aprovação', 'rich' => (string) $v['comment_submission']]);
        }
        return $d;
    }

    private static function ticketDetails(array $d, int $ticketId, bool $improvement): array
    {
        $t = new Ticket();
        if (!$t->getFromDB($ticketId)) {
            return $d;
        }
        [$cat, $sub] = TicketCategories::split((int) $t->fields['itilcategories_id']);
        $module = TicketCategories::module($ticketId);
        $num = $improvement ? Improvements::number($ticketId) : 0;
        $d['kind'] = ($improvement ? 'Melhoria #' . ($num ?: $ticketId) : $d['kind'] . ' · Chamado ' . TicketNumbers::label($ticketId));
        $d['title'] = (string) $t->fields['name'];
        $d['fields'] = [
            ['Solicitante', self::requester($ticketId) ?: '—'], ['Aberto em', self::day((string) $t->fields['date'], true)],
            ['Categoria', $cat !== '' ? $cat . ($sub !== '' ? ' › ' . $sub : '') : ($sub !== '' ? $sub : '—')], ['Módulo', $module !== '' ? $module : '—'],
        ];
        if ($improvement) {
            $row = Improvements::row($ticketId);
            if ((string) $row['tool'] !== '') {
                $d['fields'][] = ['Ferramenta', (string) $row['tool']];
            }
            $d['alerts'][] = 'Para aprovar, defina horas e prioridade na tela da melhoria.';
            $d['link_label'] = 'Abrir melhoria';
        } else {
            $d['link'] = self::portal('/front/ticket.form.php?id=' . $ticketId);
            $d['link_label'] = 'Abrir chamado completo';
        }
        if (trim(strip_tags((string) $t->fields['content'])) !== '') {
            $d['sections'][] = ['title' => 'Descrição', 'rich' => (string) $t->fields['content']];
        }
        $docs = [];
        foreach (self::documents('Ticket', $ticketId) as $doc) {
            $docs[] = [$doc['name'], self::portal('/plugins/painel/front/ticket_doc.php?ticket=' . $ticketId . '&doc=' . $doc['id'])];
        }
        if ($docs !== []) {
            $d['sections'][] = ['title' => 'Anexos', 'links' => $docs];
        }
        // Onboarding: "[Onboarding] nome – início 10/12/2026 – setor"
        if (preg_match('/in[ií]cio\s+(\d{2})\/(\d{2})\/(\d{4})/u', (string) $t->fields['name'], $m) === 1) {
            $start = strtotime($m[3] . '-' . $m[2] . '-' . $m[1]);
            if ($start !== false && self::businessDays(time(), $start) < 3) {
                $d['alerts'][] = $start < strtotime('today') ? 'A data de início já passou.' : 'Faltam menos de 3 dias úteis para o início.';
            }
        }
        return $d;
    }

    /** @return list<array{id: int, name: string}> */
    private static function documents(string $itemtype, int $itemId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['d.id', 'd.name', 'd.filename'],
            'FROM'       => 'glpi_documents AS d',
            'INNER JOIN' => ['glpi_documents_items AS di' => ['ON' => ['di' => 'documents_id', 'd' => 'id']]],
            'WHERE'      => ['di.itemtype' => $itemtype, 'di.items_id' => $itemId, 'd.is_deleted' => 0],
            'LIMIT'      => 20,
        ]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => (string) ($r['filename'] ?: $r['name'])];
        }
        return $out;
    }

    private static function businessDays(int $from, int $to): int
    {
        $n = 0;
        for ($t = strtotime('tomorrow', $from); $t <= $to; $t = strtotime('+1 day', $t)) {
            if ((int) date('N', $t) < 6) {
                $n++;
            }
        }
        return $n;
    }

    private static function day(string $value, bool $time = false): string
    {
        $ts = $value !== '' ? strtotime($value) : false;
        return $ts === false ? '—' : date($time ? 'd/m/Y H:i' : 'd/m/Y', $ts);
    }

    /** "ATIVA LOCACAO LTDA · Matriz" (sem o CNPJ, que deixa o card comprido). */
    private static function certTitle(string $name): string
    {
        $base = CertRequests::splitName($name)[0];
        $branch = CertRequests::branchOf($name);
        return $branch !== '' ? $base . ' · ' . $branch : $base;
    }

    /** Recalcula a aprovacao global do chamado depois de gravar direto. */
    private static function refreshTicketValidation(int $ticketId): void
    {
        $ticket = new Ticket();
        if ($ticketId > 0 && $ticket->getFromDB($ticketId)) {
            $global = TicketValidation::computeValidationStatus($ticket);
            $ticket->update(['id' => $ticketId, 'global_validation' => $global, '_disablenotif' => true]);
        }
    }

    /** Mensagens de erro que o GLPI deixou na sessao (" : texto"). */
    private static function glpiErrors(): string
    {
        $msgs = (array) ($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
        $text = trim(strip_tags(implode(' ', array_map('strval', $msgs))));
        return $text !== '' ? ': ' . $text : '';
    }

    private static function prefix(array $or, string $p): array
    {
        return array_map(static function (array $c) use ($p): array {
            $o = [];
            foreach ($c as $k => $v) {
                $o[$p . $k] = $v;
            }
            return $o;
        }, $or);
    }

    private static function requester(int $ticketId): string
    {
        global $DB;
        $r = $DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 1], 'LIMIT' => 1])->current();
        return $r ? TaskApproval::userName((int) $r['users_id']) : '';
    }

    private static function portal(string $path): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . $path;
    }

    /** "há 5 min", "há 2 h", "ontem" ou "01/12". */
    public static function when(string $at): string
    {
        $ts = $at !== '' ? strtotime($at) : false;
        if ($ts === false) {
            return '';
        }
        $diff = time() - $ts;
        if ($diff < 3600) {
            return $diff < 120 ? 'agora' : 'há ' . (int) floor($diff / 60) . ' min';
        }
        if (date('Y-m-d', $ts) === date('Y-m-d')) {
            return 'há ' . (int) floor($diff / 3600) . ' h';
        }
        if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) {
            return 'ontem';
        }
        return date('d/m', $ts);
    }
}
