<?php

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Project;
use ProjectTask;
use Session;
use Ticket;
use Toolbox;

/**
 * Notificacoes do Windows (agente Ativa Guardian).
 *
 * Cada aviso entra no feed do sino (glpi_plugin_ativacentral_notifications).
 * O Guardian consulta o servidor a cada minuto: quem esta logado na maquina
 * recebe os avisos novos como notificacao do Windows; clicar abre
 * notification_go.php, que marca como visto e leva para a tela certa
 * (Super-Admin ou Self-Service).
 */
class DesktopAlerts
{
    /** So avisos recentes viram notificacao (nada de enxurrada do que ja passou). */
    private const MAX_AGE_MINUTES = 30;

    /** Notificacoes por consulta; o resto vira um aviso "e mais N". */
    private const MAX_PER_POLL = 3;

    // ------------------------------------------------------------------
    // Eventos que viram aviso
    // ------------------------------------------------------------------

    /** Resposta no chamado: avisa o solicitante (quem respondeu nao). */
    public static function onFollowupAdd(\ITILFollowup $fup): void
    {
        if (($fup->fields['itemtype'] ?? '') !== 'Ticket' || !empty($fup->fields['is_private']) || !empty($fup->input['_disablenotif'])) {
            return;
        }
        $id = (int) $fup->fields['items_id'];
        $author = (int) ($fup->fields['users_id'] ?? 0);
        $name = TaskApproval::userName($author);
        self::toRequesters($id, $author, ($name !== '' ? $name : 'O T.I.') . ' respondeu ' . (Improvements::isImprovement($id) ? 'a sua melhoria' : 'o seu chamado'));
    }

    /** Solucao registrada: o solicitante confere e aprova a entrega. */
    public static function onSolutionAdd(\ITILSolution $sol): void
    {
        // SLA: finalizar sem ter respondido tambem conta como 1a resposta
        Sla::onReply($sol);
        if (($sol->fields['itemtype'] ?? '') !== 'Ticket') {
            return;
        }
        $id = (int) $sol->fields['items_id'];
        self::toRequesters($id, (int) ($sol->fields['users_id'] ?? 0), (Improvements::isImprovement($id) ? 'Melhoria entregue' : 'Chamado solucionado') . ': confira e aprove a entrega');
    }

