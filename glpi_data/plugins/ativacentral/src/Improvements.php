<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use TicketValidation;
use Toolbox;
use User;

/**
 * Melhorias: chamados do tipo "Melhoria" (Ativa Central).
 *
 * - Ao abrir (ou mudar para) Melhoria, pede a aprovacao do gestor (aprovacao
 *   do GLPI, TicketValidation): o gestor do solicitante (campo "Responsavel"
 *   do usuario) ou, sem ele, os aprovadores da configuracao do plugin.
 * - O gestor aprova na tela propria (front/improvement.approve.php), onde e
 *   obrigatorio definir horas estimadas, prioridade, ferramenta e modulo.
 * - Aprovadas aparecem na lista "Melhorias" (front/improvements.php).
 */
final class Improvements
{
    public const TABLE = 'glpi_plugin_ativacentral_improvements';

    /** Permite aceitar a aprovacao do GLPI (so pela tela de aprovacao daqui). */
    private static bool $approving = false;

    public static function url(): string
    {
        return Shell::url('/front/improvements.php');
    }

    public static function approveUrl(int $ticketId): string
    {
        return Shell::url('/front/improvement.approve.php?id=' . $ticketId);
    }

    public static function isImprovement(int $ticketId): bool
    {
        global $DB;
        if ($ticketId <= 0 || !$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            return false;
        }
        return countElementsInTable('glpi_plugin_ativacentral_ticketkinds', ['tickets_id' => $ticketId, 'kind' => 'improvement']) > 0;
    }

    /** @return array<string, mixed> linha da melhoria (vazia se nao existe) */
    public static function row(int $ticketId): array
    {
        global $DB;
        $empty = ['id' => 0, 'tickets_id' => $ticketId, 'status' => '', 'approver_id' => 0, 'hours' => null, 'priority' => 0,
            'tool' => '', 'module' => '', 'it_due_date' => null, 'comment' => '', 'requested_at' => null, 'decided_at' => null];
        if ($ticketId <= 0 || !self::ensureTable()) {
            return $empty;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current();
        return $row ? $row + $empty : $empty;
    }

    private static function save(int $ticketId, array $fields): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        if ((int) self::row($ticketId)['id'] > 0) {
            $DB->update(self::TABLE, $fields, ['tickets_id' => $ticketId]);
        } else {
            $DB->insert(self::TABLE, $fields + ['tickets_id' => $ticketId]);
        }
    }

    // ------------------------------------------------------------------
    // Pedido de aprovacao
    // ------------------------------------------------------------------

