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
        global $DB;
        if ($pending !== [] || Certificates::canDecide($uid) || in_array($uid, Managers::improvementApprovers(), true)) {
            return true;
        }
        try {
            if (countElementsInTable('glpi_projects', ['users_id' => $uid, 'is_deleted' => 0]) > 0) {
                return true;
            }
            return countElementsInTable('glpi_ticketvalidations', ['OR' => [
                ['users_id_validate' => $uid],
                ['itemtype_target' => 'User', 'items_id_target' => $uid],
            ]]) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return list<array<string, mixed>> pendentes, mais novos primeiro */
    public static function pending(int $uid, array $myGroups): array
    {
        $out = [];
        foreach (['certs', 'improvements', 'tasks', 'validations'] as $part) {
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
            $out[] = self::item('cert', (int) $r['id'], 'Certificado', CertRequests::nameWithBranch((string) ($r['cert_name'] ?? 'Certificado')),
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
            if (!$project->getFromDB((int) $r['projects_id']) || !TaskApproval::canApprove($project, $uid)) {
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
            $out[] = self::item('validation', (int) $r['id'], $kind, '#' . (int) $r['tickets_id'] . ' ' . $r['name'],
                self::requester((int) $r['tickets_id']), (string) $r['submission_date'], self::portal('/front/ticket.form.php?id=' . (int) $r['tickets_id']));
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
                    $out[] = self::item('cert', (int) $r['id'], 'Certificado', CertRequests::nameWithBranch((string) ($r['cert_name'] ?? 'Certificado')), TaskApproval::userName((int) $r['users_id']),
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
            foreach ($DB->request(['SELECT' => ['v.id', 'v.tickets_id', 'v.status', 'v.validation_date', 't.name'], 'FROM' => 'glpi_ticketvalidations AS v',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'v' => 'tickets_id']]],
                'WHERE' => array_merge(['v.users_id_validate' => $uid, 'v.status' => [TicketValidation::ACCEPTED, TicketValidation::REFUSED]], Improvements::excludeCriteria('t')),
                'ORDER' => 'v.validation_date DESC', 'LIMIT' => $limit]) as $r) {
                $out[] = self::item('validation', (int) $r['id'], 'Chamado', '#' . (int) $r['tickets_id'] . ' ' . $r['name'], self::requester((int) $r['tickets_id']),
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
                    $add(self::item('cert', (int) $r['id'], 'Certificado', CertRequests::nameWithBranch((string) ($r['cert_name'] ?? 'Certificado')), '',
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
            foreach ($DB->request(['SELECT' => ['v.id', 'v.tickets_id', 'v.status', 'v.users_id_validate', 'v.items_id_target', 'v.itemtype_target', 'v.submission_date', 'v.validation_date', 't.name', 't.itilcategories_id'],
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
                $by = (int) $r['users_id_validate'] ?: ($r['itemtype_target'] === 'User' ? (int) $r['items_id_target'] : 0);
                $add(self::item('validation', (int) $r['id'], $kind, '#' . (int) $r['tickets_id'] . ' ' . $r['name'], '',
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
        $reason = trim(strip_tags($reason));
        switch ($type) {
            case 'cert':
                return CertRequests::decide($id, $approve, $reason, $uid);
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
                $ok = (new TicketValidation())->update([
                    'id'                 => $id,
                    'status'             => $approve ? TicketValidation::ACCEPTED : TicketValidation::REFUSED,
                    'comment_validation' => $reason,
                    'users_id_validate'  => $uid,
                ]);
                if (!$ok) {
                    throw new \InvalidArgumentException('Não foi possível registrar a decisão.');
                }
                return $approve ? 'Chamado aprovado.' : 'Chamado recusado.';
        }
        throw new \InvalidArgumentException('Aprovação desconhecida.');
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
