<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativaassinatura;

use GlpiPlugin\Ativacentral\CertRequests;
use GlpiPlugin\Ativacentral\Managers;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativacentral\Sla;
use GlpiPlugin\Ativacentral\Statuses;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\UserNames;
use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\UsersConfig;
use Ticket;
use Toolbox;

/**
 * Pedido do RH pelo chamado Administrativo > Assinatura de e-mail: varias
 * pessoas com um cargo novo. O Jarbas assume o chamado (Aguardando aprovacao),
 * o Workspace ja busca a assinatura atual de cada um, o T.I. confere/edita e
 * aprova na aba Assinaturas de e-mail das Contas Microsoft; aprovado = envio
 * pelo Workspace (Jobs::apply) e o chamado fica Em execucao. Todas gravadas =
 * o Jarbas avisa e fecha; alguma falhou = nota privada e o chamado volta para
 * a fila do T.I. (o Jarbas nao fala da falha para o RH).
 *
 * Situacao do pedido: waiting, approved, closing, done, failed, refused.
 * Situacao de cada pessoa: waiting, running, done, failed, manual.
 */
final class RhRequests
{
    public const TABLE = 'glpi_plugin_ativaassinatura_rhrequests';
    public const ITEMS = 'glpi_plugin_ativaassinatura_rhitems';