    /** Tipo do chamado foi gravado: Melhoria ainda sem pedido -> pede aprovacao. */
    public static function onKind(int $ticketId, string $kind): void
    {
        if ($kind !== 'improvement') {
            return;
        }
        try {
            $row = self::row($ticketId);
            if ($row['status'] === '') {
                self::requestApproval($ticketId);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao pedir a aprovacao da melhoria #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /** @return list<int> gestores que aprovam a melhoria do chamado */
    public static function approvers(int $ticketId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 1]]) as $r) {
            $user = new User();
            if ($user->getFromDB((int) $r['users_id']) && (int) ($user->fields['users_id_supervisor'] ?? 0) > 0) {
                $out[] = (int) $user->fields['users_id_supervisor'];
            }
        }
        if ($out === []) {
            $out = self::configuredApprovers();
        }
        return array_values(array_unique(array_filter($out)));
    }

    /** Aprovadores da configuracao (logins ou e-mails separados por virgula). @return list<int> */
    public static function configuredApprovers(): array
    {
        global $DB;
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) (Settings::all()['improvement_approvers'] ?? '')) ?: [] as $key) {
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            $row = str_contains($key, '@')
                ? $DB->request(['SELECT' => 'users_id AS id', 'FROM' => 'glpi_useremails', 'WHERE' => ['email' => $key], 'LIMIT' => 1])->current()
                : $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['name' => $key, 'is_deleted' => 0], 'LIMIT' => 1])->current();
            if ($row) {
                $out[] = (int) $row['id'];
            }
        }
        return array_values(array_unique($out));
    }

    public static function requestApproval(int $ticketId): void
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId)) {
            return;
        }
        $approvers = self::approvers($ticketId);
        self::save($ticketId, ['status' => 'pending', 'requested_at' => date('Y-m-d H:i:s'), 'approver_id' => $approvers[0] ?? 0]);
        foreach ($approvers as $uid) {
            (new TicketValidation())->add([
                'tickets_id'         => $ticketId,
                'itemtype_target'    => 'User',
                'items_id_target'    => $uid,
                'comment_submission' => 'Melhoria: aprove definindo horas estimadas, prioridade, ferramenta e módulo.',
            ]);
        }
        if ($approvers !== []) {
            try {
                $ticket->getFromDB($ticketId);
                TicketView::setStatus($ticket, 'waiting_approval');
            } catch (\Throwable $e) {
                // O pedido ja foi feito; o status e so informativo.
            }
        }
    }

    // ------------------------------------------------------------------
    // Decisao do gestor
    // ------------------------------------------------------------------

    /** O usuario e um dos aprovadores pedidos e ainda nao respondeu? */
    public static function pendingValidation(int $ticketId, int $userId): ?int
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_ticketvalidations',
            'WHERE'  => ['tickets_id' => $ticketId, 'status' => TicketValidation::WAITING, 'OR' => [
                ['itemtype_target' => 'User', 'items_id_target' => $userId],
                ['users_id_validate' => $userId],
            ]],
            'LIMIT'  => 1,
        ])->current();
        return $row ? (int) $row['id'] : null;
    }

    public static function canDecide(int $ticketId, int $userId): bool
    {
        return in_array(self::row($ticketId)['status'], ['pending', ''], true) && self::pendingValidation($ticketId, $userId) !== null;
    }

    /** @throws \InvalidArgumentException */
    public static function approve(int $ticketId, int $userId, array $input): void
    {
        $validationId = self::pendingValidation($ticketId, $userId);
        if ($validationId === null) {
            throw new \InvalidArgumentException('Esta melhoria não está aguardando a sua aprovação.');
        }
        $fields = self::validFields($input);
        $ticket = new Ticket();
        $ticket->getFromDB($ticketId);
        $now = date('Y-m-d H:i:s');
        self::save($ticketId, $fields + ['status' => 'approved', 'approver_id' => $userId, 'decided_at' => $now, 'comment' => mb_substr(trim(strip_tags((string) ($input['comment'] ?? ''))), 0, 2000)]);
        self::$approving = true;
        try {
            (new TicketValidation())->update(['id' => $validationId, 'status' => TicketValidation::ACCEPTED, 'comment_validation' => trim((string) ($input['comment'] ?? '')) ?: 'Melhoria aprovada.']);
        } finally {
            self::$approving = false;
        }
        // Prioridade do chamado acompanha a definida pelo gestor.
        $ticket->update(['id' => $ticketId, 'priority' => (int) $fields['priority']]);
        try {
            $ticket->getFromDB($ticketId);
            if ((int) $ticket->fields['status'] === Ticket::WAITING) {
                TicketView::setStatus($ticket, '');
            }
        } catch (\Throwable $e) {
            // segue
        }
        Statuses::logEvent($ticketId, 'Melhoria aprovada por ' . TaskApproval::userName($userId));
    }

    /** @throws \InvalidArgumentException */
    public static function refuse(int $ticketId, int $userId, string $reason): void
    {
        $validationId = self::pendingValidation($ticketId, $userId);
        if ($validationId === null) {
            throw new \InvalidArgumentException('Esta melhoria não está aguardando a sua aprovação.');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Diga o motivo da reprovação.');
        }
        (new TicketValidation())->update(['id' => $validationId, 'status' => TicketValidation::REFUSED, 'comment_validation' => $reason]);
        self::save($ticketId, ['status' => 'refused', 'approver_id' => $userId, 'decided_at' => date('Y-m-d H:i:s'), 'comment' => mb_substr($reason, 0, 2000)]);
        Statuses::logEvent($ticketId, 'Melhoria reprovada por ' . TaskApproval::userName($userId));
    }

    /** Edicao pelo T.I. na lista (mesmos campos + previsao). @throws \InvalidArgumentException */
    public static function update(int $ticketId, array $input): void
    {
        $row = self::row($ticketId);
        if ($row['status'] !== 'approved') {
            throw new \InvalidArgumentException('Só melhorias aprovadas podem ser editadas aqui.');
        }
        $fields = self::validFields($input);
        self::save($ticketId, $fields);
        $ticket = new Ticket();
        if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['priority'] !== (int) $fields['priority']) {
            $ticket->update(['id' => $ticketId, 'priority' => (int) $fields['priority']]);
        }
    }

    /** @throws \InvalidArgumentException */
    private static function validFields(array $input): array
    {
        $hours = str_replace(',', '.', trim((string) ($input['hours'] ?? '')));
        $priority = (int) ($input['priority'] ?? 0);
        $tool = trim(strip_tags((string) ($input['tool'] ?? '')));
        $module = trim(strip_tags((string) ($input['module'] ?? '')));
        if (!is_numeric($hours) || (float) $hours <= 0) {
            throw new \InvalidArgumentException('Informe as horas estimadas (maior que zero).');
        }
        if (!isset(TicketForm::PRIORITIES[$priority])) {
            throw new \InvalidArgumentException('Escolha a prioridade.');
        }
        if ($tool === '') {
            throw new \InvalidArgumentException('Informe a ferramenta.');
        }
        if ($module === '') {
            throw new \InvalidArgumentException('Informe o módulo.');
        }
        $due = trim((string) ($input['it_due_date'] ?? ''));
        return [
            'hours'       => round((float) $hours, 2),
            'priority'    => $priority,
            'tool'        => mb_substr($tool, 0, 100),
            'module'      => mb_substr($module, 0, 100),
            'it_due_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $due) === 1 ? $due : null,
        ];
    }

    /** Aprovacao de Melhoria pela tela nativa do GLPI: obriga a usar a nossa (com os campos). */
    public static function beforeValidationUpdate(TicketValidation $validation): void
    {
        if (self::$approving || !is_array($validation->input)) {
            return;
        }
        if ((int) ($validation->input['status'] ?? 0) !== TicketValidation::ACCEPTED) {
            return;
        }
        $ticketId = (int) ($validation->fields['tickets_id'] ?? 0);
        if (!self::isImprovement($ticketId) || self::row($ticketId)['status'] === 'approved') {
            return;
        }
        $validation->input = false;
        Session::addMessageAfterRedirect('Melhoria: aprove pela tela de aprovação da melhoria, definindo horas estimadas, prioridade, ferramenta e módulo.', false, ERROR);
    }

    // ------------------------------------------------------------------
    // Telas
    // ------------------------------------------------------------------

    /** Dados da melhoria para a tela do chamado. */
    public static function summary(int $ticketId, int $me): ?array
    {
        if (!self::isImprovement($ticketId)) {
            return null;
        }
        $row = self::row($ticketId);
        return [
            'status'      => (string) $row['status'],
            'approver'    => (int) $row['approver_id'] > 0 ? TaskApproval::userName((int) $row['approver_id']) : '',
            'hours'       => $row['hours'] !== null ? self::hours((float) $row['hours']) : '',
            'priority'    => TicketForm::PRIORITIES[(int) $row['priority']] ?? '',
            'tool'        => (string) $row['tool'],
            'module'      => (string) $row['module'],
            'it_due'      => self::date((string) ($row['it_due_date'] ?? '')),
            'comment'     => (string) $row['comment'],
            'can_decide'  => self::canDecide($ticketId, $me),
            'approve_url' => self::approveUrl($ticketId),
            'list_url'    => self::url(),
        ];
    }

    /** @return array<string, mixed> dados da tela Melhorias */
    public static function listData(string $tab): array
    {
        global $DB;
        $tabs = ['approved' => 'Aprovadas', 'pending' => 'Aguardando aprovação', 'refused' => 'Reprovadas'];
        $tab = isset($tabs[$tab]) ? $tab : 'approved';
        $counts = array_fill_keys(array_keys($tabs), 0);
        $rows = [];
        if (self::ensureTable() && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request([
                'SELECT'     => [
                    'i.*', 't.name', 't.status AS ticket_status', 't.date AS ticket_date',
                    't.takeintoaccountdate', 't.solvedate', 't.closedate',
                ],
                'FROM'       => self::TABLE . ' AS i',
                'INNER JOIN' => [
                    'glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']],
                    'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
                ],
                'WHERE'      => ['t.is_deleted' => 0, 'k.kind' => 'improvement'],
                'ORDER'      => 't.date DESC',
            ]) as $r) {
                $status = (string) $r['status'];
                if (isset($counts[$status])) {
                    $counts[$status]++;
                }
                if ($status === $tab) {
                    $rows[(int) $r['tickets_id']] = $r;
                }
            }
        }
        $ids = array_keys($rows);
        $actors = [];
        $reasons = [];
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids]]) as $a) {
                $actors[(int) $a['tickets_id']][(int) $a['type']][] = (int) $a['users_id'];
            }
            foreach ($DB->request([
                'SELECT'     => ['pi.items_id', 'r.name'],
                'FROM'       => 'glpi_pendingreasons_items AS pi',
                'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
                'WHERE'      => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ids],
            ]) as $r) {
                $reasons[(int) $r['items_id']] = (string) $r['name'];
            }
        }
        $names = [];
        $name = static function (int $id) use (&$names): string {
            return $names[$id] ??= TaskApproval::userName($id);
        };
        $me = (int) Session::getLoginUserID();
        $items = [];
        foreach ($rows as $id => $r) {
            $sit = Statuses::situation((int) $r['ticket_status'], $reasons[$id] ?? '');
            $prio = (int) $r['priority'];
            $items[] = [
                'id'          => $id,
                'url'         => TicketView::url($id),
                'approve_url' => self::canDecide($id, $me) ? self::approveUrl($id) : '',
                'tool'        => (string) $r['tool'],
                'module'      => (string) $r['module'],
                'priority'    => $prio,
                'priority_label' => TicketForm::PRIORITIES[$prio] ?? '—',
                'subject'     => (string) $r['name'],
                'requester'   => implode(', ', array_map($name, $actors[$id][1] ?? [])),
                'techs'       => implode(', ', array_map($name, $actors[$id][2] ?? [])),
                'approver'    => (int) $r['approver_id'] > 0 ? $name((int) $r['approver_id']) : '',
                'situation'   => $sit,
                'sit_label'   => Statuses::SITUATIONS[$sit][0],
                'sit_tone'    => Statuses::SITUATIONS[$sit][1],
                'hours'       => $r['hours'] !== null ? self::hours((float) $r['hours']) : '',
                'hours_raw'   => $r['hours'] !== null ? (string) (float) $r['hours'] : '',
                'created'     => self::date((string) $r['ticket_date']),
                'created_raw' => substr((string) $r['ticket_date'], 0, 10),
                'it_due'      => self::date((string) ($r['it_due_date'] ?? '')),
                'it_due_raw'  => substr((string) ($r['it_due_date'] ?? ''), 0, 10),
                'late'        => !empty($r['it_due_date']) && (int) $r['ticket_status'] < 5 && substr((string) $r['it_due_date'], 0, 10) < date('Y-m-d'),
                'start'       => self::date((string) ($r['takeintoaccountdate'] ?? '')),
                'end'         => self::date((string) ($r['solvedate'] ?: $r['closedate'] ?? '')),
                'comment'     => (string) $r['comment'],
            ];
        }
        $options = static function (string $key) use ($items): array {
            $values = [];
            foreach ($items as $it) {
                foreach (array_map('trim', explode(',', (string) $it[$key])) as $v) {
                    if ($v !== '') {
                        $values[$v] = true;
                    }
                }
            }
            $values = array_keys($values);
            natcasesort($values);
            return array_values($values);
        };
        $known = self::known();
        return [
            'tab'         => $tab,
            'tabs'        => array_map(static fn (string $k, string $label): array => ['key' => $k, 'label' => $label, 'count' => $counts[$k], 'url' => self::url() . ($k !== 'approved' ? '?tab=' . $k : '')], array_keys($tabs), $tabs),
            'items'       => $items,
            'filters'     => [
                'tool'      => $options('tool'),
                'module'    => $options('module'),
                'requester' => $options('requester'),
                'techs'     => $options('techs'),
                'sit_label' => $options('sit_label'),
            ],
            'priorities'  => TicketForm::PRIORITIES,
            'known_tools'   => $known['tools'],
            'known_modules' => $known['modules'],
            'can_edit'    => Session::haveRight('ticket', UPDATE),
            'approvers_missing' => self::configuredApprovers() === [],
            'csrf'        => Session::getNewCSRFToken(),
            'action'      => self::url(),
            'css_url'     => Shell::assetUrl('css/app.css'),
        ];
    }

    /** Sugestoes de ferramenta e modulo ja usados. @return array{tools: list<string>, modules: list<string>} */
    public static function known(): array
    {
        global $DB;
        $tools = [];
        $modules = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['SELECT' => ['tool', 'module'], 'FROM' => self::TABLE, 'WHERE' => ['status' => 'approved']]) as $k) {
                if ((string) $k['tool'] !== '') {
                    $tools[(string) $k['tool']] = true;
                }
                if ((string) $k['module'] !== '') {
                    $modules[(string) $k['module']] = true;
                }
            }
        }
        return ['tools' => array_keys($tools), 'modules' => array_keys($modules)];
    }

    private static function hours(float $h): string
    {
        return rtrim(rtrim(number_format($h, 2, ',', ''), '0'), ',') . ' h';
    }

    private static function date(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? date('d/m/Y', strtotime(substr($value, 0, 10))) : '';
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
                    `tickets_id` int unsigned NOT NULL,
                    `status` varchar(20) NOT NULL DEFAULT '',
                    `approver_id` int unsigned NOT NULL DEFAULT 0,
                    `hours` decimal(8,2) DEFAULT NULL,
                    `priority` tinyint unsigned NOT NULL DEFAULT 0,
                    `tool` varchar(100) NOT NULL DEFAULT '',
                    `module` varchar(100) NOT NULL DEFAULT '',
                    `it_due_date` date DEFAULT NULL,
                    `comment` text,
                    `requested_at` timestamp NULL DEFAULT NULL,
                    `decided_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `tickets_id` (`tickets_id`),
                    KEY `status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de melhorias: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
