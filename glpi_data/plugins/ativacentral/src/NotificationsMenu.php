<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Mini menu do sino (barra do topo): o que pede atencao de quem esta logado.
 * O GLPI nao tem caixa de notificacoes propria (avisa por e-mail), entao o
 * sino junta aqui chamados novos, respostas novas, aprovacoes de chamado e
 * tarefas de projeto aguardando aprovacao.
 */
final class NotificationsMenu
{
    private const LIMIT = 5;

    public static function url(): string
    {
        return Shell::url('/front/notifications.php');
    }

    /** @return array{total: int, groups: list<array<string, mixed>>} */
    public static function data(): array
    {
        $me = (int) Session::getLoginUserID();
        $groups = [];
        foreach ([
            static fn () => self::taskApprovals($me),
            static fn () => self::ticketApprovals($me),
            static fn () => self::newReplies($me),
            static fn () => self::newTickets(),
        ] as $build) {
            try {
                $group = $build();
            } catch (\Throwable $e) {
                $group = null; // um grupo com problema nao derruba o menu
            }
            if ($group !== null && $group['count'] > 0) {
                $groups[] = $group;
            }
        }
        return ['total' => array_sum(array_column($groups, 'count')), 'groups' => $groups];
    }

    /** Chamados novos, ainda sem atendente. */
    private static function newTickets(): ?array
    {
        global $DB;
        if (!Session::haveRight('ticket', Ticket::READALL)) {
            return null;
        }
        $where = ['t.status' => Ticket::INCOMING, 't.is_deleted' => 0] + getEntitiesRestrictCriteria('t', '', '', true);
        $count = (int) ($DB->request(['COUNT' => 'c', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where])->current()['c'] ?? 0);
        $items = [];
        foreach ($DB->request(['SELECT' => ['t.id', 't.name', 't.date'], 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where, 'ORDER' => 't.date DESC', 'LIMIT' => self::LIMIT]) as $r) {
            $items[] = self::item('#' . $r['id'] . ' ' . $r['name'], 'Aberto ' . self::ago((string) $r['date']), TicketView::url((int) $r['id']));
        }
        return ['key' => 'new', 'title' => 'Chamados novos sem atendente', 'icon' => 'ti-inbox', 'tone' => 'blue', 'count' => $count, 'items' => $items, 'more' => TicketsList::url()];
    }

    /** Respostas de outras pessoas, depois da minha, nos chamados em que sou atendente. */
    private static function newReplies(int $me): ?array
    {
        global $DB;
        $since = date('Y-m-d H:i:s', strtotime('-14 days'));
        $rows = $DB->request([
            'SELECT'     => ['t.id', 't.name', 'f.users_id', 'f.date'],
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => [
                'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']],
                'glpi_itilfollowups AS f'  => ['ON' => ['f' => 'items_id', 't' => 'id']],
            ],
            'WHERE'      => [
                'tu.type' => 2, 'tu.users_id' => $me, 't.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED],
                'f.itemtype' => 'Ticket', 'f.date' => ['>=', $since],
            ],
            'ORDER'      => 'f.date ASC',
        ]);
        $last = [];
        foreach ($rows as $r) {
            // Fica so a ultima mensagem de cada chamado.
            $last[(int) $r['id']] = $r;
        }
        $items = [];
        foreach (array_reverse($last, true) as $id => $r) {
            if ((int) $r['users_id'] === $me) {
                continue;
            }
            $items[] = self::item('#' . $id . ' ' . $r['name'], TaskApproval::userName((int) $r['users_id']) . ' respondeu ' . self::ago((string) $r['date']), TicketView::url($id));
        }
        return ['key' => 'replies', 'title' => 'Respostas novas nos seus chamados', 'icon' => 'ti-message-dots', 'tone' => 'violet', 'count' => count($items), 'items' => array_slice($items, 0, self::LIMIT), 'more' => ''];
    }

    /** Aprovacoes de chamado pedidas para mim. */
    private static function ticketApprovals(int $me): ?array
    {
        global $DB;
        $where = [
            'v.status' => 2, // aguardando
            'OR'       => [['v.itemtype_target' => 'User', 'v.items_id_target' => $me], ['v.users_id_validate' => $me]],
        ];
        $items = [];
        $count = 0;
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 'v.submission_date', 'v.users_id'],
            'FROM'       => 'glpi_ticketvalidations AS v',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['v' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => $where + ['t.is_deleted' => 0],
            'ORDER'      => 'v.submission_date DESC',
        ]) as $r) {
            $count++;
            if (count($items) < self::LIMIT) {
                $items[] = self::item('#' . $r['id'] . ' ' . $r['name'], 'Pedida por ' . TaskApproval::userName((int) $r['users_id']) . ' ' . self::ago((string) $r['submission_date']), TicketView::url((int) $r['id']));
            }
        }
        return ['key' => 'ticket_approvals', 'title' => 'Chamados aguardando sua aprovação', 'icon' => 'ti-thumb-up', 'tone' => 'orange', 'count' => $count, 'items' => $items, 'more' => ''];
    }

    /** Tarefas de projeto encerradas esperando a minha aprovacao (sou o gestor). */
    private static function taskApprovals(int $me): ?array
    {
        global $DB;
        if (!$DB->tableExists(TaskApproval::TABLE)) {
            return null;
        }
        $myGroups = array_values(array_filter(array_map('intval', (array) ($_SESSION['glpigroups'] ?? []))));
        $mine = [['p.users_id' => $me]];
        if ($myGroups !== []) {
            $mine[] = ['p.users_id' => 0, 'p.groups_id' => $myGroups];
        }
        $items = [];
        $count = 0;
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 'p.name AS project', 'a.requested_by', 'a.requested_at'],
            'FROM'       => TaskApproval::TABLE . ' AS a',
            'INNER JOIN' => [
                'glpi_projecttasks AS t' => ['ON' => ['a' => 'projecttasks_id', 't' => 'id']],
                'glpi_projects AS p'     => ['ON' => ['t' => 'projects_id', 'p' => 'id']],
            ],
            'WHERE'      => ['a.status' => 'pending', 't.is_deleted' => 0, 't.projectstates_id' => TaskApproval::stateId(), 'OR' => $mine],
            'ORDER'      => 'a.requested_at DESC',
        ]) as $r) {
            $count++;
            if (count($items) < self::LIMIT) {
                $items[] = self::item((string) $r['name'], $r['project'] . ' · encerrada por ' . TaskApproval::userName((int) $r['requested_by']) . ' ' . self::ago((string) $r['requested_at']), TaskForm::editUrl((int) $r['id']));
            }
        }
        return ['key' => 'task_approvals', 'title' => 'Tarefas aguardando sua aprovação', 'icon' => 'ti-hourglass', 'tone' => 'purple', 'count' => $count, 'items' => $items, 'more' => MyTasks::url()];
    }

    private static function item(string $title, string $sub, string $url): array
    {
        return ['title' => $title, 'sub' => $sub, 'url' => $url];
    }

    private static function ago(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false || $date === '') {
            return '';
        }
        $diff = max(0, time() - $ts);
        if ($diff < 3600) {
            return 'há ' . max(1, intdiv($diff, 60)) . ' min';
        }
        if ($diff < 86400) {
            return 'há ' . intdiv($diff, 3600) . ' h';
        }
        $days = intdiv($diff, 86400);
        return $days === 1 ? 'ontem' : 'há ' . $days . ' dias';
    }
}
