<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Certificate;
use Certificate_Item;
use CertificateType;
use Computer;
use Config;
use Html;
use Manufacturer;
use Session;
use Toolbox;
use User;
use UserEmail;

/**
 * Certificados digitais encontrados nas maquinas pelo agente Ativa Workspace.
 *
 * Cada certificado (pela impressao digital) vira um Certificado nativo do GLPI,
 * sem repetir; dados extras (valido a partir de, emissor, aprovacao) ficam em
 * glpi_plugin_ativacentral_certinfo e quem tem instalado (usuario e
 * computador) em glpi_plugin_ativacentral_certinstalls. Certificados da
 * Microsoft/Windows e do governo nao entram (filtro EXCLUDE).
 */
final class Certificates
{
    public const INFO = 'glpi_plugin_ativacentral_certinfo';
    public const INSTALLS = 'glpi_plugin_ativacentral_certinstalls';
    /** Emissor ou nome com estes termos nao entra (Microsoft, Windows, governo). */
    private const EXCLUDE = '/microsoft|windows|\bms\b|adobe|\bgov\b|\.gov|governo/i';
    public const SOON_DAYS = 30;
    public const APPROVALS = [
        ''         => ['Não analisado', 'gray'],
        'pending'  => ['Aguardando aprovação', 'purple'],
        'approved' => ['Aprovado', 'green'],
        'refused'  => ['Reprovado', 'red'],
    ];
    public const TABS = [
        'main'  => ['Certificado', 'ti-certificate'],
        'users' => ['Usuários', 'ti-users'],
    ];

    public static function listUrl(): string
    {
        return Shell::url('/front/certificates.php');
    }

    public static function url(int $id, string $tab = 'main'): string
    {
        return Shell::url('/front/certificate.view.php?id=' . $id . ($tab !== 'main' ? '&tab=' . rawurlencode($tab) : ''));
    }

    // ------------------------------------------------------------------
    // Tabelas
    // ------------------------------------------------------------------

