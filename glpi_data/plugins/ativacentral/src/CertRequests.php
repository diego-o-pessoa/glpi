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
 * (Certificates::approverId) aprova ou reprova. Aprovado, o agente Ativa
 * Workspace instala sozinho na maquina de quem pediu (MachineAction
 * install_certificate, chave nao exportavel); sem maquina conhecida, sem o
 * arquivo do certificado ou se a instalacao falhar, abre chamado para o T.I.
 */
class CertRequests
{
    public const TABLE = 'glpi_plugin_ativacentral_certrequests';
    public const STATES = [
        'pending'  => ['Aguardando aprovação', 'purple'],
        'approved' => ['Aprovado', 'green'],
        'refused'  => ['Reprovado', 'red'],
    ];
    /** Andamento da instalacao automatica (pedido aprovado). */
    public const INSTALL_STATES = [
        'queued'     => ['Aprovado · na fila', 'blue'],
        'installing' => ['Instalando agora', 'blue'],
        'waiting'    => ['Aguardando quem pediu', 'orange'],
        'installed' => ['Instalado', 'green'],
        'failed'    => ['Aprovado · o T.I. vai instalar', 'orange'],
        'manual'    => ['Aprovado · o T.I. vai instalar', 'green'],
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
                    `decided_at` timestamp NULL DEFAULT NULL,
                    `decision_comment` text,
                    `tickets_id` int unsigned NOT NULL DEFAULT '0',
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `status` (`status`),
                    KEY `users_id` (`users_id`),
                    KEY `certificates_id` (`certificates_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->fieldExists(self::TABLE, 'computers_id')) {
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `computers_id` int unsigned NOT NULL DEFAULT '0',
                    ADD `windows_user` varchar(190) NOT NULL DEFAULT '', ADD `install_status` varchar(16) NOT NULL DEFAULT '',
                    ADD `install_message` varchar(255) NOT NULL DEFAULT '', ADD `installed_at` timestamp NULL DEFAULT NULL");
            }
            if (!$DB->fieldExists(self::TABLE, 'checks')) {
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `checks` varchar(255) NOT NULL DEFAULT '',
                    ADD `request_ip` varchar(45) NOT NULL DEFAULT '', ADD `vpn_user` varchar(190) NOT NULL DEFAULT ''");
            }
            if (!$DB->fieldExists(self::TABLE, 'picked_at')) {
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `picked_at` timestamp NULL DEFAULT NULL, ADD `last_try_at` timestamp NULL DEFAULT NULL");
            }
            if (!$DB->fieldExists(self::TABLE, 'granted_from')) {
                // Pedido que reaproveitou uma aprovacao anterior do mesmo certificado
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `granted_from` int unsigned NOT NULL DEFAULT '0'");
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
            'SELECT'    => ['c.id', 'c.name', 'c.date_expiration', 'i.issuer', 'i.issuer_org', 'i.subject_org', 'i.valid_to', 'i.file_name', 'ct.name AS type'],
            'FROM'      => 'glpi_certificates AS c',
            'LEFT JOIN' => [
                Certificates::INFO . ' AS i' => ['ON' => ['i' => 'certificates_id', 'c' => 'id']],
                'glpi_certificatetypes AS ct' => ['ON' => ['ct' => 'id', 'c' => 'certificatetypes_id']],
            ],
            'WHERE'     => ['c.is_deleted' => 0, 'c.is_template' => 0, 'i.registered' => 1],
            'ORDER'     => ['c.name'],
        ]) as $r) {
            // So os cadastrados com o arquivo do certificado (os antigos vieram marcados como cadastrados sem arquivo)
            if (!CertRegistry::hasFile((int) $r['id'], (string) ($r['file_name'] ?? ''))) {
                continue;
            }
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

    /** Filial de cada CNPJ da Ativa, mostrada ao lado do numero. */
    private const BRANCHES = [
        '02580316000125' => 'Matriz',
        '02580316000206' => 'Limeira',
        '02580316000397' => 'Uberlândia',
    ];

    /** Filial do certificado pelo CNPJ do nome ("Matriz"), ou vazio. */
    public static function branchOf(string $name): string
    {
        return preg_match('/(\d{14})\s*$/', trim($name), $m) === 1 ? (self::BRANCHES[$m[1]] ?? '') : '';
    }

    /** Nome do certificado com a filial: "ATIVA LOCACAO LTDA:0258... (Matriz)". */
    public static function nameWithBranch(string $name): string
    {
        $branch = self::branchOf($name);
        return $branch !== '' ? $name . ' (' . $branch . ')' : $name;
    }

    /** "ATIVA LOCACAO LTDA:02580316000125" -> ["ATIVA LOCACAO LTDA", "CNPJ 02.580.316/0001-25 · Matriz"]. */
    public static function splitName(string $name): array
    {
        if (preg_match('/^(.+?):\s*(\d{14}|\d{11})$/', trim($name), $m) === 1) {
            $d = $m[2];
            $doc = strlen($d) === 14
                ? 'CNPJ ' . substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12, 2)
                : 'CPF ' . substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2);
            if (isset(self::BRANCHES[$d])) {
                $doc .= ' · ' . self::BRANCHES[$d];
            }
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
            'SELECT'    => ['r.*', 'c.name AS cert_name', 'pc.name AS computer_name'],
            'FROM'      => self::TABLE . ' AS r',
            'LEFT JOIN' => [
                'glpi_certificates AS c' => ['ON' => ['c' => 'id', 'r' => 'certificates_id']],
                'glpi_computers AS pc'   => ['ON' => ['pc' => 'id', 'r' => 'computers_id']],
            ],
            'WHERE'     => $where,
            'ORDER'     => $order,
            'LIMIT'     => $limit,
        ]) as $r) {
            $state = self::STATES[(string) $r['status']] ?? ['—', 'gray'];
            if ((string) $r['status'] === 'approved' && isset(self::INSTALL_STATES[(string) ($r['install_status'] ?? '')])) {
                $state = self::INSTALL_STATES[(string) $r['install_status']];
            }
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
                'ticket_url'  => (int) $r['tickets_id'] > 0 ? TicketView::url((int) $r['tickets_id']) : '',
                'ticket_no'   => (int) $r['tickets_id'] > 0 ? TicketNumbers::of((int) $r['tickets_id']) : 0,
                'computer'    => (string) ($r['computer_name'] ?? ''),
                'install_status'  => (string) ($r['install_status'] ?? ''),
                'computers_id'    => (int) ($r['computers_id'] ?? 0),
                'installed_raw'   => (string) ($r['installed_at'] ?? ''),
                'checks'      => json_decode((string) ($r['checks'] ?? ''), true) ?: ['ip' => false, 'vpn' => false],
                'vpn_user'    => (string) ($r['vpn_user'] ?? ''),
                'checks_ok'   => self::checksOk(json_decode((string) ($r['checks'] ?? ''), true) ?: []),
                'install_message' => (string) ($r['install_message'] ?? ''),
                'progress'    => self::progress($r),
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

    /**
     * Se o certificado esta instalado para a pessoa, pelo inventario do Ativa
     * Workspace (certinstalls: conta do perfil ou da maquina). Com o computador
     * de onde a pessoa acessa identificado (IP do agente), vale o desse computador.
     * Durante a instalacao nao mostra nada (o andamento ja aparece).
     *
     * @param list<int> $certIds
     * @param array<int, array<string, mixed>> $lastByCert ultimo pedido por certificado
     * @return array<int, array{label: string, tone: string, hint: string, busy: bool}>
     */
    public static function installStatus(int $userId, array $certIds, array $lastByCert, int $here = -1): array
    {
        global $DB;
        $out = [];
        if ($userId <= 0 || $certIds === []) {
            return $out;
        }
        if ($here < 0) {
            $v = self::verifyRequest($userId);
            $here = !empty($v['checks']['ip']) ? (int) $v['computers_id'] : 0;
        }
        // certId => [computers_id => nome]
        $mine = [];
        $onHere = [];
        if (Certificates::ensureTables() && $DB->tableExists(Certificates::INSTALLS)) {
            foreach ($DB->request([
                'SELECT'    => ['x.certificates_id', 'x.computers_id', 'x.account', 'x.users_id', 'pc.name AS computer'],
                'FROM'      => Certificates::INSTALLS . ' AS x',
                'LEFT JOIN' => ['glpi_computers AS pc' => ['ON' => ['pc' => 'id', 'x' => 'computers_id']]],
                'WHERE'     => ['x.certificates_id' => $certIds],
            ]) as $r) {
                $cid = (int) $r['certificates_id'];
                $pc = (int) $r['computers_id'];
                // Da pessoa: gravado no nome dela, ou no computador em que a VPN
                // e dela (login do Windows diferente do GLPI nao achava ninguem),
                // ou no repositorio da maquina (sem conta) do computador de agora.
                $hers = (int) $r['users_id'] === $userId
                    || self::vpnOwner($pc) === $userId
                    || ($here > 0 && $pc === $here && (string) $r['account'] === '');
                if (!$hers) {
                    continue;
                }
                if ($here > 0 && $pc === $here) {
                    $onHere[$cid] = true;
                }
                $mine[$cid][$pc] = (string) ($r['computer'] ?? '');
            }
        }
        foreach ($certIds as $cid) {
            $last = $lastByCert[$cid] ?? null;
            $st = $last !== null && $last['status'] === 'approved' ? (string) ($last['install_status'] ?? '') : '';
            if (in_array($st, ['queued', 'installing', 'waiting'], true)) {
                $out[$cid] = ['label' => '', 'tone' => '', 'hint' => '', 'busy' => true];
                continue;
            }
            // Acabou de instalar e o inventario ainda nao passou (a cada 5 min).
            $fresh = $st === 'installed' && $last['installed_raw'] !== '' && strtotime($last['installed_raw']) > time() - 30 * 60
                && ($here <= 0 || (int) $last['computers_id'] === $here);
            $where = array_values(array_filter($mine[$cid] ?? []));
            if ($fresh || ($here > 0 ? isset($onHere[$cid]) : $where !== [])) {
                $hint = $here > 0 ? 'Neste computador' : ($where !== [] ? 'Em ' . implode(', ', array_slice($where, 0, 2)) : '');
                $out[$cid] = ['label' => 'Instalado', 'tone' => 'green', 'hint' => $hint, 'busy' => false];
            } elseif ($here > 0 && $where !== []) {
                $out[$cid] = ['label' => 'Não instalado neste computador', 'tone' => 'gray', 'hint' => 'Instalado em ' . implode(', ', array_slice($where, 0, 2)), 'busy' => false];
            } else {
                $out[$cid] = ['label' => 'Não instalado', 'tone' => 'gray', 'hint' => '', 'busy' => false];
            }
        }
        return $out;
    }

    /** Pessoa da VPN do computador, guardada na requisicao. */
    private static function vpnOwner(int $computersId): int
    {
        static $cache = [];
        if ($computersId <= 0) {
            return 0;
        }
        return $cache[$computersId] ??= self::userByVpn($computersId);
    }

    public static function countPending(): int
    {
        return self::ensureTable() ? countElementsInTable(self::TABLE, ['status' => 'pending']) : 0;
    }

    /**
     * Permissao ja concedida: ultimo pedido aprovado pelo aprovador para este
     * usuario e certificado. Com ela o usuario so solicita a instalacao.
     *
     * @return array<string, mixed>|null
     */
    public static function grant(int $certId, int $userId): ?array
    {
        global $DB;
        if (!self::ensureTable() || $certId <= 0 || $userId <= 0) {
            return null;
        }
        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['certificates_id' => $certId, 'users_id' => $userId, 'status' => 'approved', 'decided_by' => ['>', 0]],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();
        return $row ?: null;
    }

    /**
     * Certificados que o usuario ja tem permissao de instalar.
     *
     * @return array<int, true>
     */
    public static function grantedCerts(int $userId): array
    {
        global $DB;
        $out = [];
        if (!self::ensureTable() || $userId <= 0) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT'   => 'certificates_id',
            'DISTINCT' => true,
            'FROM'     => self::TABLE,
            'WHERE'    => ['users_id' => $userId, 'status' => 'approved', 'decided_by' => ['>', 0]],
        ]) as $r) {
            $out[(int) $r['certificates_id']] = true;
        }
        return $out;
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
        // Toda instalacao (inclusive de novo) passa pela aprovacao do gestor.
        $approver = Certificates::approverId();
        if ($approver <= 0) {
            throw new \InvalidArgumentException('Nenhum aprovador de certificados configurado. Fale com o T.I.');
        }
        // Maquina de quem pede: IP do agente e usuario da VPN tem de bater (instalacao automatica).
        $v = self::verifyRequest($userId);
        $DB->insert(self::TABLE, [
            'certificates_id' => $certId,
            'users_id'        => $userId,
            'computers_id'    => $v['computers_id'],
            'windows_user'    => mb_substr($v['windows_user'], 0, 190),
            'vpn_user'        => mb_substr($v['vpn_user'], 0, 190),
            'request_ip'      => mb_substr($v['ip'], 0, 45),
            'checks'          => (string) json_encode($v['checks']),
            'comment'         => mb_substr(trim($comment), 0, 2000),
            'status'          => 'pending',
            'date_creation'   => date('Y-m-d H:i:s'),
        ]);
        $cert = new Certificate();
        if ($cert->getFromDB($certId)) {
            self::mailApprover($cert, $approver, $userId, trim($comment));
        }
        $msg = 'Pedido enviado para ' . TaskApproval::userName($approver) . '.';
        if (!self::checksOk($v['checks'])) {
            $msg .= ' Não consegui confirmar que este computador é seu (' . self::checksText($v['checks']) . '); se aprovado, o T.I. instala.';
        }
        return $msg;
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
        // Na aprovacao confere a VPN de novo (pode ter conectado depois do pedido).
        $checks = json_decode((string) ($row['checks'] ?? ''), true) ?: [];
        if ($approve && !empty($checks['ip']) && (int) $row['computers_id'] > 0) {
            $id = self::checkIdentity((int) $row['computers_id'], (int) $row['users_id']);
            $checks['vpn'] = $id['vpn'];
            $row['checks'] = (string) json_encode($checks);
            $row['vpn_user'] = $id['vpn_user'] ?: (string) $row['vpn_user'];
            $DB->update(self::TABLE, ['checks' => $row['checks'], 'vpn_user' => mb_substr($row['vpn_user'], 0, 190)], ['id' => $requestId]);
        }
        $DB->update(self::TABLE, [
            'status'           => $approve ? 'approved' : 'refused',
            'decided_by'       => $me,
            'decided_at'       => date('Y-m-d H:i:s'),
            'decision_comment' => mb_substr($comment, 0, 2000),
        ], ['id' => $requestId]);
        $who = TaskApproval::userName((int) $row['users_id']);
        $auto = $approve && self::startInstall($row, $cert, $me, $comment, null);
        self::mailRequester($cert, (int) $row['users_id'], $approve, $comment, $me, $auto);
        if (!$approve) {
            return 'Pedido de ' . $who . ' reprovado.';
        }
        return $auto ? 'Aprovado: o certificado vai ser instalado sozinho na máquina de ' . $who . '.' : 'Aprovado: o T.I. vai instalar para ' . $who . '.';
    }

    /**
     * Pedido aprovado: instala sozinho (chamado do Jarbas) ou abre chamado
     * para o T.I. Sem $grant o requerente e o gestor que aprovou agora; com
     * $grant (permissao anterior) e o proprio usuario.
     */
    private static function startInstall(array $row, Certificate $cert, int $by, string $comment, ?array $grant): bool
    {
        global $DB;
        $approverId = $grant !== null ? (int) $grant['decided_by'] : $by;
        $requester = $grant !== null ? (int) $row['users_id'] : $approverId;
        $row['decision_comment'] = $comment;
        $auto = self::queueInstall($row, $cert, $by);
        if (!$auto) {
            // Sem como instalar sozinho: chamado para o T.I.
            $checks = json_decode((string) ($row['checks'] ?? ''), true) ?: [];
            $why = !self::checksOk($checks)
                ? 'Não foi possível confirmar a máquina de quem pediu (' . self::checksText($checks) . ').'
                : 'Certificado sem o arquivo .pfx/senha no cadastro.';
            $DB->update(self::TABLE, [
                'install_status'  => 'manual',
                'install_message' => $why,
                'tickets_id'      => self::openTicket($cert, (int) $row['users_id'], (string) $row['comment'], $comment, $why, $approverId, $requester, $grant),
            ], ['id' => (int) $row['id']]);
        } else {
            // Instalacao automatica: o Jarbas (robo) abre o chamado e fecha quando instalar.
            $DB->update(self::TABLE, ['tickets_id' => self::openJarbasTicket($cert, $row, $approverId, $requester, $grant)], ['id' => (int) $row['id']]);
        }
        return $auto;
    }

    /** Enfileira a instalacao automatica (Ativa Workspace). False = nao da para automatizar. */
    private static function queueInstall(array $row, Certificate $cert, int $me): bool
    {
        global $DB;
        $computerId = (int) $row['computers_id'];
        $checks = json_decode((string) ($row['checks'] ?? ''), true) ?: [];
        if ($computerId <= 0 || !self::checksOk($checks) || !class_exists(\GlpiPlugin\Ativaworkspace\MachineAction::class)) {
            return false;
        }
        $file = CertRegistry::file((int) $row['certificates_id']);
        if ($file === null || !preg_match('/\.(pfx|p12)$/i', $file['name'])) {
            return false;
        }
        $user = new \User();
        $hints = [(string) $row['windows_user'], (string) $row['vpn_user']];
        if ($user->getFromDB((int) $row['users_id'])) {
            $hints[] = (string) $user->fields['name'];
            $hints[] = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
        }
        $actionId = \GlpiPlugin\Ativaworkspace\MachineAction::queueCertificate(
            $computerId,
            (int) $row['id'],
            self::splitName((string) ($cert->fields['name'] ?? ''))[0] . ' para ' . TaskApproval::userName((int) $row['users_id']),
            array_values(array_unique(array_filter($hints))),
            $me
        );
        if ($actionId <= 0) {
            return false;
        }
        $DB->update(self::TABLE, ['install_status' => 'queued', 'install_message' => ''], ['id' => (int) $row['id']]);
        return true;
    }

    /**
     * Pfx + senha para o agente, so se o pedido esta aprovado, na fila e e
     * desta maquina. Nunca vai para log.
     *
     * @return array{pfx: string, password: string}|null
     */
    public static function installPayload(int $requestId, int $computersId): ?array
    {
        global $DB;
        $row = self::ensureTable() ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $requestId], 'LIMIT' => 1])->current() : null;
        if (!$row || $row['status'] !== 'approved' || (int) $row['computers_id'] !== $computersId
            || !in_array((string) $row['install_status'], ['queued', 'waiting', 'installing'], true)) {
            return null;
        }
        // Confere de novo na hora: a VPN da maquina ainda e de quem pediu.
        $id = self::checkIdentity($computersId, (int) $row['users_id']);
        if (!$id['vpn']) {
            Toolbox::logInFile('ativacentral', sprintf("Certificado do pedido %d nao entregue: maquina %d com VPN '%s' e Windows '%s'\n", $requestId, $computersId, $id['vpn_user'], $id['windows_user']));
            return null;
        }
        $file = CertRegistry::file((int) $row['certificates_id']);
        if ($file === null) {
            return null;
        }
        // Agente pegou: aparece "Instalando agora" na tela.
        $DB->update(self::TABLE, ['install_status' => 'installing', 'picked_at' => date('Y-m-d H:i:s'), 'last_try_at' => date('Y-m-d H:i:s')], ['id' => $requestId]);
        return ['vpn_user' => $id['vpn_user'], 'pfx' => base64_encode($file['content']), 'password' => CertRegistry::password((int) $row['certificates_id'])];
    }

    /** Resultado vindo do agente: installed / waiting / failed. */
    public static function onInstall(int $requestId, string $state, string $message): void
    {
        global $DB;
        $row = self::ensureTable() ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $requestId], 'LIMIT' => 1])->current() : null;
        if (!$row || $row['status'] !== 'approved') {
            return;
        }
        $message = trim((string) preg_replace('/^AGUARDANDO:\s*/', '', $message));
        $fields = ['install_status' => $state, 'install_message' => mb_substr($message, 0, 255), 'last_try_at' => date('Y-m-d H:i:s')];
        if ($state === 'installed') {
            $fields['installed_at'] = date('Y-m-d H:i:s');
        }
        $cert = new Certificate();
        $cert->getFromDB((int) $row['certificates_id']);
        $ticketId = (int) $row['tickets_id'];
        if ($state === 'failed' && $ticketId === 0) {
            $grant = (int) ($row['granted_from'] ?? 0) > 0 ? $row : null;
            $fields['tickets_id'] = self::openTicket($cert, (int) $row['users_id'], (string) $row['comment'], (string) $row['decision_comment'], 'A instalação automática falhou: ' . $message, (int) $row['decided_by'], $grant !== null ? (int) $row['users_id'] : 0, $grant);
        }
        $DB->update(self::TABLE, $fields, ['id' => $requestId]);
        $who = TaskApproval::userName((int) $row['users_id']);
        $pc = self::computerName((int) $row['computers_id']);
        if ($state === 'installed') {
            self::mailInstalled($cert, (int) $row['users_id']);
            // O Jarbas fecha o chamado dele.
            self::jarbasClose($ticketId, 'Certificado instalado com sucesso para ' . $who . ($pc !== '' ? ' na máquina ' . $pc : '') . '. Chamado fechado automaticamente.');
        } elseif ($state === 'failed' && $ticketId > 0) {
            // Falhou: o chamado do Jarbas fica aberto para o T.I. instalar.
            self::jarbasFollowup($ticketId, 'A instalação automática falhou: ' . $message . ' O T.I. precisa instalar o certificado manualmente na máquina' . ($pc !== '' ? ' ' . $pc : '') . '.');
        }
    }

    /**
     * Nomes de quem pede, normalizados: login, parte do e-mail, nome e sobrenome.
     *
     * @return list<string>
     */
    public static function userNames(\User $user): array
    {
        $first = (string) $user->fields['firstname'];
        $last = (string) $user->fields['realname'];
        $names = [
            self::norm((string) $user->fields['name']),
            self::norm(trim($first . ' ' . $last)),
            self::norm(trim($last . ' ' . $first)),
        ];
        // Nome com sobrenome do meio: "Kayky Silva Nascimento" -> kaykysilva, kaykynascimento.
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($first . ' ' . $last)) ?: []));
        if (count($tokens) > 1) {
            for ($i = 1; $i < count($tokens); $i++) {
                $names[] = self::norm($tokens[0] . ' ' . $tokens[$i]);
            }
        }
        $email = (string) UserEmail::getDefaultForUser((int) $user->getID());
        if ($email !== '') {
            $names[] = self::norm($email);
        }
        return array_values(array_unique(array_filter($names)));
    }

    /** Usuario do perfil da VPN ("SIMP-ATI-VPN-01-UDP4-1195-atv.diego.pessoa" -> "diegopessoa"). */
    public static function vpnUser(string $profile): string
    {
        $profile = trim(basename(str_replace('\\', '/', $profile)));
        $profile = (string) preg_replace('/\.(ovpn|conf)$/i', '', $profile);
        if (preg_match('/-(?:udp|tcp)\d?6?-\d{1,5}-(.+)$/i', $profile, $m) === 1) {
            $user = $m[1];
        } else {
            $pos = strrpos($profile, '-');
            $user = $pos === false ? $profile : substr($profile, $pos + 1);
        }
        // Prefixo da empresa antes do nome ("atv.diego.pessoa" -> "diego.pessoa").
        $tokens = array_values(array_filter(preg_split('/[^a-z]+/', (string) preg_replace('/\d+/', '', mb_strtolower($user))) ?: [], 'strlen'));
        while (count($tokens) > 1 && in_array($tokens[0], ['atv', 'ativa', 'vpn', 'usr', 'user'], true)) {
            array_shift($tokens);
        }
        return self::norm(implode('', $tokens));
    }

    /**
     * Situacao atual da maquina: perfil(s) da VPN (agente agora ou o ultimo do
     * Ativa Rede) e conta do Windows logada (Guardian, ultima hora).
     *
     * @return array{vpn: list<string>, windows: string, seen_ip: string}
     */
    public static function machineState(int $computersId): array
    {
        global $DB;
        $out = ['vpn' => [], 'windows' => '', 'seen_ip' => ''];
        $inv = 'glpi_plugin_ativaworkspace_inventory';
        if ($DB->tableExists($inv)) {
            $row = $DB->request(['SELECT' => ['data'], 'FROM' => $inv, 'WHERE' => ['computers_id' => $computersId], 'ORDER' => 'reported_at DESC', 'LIMIT' => 1])->current();
            $net = $row ? (json_decode((string) $row['data'], true)['network'] ?? []) : [];
            $out['seen_ip'] = (string) ($net['server_seen_ip'] ?? '');
            foreach (explode(',', (string) ($net['vpn']['profile'] ?? '')) as $p) {
                if (trim($p) !== '') {
                    $out['vpn'][] = trim($p);
                }
            }
        }
        $rede = 'glpi_plugin_ativarede_machines';
        if ($out['vpn'] === [] && $DB->tableExists($rede) && $DB->fieldExists($rede, 'vpn_profile')) {
            // Pelo computador e, se o Ativa Rede nao o ligou, pelo nome da maquina.
            $pc = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_computers', 'WHERE' => ['id' => $computersId], 'LIMIT' => 1])->current();
            $host = $pc ? mb_strtolower(explode('.', trim((string) $pc['name']))[0]) : '';
            $where = $host !== '' ? ['OR' => [['computers_id' => $computersId], ['hostname' => $host], ['hostname' => ['LIKE', $host . '.%']]]] : ['computers_id' => $computersId];
            $row = $DB->request(['SELECT' => ['vpn_profile'], 'FROM' => $rede, 'WHERE' => $where + ['NOT' => ['vpn_profile' => '']], 'ORDER' => 'last_report DESC', 'LIMIT' => 1])->current();
            if ($row && trim((string) $row['vpn_profile']) !== '') {
                $out['vpn'][] = trim((string) $row['vpn_profile']);
            }
        }
        $guardian = 'glpi_plugin_ativaguardian_machines';
        if ($DB->tableExists($guardian) && $DB->fieldExists($guardian, 'computers_id')) {
            $row = $DB->request(['SELECT' => ['username'], 'FROM' => $guardian, 'WHERE' => [
                'computers_id' => $computersId, 'last_contact' => ['>', date('Y-m-d H:i:s', strtotime('-1 hour'))],
            ], 'ORDER' => 'last_contact DESC', 'LIMIT' => 1])->current();
            $out['windows'] = $row ? (string) $row['username'] : '';
        }
        return $out;
    }

    /**
     * Usuario do GLPI pelo perfil da VPN da maquina (agente ou Ativa Rede).
     * So devolve quando uma unica pessoa bate com o nome da VPN; senao 0.
     */
    public static function userByVpn(int $computersId): int
    {
        global $DB;
        if ($computersId <= 0) {
            return 0;
        }
        $vpns = [];
        foreach (self::machineState($computersId)['vpn'] as $profile) {
            $v = self::vpnUser($profile);
            if ($v !== '') {
                $vpns[$v] = true;
            }
        }
        if ($vpns === []) {
            return 0;
        }
        $found = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'firstname', 'realname'],
            'FROM'   => 'glpi_users',
            'WHERE'  => ['is_active' => 1, 'is_deleted' => 0],
        ]) as $u) {
            $first = (string) $u['firstname'];
            $last = (string) $u['realname'];
            $names = [
                self::norm((string) preg_replace('/@.*$/', '', (string) $u['name'])),
                self::norm(trim($first . ' ' . $last)),
                self::norm(trim($last . ' ' . $first)),
            ];
            $tokens = array_values(array_filter(preg_split('/\s+/u', trim($first . ' ' . $last)) ?: []));
            for ($i = 1; $i < count($tokens); $i++) {
                $names[] = self::norm($tokens[0] . ' ' . $tokens[$i]);
            }
            foreach ($names as $n) {
                if ($n !== '' && isset($vpns[$n])) {
                    $found[(int) $u['id']] = true;
                    break;
                }
            }
        }
        return count($found) === 1 ? (int) array_key_first($found) : 0;
    }

    /**
     * Confere a maquina contra quem pediu: VPN e conta do Windows tem de ser da
     * mesma pessoa. Devolve o que bateu e o que nao bateu.
     *
     * @return array{vpn: bool, windows: bool, vpn_user: string, windows_user: string}
     */
    public static function checkIdentity(int $computersId, int $userId): array
    {
        $user = new \User();
        $out = ['vpn' => false, 'windows' => false, 'vpn_user' => '', 'windows_user' => ''];
        if ($computersId <= 0 || !$user->getFromDB($userId)) {
            return $out;
        }
        $names = self::userNames($user);
        $state = self::machineState($computersId);
        foreach ($state['vpn'] as $profile) {
            $vpn = self::vpnUser($profile);
            $out['vpn_user'] = $out['vpn_user'] ?: $vpn;
            if ($vpn !== '' && in_array($vpn, $names, true)) {
                $out['vpn'] = true;
                $out['vpn_user'] = $vpn;
                break;
            }
        }
        $out['windows_user'] = $state['windows'];
        $out['windows'] = $state['windows'] !== '' && in_array(self::norm($state['windows']), $names, true);
        return $out;
    }

    /**
     * Verificacao do pedido (todas obrigatorias para instalar sozinho):
     * 1) IP do navegador igual ao IP com que o agente fala com o servidor, de
     *    uma maquina so; 2) usuario da VPN dessa maquina e quem pede;
     * 3) conta do Windows logada nela e quem pede.
     *
     * @return array{computers_id: int, ip: string, checks: array<string, bool>, vpn_user: string, windows_user: string}
     */
    public static function verifyRequest(int $userId): array
    {
        global $DB;
        $ip = self::browserIp();
        $out = ['computers_id' => 0, 'ip' => $ip, 'checks' => ['ip' => false, 'vpn' => false, 'windows' => false], 'vpn_user' => '', 'windows_user' => ''];
        $inv = 'glpi_plugin_ativaworkspace_inventory';
        if ($ip === '' || !$DB->tableExists($inv)) {
            return $out;
        }
        $hits = [];
        foreach ($DB->request(['SELECT' => ['computers_id', 'data'], 'FROM' => $inv, 'WHERE' => [
            'computers_id' => ['>', 0], 'reported_at' => ['>', date('Y-m-d H:i:s', strtotime('-1 day'))],
        ]]) as $r) {
            $seen = (string) (json_decode((string) $r['data'], true)['network']['server_seen_ip'] ?? '');
            if ($seen !== '' && $seen === $ip) {
                $hits[(int) $r['computers_id']] = true;
            }
        }
        // IP compartilhado (NAT, varias maquinas): nao da para saber qual e.
        if (count($hits) !== 1) {
            return $out;
        }
        $out['computers_id'] = (int) array_key_first($hits);
        $out['checks']['ip'] = true;
        $id = self::checkIdentity($out['computers_id'], $userId);
        $out['checks']['vpn'] = $id['vpn'];
        $out['checks']['windows'] = $id['windows'];
        $out['vpn_user'] = $id['vpn_user'];
        $out['windows_user'] = $id['windows_user'];
        return $out;
    }

    public static function checksOk(array $checks): bool
    {
        // Conta do Windows nao entra: nem sempre tem o nome da pessoa (so ajuda a achar a sessao).
        return !empty($checks['ip']) && !empty($checks['vpn']);
    }

    /** Ultimo contato do agente com o servidor (inventario a cada 5 min, Guardian a cada minuto). */
    private static function agentSeen(int $computersId): ?int
    {
        global $DB;
        static $cache = [];
        if ($computersId <= 0) {
            return null;
        }
        if (array_key_exists($computersId, $cache)) {
            return $cache[$computersId];
        }
        $seen = null;
        foreach ([['glpi_plugin_ativaworkspace_inventory', 'reported_at'], ['glpi_plugin_ativaguardian_machines', 'last_contact']] as [$table, $col]) {
            if ($DB->tableExists($table) && $DB->fieldExists($table, 'computers_id')) {
                $row = $DB->request(['SELECT' => [$col], 'FROM' => $table, 'WHERE' => ['computers_id' => $computersId], 'ORDER' => $col . ' DESC', 'LIMIT' => 1])->current();
                $t = $row && $row[$col] ? strtotime((string) $row[$col]) : false;
                if ($t !== false && ($seen === null || $t > $seen)) {
                    $seen = $t;
                }
            }
        }
        return $cache[$computersId] = $seen;
    }

    /**
     * Andamento da instalacao automatica: etapas com horario e uma frase do
     * que acontece agora e quando deve terminar. Null fora da instalacao automatica.
     *
     * @return array{steps: list<array{label: string, time: string, state: string}>, hint: string, tone: string, live: bool}|null
     */
    private static function progress(array $r): ?array
    {
        $st = (string) ($r['install_status'] ?? '');
        if ((string) $r['status'] !== 'approved' || !in_array($st, ['queued', 'installing', 'waiting', 'installed', 'failed'], true)) {
            return null;
        }
        $fmt = static fn ($v): string => $v ? date('d/m H:i', strtotime((string) $v)) : '';
        $order = ['queued' => 1, 'waiting' => 2, 'installing' => 2, 'failed' => 2, 'installed' => 3];
        $pos = $order[$st];
        $steps = [
            ['label' => 'Aprovado', 'time' => $fmt($r['decided_at']), 'state' => 'done'],
            // Instalando, instalado ou falhou: o agente ja recebeu (pedidos antigos nao tem picked_at).
            ['label' => 'Agente recebeu', 'time' => $fmt($r['picked_at'] ?? ($st === 'installed' ? $r['installed_at'] : null)),
                'state' => in_array($st, ['installing', 'installed', 'failed'], true) ? 'done' : 'current'],
            ['label' => $st === 'failed' ? 'Falhou' : 'Instalado', 'time' => $fmt($r['installed_at'] ?? null), 'state' => $st === 'installed' ? 'done' : ($st === 'failed' ? 'error' : ($st === 'installing' ? 'current' : 'todo'))],
        ];
        $seen = self::agentSeen((int) $r['computers_id']);
        $online = $seen !== null && $seen > time() - 15 * 60;
        $msg = (string) ($r['install_message'] ?? '');
        switch ($st) {
            case 'queued':
                if (!$online) {
                    $hint = 'A máquina está sem contato' . ($seen ? ' desde ' . date('d/m H:i', $seen) : '') . '. Instala sozinho assim que ela for ligada e conectar.';
                    $tone = 'orange';
                } else {
                    // O agente confere a fila a cada ~5 min (junto com o inventario).
                    // O Guardian (a cada minuto) avisa o Workspace que ha certificado na fila.
                    $hint = 'Deve começar em 1 a 2 minutos.';
                    $tone = 'blue';
                }
                break;
            case 'installing':
                $hint = 'Instalando agora na máquina; leva menos de 1 minuto.';
                $tone = 'blue';
                break;
            case 'waiting':
                $hint = ($msg !== '' ? ucfirst($msg) . '. ' : '') . 'Tenta de novo a cada 5 minutos' . (!empty($r['last_try_at']) ? ' (última tentativa ' . $fmt($r['last_try_at']) . ')' : '') . '.';
                $tone = 'orange';
                break;
            case 'installed':
                $hint = $msg !== '' ? $msg : 'Instalado.';
                $tone = 'green';
                break;
            default:
                $hint = ($msg !== '' ? $msg . ' ' : '') . 'O T.I. vai instalar pelo chamado.';
                $tone = 'red';
        }
        return ['steps' => $steps, 'hint' => $hint, 'tone' => $tone, 'live' => in_array($st, ['queued', 'installing', 'waiting'], true), 'online' => $online,
            'seen' => $seen ? date('d/m H:i', $seen) : ''];
    }

    /** "IP ✓, VPN ✗, Windows ✗" para mensagens. */
    public static function checksText(array $checks): string
    {
        $parts = [];
        foreach (['ip' => 'IP do agente', 'vpn' => 'usuário da VPN'] as $k => $label) {
            $parts[] = $label . (!empty($checks[$k]) ? ' ok' : ' não confere');
        }
        return implode(', ', $parts);
    }

    private static function browserIp(): string
    {
        if (class_exists(\GlpiPlugin\Ativawallpaper\ClientIp::class)) {
            return (string) \GlpiPlugin\Ativawallpaper\ClientIp::of(\Symfony\Component\HttpFoundation\Request::createFromGlobals());
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /** "AzureAD\Diego.Pessoa", "diego.pessoa@x", "Diego Pessoa" -> "diegopessoa". */
    private static function norm(string $text): string
    {
        if (str_contains($text, '\\')) {
            $text = substr($text, strrpos($text, '\\') + 1);
        }
        $text = explode('@', $text)[0];
        $text = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));
    }

    /** Chamado de Servico para o T.I. instalar o certificado aprovado. */
    /**
     * Chamado para o T.I. instalar a mao: aberto em nome do gestor que aprovou,
     * ja com a aprovacao dele registrada no chamado.
     */
    private static function openTicket(Certificate $cert, int $userId, string $reason, string $note, string $why = '', int $approverId = 0, int $requester = 0, ?array $grant = null): int
    {
        $name = (string) ($cert->fields['name'] ?? 'certificado');
        $approverId = $approverId > 0 ? $approverId : (int) Session::getLoginUserID();
        $requester = $requester > 0 ? $requester : $approverId;
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $content = '<p>Instalar o certificado digital <b>' . $e(self::nameWithBranch($name)) . '</b> na máquina de <b>' . $e(TaskApproval::userName($userId)) . '</b>.</p>'
            . ($grant !== null
                ? '<p>' . $e(TaskApproval::userName($userId)) . ' já tem permissão: ' . $e(self::grantText($grant)) . '</p>'
                : '<p>Aprovado por ' . $e(TaskApproval::userName($approverId)) . ' em ' . date('d/m/Y H:i') . '.</p>')
            . ($reason !== '' ? '<p>Motivo do pedido: ' . $e($reason) . '</p>' : '')
            . ($note !== '' ? '<p>Observação do aprovador: ' . $e($note) . '</p>' : '')
            . ($why !== '' ? '<p><b>Por que não foi instalado sozinho:</b> ' . $e($why) . '</p>' : '');
        try {
            $ticket = new Ticket();
            $id = (int) $ticket->add([
                'name'                => 'Instalar certificado digital: ' . mb_substr(self::nameWithBranch($name), 0, 220),
                'content'             => $content,
                'type'                => Ticket::DEMAND_TYPE,
                'entities_id'         => (int) ($cert->fields['entities_id'] ?? 0),
                'itilcategories_id'   => self::ticketCategory(),
                '_users_id_requester' => $requester > 0 ? $requester : $userId,
                'users_id_recipient'  => $requester > 0 ? $requester : $userId,
            ]);
            if ($id > 0) {
                Statuses::saveKind($id, 'service');
                self::addApproval($id, $approverId, $grant !== null ? self::grantText($grant) : $note);
            }
            return max(0, $id);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Chamado do certificado: ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    /** "aprovado por Roberto Chieco em 10/11/2026 (chamado #123)." */
    private static function grantText(array $grant): string
    {
        global $DB;
        $first = (int) ($grant['granted_from'] ?? 0) > 0 ? (int) $grant['granted_from'] : (int) $grant['id'];
        $orig = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $first], 'LIMIT' => 1])->current() ?: $grant;
        $date = (string) ($orig['decided_at'] ?? '');
        return 'aprovado por ' . TaskApproval::userName((int) $orig['decided_by'])
            . ($date !== '' ? ' em ' . date('d/m/Y', strtotime($date)) : '')
            . ((int) ($orig['tickets_id'] ?? 0) > 0 ? ' (chamado ' . TicketNumbers::label((int) $orig['tickets_id']) . ')' : '') . '.';
    }

    /**
     * Aprovacao do gestor ja feita, registrada no chamado (card de aprovacao e
     * linha do tempo). Se quem esta logado nao e o aprovador (permissao
     * anterior reaproveitada), grava a resposta direto: o GLPI so deixa o
     * proprio aprovador responder.
     */
    private static function addApproval(int $ticketId, int $approverId, string $note): void
    {
        global $DB;
        if ($approverId <= 0 || $ticketId <= 0) {
            return;
        }
        $me = (int) Session::getLoginUserID();
        try {
            $validation = new \TicketValidation();
            $vid = (int) $validation->add([
                'tickets_id'         => $ticketId,
                'itemtype_target'    => \User::class,
                'items_id_target'    => $approverId,
                'comment_submission' => 'Instalação de certificado digital pedida pelo Self-Service.',
                '_disablenotif'      => true,
            ]);
            if ($vid > 0 && $me !== $approverId) {
                $now = date('Y-m-d H:i:s');
                $DB->update('glpi_ticketvalidations', [
                    'status'             => \CommonITILValidation::ACCEPTED,
                    'users_id_validate'  => $approverId,
                    'comment_validation' => ucfirst($note),
                    'validation_date'    => $now,
                ], ['id' => $vid]);
                $DB->update('glpi_tickets', ['global_validation' => \CommonITILValidation::ACCEPTED], ['id' => $ticketId]);
            } elseif ($vid > 0) {
                $validation->update([
                    'id'                 => $vid,
                    'status'             => \CommonITILValidation::ACCEPTED,
                    'comment_validation' => $note !== '' ? $note : 'Aprovado.',
                    '_disablenotif'      => true,
                ]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Aprovacao no chamado do certificado: ' . $e->getMessage() . "\n");
        }
    }

    /** Usuario robo "Jarbas" (cria na primeira vez; nao entra no GLPI, nao tem senha nem perfil). */
    /** Categoria dos chamados de instalacao: Administrativo › Solicitar certificado. */
    public static function ticketCategory(): int
    {
        return TicketCategories::idOf('Administrativo', 'Solicitar certificado');
    }

    public static function jarbasId(): int
    {
        global $DB;
        $id = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        if ($id > 0 && countElementsInTable('glpi_users', ['id' => $id, 'is_deleted' => 0]) > 0) {
            self::jarbasProfile($id);
            self::jarbasName($id);
            return $id;
        }
        $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['name' => 'jarbas', 'is_deleted' => 0], 'LIMIT' => 1])->current();
        if ($row) {
            $id = (int) $row['id'];
            self::jarbasName($id);
        } else {
            $DB->insert('glpi_users', [
                'name'          => 'jarbas',
                'firstname'     => '',
                'realname'      => 'Jarbas',
                'is_active'     => 1,
                'authtype'      => 1,
                'comment'       => 'Robô da Ativa Central: abre e fecha chamados automáticos (ex.: instalação de certificado).',
                'date_creation' => date('Y-m-d H:i:s'),
                'date_mod'      => date('Y-m-d H:i:s'),
            ]);
            $id = (int) $DB->insertId();
        }
        self::jarbasProfile($id);
        \Config::setConfigurationValues('plugin:ativacentral', ['jarbas_user' => $id]);
        return $id;
    }

    /** Nome "Jarbas" no sobrenome: sem ele o GLPI mostra o login ("jarbas"). */
    private static function jarbasName(int $userId): void
    {
        global $DB;
        $DB->update('glpi_users', ['realname' => 'Jarbas', 'firstname' => ''], ['id' => $userId, 'NOT' => ['realname' => 'Jarbas']]);
    }

    /**
     * Jarbas como atendente: perfil de tecnico (o primeiro com direito de
     * atender chamados) na entidade raiz. Sem senha, ele nunca entra no GLPI.
     */
    private static function jarbasProfile(int $userId): void
    {
        global $DB;
        if ($userId <= 0 || countElementsInTable('glpi_profiles_users', ['users_id' => $userId]) > 0) {
            return;
        }
        $profile = null;
        foreach ($DB->request([
            'SELECT'     => ['p.id', 'p.name'],
            'FROM'       => 'glpi_profiles AS p',
            'INNER JOIN' => ['glpi_profilerights AS pr' => ['ON' => ['pr' => 'profiles_id', 'p' => 'id']]],
            'WHERE'      => ['p.interface' => 'central', 'pr.name' => 'ticket', new \Glpi\DBAL\QueryExpression('(' . $DB->quoteName('pr.rights') . ' & ' . Ticket::OWN . ') > 0')],
            'ORDER'      => ['p.id'],
        ]) as $p) {
            // Prefere o perfil de tecnico; evita dar Super-Admin ao robo.
            if (preg_match('/tech|t[eé]cnic|atend/i', (string) $p['name'])) {
                $profile = (int) $p['id'];
                break;
            }
            if ($profile === null && !preg_match('/super|admin/i', (string) $p['name'])) {
                $profile = (int) $p['id'];
            }
        }
        if ($profile !== null) {
            $DB->insert('glpi_profiles_users', ['users_id' => $userId, 'profiles_id' => $profile, 'entities_id' => 0, 'is_recursive' => 1, 'is_dynamic' => 0]);
        }
    }

    private static function computerName(int $computersId): string
    {
        global $DB;
        if ($computersId <= 0) {
            return '';
        }
        $row = $DB->request(['SELECT' => 'name', 'FROM' => 'glpi_computers', 'WHERE' => ['id' => $computersId], 'LIMIT' => 1])->current();
        return $row ? (string) $row['name'] : '';
    }

    /** Chamado aberto pelo Jarbas quando a instalacao automatica e enfileirada. */
    private static function openJarbasTicket(Certificate $cert, array $row, int $approverId, int $requester = 0, ?array $grant = null): int
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $name = (string) ($cert->fields['name'] ?? 'certificado');
        $who = TaskApproval::userName((int) $row['users_id']);
        $pc = self::computerName((int) $row['computers_id']);
        $jarbas = self::jarbasId();
        $requester = $requester > 0 ? $requester : $approverId;
        $content = ($grant !== null
                ? '<p><b>' . $e($who) . '</b> solicitou a instalação do certificado digital <b>' . $e(self::nameWithBranch($name)) . '</b>'
                    . ($pc !== '' ? ' na máquina <b>' . $e($pc) . '</b>' : '') . ' em ' . date('d/m/Y H:i') . '.</p>'
                    . '<p>Já tem permissão: ' . $e(self::grantText($grant)) . '</p>'
                : '<p><b>' . $e(TaskApproval::userName($approverId)) . '</b> aprovou o certificado digital <b>' . $e(self::nameWithBranch($name)) . '</b> para <b>' . $e($who) . '</b>'
                    . ($pc !== '' ? ' na máquina <b>' . $e($pc) . '</b>' : '') . ' em ' . date('d/m/Y H:i') . '.</p>')
            . ((string) $row['comment'] !== '' ? '<p>Motivo do pedido: ' . $e((string) $row['comment']) . '</p>' : '')
            . '<p>O Ativa Workspace vai instalar sozinho. Este chamado é fechado automaticamente quando o certificado for instalado.</p>';
        try {
            $ticket = new Ticket();
            $id = (int) $ticket->add([
                'name'                => 'Instalar certificado digital: ' . mb_substr(self::nameWithBranch($name), 0, 220),
                'content'             => $content,
                'type'                => Ticket::DEMAND_TYPE,
                'entities_id'         => (int) ($cert->fields['entities_id'] ?? 0),
                'itilcategories_id'   => self::ticketCategory(),
                // requerente: o gestor que aprovou; com permissao anterior, quem pediu
                '_users_id_requester' => $requester > 0 ? $requester : $jarbas,
                'users_id_recipient'  => $jarbas,
            ]);
            if ($id > 0) {
                Statuses::saveKind($id, 'service');
                // Aprovacao antes: o GLPI mexe no status ao registrar; o Jarbas deixa "Em atendimento".
                self::addApproval($id, $approverId, $grant !== null ? self::grantText($grant) : (string) ($row['decision_comment'] ?? ''));
                self::jarbasOwns($id, $jarbas);
            }
            return max(0, $id);
        } catch (\Throwable $ex) {
            Toolbox::logInFile('ativacentral', 'Chamado do Jarbas: ' . $ex->getMessage() . "\n");
            return 0;
        }
    }

    /**
     * O chamado e todo do Jarbas: quem abriu (a mensagem aparece em nome dele,
     * nao do gestor logado) e o atendente; fica "Em atendimento".
     */
    public static function jarbasOwns(int $ticketId, int $jarbas): void
    {
        global $DB;
        $DB->update('glpi_tickets', ['users_id_recipient' => $jarbas, 'status' => Ticket::ASSIGNED], ['id' => $ticketId]);
        $assign = \CommonITILActor::ASSIGN;
        if (countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $jarbas, 'type' => $assign]) === 0) {
            $DB->insert('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $jarbas, 'type' => $assign, 'use_notification' => 0]);
        }
    }

    public static function jarbasFollowup(int $ticketId, string $text): void
    {
        if ($ticketId <= 0) {
            return;
        }
        try {
            (new \ITILFollowup())->add([
                'itemtype'   => Ticket::class,
                'items_id'   => $ticketId,
                'users_id'   => self::jarbasId(),
                // Marca de atendente: aberto pelo Self-Service o gancho do painel marcaria como do solicitante
                // Em <p> para o e-mail tratar como HTML (texto puro seria escapado e mostraria a marca)
                'content'    => self::jarbasHtml($text) . "\n<!-- ATENDENTE_REPLY -->",
                'is_private' => 0,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Acompanhamento do Jarbas: ' . $e->getMessage() . "\n");
        }
    }

    /** Texto do Jarbas em HTML: paragrafo, sem escapar aspas (evita &quot; no e-mail). */
    public static function jarbasHtml(string $text): string
    {
        return '<p>' . nl2br(htmlspecialchars(trim($text), ENT_NOQUOTES, 'UTF-8'), false) . '</p>';
    }

    /** O Jarbas soluciona e fecha o chamado (sem esperar aprovacao da solucao). */
    public static function jarbasClose(int $ticketId, string $text): void
    {
        $ticket = new Ticket();
        if ($ticketId <= 0 || !$ticket->getFromDB($ticketId) || in_array((int) $ticket->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true)) {
            return;
        }
        try {
            (new \ITILSolution())->add([
                'itemtype' => Ticket::class,
                'items_id' => $ticketId,
                'users_id' => self::jarbasId(),
                'content'  => self::jarbasHtml($text),
                'status'   => \CommonITILValidation::ACCEPTED,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Solucao do Jarbas: ' . $e->getMessage() . "\n");
        }
        // Fecha direto no banco: chamado pelo agente (sem sessao), o GLPI ignora a troca de status.
        global $DB;
        $now = date('Y-m-d H:i:s');
        $DB->update('glpi_tickets', [
            'status'    => Ticket::CLOSED,
            'solvedate' => $ticket->fields['solvedate'] ?: $now,
            'closedate' => $now,
            'date_mod'  => $now,
        ], ['id' => $ticketId]);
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
        $name = self::nameWithBranch((string) $cert->fields['name']);
        $rows = ['Certificado' => (string) $cert->fields['name'], 'Filial' => self::branchOf((string) $cert->fields['name']) ?: '—', 'Pedido por' => TaskApproval::userName($by)];
        $sector = Certificates::sector($by);
        if ($sector !== '') {
            $rows['Setor'] = $sector;
        }
        if ($comment !== '') {
            $rows['Motivo'] = $comment;
        }
        $html = Mail::layoutPublic(
            'Pedido de certificado digital',
            $e($name),
            '<p>' . $e(TaskApproval::userName($by)) . ' pediu para instalar este certificado digital na máquina. Aprove ou reprove o pedido.</p>' . Mail::tablePublic(array_map($e, $rows)),
            'Ver o pedido',
            $e($link),
            'Central Ativa T.I · Certificados'
        );
        Mail::queueSystemMail($email, 'Pedido de certificado: ' . $name, $html, 'Pedido de certificado: ' . $name . "\n" . $link, 'certificate_request');
    }

    private static function mailRequester(Certificate $cert, int $userId, bool $approved, string $comment, int $by, bool $auto = false): void
    {
        $email = (string) UserEmail::getDefaultForUser($userId);
        if ($email === '') {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $link = self::baseUrl() . '/plugins/painel/front/certificates.php';
        $name = self::nameWithBranch((string) $cert->fields['name']);
        $rows = ['Certificado' => (string) $cert->fields['name'], 'Filial' => self::branchOf((string) $cert->fields['name']) ?: '—', 'Decisão' => $approved ? 'Aprovado' : 'Reprovado', 'Por' => TaskApproval::userName($by)];
        if ($comment !== '') {
            $rows['Observação'] = $comment;
        }
        $intro = !$approved ? 'Seu pedido não foi aprovado.'
            : ($auto ? 'Seu pedido foi aprovado. O certificado vai ser instalado sozinho na sua máquina nos próximos minutos (com você logado).'
                : 'Seu pedido foi aprovado. O T.I. vai instalar o certificado na sua máquina.');
        $html = Mail::layoutPublic(
            $approved ? 'Certificado aprovado' : 'Certificado não aprovado',
            $e($name),
            '<p>' . $e($intro) . '</p>' . Mail::tablePublic(array_map($e, $rows)),
            'Ver meus pedidos',
            $e($link),
            'Central Ativa T.I · Certificados'
        );
        Mail::queueSystemMail($email, ($approved ? 'Certificado aprovado: ' : 'Certificado não aprovado: ') . $name, $html, $intro . "\n" . $link, 'certificate_request');
    }

    private static function mailInstalled(Certificate $cert, int $userId): void
    {
        $email = (string) UserEmail::getDefaultForUser($userId);
        if ($email === '') {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $link = self::baseUrl() . '/plugins/painel/front/certificates.php';
        $name = self::nameWithBranch((string) $cert->fields['name']);
        $branch = self::branchOf((string) $cert->fields['name']);
        $intro = 'O certificado' . ($branch !== '' ? ' da filial ' . $branch : '') . ' foi instalado na sua máquina e já pode ser usado.';
        $html = Mail::layoutPublic('Certificado instalado', $e($name), '<p>' . $e($intro) . '</p>', 'Ver meus pedidos', $e($link), 'Central Ativa T.I · Certificados');
        Mail::queueSystemMail($email, 'Certificado instalado: ' . $name, $html, $intro . "\n" . $link, 'certificate_request');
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
