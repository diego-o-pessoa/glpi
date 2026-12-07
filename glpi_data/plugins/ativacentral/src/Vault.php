<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use GLPIKey;
use Session;
use Toolbox;

/**
 * Cofre de acessos (Acessos estrategicos): logins e senhas de sistemas,
 * portais e equipamentos.
 *
 * Senha e observacoes ficam criptografadas com a chave do GLPI (GLPIKey);
 * a lista nunca leva a senha: ela so sai pela tela de revelar
 * (front/vault.secret.php), e cada vez que alguem ve ou copia fica no
 * historico (quem, quando e de que IP).
 *
 * Quem entra: perfil com direito de alterar a configuracao (Super-Admin) e
 * as pessoas liberadas por ele na propria tela ("Quem acessa").
 */
final class Vault
{
    public const TABLE = 'glpi_plugin_ativacentral_vault';
    public const LOG_TABLE = 'glpi_plugin_ativacentral_vaultlog';
    private const USERS_KEY = 'vault_users';

    public const ACTIONS = [
        'create' => 'Cadastrou',
        'update' => 'Alterou',
        'view'   => 'Viu a senha',
        'copy'   => 'Copiou a senha',
        'notes'  => 'Viu as observações',
        'delete' => 'Excluiu',
    ];

    public static function url(): string
    {
        return Shell::url('/front/vault.php');
    }

    public static function secretUrl(): string
    {
        return Shell::url('/front/vault.secret.php');
    }

    /** Administra o cofre: libera pessoas e exclui acessos. */
    public static function canManage(): bool
    {
        return Session::getCurrentInterface() === 'central' && (bool) Session::haveRight('config', UPDATE);
    }

    public static function canView(): bool
    {
        if (Session::getCurrentInterface() !== 'central') {
            return false;
        }
        if (self::canManage()) {
            return true;
        }
        $me = (int) Session::getLoginUserID();
        return $me > 0 && in_array($me, self::allowedUsers(), true);
    }

    /** @return list<int> pessoas liberadas (alem do Super-Admin) */
    public static function allowedUsers(): array
    {
        $raw = (string) (Config::getConfigurationValues(Settings::CONTEXT, [self::USERS_KEY])[self::USERS_KEY] ?? '');
        $ids = json_decode($raw, true);
        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
    }

    /** @param list<int> $ids */
    private static function saveAllowed(array $ids): void
    {
        Config::setConfigurationValues(Settings::CONTEXT, [self::USERS_KEY => json_encode(array_values(array_unique($ids)))]);
    }

