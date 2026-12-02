<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Certificate;
use Html;
use Session;
use Ticket;
use Toolbox;
use UserEmail;

/**
 * Pedido de instalacao de certificado digital: o usuario (Self-Service) pede
 * para instalar um certificado na maquina dele e o aprovador de certificados
 * (Certificates::approverId) aprova ou reprova. Aprovado abre um chamado de
 * Servico para o T.I. instalar; o usuario recebe e-mail com a decisao.
 */
class CertRequests
{
    public const TABLE = 'glpi_plugin_ativacentral_certrequests';
    public const STATES = [
        'pending'  => ['Aguardando aprovação', 'purple'],
        'approved' => ['Aprovado', 'green'],
        'refused'  => ['Reprovado', 'red'],
    ];

    public static function ensureTable(): bool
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
                    `certificates_id` int unsigned NOT NULL,
                    `users_id` int unsigned NOT NULL,
                    `comment` text,
                    `status` varchar(16) NOT NULL DEFAULT 'pending',
                    `decided_by` int unsigned NOT NULL DEFAULT '0',
                    `decided_at` datetime DEFAULT NULL,
                    `decision_comment` text,
                    `tickets_id` int unsigned NOT NULL DEFAULT '0',
                    `date_creation` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `status` (`status`),
                    KEY `users_id` (`users_id`),
                    KEY `certificates_id` (`certificates_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de pedidos de certificado: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    /**
     * Certificados que o usuario pode pedir: vigentes e fora do filtro.
     *
     * @return list<array<string, mixed>>
     */
    public static function available(): array
    {
        global $DB;
        Certificates::ensureTables();
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['c.id', 'c.name', 'c.date_expiration', 'i.issuer', 'i.issuer_org', 'i.subject_org', 'i.valid_to', 'ct.name AS type'],
            'FROM'      => 'glpi_certificates AS c',
            'LEFT JOIN' => [
                Certificates::INFO . ' AS i' => ['ON' => ['i' => 'certificates_id', 'c' => 'id']],
                'glpi_certificatetypes AS ct' => ['ON' => ['ct' => 'id', 'c' => 'certificatetypes_id']],
            ],
            'WHERE'     => ['c.is_deleted' => 0, 'c.is_template' => 0, 'i.registered' => 1],
            'ORDER'     => ['c.name'],
        ]) as $r) {
            if (Certificates::excluded(['subject' => $r['name'], 'issuer' => $r['issuer'], 'issuer_org' => $r['issuer_org'], 'subject_org' => $r['subject_org']])) {
                continue;
            }
            $validTo = (string) ($r['valid_to'] ?: $r['date_expiration'] ?: '');
            $status = Certificates::status($validTo !== '' ? $validTo : null);
            if ($status['key'] === 'expired') {
                continue;
            }
            [$holder, $doc] = self::splitName((string) $r['name']);
            $out[] = [
                'id'       => (int) $r['id'],
                'name'     => (string) $r['name'],
                'holder'   => $holder,
                'doc'      => $doc,
                'issuer'   => (string) ($r['issuer'] ?? ''),
                'type'     => (string) ($r['type'] ?? ''),
                'valid_to' => $validTo !== '' ? date('d/m/Y', strtotime($validTo)) : '—',
                'status'   => $status,
            ];
        }
        return $out;
    }

    /** "ATIVA LOCACAO LTDA:02580316000125" -> ["ATIVA LOCACAO LTDA", "CNPJ 02.580.316/0001-25"]. */
    public static function splitName(string $name): array
    {
        if (preg_match('/^(.+?):\s*(\d{14}|\d{11})$/', trim($name), $m) === 1) {
            $d = $m[2];
            $doc = strlen($d) === 14
                ? 'CNPJ ' . substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12, 2)
                : 'CPF ' . substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2);
            return [trim($m[1]), $doc];
        }
        return [trim($name), ''];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(array $where, string $order = 'r.id DESC', int $limit = 200): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['r.*', 'c.name AS cert_name'],
            'FROM'      => self::TABLE . ' AS r',
            'LEFT JOIN' => ['glpi_certificates AS c' => ['ON' => ['c' => 'id', 'r' => 'certificates_id']]],
            'WHERE'     => $where,
            'ORDER'     => $order,
            'LIMIT'     => $limit,
        ]) as $r) {
            $state = self::STATES[(string) $r['status']] ?? ['—', 'gray'];
            [$holder, $doc] = self::splitName((string) ($r['cert_name'] ?? ''));
            $who = TaskApproval::userName((int) $r['users_id']);
            $out[] = [
                'id'          => (int) $r['id'],
                'cert_id'     => (int) $r['certificates_id'],
                'cert_name'   => (string) ($r['cert_name'] ?? 'Certificado removido'),
                'cert_url'    => Certificates::url((int) $r['certificates_id']),
                'holder'      => $holder,
                'doc'         => $doc,
                'user_id'     => (int) $r['users_id'],
                'user'        => $who,
                'initials'    => self::initials($who),
                'sector'      => Certificates::sector((int) $r['users_id']),
                'comment'     => (string) ($r['comment'] ?? ''),
                'status'      => (string) $r['status'],
                'state_label' => $state[0],
                'state_tone'  => $state[1],
                'date'        => $r['date_creation'] ? Html::convDateTime((string) $r['date_creation']) : '',
                'decided_by'  => (int) $r['decided_by'] > 0 ? TaskApproval::userName((int) $r['decided_by']) : '',
                'decided_at'  => $r['decided_at'] ? Html::convDateTime((string) $r['decided_at']) : '',
                'decision_comment' => (string) ($r['decision_comment'] ?? ''),
                'tickets_id'  => (int) $r['tickets_id'],
            ];
        }
        return $out;
    }

    public static function pending(): array
    {
        return self::rows(['r.status' => 'pending'], 'r.id ASC');
    }

    public static function mine(int $userId): array
    {
        return self::rows(['r.users_id' => $userId], 'r.id DESC', 30);
    }

    public static function forCertificate(int $certId): array
    {
        return self::rows(['r.certificates_id' => $certId], 'r.id DESC', 50);
    }

    public static function countPending(): int
    {
        return self::ensureTable() ? countElementsInTable(self::TABLE, ['status' => 'pending']) : 0;
    }

    /** Pedido do usuario logado. */
    public static function create(int $certId, int $userId, string $comment): string
    {
        global $DB;
        if (!self::ensureTable() || $userId <= 0) {
            throw new \InvalidArgumentException('Não foi possível registrar o pedido.');
        }
        $ids = array_column(self::available(), 'id');
        if (!in_array($certId, $ids, true)) {
            throw new \InvalidArgumentException('Certificado não disponível para pedido.');
        }
        if (countElementsInTable(self::TABLE, ['certificates_id' => $certId, 'users_id' => $userId, 'status' => 'pending']) > 0) {
            throw new \InvalidArgumentException('Você já pediu este certificado; aguarde a aprovação.');
        }
        $approver = Certificates::approverId();
        if ($approver <= 0) {
            throw new \InvalidArgumentException('Nenhum aprovador de certificados configurado. Fale com o T.I.');
        }
        $DB->insert(self::TABLE, [
            'certificates_id' => $certId,
            'users_id'        => $userId,
            'comment'         => mb_substr(trim($comment), 0, 2000),
            'status'          => 'pending',
            'date_creation'   => date('Y-m-d H:i:s'),
        ]);
        $cert = new Certificate();
        if ($cert->getFromDB($certId)) {
            self::mailApprover($cert, $approver, $userId, trim($comment));
        }
        return 'Pedido enviado para ' . TaskApproval::userName($approver) . '.';
    }

    /** Aprovar/reprovar (so o aprovador). */
    public static function decide(int $requestId, bool $approve, string $comment, int $me): string
    {
        global $DB;
        if (!Certificates::canDecide($me)) {
            throw new \InvalidArgumentException('Só o aprovador de certificados pode decidir.');
        }
        $comment = trim($comment);
        if (!$approve && mb_strlen($comment) < 3) {
            throw new \InvalidArgumentException('Explique o motivo da reprovação.');
        }
        $row = self::ensureTable() ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $requestId], 'LIMIT' => 1])->current() : null;
        if (!$row || $row['status'] !== 'pending') {
            throw new \InvalidArgumentException('Pedido não encontrado ou já decidido.');
        }
        $cert = new Certificate();
        $cert->getFromDB((int) $row['certificates_id']);
        $ticketId = $approve ? self::openTicket($cert, (int) $row['users_id'], (string) $row['comment'], $comment) : 0;
        $DB->update(self::TABLE, [
            'status'           => $approve ? 'approved' : 'refused',
            'decided_by'       => $me,
            'decided_at'       => date('Y-m-d H:i:s'),
            'decision_comment' => mb_substr($comment, 0, 2000),
            'tickets_id'       => $ticketId,
        ], ['id' => $requestId]);
        self::mailRequester($cert, (int) $row['users_id'], $approve, $comment, $me);
        $who = TaskApproval::userName((int) $row['users_id']);
        return $approve ? 'Aprovado: o T.I. vai instalar para ' . $who . '.' : 'Pedido de ' . $who . ' reprovado.';
    }

    /** Chamado de Servico para o T.I. instalar o certificado aprovado. */
    private static function openTicket(Certificate $cert, int $userId, string $reason, string $note): int
    {
        $name = (string) ($cert->fields['name'] ?? 'certificado');
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $content = '<p>Instalar o certificado digital <b>' . $e($name) . '</b> na máquina de <b>' . $e(TaskApproval::userName($userId)) . '</b>.</p>'
            . '<p>Aprovado por ' . $e(TaskApproval::userName((int) Session::getLoginUserID())) . ' em ' . date('d/m/Y H:i') . '.</p>'
            . ($reason !== '' ? '<p>Motivo do pedido: ' . $e($reason) . '</p>' : '')
            . ($note !== '' ? '<p>Observação do aprovador: ' . $e($note) . '</p>' : '');
        try {
            $ticket = new Ticket();
            $id = (int) $ticket->add([
                'name'                => 'Instalar certificado digital: ' . mb_substr($name, 0, 200),
                'content'             => $content,
                'type'                => Ticket::DEMAND_TYPE,
                'entities_id'         => (int) ($cert->fields['entities_id'] ?? 0),
                '_users_id_requester' => $userId,
            ]);
            if ($id > 0) {
                Statuses::saveKind($id, 'service');
            }
            return max(0, $id);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Chamado do certificado: ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    private static function baseUrl(): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
    }

    private static function mailApprover(Certificate $cert, int $approver, int $by, string $comment): void
    {
        $email = (string) UserEmail::getDefaultForUser($approver);
        if ($email === '') {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $link = self::baseUrl() . '/plugins/painel/front/certificates.php';
        $rows = ['Certificado' => (string) $cert->fields['name'], 'Pedido por' => TaskApproval::userName($by)];
        $sector = Certificates::sector($by);
        if ($sector !== '') {
            $rows['Setor'] = $sector;
        }
        if ($comment !== '') {
            $rows['Motivo'] = $comment;
        }
        $html = Mail::layoutPublic(
            'Pedido de certificado digital',
            $e((string) $cert->fields['name']),
            '<p>' . $e(TaskApproval::userName($by)) . ' pediu para instalar este certificado digital na máquina. Aprove ou reprove o pedido.</p>' . Mail::tablePublic(array_map($e, $rows)),
            'Ver o pedido',
            $e($link),
            'Ativa Central · Certificados'
        );
        Mail::queueSystemMail($email, 'Pedido de certificado: ' . $cert->fields['name'], $html, 'Pedido de certificado: ' . $cert->fields['name'] . "\n" . $link, 'certificate_request');
    }

    private static function mailRequester(Certificate $cert, int $userId, bool $approved, string $comment, int $by): void
    {
        $email = (string) UserEmail::getDefaultForUser($userId);
        if ($email === '') {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $link = self::baseUrl() . '/plugins/painel/front/certificates.php';
        $rows = ['Certificado' => (string) $cert->fields['name'], 'Decisão' => $approved ? 'Aprovado' : 'Reprovado', 'Por' => TaskApproval::userName($by)];
        if ($comment !== '') {
            $rows['Observação'] = $comment;
        }
        $intro = $approved
            ? 'Seu pedido foi aprovado. O T.I. vai instalar o certificado na sua máquina.'
            : 'Seu pedido não foi aprovado.';
        $html = Mail::layoutPublic(
            $approved ? 'Certificado aprovado' : 'Certificado não aprovado',
            $e((string) $cert->fields['name']),
            '<p>' . $e($intro) . '</p>' . Mail::tablePublic(array_map($e, $rows)),
            'Ver meus pedidos',
            $e($link),
            'Ativa Central · Certificados'
        );
        Mail::queueSystemMail($email, ($approved ? 'Certificado aprovado: ' : 'Certificado não aprovado: ') . $cert->fields['name'], $html, $intro . "\n" . $link, 'certificate_request');
    }

    private static function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: []));
        if ($parts === []) {
            return '?';
        }
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));
    }
}