    public static function ensureTables(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::INFO)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::INFO . "` (
                    `certificates_id` int unsigned NOT NULL,
                    `thumbprint` varchar(64) NOT NULL,
                    `issuer` varchar(255) NOT NULL DEFAULT '',
                    `issuer_org` varchar(255) NOT NULL DEFAULT '',
                    `subject_org` varchar(255) NOT NULL DEFAULT '',
                    `valid_from` datetime DEFAULT NULL,
                    `valid_to` datetime DEFAULT NULL,
                    `has_key` tinyint NOT NULL DEFAULT '0',
                    `edited` tinyint NOT NULL DEFAULT '0',
                    `approval` varchar(16) NOT NULL DEFAULT '',
                    `approval_requested_by` int unsigned NOT NULL DEFAULT '0',
                    `approval_requested_at` datetime DEFAULT NULL,
                    `approval_by` int unsigned NOT NULL DEFAULT '0',
                    `approval_at` datetime DEFAULT NULL,
                    `approval_comment` text,
                    `first_seen` datetime DEFAULT NULL,
                    `last_seen` datetime DEFAULT NULL,
                    PRIMARY KEY (`certificates_id`),
                    UNIQUE KEY `thumbprint` (`thumbprint`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::INSTALLS)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::INSTALLS . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `certificates_id` int unsigned NOT NULL,
                    `computers_id` int unsigned NOT NULL,
                    `account` varchar(190) NOT NULL DEFAULT '',
                    `users_id` int unsigned NOT NULL DEFAULT '0',
                    `last_seen` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `unicity` (`certificates_id`, `computers_id`, `account`),
                    KEY `computers_id` (`computers_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar as tabelas de certificados: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    // ------------------------------------------------------------------
    // Agente -> GLPI
    // ------------------------------------------------------------------

    /** Certificado da Microsoft/Windows ou do governo (nao entra). */
    public static function excluded(array $cert): bool
    {
        $text = implode(' ', [
            (string) ($cert['issuer'] ?? ''), (string) ($cert['issuer_org'] ?? ''),
            (string) ($cert['subject'] ?? ''), (string) ($cert['subject_org'] ?? ''),
        ]);
        if (preg_match(self::EXCLUDE, $text) === 1) {
            return true;
        }
        // Nome que e so um codigo (GUID "82c446a6-41db-..." ou hexa longo): certificado de sistema.
        $subject = trim((string) ($cert['subject'] ?? ''));
        return preg_match('/^\{?[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\}?$/i', $subject) === 1
            || preg_match('/^[0-9a-f]{16,}$/i', $subject) === 1;
    }

    /** Nome da pessoa como no Ativa Remote: Ativa Rede (manual/VPN), depois o usuario do GLPI, depois a conta. */
    private static function personName(int $computersId, string $computer, string $account, int $userId): string
    {
        $login = (string) preg_replace('/^.*\\\\/', '', $account);
        if (class_exists(\GlpiPlugin\Ativarede\PersonName::class)) {
            $name = trim(\GlpiPlugin\Ativarede\PersonName::forComputer($computersId, $computer, $login));
            if ($name !== '' && !\GlpiPlugin\Ativarede\PersonName::isGeneric($name)) {
                return $name;
            }
        }
        $name = $userId > 0 ? TaskApproval::userName($userId) : '';
        return $name !== '' ? $name : $login;
    }

    /** Tipo pelo conteudo: e-CNPJ/e-CPF (ICP-Brasil), autoassinado ou outro; A1 = tem chave instalada. */
    public static function guessType(array $cert): string
    {
        $subject = (string) ($cert['subject'] ?? '');
        $issuerText = (string) ($cert['issuer'] ?? '') . ' ' . (string) ($cert['issuer_org'] ?? '') . ' ' . (string) ($cert['subject_org'] ?? '');
        if (preg_match('/:\s*\d{14}\b/', $subject) === 1) {
            $type = 'e-CNPJ';
        } elseif (preg_match('/:\s*\d{11}\b/', $subject) === 1) {
            $type = 'e-CPF';
        } elseif (stripos($issuerText, 'ICP-Brasil') !== false) {
            $type = 'ICP-Brasil';
        } elseif ($subject !== '' && $subject === (string) ($cert['issuer'] ?? '')) {
            return 'Autoassinado';
        } else {
            return 'Outro';
        }
        return $type . (!empty($cert['has_key']) ? ' A1' : '');
    }

    /**
     * Inventario do agente: grava os certificados da maquina (sem repetir) e
     * quem tem instalado. Chamado pelo Ativa Workspace a cada inventario.
     *
     * @param list<array<string, mixed>> $certs
     */
    public static function syncFromInventory(int $computersId, array $certs): void
    {
        global $DB;
        if ($computersId <= 0 || !self::ensureTables()) {
            return;
        }
        $computer = new Computer();
        if (!$computer->getFromDB($computersId)) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $seen = [];
        foreach (array_slice($certs, 0, 200) as $cert) {
            if (!is_array($cert) || self::excluded($cert)) {
                continue;
            }
            $thumb = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($cert['thumbprint'] ?? '')) ?? '');
            if (strlen($thumb) < 32) {
                continue;
            }
            try {
                $certId = self::upsert($thumb, $cert, $computer, $now);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Certificado ' . $thumb . ': ' . $e->getMessage() . "\n");
                continue;
            }
            if ($certId <= 0) {
                continue;
            }
            // Computador ligado ao certificado (aba nativa "Itens" tambem mostra).
            if (countElementsInTable('glpi_certificates_items', ['certificates_id' => $certId, 'itemtype' => 'Computer', 'items_id' => $computersId]) === 0) {
                (new Certificate_Item())->add(['certificates_id' => $certId, 'itemtype' => 'Computer', 'items_id' => $computersId]);
            }
            $accounts = array_values(array_filter(array_map('strval', (array) ($cert['users'] ?? []))));
            if ($accounts === [] || !empty($cert['machine'])) {
                $accounts[] = '';
            }
            foreach (array_unique($accounts) as $account) {
                $account = mb_substr(trim($account), 0, 190);
                $userId = self::matchUser($account, $computer);
                $DB->updateOrInsert(self::INSTALLS, ['users_id' => $userId, 'last_seen' => $now], [
                    'certificates_id' => $certId, 'computers_id' => $computersId, 'account' => $account,
                ]);
                $seen[] = $certId . '|' . $account;
            }
        }
        // O que nao esta mais na maquina sai da lista de instalados.
        foreach ($DB->request(['SELECT' => ['id', 'certificates_id', 'account'], 'FROM' => self::INSTALLS, 'WHERE' => ['computers_id' => $computersId]]) as $row) {
            if (!in_array($row['certificates_id'] . '|' . $row['account'], $seen, true)) {
                $DB->delete(self::INSTALLS, ['id' => (int) $row['id']]);
            }
        }
    }

    /**
     * Diagnostico do agente: quantas maquinas mandaram inventario, quantas ja
     * com certificados (agente novo) e erros de leitura reportados.
     *
     * @return array{machines: int, with_certs: int, found: int, errors: list<string>}
     */
    public static function agentStatus(): array
    {
        global $DB;
        $out = ['machines' => 0, 'with_certs' => 0, 'found' => 0, 'errors' => []];
        $table = 'glpi_plugin_ativaworkspace_inventory';
        if (!$DB->tableExists($table)) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['hostname', 'data'], 'FROM' => $table]) as $row) {
            $out['machines']++;
            $data = json_decode((string) $row['data'], true);
            if (!is_array($data) || !array_key_exists('certificates', $data)) {
                continue;
            }
            $out['with_certs']++;
            foreach ((array) $data['certificates'] as $c) {
                $out['found'] += is_array($c) && !self::excluded($c) ? 1 : 0;
            }
            foreach ((array) ($data['certificates_errors'] ?? []) as $err) {
                $out['errors'][] = $row['hostname'] . ': ' . mb_substr((string) $err, 0, 160);
            }
        }
        $out['errors'] = array_slice($out['errors'], 0, 8);
        return $out;
    }

    /** Le de novo os inventarios ja recebidos (sem esperar o proximo envio do agente). */
    public static function resyncAll(): int
    {
        global $DB;
        $table = 'glpi_plugin_ativaworkspace_inventory';
        if (!$DB->tableExists($table)) {
            return 0;
        }
        $done = 0;
        self::purgeExcluded();
        foreach ($DB->request(['SELECT' => ['computers_id', 'data'], 'FROM' => $table]) as $row) {
            $data = json_decode((string) $row['data'], true);
            if (is_array($data) && is_array($data['certificates'] ?? null)) {
                self::syncFromInventory((int) $row['computers_id'], $data['certificates']);
                $done++;
            }
        }
        return $done;
    }

    /** Tira os ja gravados que o filtro passou a excluir (ex.: Microsoft "MS", Adobe). */
    public static function purgeExcluded(): int
    {
        global $DB;
        if (!self::ensureTables()) {
            return 0;
        }
        $gone = 0;
        $rows = $DB->request([
            'SELECT'    => ['i.certificates_id', 'i.issuer', 'i.issuer_org', 'i.subject_org', 'c.name'],
            'FROM'      => self::INFO . ' AS i',
            'LEFT JOIN' => ['glpi_certificates AS c' => ['ON' => ['i' => 'certificates_id', 'c' => 'id']]],
        ]);
        foreach ($rows as $row) {
            $cert = ['subject' => (string) $row['name'], 'issuer' => (string) $row['issuer'], 'issuer_org' => (string) $row['issuer_org'], 'subject_org' => (string) $row['subject_org']];
            if (!self::excluded($cert)) {
                continue;
            }
            $id = (int) $row['certificates_id'];
            try {
                (new Certificate())->delete(['id' => $id], true);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Remover certificado ' . $id . ': ' . $e->getMessage() . "\n");
            }
            $DB->delete(self::INSTALLS, ['certificates_id' => $id]);
            $DB->delete(self::INFO, ['certificates_id' => $id]);
            $gone++;
        }
        return $gone;
    }

    private static function upsert(string $thumb, array $cert, Computer $computer, string $now): int
    {
        global $DB;
        $validFrom = self::dt((string) ($cert['valid_from'] ?? ''));
        $validTo = self::dt((string) ($cert['valid_to'] ?? ''));
        $info = $DB->request(['FROM' => self::INFO, 'WHERE' => ['thumbprint' => $thumb], 'LIMIT' => 1])->current();
        $subject = mb_substr(trim((string) ($cert['subject'] ?? '')) ?: 'Certificado ' . substr($thumb, 0, 8), 0, 255);
        $issuer = mb_substr(trim((string) ($cert['issuer'] ?? '')), 0, 255);

        $native = new Certificate();
        if ($info && $native->getFromDB((int) $info['certificates_id']) && !$native->fields['is_deleted']) {
            $certId = (int) $info['certificates_id'];
            $DB->update(self::INFO, ['last_seen' => $now, 'has_key' => max((int) $info['has_key'], !empty($cert['has_key']) ? 1 : 0)], ['certificates_id' => $certId]);
            return $certId;
        }
        $certId = (int) $native->add([
            'name'                => $subject,
            'serial'              => mb_substr((string) ($cert['serial'] ?? ''), 0, 255),
            'entities_id'         => (int) $computer->fields['entities_id'],
            'is_recursive'        => 1,
            'manufacturers_id'    => self::dropdownId(Manufacturer::class, $issuer),
            'certificatetypes_id' => self::dropdownId(CertificateType::class, self::guessType($cert)),
            'date_expiration'     => $validTo !== null ? substr($validTo, 0, 10) : null,
            'is_autosign'         => $subject === $issuer ? 1 : 0,
            'comment'             => 'Encontrado pelo agente Ativa Workspace.',
        ]);
        if ($certId <= 0) {
            return 0;
        }
        $row = [
            'certificates_id' => $certId,
            'thumbprint'      => $thumb,
            'issuer'          => $issuer,
            'issuer_org'      => mb_substr((string) ($cert['issuer_org'] ?? ''), 0, 255),
            'subject_org'     => mb_substr((string) ($cert['subject_org'] ?? ''), 0, 255),
            'valid_from'      => $validFrom,
            'valid_to'        => $validTo,
            'has_key'         => !empty($cert['has_key']) ? 1 : 0,
            'first_seen'      => $now,
            'last_seen'       => $now,
        ];
        if ($info) {
            // Certificado nativo foi apagado: recria e religa a mesma impressao digital.
            $DB->update(self::INFO, $row + ['edited' => 0], ['thumbprint' => $thumb]);
        } else {
            $DB->insert(self::INFO, $row);
        }
        return $certId;
    }

    private static function dt(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1 ? $value : null;
    }

    /** Id do item de lista (fabricante, tipo) pelo nome; cria se nao existe. */
    private static function dropdownId(string $class, string $name): int
    {
        global $DB;
        $name = trim($name);
        if ($name === '') {
            return 0;
        }
        $item = new $class();
        $row = $DB->request(['SELECT' => 'id', 'FROM' => $item::getTable(), 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
        if ($row) {
            return (int) $row['id'];
        }
        return (int) $item->add(['name' => mb_substr($name, 0, 255), 'entities_id' => 0, 'is_recursive' => 1]);
    }

    /** Conta do Windows (DOMINIO\usuario) -> usuario do GLPI; senao o usuario do computador. */
    private static function matchUser(string $account, Computer $computer): int
    {
        global $DB;
        $login = $account !== '' ? (string) preg_replace('/^.*\\\\/', '', $account) : '';
        if ($login !== '') {
            $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0, 'OR' => [
                ['name' => $login], ['name' => ['LIKE', $login . '@%']],
            ]], 'LIMIT' => 1])->current();
            if ($row) {
                return (int) $row['id'];
            }
        }
        return (int) ($computer->fields['users_id'] ?? 0);
    }

    // ------------------------------------------------------------------
    // Aprovacao
    // ------------------------------------------------------------------

    /** Quem aprova certificados (configuravel; padrao: Roberto Chieco). */
    public static function approverId(): int
    {
        global $DB;
        $configured = (int) (Config::getConfigurationValues('plugin:ativacentral', ['certificate_approver'])['certificate_approver'] ?? 0);
        if ($configured > 0) {
            return $configured;
        }
        $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => [
            'is_deleted' => 0, 'is_active' => 1, 'realname' => ['LIKE', '%Chieco%'], 'firstname' => ['LIKE', 'Roberto%'],
        ], 'LIMIT' => 1])->current();
        return $row ? (int) $row['id'] : 0;
    }

    public static function setApprover(int $userId): void
    {
        Config::setConfigurationValues('plugin:ativacentral', ['certificate_approver' => max(0, $userId)]);
    }

    public static function info(int $certId): array
    {
        global $DB;
        $empty = ['certificates_id' => $certId, 'thumbprint' => '', 'issuer' => '', 'issuer_org' => '', 'subject_org' => '', 'valid_from' => null, 'valid_to' => null,
            'has_key' => 0, 'edited' => 0, 'approval' => '', 'approval_requested_by' => 0, 'approval_requested_at' => null, 'approval_by' => 0, 'approval_at' => null,
            'approval_comment' => '', 'first_seen' => null, 'last_seen' => null];
        if (!self::ensureTables()) {
            return $empty;
        }
        $row = $DB->request(['FROM' => self::INFO, 'WHERE' => ['certificates_id' => $certId], 'LIMIT' => 1])->current();
        return $row ? $row + $empty : $empty;
    }

    private static function saveInfo(int $certId, array $fields): void
    {
        global $DB;
        if (!self::ensureTables()) {
            return;
        }
        if ($DB->request(['SELECT' => 'certificates_id', 'FROM' => self::INFO, 'WHERE' => ['certificates_id' => $certId]])->count() > 0) {
            $DB->update(self::INFO, $fields, ['certificates_id' => $certId]);
        } else {
            $DB->insert(self::INFO, $fields + ['certificates_id' => $certId, 'thumbprint' => 'MANUAL-' . $certId]);
        }
    }

    /**
     * Acoes da tela (POST): salvar, pedir aprovacao, aprovar, reprovar.
     *
     * @throws \InvalidArgumentException
     */
    public static function handle(Certificate $cert, array $post): string
    {
        $id = (int) $cert->getID();
        $me = (int) Session::getLoginUserID();
        $action = (string) ($post['cert_action'] ?? '');
        $approver = self::approverId();
        switch ($action) {
            case 'save':
                self::requireUpdate($cert);
                $name = trim((string) ($post['name'] ?? ''));
                if ($name === '') {
                    throw new \InvalidArgumentException('Informe o nome (emitido para).');
                }
                $from = self::dateInput((string) ($post['valid_from'] ?? ''));
                $to = self::dateInput((string) ($post['valid_to'] ?? ''));
                $issuer = trim((string) ($post['issuer'] ?? ''));
                $type = trim((string) ($post['type'] ?? ''));
                $cert->update([
                    'id'                  => $id,
                    'name'                => mb_substr($name, 0, 255),
                    'serial'              => mb_substr(trim((string) ($post['serial'] ?? '')), 0, 255),
                    'manufacturers_id'    => self::dropdownId(Manufacturer::class, $issuer),
                    'certificatetypes_id' => self::dropdownId(CertificateType::class, $type),
                    'date_expiration'     => $to,
                    'comment'             => (string) ($post['comment'] ?? $cert->fields['comment']),
                ]);
                self::saveInfo($id, [
                    'issuer'     => mb_substr($issuer, 0, 255),
                    'valid_from' => $from !== null ? $from . ' 00:00:00' : null,
                    'valid_to'   => $to !== null ? $to . ' 23:59:59' : null,
                    'edited'     => 1,
                ]);
                return 'Certificado salvo.';

            case 'request':
                self::requireUpdate($cert);
                if ($approver <= 0) {
                    throw new \InvalidArgumentException('Nenhum aprovador de certificados configurado.');
                }
                self::saveInfo($id, [
                    'approval' => 'pending', 'approval_requested_by' => $me, 'approval_requested_at' => date('Y-m-d H:i:s'),
                    'approval_by' => 0, 'approval_at' => null, 'approval_comment' => mb_substr(trim((string) ($post['comment'] ?? '')), 0, 2000),
                ]);
                self::notifyApprover($cert, $approver, $me, trim((string) ($post['comment'] ?? '')));
                return 'Aprovação pedida a ' . TaskApproval::userName($approver) . '.';

            case 'approve':
            case 'refuse':
                if (!self::canDecide($me)) {
                    throw new \InvalidArgumentException('Só o aprovador de certificados pode decidir.');
                }
                $comment = trim((string) ($post['comment'] ?? ''));
                if ($action === 'refuse' && mb_strlen($comment) < 3) {
                    throw new \InvalidArgumentException('Explique o motivo da reprovação.');
                }
                self::saveInfo($id, [
                    'approval' => $action === 'approve' ? 'approved' : 'refused', 'approval_by' => $me,
                    'approval_at' => date('Y-m-d H:i:s'), 'approval_comment' => mb_substr($comment, 0, 2000),
                ]);
                return $action === 'approve' ? 'Certificado aprovado.' : 'Certificado reprovado.';
        }
        throw new \InvalidArgumentException('Ação inválida.');
    }

    public static function canDecide(int $userId): bool
    {
        return $userId > 0 && $userId === self::approverId();
    }

    private static function requireUpdate(Certificate $cert): void
    {
        if (!$cert->can((int) $cert->getID(), UPDATE)) {
            throw new \InvalidArgumentException('Você não pode alterar este certificado.');
        }
    }

    private static function dateInput(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    private static function notifyApprover(Certificate $cert, int $approver, int $by, string $comment): void
    {
        $email = (string) UserEmail::getDefaultForUser($approver);
        if ($email === '') {
            return;
        }
        global $CFG_GLPI;
        $id = (int) $cert->getID();
        $info = self::info($id);
        $link = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/ativacentral/front/certificate.view.php?id=' . $id;
        $rows = [
            'Emitido para' => (string) $cert->fields['name'],
            'Emitido por'  => (string) $info['issuer'],
            'Válido até'   => $cert->fields['date_expiration'] ? date('d/m/Y', strtotime((string) $cert->fields['date_expiration'])) : '—',
            'Pedido por'   => TaskApproval::userName($by),
        ];
        if ($comment !== '') {
            $rows['Observação'] = $comment;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = Mail::layoutPublic(
            'Certificado aguardando sua aprovação',
            $e((string) $cert->fields['name']),
            '<p>' . $e(TaskApproval::userName($by)) . ' pediu a sua aprovação para este certificado digital.</p>' . Mail::tablePublic(array_map($e, $rows)),
            'Ver o certificado',
            $e($link),
            'Ativa Central · Certificados'
        );
        $text = 'Certificado aguardando sua aprovação: ' . $cert->fields['name'] . "\n" . $link;
        Mail::queueSystemMail($email, 'Certificado aguardando aprovação: ' . $cert->fields['name'], $html, $text, 'certificate_approval');
    }

    // ------------------------------------------------------------------
    // Telas
    // ------------------------------------------------------------------

    /** Vigente / Vence em breve / Vencido pela data de validade. */
    public static function status(?string $validTo): array
    {
        if ($validTo === null || $validTo === '') {
            return ['key' => 'unknown', 'label' => 'Sem validade', 'tone' => 'gray'];
        }
        $end = strtotime(substr($validTo, 0, 10) . ' 23:59:59');
        if ($end < time()) {
            return ['key' => 'expired', 'label' => 'Vencido', 'tone' => 'red'];
        }
        if ($end < strtotime('+' . self::SOON_DAYS . ' days')) {
            return ['key' => 'soon', 'label' => 'Vence em breve', 'tone' => 'orange'];
        }
        return ['key' => 'valid', 'label' => 'Vigente', 'tone' => 'green'];
    }

    /** @return array<string, mixed> */
    public static function listData(): array
    {
        global $DB;
        self::ensureTables();
        $me = (int) Session::getLoginUserID();
        $rows = [];
        foreach ($DB->request([
            'SELECT'    => ['c.id', 'c.name', 'c.serial', 'c.date_expiration', 'm.name AS manufacturer', 'ct.name AS type', 'i.issuer', 'i.issuer_org', 'i.subject_org', 'i.valid_from', 'i.valid_to', 'i.approval', 'i.approval_requested_at', 'i.approval_requested_by', 'i.last_seen'],
            'FROM'      => 'glpi_certificates AS c',
            'LEFT JOIN' => [
                self::INFO . ' AS i' => ['ON' => ['i' => 'certificates_id', 'c' => 'id']],
                'glpi_manufacturers AS m' => ['ON' => ['m' => 'id', 'c' => 'manufacturers_id']],
                'glpi_certificatetypes AS ct' => ['ON' => ['ct' => 'id', 'c' => 'certificatetypes_id']],
            ],
            'WHERE'     => ['c.is_deleted' => 0, 'c.is_template' => 0] + getEntitiesRestrictCriteria('c', '', '', true),
            'ORDER'     => ['c.date_expiration ASC', 'c.name ASC'],
        ]) as $r) {
            // Os que o filtro exclui nao aparecem nem contam (mesmo antes de limpar).
            if ($r['issuer'] !== null && self::excluded(['subject' => $r['name'], 'issuer' => $r['issuer'], 'issuer_org' => $r['issuer_org'], 'subject_org' => $r['subject_org']])) {
                continue;
            }
            $rows[(int) $r['id']] = $r;
        }
        $users = [];
        $computers = [];
        if ($rows !== [] && $DB->tableExists(self::INSTALLS)) {
            foreach ($DB->request([
                'SELECT'    => ['x.certificates_id', 'x.computers_id', 'x.users_id', 'x.account', 'pc.name AS computer'],
                'FROM'      => self::INSTALLS . ' AS x',
                'LEFT JOIN' => ['glpi_computers AS pc' => ['ON' => ['pc' => 'id', 'x' => 'computers_id']]],
                'WHERE'     => ['x.certificates_id' => array_keys($rows)],
            ]) as $x) {
                $cid = (int) $x['certificates_id'];
                $computers[$cid][(int) $x['computers_id']] = true;
                $who = self::personName((int) $x['computers_id'], (string) ($x['computer'] ?? ''), (string) $x['account'], (int) $x['users_id']);
                if ($who !== '') {
                    $users[$cid][$who] = true;
                }
            }
        }
        $items = [];
        $pending = [];
        $kpis = ['total' => 0, 'valid' => 0, 'soon' => 0, 'expired' => 0, 'pending' => 0];
        foreach ($rows as $id => $r) {
            $validTo = (string) ($r['valid_to'] ?: $r['date_expiration'] ?: '');
            $status = self::status($validTo !== '' ? $validTo : null);
            $approval = (string) ($r['approval'] ?? '');
            $who = array_keys($users[$id] ?? []);
            $item = [
                'id'          => $id,
                'url'         => self::url($id),
                'name'        => (string) $r['name'],
                'issuer'      => (string) ($r['issuer'] ?: $r['manufacturer'] ?: ''),
                'type'        => (string) ($r['type'] ?? ''),
                'serial'      => (string) ($r['serial'] ?? ''),
                'status'      => $status,
                'valid_from'  => $r['valid_from'] ? date('d/m/Y', strtotime((string) $r['valid_from'])) : '—',
                'valid_to'    => $validTo !== '' ? date('d/m/Y', strtotime($validTo)) : '—',
                'valid_raw'   => $validTo !== '' ? substr($validTo, 0, 10) : '9999-12-31',
                'users'       => $who,
                'users_count' => count($who),
                'computers'   => count($computers[$id] ?? []),
                'approval'    => $approval,
                'approval_label' => self::APPROVALS[$approval][0] ?? '',
                'approval_tone'  => self::APPROVALS[$approval][1] ?? 'gray',
            ];
            $items[] = $item;
            $kpis['total']++;
            $kpis[$status['key']] = ($kpis[$status['key']] ?? 0) + 1;
            if ($approval === 'pending') {
                $kpis['pending']++;
                $pending[] = $item + [
                    'requested_by' => TaskApproval::userName((int) $r['approval_requested_by']),
                    'requested_at' => $r['approval_requested_at'] ? Html::convDateTime((string) $r['approval_requested_at']) : '',
                ];
            }
        }
        // Vigentes em cima (o que vence antes primeiro), vencidos embaixo (o mais recente primeiro).
        usort($items, static function (array $a, array $b): int {
            $ea = $a['status']['key'] === 'expired';
            $eb = $b['status']['key'] === 'expired';
            if ($ea !== $eb) {
                return $ea ? 1 : -1;
            }
            return $ea ? strcmp($b['valid_raw'], $a['valid_raw']) : strcmp($a['valid_raw'], $b['valid_raw']);
        });
        $approver = self::approverId();
        return [
            'items'         => $items,
            'pending'       => $pending,
            'kpis'          => $kpis,
            'types'         => array_values(array_unique(array_filter(array_column($items, 'type')))),
            'approvals'     => self::APPROVALS,
            'can_decide'    => self::canDecide($me),
            'approver_name' => $approver > 0 ? TaskApproval::userName($approver) : '',
            'can_config'    => Session::haveRight('config', UPDATE),
            'agent'         => self::agentStatus(),
            'approver_html' => Session::haveRight('config', UPDATE) ? User::dropdown(['name' => 'approver', 'value' => $approver, 'right' => 'all', 'display' => false, 'width' => '100%']) : '',
            'action'        => self::listUrl(),
            'csrf'          => Session::getNewCSRFToken(),
            'css_url'       => Shell::assetUrl('css/app.css'),
        ];
    }

    /** @return array<string, mixed> */
    public static function viewData(Certificate $cert, string $tab, string $error = ''): array
    {
        global $DB;
        $id = (int) $cert->getID();
        $info = self::info($id);
        $f = $cert->fields;
        $validTo = (string) ($info['valid_to'] ?: $f['date_expiration'] ?: '');
        $installs = [];
        $computers = [];
        if (self::ensureTables()) {
            foreach ($DB->request([
                'SELECT'    => ['x.account', 'x.users_id', 'x.last_seen', 'x.computers_id', 'pc.name AS computer'],
                'FROM'      => self::INSTALLS . ' AS x',
                'LEFT JOIN' => ['glpi_computers AS pc' => ['ON' => ['pc' => 'id', 'x' => 'computers_id']]],
                'WHERE'     => ['x.certificates_id' => $id],
                'ORDER'     => ['pc.name', 'x.account'],
            ]) as $x) {
                $uid = (int) $x['users_id'];
                $name = self::personName((int) $x['computers_id'], (string) ($x['computer'] ?? ''), (string) $x['account'], $uid);
                // Mesma pessoa na mesma maquina (repositorio da maquina e do usuario) aparece uma vez so.
                $key = mb_strtolower($name) . '|' . (int) $x['computers_id'];
                if ($name !== '' && isset($installs[$key])) {
                    if ($installs[$key]['account'] === '' && (string) $x['account'] !== '') {
                        $installs[$key]['account'] = (string) $x['account'];
                    }
                    continue;
                }
                $installs[$name !== '' ? $key : 'x' . count($installs)] = [
                    'name'      => $name !== '' ? $name : ((string) $x['account'] !== '' ? (string) preg_replace('/^.*\\\\/', '', (string) $x['account']) : 'Repositório da máquina'),
                    'initials'  => self::initials($name !== '' ? $name : (string) $x['account']),
                    'account'   => (string) $x['account'],
                    'sector'    => $uid > 0 ? self::sector($uid) : '',
                    'computer'  => (string) ($x['computer'] ?? ''),
                    'computer_url' => Shell::glpiUrl('/front/computer.form.php?id=' . (int) $x['computers_id']),
                    'last_seen' => $x['last_seen'] ? Html::convDateTime((string) $x['last_seen']) : '',
                ];
                $computers[(string) ($x['computer'] ?? '')] = true;
            }
            // Computador ligado a mao (aba nativa) tambem conta.
            foreach ($DB->request([
                'SELECT'     => ['pc.name'],
                'FROM'       => 'glpi_certificates_items AS ci',
                'INNER JOIN' => ['glpi_computers AS pc' => ['ON' => ['pc' => 'id', 'ci' => 'items_id']]],
                'WHERE'      => ['ci.certificates_id' => $id, 'ci.itemtype' => 'Computer'],
            ]) as $pc) {
                $computers[(string) $pc['name']] = true;
            }
        }
        $installs = array_values($installs);
        // Mesma conta da lista: pessoas diferentes (quem esta em duas maquinas conta uma vez).
        $people = array_values(array_unique(array_filter(array_column($installs, 'name'), static fn ($n) => $n !== 'Repositório da máquina')));
        $tabs = [];
        foreach (self::TABS as $key => [$label, $icon]) {
            $tabs[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => self::url($id, $key), 'active' => $tab === $key, 'count' => $key === 'users' ? count($people) : 0];
        }
        $approval = (string) $info['approval'];
        $me = (int) Session::getLoginUserID();
        $approver = self::approverId();
        $issuer = (string) ($info['issuer'] ?: ($f['manufacturers_id'] ? \Dropdown::getDropdownName('glpi_manufacturers', (int) $f['manufacturers_id']) : ''));
        $type = $f['certificatetypes_id'] ? (string) \Dropdown::getDropdownName('glpi_certificatetypes', (int) $f['certificatetypes_id']) : '';
        $knownTypes = [];
        foreach ($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_certificatetypes', 'ORDER' => 'name']) as $t) {
            $knownTypes[] = (string) $t['name'];
        }
        return [
            'id'          => $id,
            'tab'         => $tab,
            'tabs'        => $tabs,
            'title'       => (string) $f['name'],
            'status'      => self::status($validTo !== '' ? $validTo : null),
            'f_name'      => (string) $f['name'],
            'f_issuer'    => $issuer,
            'f_type'      => $type,
            'f_serial'    => (string) $f['serial'],
            'f_from'      => $info['valid_from'] ? substr((string) $info['valid_from'], 0, 10) : '',
            'f_to'        => $validTo !== '' ? substr($validTo, 0, 10) : '',
            'f_comment'   => (string) $f['comment'],
            'known_types' => array_values(array_unique(array_merge(['e-CNPJ A1', 'e-CPF A1', 'e-CNPJ', 'e-CPF', 'ICP-Brasil', 'Autoassinado', 'Outro'], $knownTypes))),
            'thumbprint'  => str_starts_with((string) $info['thumbprint'], 'MANUAL-') ? '' : (string) $info['thumbprint'],
            'has_key'     => (int) $info['has_key'] === 1,
            'people'      => $people,
            'computers'   => array_values(array_filter(array_keys($computers))),
            'installs'    => $installs,
            'first_seen'  => $info['first_seen'] ? Html::convDateTime((string) $info['first_seen']) : '',
            'last_seen'   => $info['last_seen'] ? Html::convDateTime((string) $info['last_seen']) : '',
            'approval'    => $approval,
            'approval_label' => self::APPROVALS[$approval][0] ?? '',
            'approval_tone'  => self::APPROVALS[$approval][1] ?? 'gray',
            'approval_by'    => (int) $info['approval_by'] > 0 ? TaskApproval::userName((int) $info['approval_by']) : '',
            'approval_at'    => $info['approval_at'] ? Html::convDateTime((string) $info['approval_at']) : '',
            'approval_requested_by' => (int) $info['approval_requested_by'] > 0 ? TaskApproval::userName((int) $info['approval_requested_by']) : '',
            'approval_requested_at' => $info['approval_requested_at'] ? Html::convDateTime((string) $info['approval_requested_at']) : '',
            'approval_comment' => (string) $info['approval_comment'],
            'approver_name' => $approver > 0 ? TaskApproval::userName($approver) : '',
            'can_update'  => $cert->can($id, UPDATE),
            'can_decide'  => self::canDecide($me) && $approval === 'pending',
            'error'       => $error,
            'back'        => self::listUrl(),
            'action'      => self::url($id, $tab),
            'native_url'  => Shell::glpiUrl('/front/certificate.form.php?id=' . $id . '&classic=1'),
            'csrf'        => Session::getNewCSRFToken(),
            'css_url'     => Shell::assetUrl('css/app.css'),
        ];
    }

    private static function sector(int $userId): string
    {
        global $DB;
        $row = $DB->request([
            'SELECT'     => ['g.name'],
            'FROM'       => 'glpi_groups_users AS gu',
            'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]],
            'WHERE'      => ['gu.users_id' => $userId],
            'LIMIT'      => 1,
        ])->current();
        return (string) ($row['name'] ?? '');
    }

    private static function initials(string $name): string
    {
        $name = trim((string) preg_replace('/^.*\\\\/', '', $name));
        $parts = preg_split('/\s+/u', $name) ?: [];
        $parts = array_values(array_filter($parts));
        if ($parts === []) {
            return '?';
        }
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : mb_substr($parts[0], 1, 1)));
    }
}