    public static function ensureTables(): bool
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
                    `name` varchar(255) NOT NULL DEFAULT '',
                    `category` varchar(100) NOT NULL DEFAULT '',
                    `url` varchar(500) NOT NULL DEFAULT '',
                    `username` varchar(255) NOT NULL DEFAULT '',
                    `password` text NULL,
                    `notes` text NULL,
                    `users_id_creation` int unsigned NOT NULL DEFAULT 0,
                    `users_id_mod` int unsigned NOT NULL DEFAULT 0,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    `date_mod` timestamp NULL DEFAULT NULL,
                    `date_password` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `category` (`category`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::LOG_TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::LOG_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `vault_id` int unsigned NOT NULL DEFAULT 0,
                    `name` varchar(255) NOT NULL DEFAULT '',
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `action` varchar(16) NOT NULL DEFAULT '',
                    `ip` varchar(64) NOT NULL DEFAULT '',
                    `date` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `vault_id` (`vault_id`),
                    KEY `date` (`date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Cofre: falha ao criar as tabelas: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }

    private static function encrypt(string $plain): ?string
    {
        return $plain === '' ? null : (string) (new GLPIKey())->encrypt($plain);
    }

    private static function decrypt(?string $enc): string
    {
        if ($enc === null || $enc === '') {
            return '';
        }
        try {
            return (string) (new GLPIKey())->decrypt($enc);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** @return array<string, mixed>|null */
    private static function get(int $id): ?array
    {
        global $DB;
        if ($id <= 0 || !self::ensureTables()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current();
        return is_array($row) ? $row : null;
    }

    public static function log(int $vaultId, string $action, string $name = ''): void
    {
        global $DB;
        if (!isset(self::ACTIONS[$action]) || !self::ensureTables()) {
            return;
        }
        if ($name === '' && $vaultId > 0) {
            $name = (string) (self::get($vaultId)['name'] ?? '');
        }
        $DB->insert(self::LOG_TABLE, [
            'vault_id' => $vaultId,
            'name'     => mb_substr($name, 0, 255),
            'users_id' => (int) Session::getLoginUserID(),
            'action'   => $action,
            'ip'       => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            'date'     => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Senha (ou observacoes) de um acesso, registrando no historico.
     *
     * @return array{password: string, username: string, notes: string}
     */
    public static function reveal(int $id, string $action): array
    {
        $row = self::get($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Acesso não encontrado.');
        }
        $action = in_array($action, ['view', 'copy', 'notes'], true) ? $action : 'view';
        self::log($id, $action, (string) $row['name']);
        return [
            'password' => $action === 'notes' ? '' : self::decrypt($row['password']),
            'username' => (string) $row['username'],
            'notes'    => $action === 'notes' ? self::decrypt($row['notes']) : '',
        ];
    }

    /**
     * Cria ou altera. Senha vazia na alteracao mantem a atual.
     *
     * @throws \InvalidArgumentException
     */
    public static function save(array $input): int
    {
        global $DB;
        if (!self::ensureTables()) {
            throw new \InvalidArgumentException('Não foi possível preparar o cofre.');
        }
        $id = (int) ($input['id'] ?? 0);
        $clean = static fn (string $k, int $max): string => mb_substr(trim(strip_tags((string) ($input[$k] ?? ''))), 0, $max);
        $name = $clean('name', 255);
        if ($name === '') {
            throw new \InvalidArgumentException('Informe o nome do acesso.');
        }
        $url = $clean('url', 500);
        if ($url !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) && preg_match('#^[\w.-]+\.[a-z]{2,}#i', $url) === 1) {
            $url = 'https://' . $url;
        }
        $password = (string) ($input['password'] ?? '');
        $notes = trim((string) ($input['notes'] ?? ''));
        $now = date('Y-m-d H:i:s');
        $me = (int) Session::getLoginUserID();
        $fields = [
            'name'         => $name,
            'category'     => $clean('category', 100),
            'url'          => $url,
            'username'     => $clean('username', 255),
            'notes'        => self::encrypt(mb_substr($notes, 0, 5000)),
            'users_id_mod' => $me,
            'date_mod'     => $now,
        ];
        if ($id > 0) {
            if (self::get($id) === null) {
                throw new \InvalidArgumentException('Acesso não encontrado.');
            }
            if ($password !== '') {
                $fields['password'] = self::encrypt($password);
                $fields['date_password'] = $now;
            }
            // Observacoes nao vem preenchidas na edicao: vazio sem carregar = manter
            if ($notes === '' && (string) ($input['notes_loaded'] ?? '') !== '1') {
                unset($fields['notes']);
            }
            $DB->update(self::TABLE, $fields, ['id' => $id]);
            self::log($id, 'update', $name);
            return $id;
        }
        $fields += [
            'password'          => self::encrypt($password),
            'date_password'     => $password !== '' ? $now : null,
            'users_id_creation' => $me,
            'date_creation'     => $now,
        ];
        $DB->insert(self::TABLE, $fields);
        $id = (int) $DB->insertId();
        self::log($id, 'create', $name);
        return $id;
    }

    /** @throws \InvalidArgumentException */
    public static function delete(int $id): void
    {
        global $DB;
        if (!self::canManage()) {
            throw new \InvalidArgumentException('Só o administrador do cofre pode excluir.');
        }
        $row = self::get($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Acesso não encontrado.');
        }
        $DB->delete(self::TABLE, ['id' => $id]);
        self::log($id, 'delete', (string) $row['name']);
    }

    /** @throws \InvalidArgumentException */
    public static function grant(int $userId): void
    {
        if (!self::canManage()) {
            throw new \InvalidArgumentException('Só o administrador do cofre libera pessoas.');
        }
        if ($userId <= 0 || countElementsInTable('glpi_users', ['id' => $userId, 'is_deleted' => 0]) === 0) {
            throw new \InvalidArgumentException('Escolha uma pessoa.');
        }
        self::saveAllowed(array_merge(self::allowedUsers(), [$userId]));
    }

    /** @throws \InvalidArgumentException */
    public static function revoke(int $userId): void
    {
        if (!self::canManage()) {
            throw new \InvalidArgumentException('Só o administrador do cofre tira pessoas.');
        }
        self::saveAllowed(array_values(array_diff(self::allowedUsers(), [$userId])));
    }

    /** @return list<array{date: string, who: string, action: string, ip: string, name: string}> */
    public static function history(int $vaultId = 0, int $limit = 40): array
    {
        global $DB;
        if (!self::ensureTables()) {
            return [];
        }
        $out = [];
        $where = $vaultId > 0 ? ['vault_id' => $vaultId] : [];
        foreach ($DB->request(['FROM' => self::LOG_TABLE, 'WHERE' => $where, 'ORDER' => ['date DESC', 'id DESC'], 'LIMIT' => $limit]) as $r) {
            $out[] = [
                'date'   => !empty($r['date']) ? date('d/m/Y H:i', strtotime((string) $r['date'])) : '',
                'who'    => TaskApproval::userName((int) $r['users_id']),
                'action' => self::ACTIONS[(string) $r['action']] ?? (string) $r['action'],
                'kind'   => (string) $r['action'],
                'ip'     => (string) $r['ip'],
                'name'   => (string) $r['name'],
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> dados da tela */
    public static function data(): array
    {
        global $DB;
        $items = [];
        $cats = [];
        if (self::ensureTables()) {
            foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => ['category', 'name']]) as $r) {
                $cat = (string) $r['category'];
                if ($cat !== '') {
                    $cats[$cat] = ($cats[$cat] ?? 0) + 1;
                }
                $host = (string) (parse_url((string) $r['url'], PHP_URL_HOST) ?: '');
                $items[] = [
                    'id'           => (int) $r['id'],
                    'name'         => (string) $r['name'],
                    'category'     => $cat,
                    'url'          => preg_match('#^https?://#i', (string) $r['url']) === 1 ? (string) $r['url'] : '',
                    'url_text'     => (string) $r['url'],
                    'host'         => $host,
                    'username'     => (string) $r['username'],
                    'has_password' => !empty($r['password']),
                    'has_notes'    => !empty($r['notes']),
                    'updated'      => !empty($r['date_mod']) ? date('d/m/Y', strtotime((string) $r['date_mod'])) : '',
                    'updated_by'   => (int) $r['users_id_mod'] > 0 ? TaskApproval::userName((int) $r['users_id_mod']) : '',
                    'pwd_age'      => !empty($r['date_password']) ? (int) floor((time() - strtotime((string) $r['date_password'])) / 86400) : null,
                    'q'            => mb_strtolower($r['name'] . ' ' . $cat . ' ' . $r['url'] . ' ' . $r['username']),
                ];
            }
        }
        ksort($cats, SORT_NATURAL | SORT_FLAG_CASE);
        $allowed = [];
        if (self::canManage()) {
            foreach (self::allowedUsers() as $uid) {
                $allowed[] = ['id' => $uid, 'name' => TaskApproval::userName($uid)];
            }
        }
        return [
            'items'       => $items,
            'categories'  => $cats,
            'can_manage'  => self::canManage(),
            'allowed'     => $allowed,
            'history'     => self::canManage() ? self::history(0, 60) : [],
            'csrf'        => Session::getNewCSRFToken(),
            'action'      => self::url(),
            'secret_url'  => self::secretUrl(),
            'css_url'     => Shell::assetUrl('css/app.css'),
        ];
    }
}