    public static function ensureTables(): bool
    {
        global $DB;
        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        if (!$DB->tableExists(self::TABLE)) {
            $DB->doQuery("CREATE TABLE `" . self::TABLE . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `tickets_id` int {$sign} NOT NULL DEFAULT 0,
                `role` varchar(80) NOT NULL DEFAULT '',
                `requested_by` int {$sign} NOT NULL DEFAULT 0,
                `status` varchar(16) NOT NULL DEFAULT 'waiting',
                `approved_by` int {$sign} NOT NULL DEFAULT 0,
                `reason` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `tickets_id` (`tickets_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        }
        if (!$DB->tableExists(self::ITEMS)) {
            $DB->doQuery("CREATE TABLE `" . self::ITEMS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `requests_id` int {$sign} NOT NULL DEFAULT 0,
                `users_id` int {$sign} NOT NULL DEFAULT 0,
                `email` varchar(255) NOT NULL DEFAULT '',
                `computers_id` int {$sign} NOT NULL DEFAULT 0,
                `read_action_id` int {$sign} NOT NULL DEFAULT 0,
                `fields` text,
                `jobs_id` int {$sign} NOT NULL DEFAULT 0,
                `role` varchar(80) NOT NULL DEFAULT '',
                `status` varchar(16) NOT NULL DEFAULT 'waiting',
                `message` varchar(255) NOT NULL DEFAULT '',
                PRIMARY KEY (`id`),
                KEY `requests_id` (`requests_id`),
                KEY `jobs_id` (`jobs_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        }
        // Cargo por pessoa (tabelas criadas antes so tinham o cargo do pedido)
        if ($DB->tableExists(self::ITEMS) && !$DB->fieldExists(self::ITEMS, 'role')) {
            $DB->doQuery("ALTER TABLE `" . self::ITEMS . "` ADD `role` varchar(80) NOT NULL DEFAULT '' AFTER `fields`");
        }
        return $DB->tableExists(self::TABLE) && $DB->tableExists(self::ITEMS);
    }

    // ------------------------------------------------------------------
    // Abertura (chamado do RH)
    // ------------------------------------------------------------------

    /**
     * Chamado aberto pela abertura guiada: grava o pedido (cada pessoa com o
     * seu cargo novo), o Jarbas assume e pede a aprovacao do T.I.; a
     * assinatura atual de cada um ja e buscada.
     *
     * @param array<int, string> $people id do usuario => cargo novo
     */
    public static function open(int $ticketId, array $people, int $requestedBy): void
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensureTables()) {
            return;
        }
        $roles = [];
        foreach ($people as $uid => $role) {
            if ((int) $uid > 0) {
                $roles[(int) $uid] = mb_substr(trim((string) $role), 0, 80);
            }
        }
        if ($roles === []) {
            return;
        }
        $same = count(array_unique($roles)) === 1 ? (string) reset($roles) : '';
        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'tickets_id'    => $ticketId,
            'role'          => $same,
            'requested_by'  => $requestedBy,
            'status'        => 'waiting',
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $reqId = (int) $DB->insertId();
        foreach ($roles as $uid => $role) {
            $DB->insert(self::ITEMS, [
                'requests_id' => $reqId,
                'users_id'    => $uid,
                'role'        => $role,
                'email'       => mb_strtolower(trim((string) \UserEmail::getDefaultForUser($uid))),
                'status'      => 'waiting',
            ]);
        }
        self::findComputers($reqId);
        self::readCurrent($reqId);

        // O Jarbas assume e avisa o RH
        $jarbas = CertRequests::jarbasId();
        CertRequests::jarbasOwns($ticketId, $jarbas);
        self::setWaitingApproval($ticketId);
        $plural = count($roles) > 1;
        $who = $same !== ''
            ? self::namesText(array_keys($roles)) . ' com o novo cargo de ' . rtrim($same, '.')
            : self::listText(array_map(static fn (int $uid, string $role): string => self::userName($uid) . ' (novo cargo: ' . $role . ')', array_keys($roles), $roles));
        CertRequests::jarbasFollowup($ticketId, 'Olá! Recebi o pedido para atualizar a assinatura de e-mail de ' . $who
            . '. O pedido foi enviado para a aprovação do T.I. e, assim que for aprovado, '
            . ($plural ? 'as assinaturas serão atualizadas' : 'a assinatura será atualizada') . ' automaticamente.');

        // Aviso no sino para quem aprova no T.I.
        $title = 'Assinatura de e-mail para aprovar · Chamado #' . TicketNumbers::of($ticketId);
        $sub = self::namesText(array_keys($roles)) . ($same !== '' ? ' → ' . $same : ' · cargos diferentes');
        foreach (self::approvers() as $uid) {
            NotificationsMenu::pushFeed($uid, 'approval', $title, mb_substr($sub, 0, 200), self::url($reqId));
        }
    }

    /** Gestores do T.I. (sem gestor cadastrado, ninguem recebe aviso; a aba mostra o pedido). */
    private static function approvers(): array
    {
        try {
            return array_map('intval', Managers::improvementApprovers());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Computador de cada pessoa que pode receber a assinatura (pronto primeiro). */
    public static function findComputers(int $reqId): void
    {
        global $DB;
        try {
            $rows = Jobs::people()['rows'];
        } catch (\Throwable $e) {
            return;
        }
        foreach (self::itemRows($reqId) as $it) {
            if ((int) $it['computers_id'] > 0 || !in_array($it['status'], ['waiting', 'manual'], true)) {
                continue;
            }
            $best = null;
            foreach ($rows as $r) {
                $same = ((int) $it['users_id'] > 0 && $r['user_id'] === (int) $it['users_id'])
                    || ($it['email'] !== '' && mb_strtolower($r['email']) === $it['email']);
                if ($same && ($best === null || ($best['state'] !== 'ready' && $r['state'] === 'ready'))) {
                    $best = $r;
                }
            }
            if ($best !== null) {
                $DB->update(self::ITEMS, [
                    'computers_id' => $best['computers_id'],
                    'email'        => $it['email'] !== '' ? $it['email'] : mb_strtolower($best['email']),
                ], ['id' => (int) $it['id']]);
            }
        }
    }

    /** Pede ao Workspace a assinatura atual de cada pessoa com computador. */
    public static function readCurrent(int $reqId): void
    {
        global $DB;
        foreach (self::itemRows($reqId) as $it) {
            if ((int) $it['computers_id'] <= 0 || $it['status'] !== 'waiting') {
                continue;
            }
            try {
                $action = \GlpiPlugin\Ativaworkspace\MachineAction::queueSignatureRead(
                    (int) $it['computers_id'],
                    (string) $it['email'],
                    self::userName((int) $it['users_id']),
                    (int) (\Session::getLoginUserID() ?: 0)
                );
                $DB->update(self::ITEMS, ['read_action_id' => $action], ['id' => (int) $it['id']]);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativaassinatura', 'Buscar assinatura atual: ' . $e->getMessage() . "\n");
            }
        }
    }

    // ------------------------------------------------------------------
    // Tela de aprovacao (Contas Microsoft > Assinaturas de e-mail)
    // ------------------------------------------------------------------

    public static function waiting(): int
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return 0;
        }
        return (int) countElementsInTable(self::TABLE, ['status' => 'waiting']);
    }

    /** Pedidos para a lista: aguardando primeiro, depois os recentes. */
    public static function list(int $limit = 30): array
    {
        global $DB;
        if (!self::ensureTables()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id DESC', 'LIMIT' => $limit]) as $r) {
            $out[] = self::summary($r, self::itemRows((int) $r['id']));
        }
        // Aguardando aprovacao primeiro
        usort($out, static fn (array $a, array $b): int => [(int) ($a['status'] !== 'waiting'), -$a['id']] <=> [(int) ($b['status'] !== 'waiting'), -$b['id']]);
        return $out;
    }

    private static function summary(array $r, array $items): array
    {
        $names = array_map(static fn (array $it): string => self::userName((int) $it['users_id']), $items);
        $roles = array_values(array_unique(array_filter(array_map(static fn (array $it): string => (string) ($it['role'] ?? ''), $items))));
        $role = (string) $r['role'] !== '' ? (string) $r['role'] : (count($roles) === 1 ? $roles[0] : (count($roles) > 1 ? 'cargos diferentes' : ''));
        return [
            'id'      => (int) $r['id'],
            'ticket'  => (int) $r['tickets_id'],
            'number'  => TicketNumbers::of((int) $r['tickets_id']),
            'role'    => $role,
            'status'  => (string) $r['status'],
            'label'   => self::statusLabel((string) $r['status']),
            'by'      => self::userName((int) $r['requested_by']),
            'when'    => date('d/m/Y H:i', strtotime((string) $r['date_creation'])),
            'names'   => $names,
            'count'   => count($items),
            'approver'=> (int) $r['approved_by'] > 0 ? self::userName((int) $r['approved_by']) : '',
            'reason'  => (string) ($r['reason'] ?? ''),
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'waiting'           => 'Aguardando aprovação',
            'approved','closing'=> 'Atualizando',
            'done'              => 'Atualizadas',
            'failed'            => 'T.I. atualiza à mão',
            'refused'           => 'Não aprovado',
            default             => $status,
        };
    }

    /** Pedido com cada pessoa: assinatura atual, campos ja preenchidos e situacao. */
    public static function detail(int $reqId): ?array
    {
        global $DB;
        if (!self::ensureTables()) {
            return null;
        }
        $r = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $reqId], 'LIMIT' => 1])->current();
        if (!is_array($r)) {
            return null;
        }
        self::refresh($reqId);
        $r = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $reqId], 'LIMIT' => 1])->current();
        $items = self::itemRows($reqId);
        $out = self::summary($r, $items);
        $out['people'] = [];
        $reading = 0;
        foreach ($items as $it) {
            $pc = (int) $it['computers_id'];
            $read = (int) $it['read_action_id'] > 0 ? Jobs::readStatus((int) $it['read_action_id']) : null;
            if ($read !== null && !$read['final']) {
                $reading++;
            }
            $current = $pc > 0 ? Jobs::current($pc) : null;
            $saved = json_decode((string) ($it['fields'] ?? ''), true);
            $job = (int) $it['jobs_id'] > 0 ? Jobs::find((int) $it['jobs_id']) : null;
            $computer = '';
            if ($pc > 0) {
                $c = new \Computer();
                $computer = $c->getFromDB($pc) ? (string) $c->fields['name'] : '';
            }
            $out['people'][] = [
                'id'       => (int) $it['id'],
                'user_id'  => (int) $it['users_id'],
                'person'   => self::userName((int) $it['users_id']),
                'email'    => (string) $it['email'],
                'computer' => $computer,
                'computers_id' => $pc,
                'read'     => $read,
                'current'  => $current,
                'fields'   => is_array($saved) ? $saved : self::prefill($it, $current, (string) (($it['role'] ?? '') !== '' ? $it['role'] : $r['role'])),
                'role'     => (string) (($it['role'] ?? '') !== '' ? $it['role'] : $r['role']),
                'status'   => (string) $it['status'],
                'message'  => (string) $it['message'],
                'job'      => $job,
            ];
        }
        $out['reading'] = $reading;
        return $out;
    }

    /**
     * Campos da assinatura: o cadastro (Jobs::defaults), por cima o que a
     * assinatura atual mostra e, por ultimo, o cargo pedido pelo RH.
     */
    private static function prefill(array $it, ?array $current, string $role): array
    {
        $fields = Jobs::defaults((int) $it['users_id'], (string) $it['email']);
        $guess = [];
        foreach ($current['parts'] ?? [] as $p) {
            if (($p['guess'] ?? []) !== []) {
                $guess = $p['guess'];
                break; // Outlook web primeiro
            }
        }
        foreach (['branch', 'phone', 'ramal', 'email'] as $k) {
            if (($guess[$k] ?? '') !== '') {
                $fields[$k] = $guess[$k];
            } elseif (!empty($guess['complete']) && in_array($k, ['phone', 'ramal'], true)) {
                $fields[$k] = ''; // a assinatura atual nao tem: nao herda de um envio antigo
            }
        }
        // Nome lido so vale se bater com o cadastro do GLPI (a 1a linha pode ser outra coisa)
        $glpiName = self::userName((int) $it['users_id']);
        if (($guess['name'] ?? '') !== '' && self::sameName((string) $guess['name'], $glpiName !== '' ? $glpiName : (string) ($fields['name'] ?? ''))) {
            $fields['name'] = $guess['name'];
        } elseif ($glpiName !== '' && !self::sameName((string) ($fields['name'] ?? ''), $glpiName)) {
            $fields['name'] = $glpiName; // envio antigo com outro nome (teste): volta ao cadastro
        }
        if (trim($role) !== '') {
            $fields['role'] = trim($role);
        } elseif (($guess['role'] ?? '') !== '') {
            $fields['role'] = $guess['role'];
        }
        return Signature::clean($fields);
    }

    private static function sameName(string $a, string $b): bool
    {
        $w = static fn (string $s): array => array_filter(preg_split('/\s+/', mb_strtolower(trim($s))) ?: [], static fn ($x) => mb_strlen((string) $x) > 2);
        return $b === '' || array_intersect($w($a), $w($b)) !== [];
    }

    /** Busca de novo a assinatura atual (botao na tela de aprovacao). */
    public static function reread(int $reqId): void
    {
        self::findComputers($reqId);
        self::readCurrent($reqId);
    }

    // ------------------------------------------------------------------
    // Aprovar / recusar
    // ------------------------------------------------------------------

    /**
     * Aprova com os campos conferidos de cada pessoa e envia pelo Workspace.
     *
     * @param array<int|string, array<string, string>> $fieldsByItem id do item => campos
     */
    public static function approve(int $reqId, array $fieldsByItem): void
    {
        global $DB;
        $r = self::row($reqId);
        if ($r === null || $r['status'] !== 'waiting') {
            throw new \RuntimeException('Este pedido já foi decidido.');
        }
        $me = (int) \Session::getLoginUserID();
        $DB->update(self::TABLE, ['status' => 'approved', 'approved_by' => $me, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $reqId, 'status' => 'waiting']);
        if ($DB->affectedRows() < 1) {
            throw new \RuntimeException('Este pedido já foi decidido.');
        }
        self::findComputers($reqId);
        foreach (self::itemRows($reqId) as $it) {
            $fields = Signature::clean((array) ($fieldsByItem[$it['id']] ?? []) + ['branch' => '1']);
            $row = ['fields' => json_encode($fields, JSON_UNESCAPED_UNICODE)];
            self::saveToUsers($fields);
            if ((int) $it['computers_id'] <= 0) {
                $row += ['status' => 'manual', 'message' => 'Sem computador pronto para receber a assinatura.'];
            } elseif ($fields['name'] === '' || $fields['email'] === '') {
                $row += ['status' => 'manual', 'message' => 'Nome e e-mail são obrigatórios.'];
            } else {
                try {
                    $job = Jobs::apply((int) $it['computers_id'], (int) $it['users_id'], $fields);
                    $row += ['jobs_id' => $job, 'status' => 'running', 'message' => ''];
                } catch (\Throwable $e) {
                    $row += ['status' => 'manual', 'message' => mb_substr($e->getMessage(), 0, 255)];
                }
            }
            $DB->update(self::ITEMS, $row, ['id' => (int) $it['id']]);
        }

        // Chamado: Em execucao e o Jarbas avisa
        $ticketId = (int) $r['tickets_id'];
        self::setRunning($ticketId);
        $plural = count(self::itemRows($reqId)) > 1;
        CertRequests::jarbasFollowup($ticketId, 'O pedido foi aprovado pelo T.I. (' . self::userName($me) . '). '
            . ($plural ? 'As assinaturas estão sendo atualizadas.' : 'A assinatura está sendo atualizada.'));
        self::refresh($reqId);
    }

    public static function refuse(int $reqId, string $reason): void
    {
        global $DB;
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('Informe o motivo.');
        }
        $DB->update(self::TABLE, [
            'status' => 'refused', 'approved_by' => (int) \Session::getLoginUserID(),
            'reason' => mb_substr($reason, 0, 2000), 'date_mod' => date('Y-m-d H:i:s'),
        ], ['id' => $reqId, 'status' => 'waiting']);
        if ($DB->affectedRows() < 1) {
            throw new \RuntimeException('Este pedido já foi decidido.');
        }
        $r = self::row($reqId);
        CertRequests::jarbasClose((int) $r['tickets_id'], 'O T.I. não aprovou o pedido de atualização da assinatura de e-mail. Motivo: ' . $reason);
    }

    // ------------------------------------------------------------------
    // Andamento dos envios
    // ------------------------------------------------------------------

    /** Envio terminou (Jobs::onReport): confere o pedido do job. */
    public static function onJob(int $jobId): void
    {
        global $DB;
        if ($jobId <= 0 || !$DB->tableExists(self::ITEMS)) {
            return;
        }
        $it = $DB->request(['SELECT' => ['requests_id'], 'FROM' => self::ITEMS, 'WHERE' => ['jobs_id' => $jobId], 'LIMIT' => 1])->current();
        if (is_array($it)) {
            self::refresh((int) $it['requests_id']);
        }
    }

    /** Atualiza cada pessoa pelo envio e, com todos terminados, fecha ou devolve ao T.I. */
    public static function refresh(int $reqId): void
    {
        global $DB;
        $r = self::row($reqId);
        if ($r === null || $r['status'] !== 'approved') {
            return;
        }
        $running = 0;
        foreach (self::itemRows($reqId) as $it) {
            if ($it['status'] !== 'running') {
                continue;
            }
            $job = Jobs::find((int) $it['jobs_id']);
            if ($job === null) {
                $DB->update(self::ITEMS, ['status' => 'failed', 'message' => 'Envio não encontrado.'], ['id' => (int) $it['id']]);
            } elseif ($job['final']) {
                $DB->update(self::ITEMS, ['status' => $job['status'] === 'done' ? 'done' : 'failed', 'message' => mb_substr((string) $job['message'], 0, 255)], ['id' => (int) $it['id']]);
            } else {
                $running++;
            }
        }
        if ($running > 0) {
            return;
        }
        // So um processo fecha
        $DB->update(self::TABLE, ['status' => 'closing', 'date_mod' => date('Y-m-d H:i:s')], ['id' => $reqId, 'status' => 'approved']);
        if ($DB->affectedRows() < 1) {
            return;
        }
        $items = self::itemRows($reqId);
        $done = array_filter($items, static fn (array $it): bool => $it['status'] === 'done');
        $ticketId = (int) $r['tickets_id'];
        if (count($done) === count($items) && $items !== []) {
            $names = self::namesText(array_map(static fn (array $it): int => (int) $it['users_id'], $items));
            $text = count($items) > 1
                ? 'As assinaturas de e-mail de ' . $names . ' foram atualizadas com sucesso. Chamado encerrado.'
                : 'A assinatura de e-mail de ' . $names . ' foi atualizada com sucesso. Chamado encerrado.';
            CertRequests::jarbasClose($ticketId, $text);
            $DB->update(self::TABLE, ['status' => 'done', 'date_mod' => date('Y-m-d H:i:s')], ['id' => $reqId]);
            return;
        }
        // Alguma nao foi: so o T.I. fica sabendo (nota privada) e o chamado volta para a fila
        $lines = [];
        foreach ($items as $it) {
            $lines[] = self::userName((int) $it['users_id']) . ': ' . ($it['status'] === 'done' ? 'atualizada' : 'atualizar à mão'
                . ($it['message'] !== '' ? ' (' . $it['message'] . ')' : ''));
        }
        self::privateNote($ticketId, "Não consegui atualizar todas as assinaturas automaticamente. Falta o T.I. atualizar à mão:\n" . implode("\n", $lines)
            . "\nOs dados aprovados estão em Contas Microsoft › Assinaturas de e-mail.");
        self::releaseToTi($ticketId);
        $DB->update(self::TABLE, ['status' => 'failed', 'date_mod' => date('Y-m-d H:i:s')], ['id' => $reqId]);
    }

    // ------------------------------------------------------------------
    // Chamado (sem depender da permissao de quem esta logado)
    // ------------------------------------------------------------------

    private static function setWaitingApproval(int $ticketId): void
    {
        global $DB;
        $DB->update('glpi_tickets', ['status' => Ticket::WAITING, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $ticketId]);
        try {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId)) {
                $reason = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_pendingreasons', 'WHERE' => ['name' => 'Aguardando aprovação'], 'LIMIT' => 1])->current();
                \PendingReason_Item::deleteForItem($ticket);
                if ($reason) {
                    \PendingReason_Item::createForItem($ticket, ['pendingreasons_id' => (int) $reason['id'], 'followup_frequency' => 0, 'followups_before_resolution' => 0]);
                }
            }
            Statuses::logEvent($ticketId, 'Status definido como "Aguardando aprovação"');
            Sla::refreshPause($ticketId);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativaassinatura', 'Status do chamado: ' . $e->getMessage() . "\n");
        }
    }

    private static function setRunning(int $ticketId): void
    {
        global $DB;
        $DB->update('glpi_tickets', ['status' => Ticket::PLANNED, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $ticketId]);
        try {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId)) {
                \PendingReason_Item::deleteForItem($ticket);
            }
            Statuses::logEvent($ticketId, 'Status definido como "Em execução"');
            Sla::refreshPause($ticketId);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativaassinatura', 'Status do chamado: ' . $e->getMessage() . "\n");
        }
    }

    /** O Jarbas sai do chamado: volta para a fila (Aguardando atendente). */
    private static function releaseToTi(int $ticketId): void
    {
        global $DB;
        $DB->delete('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => CertRequests::jarbasId(), 'type' => \CommonITILActor::ASSIGN]);
        $DB->update('glpi_tickets', ['status' => Ticket::INCOMING, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $ticketId]);
        try {
            Statuses::logEvent($ticketId, 'Voltou para a fila do T.I.');
        } catch (\Throwable $e) {
        }
    }

    private static function privateNote(int $ticketId, string $text): void
    {
        try {
            (new \ITILFollowup())->add([
                'itemtype'   => Ticket::class,
                'items_id'   => $ticketId,
                'users_id'   => CertRequests::jarbasId(),
                'content'    => CertRequests::jarbasHtml($text) . "\n<!-- ATENDENTE_REPLY -->",
                'is_private' => 1,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativaassinatura', 'Nota do Jarbas: ' . $e->getMessage() . "\n");
        }
    }

    /** Guarda a assinatura aprovada tambem na lista do Ativa Usuarios (mesmo e-mail). */
    private static function saveToUsers(array $fields): void
    {
        global $DB;
        if ($fields['email'] === '' || !$DB->tableExists(Signature::TABLE)) {
            return;
        }
        try {
            $row = $DB->request(['SELECT' => 'id', 'FROM' => Signature::TABLE, 'WHERE' => ['email' => $fields['email']], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
            Signature::save($fields + ['id' => is_array($row) ? (int) $row['id'] : 0]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativaassinatura', 'Assinatura no Ativa Usuarios: ' . $e->getMessage() . "\n");
        }
    }

    // ------------------------------------------------------------------

    private static function row(int $reqId): ?array
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return null;
        }
        $r = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $reqId], 'LIMIT' => 1])->current();
        return is_array($r) ? $r : null;
    }

    private static function itemRows(int $reqId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::ITEMS, 'WHERE' => ['requests_id' => $reqId], 'ORDER' => 'id']) as $r) {
            $r['id'] = (int) $r['id'];
            $r['email'] = (string) $r['email'];
            $r['status'] = (string) $r['status'];
            $r['message'] = (string) $r['message'];
            $out[] = $r;
        }
        return $out;
    }

    public static function userName(int $uid): string
    {
        if ($uid <= 0) {
            return '';
        }
        $user = new \User();
        if (!$user->getFromDB($uid)) {
            return '#' . $uid;
        }
        $name = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
        $name = $name !== '' ? $name : (string) $user->fields['name'];
        return class_exists(UserNames::class) ? UserNames::clean($name) : $name;
    }

    /** "Ana", "Ana e Bruno", "Ana, Bruno e Carla". */
    private static function namesText(array $userIds): string
    {
        return self::listText(array_map([self::class, 'userName'], array_map('intval', $userIds)));
    }

    private static function listText(array $parts): string
    {
        $last = array_pop($parts);
        return $parts === [] ? (string) $last : implode(', ', $parts) . ' e ' . $last;
    }

    public static function url(int $reqId = 0): string
    {
        return UsersConfig::url('signatures.php' . ($reqId > 0 ? '?req=' . $reqId : ''));
    }
}
