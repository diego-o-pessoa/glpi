<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Config;
use Project;
use Ticket;
use Ticket_User;
use Toolbox;

/**
 * Pessoas de chamados, melhorias e projetos:
 * - Solicitante: um so (no chamado/melhoria aprova a entrega; no projeto o
 *   encerramento, em ProjectClosure).
 * - Responsavel pela execucao: um so no chamado/melhoria (no projeto, gerente
 *   e equipe).
 * - Visualizadores: varios, so leitura. No chamado sao os observadores do
 *   GLPI; no projeto ficam em VIEWERS_TABLE. Recebem e-mail e aviso no sino.
 */
final class People
{
    public const VIEWERS_TABLE = 'glpi_plugin_ativacentral_projectviewers';
    private const MARK = 'ticket_people_v1';
    private const AUTOCLOSE_MARK = 'autoclose_never_v2';
    /** Dias para o GLPI aprovar sozinho uma entrega sem resposta do solicitante. */
    public const AUTOCLOSE_DAYS = 7;

    /** Migracao (uma vez): um solicitante e um responsavel por chamado, aceite da entrega. */
    public static function ensure(): void
    {
        global $DB;
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        self::ensureViewersTable();
        $cfg = Config::getConfigurationValues('plugin:ativacentral', [self::MARK, self::AUTOCLOSE_MARK]);
        if (empty($cfg[self::AUTOCLOSE_MARK])) {
            // O GLPI vem com "Nunca" (-10): a entrega sem resposta ficava aberta para sempre
            Config::setConfigurationValues('plugin:ativacentral', [self::AUTOCLOSE_MARK => date('Y-m-d H:i:s')]);
            $DB->update('glpi_entities', ['autoclose_delay' => self::AUTOCLOSE_DAYS], ['autoclose_delay' => [0, \Entity::CONFIG_NEVER]]);
            self::forgetAutocloseCache();
        }
        if (!empty($cfg[self::MARK])) {
            return;
        }
        Config::setConfigurationValues('plugin:ativacentral', [self::MARK => date('Y-m-d H:i:s')]);
        try {
            // Mais de um solicitante/atendente: o primeiro fica, os outros viram visualizadores.
            foreach ([CommonITILActor::REQUESTER, CommonITILActor::ASSIGN] as $type) {
                $seen = [];
                foreach ($DB->request(['SELECT' => ['id', 'tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => $type], 'ORDER' => 'id ASC']) as $r) {
                    $tid = (int) $r['tickets_id'];
                    if (!isset($seen[$tid])) {
                        $seen[$tid] = true;
                        continue;
                    }
                    $dup = countElementsInTable('glpi_tickets_users', ['tickets_id' => $tid, 'users_id' => (int) $r['users_id'], 'type' => CommonITILActor::OBSERVER]);
                    if ($dup > 0) {
                        $DB->delete('glpi_tickets_users', ['id' => (int) $r['id']]);
                    } else {
                        $DB->update('glpi_tickets_users', ['type' => CommonITILActor::OBSERVER], ['id' => (int) $r['id']]);
                    }
                }
            }
            // Fechar na hora ao solucionar (0) pularia o aceite do solicitante.
            $DB->update('glpi_entities', ['autoclose_delay' => self::AUTOCLOSE_DAYS], ['autoclose_delay' => 0]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pessoas (migracao): ' . $e->getMessage() . "\n");
        }
    }

    /** O GLPI guarda a configuracao da entidade em cache; mudar so o banco deixava o "Nunca" valendo. */
    private static function forgetAutocloseCache(): void
    {
        global $DB, $GLPI_CACHE;
        $keys = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_entities']) as $r) {
            $keys[] = sprintf('entity_%d_config_autoclose_delay', (int) $r['id']);
        }
        $GLPI_CACHE->deleteMultiple($keys);
    }

    private static function ensureViewersTable(): void
    {
        global $DB;
        if (!$DB->tableExists(self::VIEWERS_TABLE)) {
            $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::VIEWERS_TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `projects_id` int unsigned NOT NULL,
                `users_id` int unsigned NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `project_user` (`projects_id`, `users_id`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    // ------------------------------------------------------------------
    // Chamados e melhorias
    // ------------------------------------------------------------------

    /** Troca o solicitante (fica um so). */
    public static function setRequester(int $ticketId, int $userId): void
    {
        self::setSingle($ticketId, $userId, CommonITILActor::REQUESTER);
    }

    /** Troca o responsavel pela execucao (fica um so). */
    public static function setResponsible(int $ticketId, int $userId): void
    {
        self::setSingle($ticketId, $userId, CommonITILActor::ASSIGN);
    }

    private static function setSingle(int $ticketId, int $userId, int $type): void
    {
        global $DB;
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Escolha a pessoa.');
        }
        $has = false;
        foreach ($DB->request(['SELECT' => ['id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => $type]]) as $r) {
            if ((int) $r['users_id'] === $userId) {
                $has = true;
                continue;
            }
            (new Ticket_User())->delete(['id' => (int) $r['id']], true);
        }
        // Quem vira solicitante/responsavel deixa de ser so visualizador
        $DB->delete('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::OBSERVER]);
        if (!$has) {
            (new Ticket_User())->add(['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => $type]);
        }
    }

    public static function addTicketViewer(int $ticketId, int $userId): void
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Escolha quem vai acompanhar.');
        }
        if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId]) > 0) {
            throw new \InvalidArgumentException('Essa pessoa já está ' . (Improvements::isImprovement($ticketId) ? 'na melhoria.' : 'no chamado.'));
        }
        if ((new Ticket_User())->add(['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::OBSERVER])) {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId)) {
                $isImp = Improvements::isImprovement($ticketId);
                self::tell($userId, 'Você está acompanhando ' . ($isImp ? 'a melhoria ' : 'o chamado ') . TicketNumbers::label($ticketId), (string) $ticket->fields['name'], self::ticketUrl($ticketId),
                    '[' . TicketNumbers::title($ticketId) . '] Você foi incluído como visualizador',
                    'Você foi incluído como visualizador ' . ($isImp ? 'da melhoria' : 'do chamado') . ' <b>' . TicketNumbers::label($ticketId) . ' — ' . self::e((string) $ticket->fields['name']) . '</b>. Você recebe as atualizações e acompanha pelo portal, sem responder.');
            }
        }
    }

    public static function removeTicketViewer(int $ticketId, int $linkId): void
    {
        $link = new Ticket_User();
        if ($link->getFromDB($linkId) && (int) $link->fields['tickets_id'] === $ticketId && (int) $link->fields['type'] === CommonITILActor::OBSERVER) {
            $link->delete(['id' => $linkId], true);
        }
    }

    /** Visualizador (e nao solicitante) do chamado. */
    public static function isTicketViewer(int $ticketId, int $userId): bool
    {
        return countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::OBSERVER]) > 0
            && countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::REQUESTER]) === 0;
    }

    /** @return list<int> */
    public static function ticketViewers(int $ticketId): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => CommonITILActor::OBSERVER]]) as $r) {
            $ids[] = (int) $r['users_id'];
        }
        return array_values(array_unique($ids));
    }

    /**
     * Gancho item_update de Ticket: mudou o status, avisa os visualizadores no sino.
     * (O e-mail vai pelos avisos do GLPI, que tambem mandam para observadores.)
     */
    public static function onTicketUpdate(Ticket $ticket): void
    {
        Improvements::onTicketUpdate($ticket);
        // SLA: prioridade/categoria recalculam; "Aguardando" pausa o encerramento.
        Sla::onTicketUpdate($ticket);
        if (!in_array('status', $ticket->updates ?? [], true)) {
            return;
        }
        try {
            $id = (int) $ticket->getID();
            $label = Statuses::STATUS[Statuses::status((int) $ticket->fields['status'], '', Statuses::isCancelled($id))][0] ?? '';
            foreach (self::ticketViewers($id) as $uid) {
                self::feed($uid, TicketNumbers::title($id) . ' ' . (string) $ticket->fields['name'], 'Status: ' . $label, self::ticketUrl($id));
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pessoas (status): ' . $e->getMessage() . "\n");
        }
    }

    /** Gancho item_add de ITILFollowup: resposta nova vai para o sino dos visualizadores. */
    public static function onFollowupAdd(\ITILFollowup $fup): void
    {
        Perf::mark('fup.hook');
        // Solicitante: aviso no sino e notificacao do Windows.
        DesktopAlerts::onFollowupAdd($fup);
        Perf::mark('fup.alerts');
        // SLA: 1a resposta fecha e a execucao comeca
        Sla::onReply($fup);
        Perf::mark('fup.sla');
        if (($fup->fields['itemtype'] ?? '') !== 'Ticket' || !empty($fup->fields['is_private'])) {
            return;
        }
        try {
            $id = (int) $fup->fields['items_id'];
            $ticket = new Ticket();
            if (!$ticket->getFromDB($id)) {
                return;
            }
            $author = TaskApproval::userName((int) $fup->fields['users_id']);
            foreach (self::ticketViewers($id) as $uid) {
                if ($uid !== (int) $fup->fields['users_id']) {
                    self::feed($uid, TicketNumbers::title($id) . ' ' . (string) $ticket->fields['name'], ($author !== '' ? $author : 'Alguém') . ' respondeu', self::ticketUrl($id));
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pessoas (resposta): ' . $e->getMessage() . "\n");
        }
    }

    /** Aceite da entrega pelo solicitante (chamado solucionado). */
    public static function answerDelivery(int $ticketId, int $userId, bool $approve, string $reason, int $rating = 0): string
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId) || (int) $ticket->fields['status'] !== Ticket::SOLVED) {
            throw new \InvalidArgumentException('Este chamado não está aguardando a sua aprovação.');
        }
        if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::REQUESTER]) === 0) {
            throw new \InvalidArgumentException('Só o solicitante aprova a entrega.');
        }
        $reason = trim($reason);
        if (!$approve && $reason === '') {
            throw new \InvalidArgumentException('Conte o que faltou para o T.I. continuar o atendimento.');
        }
        $ratings = ProjectClosure::RATINGS;
        if ($approve) {
            // Nota de 1 a 5, como no aceite dos projetos; nota baixa pede o motivo
            if (!isset($ratings[$rating])) {
                throw new \InvalidArgumentException('Escolha uma nota de 1 a 5 para aprovar a entrega.');
            }
            if ($rating <= 3 && mb_strlen($reason) < 5) {
                throw new \InvalidArgumentException('Com nota ' . $rating . ' (' . $ratings[$rating][0] . '), conte no comentário o que pode melhorar.');
            }
        }
        $input = ['itemtype' => 'Ticket', 'items_id' => $ticketId, 'users_id' => $userId, 'is_private' => 0];
        if ($approve) {
            $input['add_close'] = 1;
            $input['content'] = 'Entrega aprovada · nota ' . $rating . ' (' . $ratings[$rating][0] . ')' . ($reason !== '' ? "\n" . $reason : '');
        } else {
            $input['add_reopen'] = 1;
            $input['content'] = 'Entrega recusada: ' . $reason;
        }
        if (!(new \ITILFollowup())->add($input)) {
            throw new \InvalidArgumentException('Não foi possível registrar a sua resposta.');
        }
        if ($approve) {
            self::saveRating($ticketId, $userId, $rating, $reason);
        }
        $isImp = Improvements::isImprovement($ticketId);
        Statuses::logEvent($ticketId, $approve ? 'Solicitante aprovou a entrega (nota ' . $rating . ')' : 'Solicitante recusou a entrega; ' . ($isImp ? 'melhoria reaberta' : 'chamado reaberto'));
        return $approve ? 'Entrega aprovada. ' . ($isImp ? 'Melhoria concluída.' : 'Chamado concluído.') : 'Entrega recusada. ' . ($isImp ? 'A melhoria' : 'O chamado') . ' voltou para o T.I.';
    }

    /**
     * Solicitante reabre pelo Self-Service um chamado ja fechado (ou cancelado),
     * contando o motivo. Volta para o responsavel (ou para a fila, sem responsavel).
     *
     * @throws \InvalidArgumentException
     */
    public static function reopenByRequester(int $ticketId, int $userId, string $reason): string
    {
        global $DB;
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId) || (int) $ticket->fields['status'] !== Ticket::CLOSED || Improvements::isImprovement($ticketId)) {
            throw new \InvalidArgumentException('Este chamado não pode ser reaberto.');
        }
        if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => CommonITILActor::REQUESTER]) === 0) {
            throw new \InvalidArgumentException('Só o solicitante reabre o chamado.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Conte por que o chamado precisa ser reaberto.');
        }
        $hasTech = countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'type' => CommonITILActor::ASSIGN]) > 0;
        $status = $hasTech ? Ticket::ASSIGNED : Ticket::INCOMING;
        // O Self-Service nem sempre pode mudar o status: se o GLPI nao mudar, grava direto
        $ticket->update(['id' => $ticketId, 'status' => $status, 'solvedate' => null, 'closedate' => null]);
        $ticket->getFromDB($ticketId);
        if ((int) $ticket->fields['status'] !== $status) {
            $DB->update('glpi_tickets', ['status' => $status, 'solvedate' => null, 'closedate' => null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $ticketId]);
        }
        Statuses::clearCancelled($ticketId);
        (new \ITILFollowup())->add([
            'itemtype' => 'Ticket', 'items_id' => $ticketId, 'users_id' => $userId, 'is_private' => 0,
            'content'  => 'Chamado reaberto: ' . $reason,
        ]);
        Statuses::logEvent($ticketId, 'Solicitante reabriu o chamado');
        // Aviso no sino (e no Windows) para quem atende
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => CommonITILActor::ASSIGN]]) as $r) {
            NotificationsMenu::pushFeed((int) $r['users_id'], 'ticket', 'Chamado ' . TicketNumbers::label($ticketId) . ' ' . $ticket->fields['name'],
                'Reaberto pelo solicitante: ' . mb_substr($reason, 0, 140), TicketView::url($ticketId));
        }
        Sla::sync($ticketId, true);
        return 'Chamado reaberto. O T.I. já foi avisado.';
    }

    private const RATING_TABLE = 'glpi_plugin_ativacentral_ticketratings';

    private static function ensureRatingTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok === null) {
            try {
                if (!$DB->tableExists(self::RATING_TABLE)) {
                    $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::RATING_TABLE . "` (
                        `tickets_id` int unsigned NOT NULL,
                        `users_id` int unsigned NOT NULL DEFAULT 0,
                        `rating` tinyint unsigned NOT NULL DEFAULT 0,
                        `comment` text NULL,
                        `date` timestamp NULL DEFAULT NULL,
                        PRIMARY KEY (`tickets_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
                $ok = true;
            } catch (\Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** Guarda a nota que o solicitante deu ao aprovar a entrega (a ultima vale). */
    public static function saveRating(int $ticketId, int $userId, int $rating, string $comment): void
    {
        global $DB;
        if ($ticketId > 0 && $rating >= 1 && $rating <= 5 && self::ensureRatingTable()) {
            $DB->updateOrInsert(self::RATING_TABLE, ['users_id' => $userId, 'rating' => $rating, 'comment' => $comment !== '' ? mb_substr($comment, 0, 2000) : null, 'date' => date('Y-m-d H:i:s')], ['tickets_id' => $ticketId]);
        }
    }

    /**
     * Nota da entrega do chamado, ou null se ainda nao avaliado.
     *
     * @return array{rating:int,label:string,color:string,bg:string,comment:string,date:string,users_id:int}|null
     */
    public static function rating(int $ticketId): ?array
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensureRatingTable()) {
            return null;
        }
        $r = $DB->request(['FROM' => self::RATING_TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current();
        $n = (int) ($r['rating'] ?? 0);
        if (!$r || !isset(ProjectClosure::RATINGS[$n])) {
            return null;
        }
        [$label, $color, $bg] = ProjectClosure::RATINGS[$n];
        return ['rating' => $n, 'label' => $label, 'color' => $color, 'bg' => $bg, 'comment' => (string) ($r['comment'] ?? ''), 'date' => (string) ($r['date'] ?? ''), 'users_id' => (int) $r['users_id']];
    }

    // ------------------------------------------------------------------
    // Projetos
    // ------------------------------------------------------------------

    /** @return list<int> */
    public static function projectViewers(int $projectId): array
    {
        global $DB;
        self::ensureViewersTable();
        $ids = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => self::VIEWERS_TABLE, 'WHERE' => ['projects_id' => $projectId], 'ORDER' => 'id ASC']) as $r) {
            $ids[] = (int) $r['users_id'];
        }
        return $ids;
    }

    /** @return list<int> projetos que o usuario acompanha */
    public static function viewedProjects(int $userId): array
    {
        global $DB;
        self::ensureViewersTable();
        $ids = [];
        foreach ($DB->request(['SELECT' => 'projects_id', 'FROM' => self::VIEWERS_TABLE, 'WHERE' => ['users_id' => $userId]]) as $r) {
            $ids[] = (int) $r['projects_id'];
        }
        return $ids;
    }

    /** Grava a lista de visualizadores do projeto; quem entra recebe aviso. */
    public static function setProjectViewers(Project $project, array $userIds): void
    {
        global $DB;
        self::ensureViewersTable();
        $pid = (int) $project->getID();
        $new = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $u): bool => $u > 0)));
        $old = self::projectViewers($pid);
        foreach (array_diff($old, $new) as $uid) {
            $DB->delete(self::VIEWERS_TABLE, ['projects_id' => $pid, 'users_id' => $uid]);
        }
        foreach (array_diff($new, $old) as $uid) {
            $DB->insert(self::VIEWERS_TABLE, ['projects_id' => $pid, 'users_id' => $uid]);
            $url = self::projectUrl($pid);
            self::feed($uid, 'Você está acompanhando o projeto', (string) $project->fields['name'], $url);
            Mail::projectNotice($project, $uid, '[Projeto] Você foi incluído como visualizador: ' . $project->fields['name'],
                'Você está acompanhando um projeto',
                'Você foi incluído como visualizador do projeto <b>' . self::e((string) $project->fields['name']) . '</b>. Você recebe as atualizações e acompanha o andamento pelo portal, sem editar.',
                [], 'Ver projeto', $url, 'project_viewer');
        }
    }

    /** Gancho item_update de ProjectTask: tarefa mudou de status, avisa os visualizadores. */
    public static function onTaskUpdate(\ProjectTask $task): void
    {
        ProjectClosure::onTaskChange($task);
        if (!in_array('projectstates_id', $task->updates ?? [], true)) {
            return;
        }
        try {
            $project = new Project();
            $pid = (int) $task->fields['projects_id'];
            if (!$project->getFromDB($pid)) {
                return;
            }
            $state = (string) \Dropdown::getDropdownName('glpi_projectstates', (int) $task->fields['projectstates_id']);
            $state = $state !== '&nbsp;' ? $state : '';
            $url = self::projectUrl($pid);
            foreach (self::projectViewers($pid) as $uid) {
                if ($uid === (int) \Session::getLoginUserID()) {
                    continue;
                }
                self::feed($uid, (string) $project->fields['name'], 'Tarefa "' . $task->fields['name'] . '"' . ($state !== '' ? ': ' . $state : ''), $url);
                Mail::projectNotice($project, $uid, '[Projeto] Atualização: ' . $project->fields['name'],
                    'Atualização no projeto que você acompanha',
                    'A tarefa <b>' . self::e((string) $task->fields['name']) . '</b> mudou de status.',
                    ['Status' => self::e($state ?: '—'), 'Andamento do projeto' => (int) $project->fields['percent_done'] . '%'],
                    'Ver projeto', $url, 'project_viewer');
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pessoas (tarefa): ' . $e->getMessage() . "\n");
        }
    }

    // ------------------------------------------------------------------

    /** Link que serve para os dois perfis (o Self-Service e o Super-Admin redirecionam). */
    public static function projectUrl(int $id): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/front/project.form.php?id=' . $id;
    }

    public static function ticketUrl(int $id): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/front/ticket.form.php?id=' . $id;
    }

    /** Aviso no sino (Super-Admin e Self-Service). */
    private static function feed(int $userId, string $title, string $sub, string $url): void
    {
        NotificationsMenu::pushFeed($userId, 'view', $title, $sub, $url);
    }

    /** Sino + e-mail simples (fora dos modelos do GLPI). */
    private static function tell(int $userId, string $title, string $sub, string $url, string $subject, string $intro): void
    {
        self::feed($userId, $title, $sub, $url);
        $email = \UserEmail::getDefaultForUser($userId);
        if ($email === '') {
            return;
        }
        $name = TaskApproval::userName($userId);
        $html = Mail::layoutPublic(self::e($title), self::e($sub), '<p>Olá, ' . self::e($name) . '.</p><p>' . $intro . '</p>', 'Acompanhar', self::e($url), 'Equipe de T.I. — Ativa Locação.');
        $text = "Olá, $name.\n\n" . html_entity_decode(strip_tags($intro), ENT_QUOTES, 'UTF-8') . "\n\n$url";
        try {
            Mail::queueSystemMail($email, $subject, $html, $text, 'ticket_viewer');
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pessoas (e-mail): ' . $e->getMessage() . "\n");
        }
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
