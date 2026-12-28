<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use PendingReason_Item;
use Ticket;
use TicketValidation;
use Toolbox;

/**
 * Aprovacao ANTES do atendimento (so alguns pedidos da abertura guiada, ex.:
 * Protheus > Acessos e Senhas > Liberar rotina): o chamado nasce "Aguardando
 * aprovacao" com o pedido (TicketValidation do GLPI) para o gestor do modulo
 * (Gestores > Aprovacao de rotinas do Protheus). Aprovado: volta para a fila
 * do T.I. ("Aguardando atendente") e o SLA comeca dai. Recusado: o chamado e
 * cancelado com o motivo. Nos outros chamados a aprovacao continua depois,
 * pedida pelo atendente, como sempre.
 */
final class OpenApproval
{
    private const TABLE = 'glpi_plugin_ativacentral_openapprovals';

    /**
     * Pede a aprovacao dos gestores do modulo.
     *
     * @return list<int> quem vai aprovar (vazio = sem gestor, segue direto para o T.I.)
     */
    public static function request(int $ticketId, string $module, string $what): array
    {
        global $DB;
        $approvers = Managers::moduleApprovers($module);
        if ($ticketId <= 0 || $approvers === [] || !self::ensureTable()) {
            return [];
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId)) {
            return [];
        }
        $DB->updateOrInsert(self::TABLE, ['module' => mb_substr($module, 0, 100), 'state' => 'waiting', 'requested_at' => date('Y-m-d H:i:s')], ['tickets_id' => $ticketId]);
        foreach ($approvers as $uid) {
            (new TicketValidation())->add([
                'tickets_id'         => $ticketId,
                'itemtype_target'    => 'User',
                'items_id_target'    => $uid,
                'comment_submission' => $what . ' (módulo ' . $module . '): aprove para o T.I. fazer a liberação.',
            ]);
            // Gestor entra como visualizador (so leitura no portal, sem responder);
            // sem o aviso de "incluido", ele ja recebe o pedido de aprovacao
            if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $uid]) === 0) {
                (new \Ticket_User())->add(['tickets_id' => $ticketId, 'users_id' => $uid, 'type' => \CommonITILActor::OBSERVER, '_disablenotif' => true]);
            }
            self::mail($uid, $ticket, $module, $what);
            NotificationsMenu::pushFeed($uid, 'approval', 'Chamado ' . TicketNumbers::label($ticketId) . ' ' . $ticket->fields['name'], 'Aguardando a sua aprovação (gestor do módulo ' . $module . ')', People::ticketUrl($ticketId));
        }
        try {
            $ticket->getFromDB($ticketId);
            TicketView::setStatus($ticket, 'waiting_approval');
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Status da aprovacao antes do atendimento: ' . $e->getMessage() . "\n");
        }
        Statuses::logEvent($ticketId, 'Aguardando aprovação de ' . implode(', ', array_map([TaskApproval::class, 'userName'], $approvers)) . ' (gestor do módulo ' . $module . ')');
        return $approvers;
    }

    /** O chamado teve aprovacao antes do atendimento (a fase vai antes do atendente). */
    public static function has(int $ticketId): bool
    {
        return self::row($ticketId) !== null;
    }

    /** E-mail ao gestor: o pedido precisa da aprovacao dele antes de ir para o T.I. */
    private static function mail(int $uid, Ticket $ticket, string $module, string $what): void
    {
        global $CFG_GLPI;
        try {
            $email = (string) \UserEmail::getDefaultForUser($uid);
            if ($email === '') {
                return;
            }
            $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $id = (int) $ticket->getID();
            $by = TaskApproval::userName((int) $ticket->fields['users_id_recipient']);
            $link = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/painel/front/overview.php';
            $rows = [
                'Chamado'    => TicketNumbers::label($id) . ' — ' . (string) $ticket->fields['name'],
                'Pedido'     => $what,
                'Módulo'     => $module,
                'Pedido por' => $by !== '' ? $by : '—',
            ];
            $html = Mail::layoutPublic(
                'Pedido aguardando a sua aprovação',
                $e($what . ' — módulo ' . $module),
                '<p>Olá, ' . $e(TaskApproval::userName($uid)) . '.</p><p>' . $e($by !== '' ? $by : 'Um usuário') . ' abriu um pedido que precisa da sua aprovação como gestor do módulo <b>' . $e($module) . '</b>. '
                    . 'O T.I. só faz a liberação depois que você aprovar. Aprove ou recuse em Minhas aprovações, na Visão Geral do portal.</p>'
                    . Mail::tablePublic(array_map($e, $rows)),
                'Aprovar ou recusar',
                $e($link),
                'Equipe de T.I. — Ativa Locação.'
            );
            $subject = '[Chamado ' . TicketNumbers::label($id) . '] Aprovação necessária: ' . $what . ' (' . $module . ')';
            Mail::queueSystemMail($email, $subject, $html, $subject . "\n" . $link, 'ativa_open_approval');
        } catch (\Throwable $ex) {
            Toolbox::logInFile('ativacentral', 'E-mail da aprovacao antes do atendimento: ' . $ex->getMessage() . "\n");
        }
    }

    /** Gancho: TicketValidation alterada (resposta do gestor). */
    public static function onValidationUpdate(TicketValidation $v): void
    {
        self::sync((int) ($v->fields['tickets_id'] ?? 0));
    }

    /**
     * Confere as respostas: todas aprovadas = libera para o T.I.; uma recusa =
     * cancela. Pode ser chamada mais de uma vez (so age enquanto espera).
     */
    public static function sync(int $ticketId): void
    {
        global $DB;
        // Melhoria nao passa por esta aprovacao (dado herdado de chamado excluido fechava a melhoria)
        if (Improvements::isImprovement($ticketId)) {
            return;
        }
        $row = self::row($ticketId);
        if ($row !== null && $row['state'] === 'refused') {
            // Recusado e ainda aberto (recusa antes desta correcao): fecha agora
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['status'] < Ticket::SOLVED) {
                PendingReason_Item::deleteForItem($ticket);
                self::setTicketStatus($ticket, Ticket::CLOSED);
            }
            return;
        }
        if ($row === null || $row['state'] !== 'waiting') {
            return;
        }
        try {
            $waiting = 0;
            $refused = null;
            $approvedBy = [];
            foreach ($DB->request(['FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => 'id ASC']) as $v) {
                $who = (int) ($v['users_id_validate'] ?: $v['items_id_target']);
                match ((int) $v['status']) {
                    TicketValidation::WAITING  => $waiting++,
                    TicketValidation::REFUSED  => $refused ??= $v + ['who' => $who],
                    TicketValidation::ACCEPTED => $approvedBy[] = $who,
                    default                    => null,
                };
            }
            $ticket = new Ticket();
            if (!$ticket->getFromDB($ticketId)) {
                return;
            }
            if ($refused !== null) {
                $DB->update(self::TABLE, ['state' => 'refused'], ['tickets_id' => $ticketId]);
                $name = TaskApproval::userName((int) $refused['who']);
                $reason = trim(strip_tags((string) $refused['comment_validation']));
                Statuses::markCancelled($ticketId, 'Recusado por ' . $name . ($reason !== '' && $reason !== '-' ? ': ' . $reason : ''));
                Statuses::logEvent($ticketId, 'Pedido recusado por ' . $name);
                // Sem mensagem na conversa: a recusa e o motivo aparecem na barra de fases;
                // o solicitante e avisado pelo sino (e notificacao do Windows)
                foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => \CommonITILActor::REQUESTER]]) as $req) {
                    NotificationsMenu::pushFeed((int) $req['users_id'], 'ticket', 'Chamado ' . TicketNumbers::label($ticketId) . ' ' . $ticket->fields['name'],
                        'Pedido recusado por ' . $name . ($reason !== '' && $reason !== '-' ? ': ' . $reason : ''), People::ticketUrl($ticketId));
                }
                PendingReason_Item::deleteForItem($ticket);
                // Fecha o chamado. Quem recusa costuma ser do Self-Service, sem permissao
                // para mudar o status: se o GLPI nao fechar, grava direto no banco.
                self::setTicketStatus($ticket, Ticket::CLOSED);
                return;
            }
            if ($waiting > 0 || $approvedBy === []) {
                return;
            }
            // Aprovado: volta para a fila do T.I. e o SLA conta de agora
            $DB->update(self::TABLE, ['state' => 'approved'], ['tickets_id' => $ticketId]);
            PendingReason_Item::deleteForItem($ticket);
            self::setTicketStatus($ticket, Ticket::INCOMING);
            Statuses::logEvent($ticketId, 'Aprovado por ' . implode(', ', array_map([TaskApproval::class, 'userName'], array_unique($approvedBy))) . '; chamado liberado para o T.I.');
            Sla::sync($ticketId, true);
            NewTicketMail::send($ticketId, true);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Aprovacao antes do atendimento #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Muda o status pelo GLPI; quem decide costuma ser do Self-Service, sem
     * permissao para isso: se o GLPI nao mudar, grava direto no banco.
     */
    private static function setTicketStatus(Ticket $ticket, int $status): void
    {
        global $DB;
        $id = (int) $ticket->getID();
        $ticket->update(['id' => $id, 'status' => $status, '_disablenotif' => true]);
        $ticket->getFromDB($id);
        if ((int) $ticket->fields['status'] === $status) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $set = ['status' => $status, 'date_mod' => $now];
        if ($status === Ticket::CLOSED) {
            $set += ['solvedate' => $ticket->fields['solvedate'] ?: $now, 'closedate' => $now];
        }
        $DB->update('glpi_tickets', $set, ['id' => $id]);
    }

    /** @param list<int> $ids @return array<int, string> id => waiting, approved ou refused (so os que passam por aqui) */
    public static function states(array $ids): array
    {
        global $DB;
        $out = [];
        if ($ids === [] || !self::ensureTable()) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['tickets_id', 'state'], 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']] = (string) $r['state'];
        }
        return $out;
    }

    /** @return array{module: string, state: string}|null */
    private static function row(int $ticketId): ?array
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensureTable()) {
            return null;
        }
        $r = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current();
        return $r ? ['module' => (string) $r['module'], 'state' => (string) $r['state']] : null;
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
                    `tickets_id` int unsigned NOT NULL,
                    `module` varchar(100) NOT NULL DEFAULT '',
                    `state` varchar(20) NOT NULL DEFAULT 'waiting',
                    `requested_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de aprovacoes antes do atendimento: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