    /** Atendente colocado no chamado: avisa ele e o solicitante. */
    public static function onTicketUserAdd(\Ticket_User $link): void
    {
        if ((int) ($link->fields['type'] ?? 0) !== CommonITILActor::ASSIGN) {
            return;
        }
        try {
            $id = (int) $link->fields['tickets_id'];
            $tech = (int) $link->fields['users_id'];
            $ticket = new Ticket();
            if ($tech <= 0 || !$ticket->getFromDB($id) || (int) $ticket->fields['status'] >= Ticket::SOLVED) {
                return;
            }
            $me = (int) Session::getLoginUserID();
            $isImp = Improvements::isImprovement($id);
            if ($tech !== $me) {
                self::push($tech, $isImp ? 'improvement' : 'ticket', TicketNumbers::title($id) . ' ' . $ticket->fields['name'], 'Você é o responsável por ' . ($isImp ? 'esta melhoria' : 'este chamado'), People::ticketUrl($id));
            }
            // Na abertura o solicitante ja sabe do chamado; avisa so depois.
            if (strtotime((string) $ticket->fields['date_creation']) < time() - 120) {
                $name = TaskApproval::userName($tech);
                self::toRequesters($id, $tech, ($name !== '' ? $name : 'O T.I.') . ' está cuidando ' . ($isImp ? 'da sua melhoria' : 'do seu chamado'));
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Aviso de atendente: ' . $e->getMessage() . "\n");
        }
    }

    /** Pedido de aprovacao do GLPI (chamado/melhoria): avisa quem aprova. */
    public static function onValidationAdd(\TicketValidation $v): void
    {
        try {
            $uid = (int) ($v->fields['users_id_validate'] ?? 0);
            $id = (int) ($v->fields['tickets_id'] ?? 0);
            $ticket = new Ticket();
            if ($uid <= 0 || $uid === (int) Session::getLoginUserID() || !$ticket->getFromDB($id)) {
                return;
            }
            $isImp = Improvements::isImprovement($id);
            self::push($uid, 'approval', TicketNumbers::title($id) . ' ' . $ticket->fields['name'], 'Aguardando a sua aprovação', $isImp ? Improvements::approveUrl($id) : People::ticketUrl($id));
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Aviso de aprovacao: ' . $e->getMessage() . "\n");
        }
    }

    /** Tarefa finalizada por quem fez: avisa o gestor que aprova. */
    public static function taskRequested(ProjectTask $task, Project $project, int $approver, int $by): void
    {
        $name = TaskApproval::userName($by);
        self::push($approver, 'approval', 'Tarefa: ' . $task->fields['name'], ($name !== '' ? $name . ' finalizou; ' : '') . 'aguardando a sua aprovação', TaskForm::editUrl((int) $task->getID()));
    }

    /** Gestor decidiu a tarefa: avisa quem pediu. */
    public static function taskDecided(ProjectTask $task, Project $project, int $userId, bool $approved, int $by): void
    {
        $name = TaskApproval::userName($by);
        self::push($userId, 'task', 'Tarefa: ' . $task->fields['name'], ($approved ? 'Aprovada' : 'Reprovada') . ($name !== '' ? ' por ' . $name : '') . ($approved ? '' : ': veja o motivo e corrija'), TaskForm::editUrl((int) $task->getID()));
    }

    /** Melhoria aprovada ou recusada: avisa quem pediu. */
    public static function improvementDecided(int $ticketId, bool $approved, int $by): void
    {
        $name = TaskApproval::userName($by);
        self::toRequesters($ticketId, $by, 'Melhoria ' . ($approved ? 'aprovada' : 'recusada') . ($name !== '' ? ' por ' . $name : ''));
    }

    private static function toRequesters(int $ticketId, int $author, string $sub): void
    {
        global $DB;
        try {
            $ticket = new Ticket();
            if (!$ticket->getFromDB($ticketId)) {
                return;
            }
            $me = (int) Session::getLoginUserID();
            $title = TicketNumbers::title($ticketId) . ' ' . $ticket->fields['name'];
            foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => CommonITILActor::REQUESTER]]) as $r) {
                $uid = (int) $r['users_id'];
                if ($uid > 0 && $uid !== $author && $uid !== $me) {
                    self::push($uid, Improvements::isImprovement($ticketId) ? 'improvement' : 'ticket', $title, $sub, People::ticketUrl($ticketId));
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Aviso ao solicitante: ' . $e->getMessage() . "\n");
        }
    }

    private static function push(int $userId, string $kind, string $title, string $sub, string $url): void
    {
        NotificationsMenu::pushFeed($userId, $kind, $title, $sub, $url);
    }

    // ------------------------------------------------------------------
    // Entrega ao agente
    // ------------------------------------------------------------------

    /**
     * Avisos novos para quem esta logado na maquina. Cada aviso vai uma vez so
     * (toasted_at), mesmo que a pessoa tenha mais de um computador.
     *
     * @return list<array{id: int, title: string, body: string, url: string}>
     */
    public static function forMachine(int $computersId, string $windowsUser): array
    {
        global $DB, $CFG_GLPI;
        $table = NotificationsMenu::FEED_TABLE;
        if (!self::ensureColumn()) {
            return [];
        }
        // Ninguem logado no Windows: guarda os avisos para quando entrar.
        if (trim($windowsUser) === '') {
            return [];
        }
        $userId = self::userOnMachine($computersId);
        // Quem tem o Ativa Atendimento recebe os avisos so por ele.
        if ($userId <= 0 || Desk::usesApp($userId)) {
            return [];
        }
        $rows = [];
        foreach ($DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'users_id'   => $userId,
                'toasted_at' => null,
                'seen_at'    => null,
                'date'       => ['>=', date('Y-m-d H:i:s', strtotime('-' . self::MAX_AGE_MINUTES . ' minutes'))],
            ],
            'ORDER' => 'id ASC',
            'LIMIT' => 50,
        ]) as $r) {
            $rows[] = $r;
        }
        if ($rows === []) {
            return [];
        }
        $DB->update($table, ['toasted_at' => date('Y-m-d H:i:s')], ['id' => array_column($rows, 'id')]);

        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $go = $base . '/plugins/painel/front/notification_go.php';
        $out = [];
        $extra = count($rows) - self::MAX_PER_POLL;
        foreach (array_slice($rows, -self::MAX_PER_POLL) as $r) {
            $out[] = [
                'id'    => (int) $r['id'],
                'title' => mb_substr((string) $r['title'], 0, 120),
                'body'  => mb_substr((string) $r['sub'], 0, 200),
                'url'   => $go . '?id=' . (int) $r['id'],
            ];
        }
        if ($extra > 0) {
            // Muitos de uma vez: um aviso so para o resto, abre o sino.
            array_unshift($out, [
                'id'    => 0,
                'title' => 'Você tem mais ' . $extra . ($extra === 1 ? ' novidade' : ' novidades') . ' no GLPI',
                'body'  => 'Abra o sino para ver tudo.',
                'url'   => $go,
            ]);
        }
        return $out;
    }

    /**
     * Usuario do GLPI de quem esta na maquina: o dono do perfil da VPN dela
     * (mesma checagem dos certificados). Guardado 10 min para a consulta
     * frequente do agente nao varrer os usuarios toda vez.
     */
    public static function userOnMachine(int $computersId): int
    {
        global $GLPI_CACHE;
        if ($computersId <= 0) {
            return 0;
        }
        $key = 'ativacentral_notif_user_' . $computersId;
        try {
            $cached = $GLPI_CACHE?->get($key);
            if (is_int($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            // sem cache: calcula
        }
        $uid = CertRequests::userByVpn($computersId);
        try {
            $GLPI_CACHE?->set($key, $uid, 600);
        } catch (\Throwable $e) {
            // segue
        }
        return $uid;
    }

    /** Coluna toasted_at no feed (criada na hora, uma vez). */
    private static function ensureColumn(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $table = NotificationsMenu::FEED_TABLE;
        try {
            if (!$DB->tableExists($table)) {
                return $ok = false;
            }
            if (!$DB->fieldExists($table, 'toasted_at', false)) {
                // Os avisos que ja existiam nao viram notificacao.
                $DB->doQuery("ALTER TABLE `$table` ADD `toasted_at` timestamp NULL DEFAULT NULL");
                $DB->doQuery("UPDATE `$table` SET `toasted_at` = NOW()");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Notificacoes do Windows: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
