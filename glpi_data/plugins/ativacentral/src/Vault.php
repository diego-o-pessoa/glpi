<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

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
 * Quem entra: so o T.I. (membros do setor de T.I. cadastrado em Gestores,
 * o mesmo das melhorias, e o gestor dele). Excluir: T.I. com direito de
 * alterar a configuracao.
 */
final class Vault
{
    public const TABLE = 'glpi_plugin_ativacentral_vault';
    public const LOG_TABLE = 'glpi_plugin_ativacentral_vaultlog';

    public const ACTIONS = [
        'create' => 'Cadastrou',
        'update' => 'Alterou',
        'view'   => 'Viu a senha',
        'copy'   => 'Copiou a senha',
        'notes'  => 'Viu as observações',
        'delete' => 'Excluiu',
        'confirm' => 'Confirmou que a senha continua',
        'vpn_view' => 'Viu a senha da VPN',
        'vpn_copy' => 'Copiou a senha da VPN',
        'vpnf_add' => 'Anexou arquivo da VPN',
        'vpnf_get' => 'Baixou arquivo da VPN',
        'vpnf_del' => 'Tirou arquivo da VPN',
        'sheet'   => 'Enviou a senha para a planilha',
        'unlock'  => 'Abriu o cofre com a senha',
        'lock_fail' => 'Errou a senha do cofre',
        'lock_set' => 'Definiu a senha do cofre',
        'lock_change' => 'Trocou a senha do cofre',
    ];

    public static function url(): string
    {
        return Shell::url('/front/vault.php');
    }

    public static function secretUrl(): string
    {
        return Shell::url('/front/vault.secret.php');
    }

    /** Membro do T.I. (setor das melhorias em Gestores) ou gestor dele. */
    public static function isTI(int $userId = 0): bool
    {
        $userId = $userId > 0 ? $userId : (int) Session::getLoginUserID();
        if ($userId <= 0) {
            return false;
        }
        // O menu pergunta em toda pagina: uma consulta por requisicao
        static $cache = [];
        return $cache[$userId] ??= in_array($userId, Managers::improvementTeam(), true) || in_array($userId, Managers::improvementApprovers(), true);
    }

    /** Exclui acessos: T.I. com direito de alterar a configuracao. */
    public static function canManage(): bool
    {
        return self::canView() && (bool) Session::haveRight('config', UPDATE);
    }

    /** So o T.I. entra no cofre. */
    public static function canView(): bool
    {
        return Session::getCurrentInterface() === 'central' && self::isTI();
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
                    `branch` varchar(100) NOT NULL DEFAULT '',
                    PRIMARY KEY (`id`),
                    KEY `category` (`category`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->fieldExists(self::TABLE, 'pwd_days')) {
                // Validade da senha (dias) e ultima conferencia (troca ou "continua a mesma")
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `pwd_days` smallint unsigned NULL DEFAULT NULL, ADD `pwd_checked` timestamp NULL DEFAULT NULL");
            }
            if (!$DB->fieldExists(self::TABLE, 'kind')) {
                // Tipo do registro: '' = acesso (equipamento/sistema), 'user' = conta de
                // usuario da Ativa (aba propria). ref = matricula/filial, sem segredo, para busca
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `kind` varchar(20) NOT NULL DEFAULT '', ADD `ref` varchar(255) NOT NULL DEFAULT '', ADD KEY `kind` (`kind`)");
            }
            if (!$DB->fieldExists(self::TABLE, 'branch')) {
                // Filial de cada acesso (criada na hora)
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `branch` varchar(100) NOT NULL DEFAULT ''");
            }
            if (!$DB->fieldExists(self::TABLE, 'sheet')) {
                // Usuarios da Ativa: aba da planilha de origem (todos/Usuarios), datas,
                // login do Protheus e VPN (senha da VPN criptografada como a outra)
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `sheet` varchar(60) NOT NULL DEFAULT '', ADD `admission` date NULL DEFAULT NULL, ADD `dismissal` date NULL DEFAULT NULL, ADD `protheus_user` varchar(255) NOT NULL DEFAULT '', ADD `vpn_user` varchar(255) NOT NULL DEFAULT '', ADD `vpn_password` text NULL");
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
        $action = in_array($action, ['view', 'copy', 'notes', 'vpn_view', 'vpn_copy', 'sheet'], true) ? $action : 'view';
        self::log($id, $action, (string) $row['name']);
        if (str_starts_with($action, 'vpn_')) {
            return ['password' => self::decrypt($row['vpn_password'] ?? null), 'username' => (string) ($row['vpn_user'] ?? ''), 'notes' => ''];
        }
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
            'branch'       => self::branchName($clean('branch', 100)),
            'pwd_days'     => ($days = (int) ($input['pwd_days'] ?? 0)) > 0 ? min($days, 3650) : null,
            'notes'        => self::encrypt(mb_substr($notes, 0, 5000)),
            'users_id_mod' => $me,
            'date_mod'     => $now,
        ];
        if (array_key_exists('kind', $input)) {
            $fields['kind'] = ($input['kind'] ?? '') === 'user' ? 'user' : '';
        }
        if (array_key_exists('ref', $input)) {
            $fields['ref'] = $clean('ref', 255);
        }
        // Campos dos Usuarios da Ativa (so quando vierem no envio)
        foreach (['sheet' => 60, 'protheus_user' => 255, 'vpn_user' => 255] as $k => $max) {
            if (array_key_exists($k, $input)) {
                $fields[$k] = $clean($k, $max);
            }
        }
        foreach (['admission', 'dismissal'] as $k) {
            if (array_key_exists($k, $input)) {
                $d = trim((string) $input[$k]);
                $fields[$k] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 ? $d : null;
            }
        }
        $vpnPassword = (string) ($input['vpn_password'] ?? '');
        if ($id > 0) {
            if ($vpnPassword !== '') {
                $fields['vpn_password'] = self::encrypt($vpnPassword);
            }
            if (self::get($id) === null) {
                throw new \InvalidArgumentException('Acesso não encontrado.');
            }
            if ($password !== '') {
                $fields['password'] = self::encrypt($password);
                $fields['date_password'] = $now;
                $fields['pwd_checked'] = $now;
            }
            // Importacao sem a coluna de validade mantem a atual
            if (!array_key_exists('pwd_days', $input)) {
                unset($fields['pwd_days']);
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
            'vpn_password'      => self::encrypt($vpnPassword),
            'password'          => self::encrypt($password),
            'date_password'     => $password !== '' ? $now : null,
            'pwd_checked'       => $password !== '' ? $now : null,
            'users_id_creation' => $me,
            'date_creation'     => $now,
        ];
        $DB->insert(self::TABLE, $fields);
        $id = (int) $DB->insertId();
        self::log($id, 'create', $name);
        return $id;
    }

    /** A senha continua a mesma: o prazo da validade recomeca hoje. @throws \InvalidArgumentException */
    public static function confirm(int $id): void
    {
        global $DB;
        $row = self::get($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Acesso não encontrado.');
        }
        $DB->update(self::TABLE, ['pwd_checked' => date('Y-m-d H:i:s')], ['id' => $id]);
        self::log($id, 'confirm', (string) $row['name']);
    }

    /**
     * Situacao da validade: ok, soon (ate 7 dias), expired; null sem validade.
     *
     * @param array<string, mixed> $r
     * @return array{state: string, left: int, due: string, days: int}|null
     */
    private static function validity(array $r): ?array
    {
        $days = (int) ($r['pwd_days'] ?? 0);
        if ($days <= 0 || empty($r['password'])) {
            return null;
        }
        $base = (string) ($r['pwd_checked'] ?: ($r['date_password'] ?: ($r['date_creation'] ?? '')));
        if ($base === '') {
            return null;
        }
        $due = strtotime(date('Y-m-d', strtotime($base)) . ' +' . $days . ' days');
        $left = (int) floor(($due - strtotime(date('Y-m-d'))) / 86400);
        return [
            'state' => $left < 0 ? 'expired' : ($left <= 7 ? 'soon' : 'ok'),
            'left'  => $left,
            'due'   => date('d/m/Y', $due),
            'days'  => $days,
        ];
    }

    /** @throws \InvalidArgumentException */
    public static function delete(int $id): void
    {
        global $DB;
        if (!self::canManage()) {
            throw new \InvalidArgumentException('Só o T.I. com acesso à configuração pode excluir.');
        }
        $row = self::get($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Acesso não encontrado.');
        }
        VaultVpn::purge($id);
        $DB->delete(self::TABLE, ['id' => $id]);
        self::log($id, 'delete', (string) $row['name']);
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

    /** Grupos de categoria: chave => [nome, icone]; a cor fica no CSS (is-sec, is-net...). */
    public const CAT_GROUPS = [
        'sec' => ['Segurança', 'ti-shield'],
        'net' => ['Rede', 'ti-network'],
        'tel' => ['Telefonia', 'ti-phone'],
        'sys' => ['Sistemas', 'ti-apps'],
        'oth' => ['Outros', 'ti-dots'],
    ];

    /** Categoria (texto livre) -> [grupo, icone], por palavra-chave. */
    private const CAT_RULES = [
        ['camera|dvr|nvr|nvd|cftv', 'sec', 'ti-video'],
        ['controle de acesso|facial|catraca|interfone', 'sec', 'ti-scan-eye'],
        ['alarme', 'sec', 'ti-alarm'],
        ['firewall', 'net', 'ti-shield-lock'],
        ['roteador|router|mikrotik', 'net', 'ti-router'],
        ['switch', 'net', 'ti-switch-horizontal'],
        ['wi-?fi|access point|unifi', 'net', 'ti-wifi'],
        ['vpn', 'net', 'ti-lock'],
        ['pabx|central telef', 'tel', 'ti-server-2'],
        ['telefon|voip|ramal', 'tel', 'ti-phone'],
        ['servidor|storage|nas', 'sys', 'ti-server'],
        ['portal|site|web', 'sys', 'ti-world'],
        ['banco', 'sys', 'ti-building-bank'],
        ['e-?mail|microsoft|365', 'sys', 'ti-mail'],
        ['sistema|software|erp|protheus', 'sys', 'ti-apps'],
        ['impressora', 'oth', 'ti-printer'],
        ['nobreak', 'oth', 'ti-battery-charging'],
    ];

    /** Cores fixas das filiais conhecidas; as outras pegam da paleta pelo nome. */
    private const BRANCH_COLORS = [
        'matriz' => '#4a6cf7', 'limeira' => '#0d9488', 'ribeirao preto' => '#ea580c', 'uberlandia' => '#c026d3',
    ];
    private const PALETTE = ['#0891b2', '#16a34a', '#dc2626', '#9333ea', '#ca8a04', '#db2777', '#2563eb', '#65a30d', '#7c3aed', '#0f766e'];

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @return array{group: string, icon: string} */
    public static function categoryInfo(string $category): array
    {
        $n = self::norm($category);
        if ($n !== '') {
            foreach (self::CAT_RULES as [$re, $group, $icon]) {
                if (preg_match('/' . $re . '/u', $n) === 1) {
                    return ['group' => $group, 'icon' => $icon];
                }
            }
        }
        return ['group' => 'oth', 'icon' => 'ti-key'];
    }

    public static function branchColor(string $branch): string
    {
        $n = self::norm($branch);
        if ($n === '') {
            // Grupo Ativa (vale para todas as filiais): azul-marinho da marca
            return '#1a2340';
        }
        return self::BRANCH_COLORS[$n] ?? self::PALETTE[abs(crc32($n)) % count(self::PALETTE)];
    }

    /**
     * Filiais do combo: so os Locais do GLPI "Ativa Locação - Cidade", com o
     * nome da cidade ("Limeira"), na ordem de Branch::ORDER.
     *
     * @return list<string>
     */
    public static function branchOptions(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        foreach ($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_locations', 'ORDER' => 'name']) as $r) {
            if (preg_match('/^\s*ativa\s+loca[cç][aã]o\s*[-–—:]\s*(.+?)\s*$/iu', (string) $r['name'], $m) === 1) {
                $out[self::norm($m[1])] = $m[1];
            }
        }
        $out = Branch::sorted($out);
        return $cache = array_values($out);
    }

    /** Grafia unica: "limeira" vira "Limeira" se ja existir assim. */
    private static function branchName(string $branch): string
    {
        // "Ativa Locação - Limeira" (planilha) vira so "Limeira"
        $branch = trim((string) preg_replace('/^\s*ativa\s+loca[cç][aã]o\s*[-–—:]\s*/iu', '', $branch));
        if ($branch === '') {
            return '';
        }
        foreach (self::branchOptions() as $opt) {
            if (self::norm($opt) === self::norm($branch)) {
                return $opt;
            }
        }
        return $branch;
    }

    /**
     * Uma vez: acessos sem filial ganham a filial que aparece no nome
     * ("Facial Interfone Limeira", "DVR LIMEIRA (ESCRITORIO)").
     */
    private static function fillBranches(): void
    {
        global $DB;
        $done = (string) (\Config::getConfigurationValues(Settings::CONTEXT, ['vault_branch_v1'])['vault_branch_v1'] ?? '');
        if ($done === '1') {
            return;
        }
        $known = ['Matriz', 'Limeira', 'Ribeirão Preto', 'Uberlândia'];
        foreach (self::branchOptions() as $opt) {
            $known[] = $opt;
        }
        // Nomes mais longos primeiro ("Ribeirao Preto" antes de "Preto")
        usort($known, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => self::TABLE, 'WHERE' => ['branch' => '']]) as $r) {
            $name = ' ' . self::norm((string) $r['name']) . ' ';
            foreach ($known as $b) {
                $nb = self::norm($b);
                if (mb_strlen($nb) >= 4 && preg_match('/[^a-z0-9]' . preg_quote($nb, '/') . '[^a-z0-9]/u', $name) === 1) {
                    $DB->update(self::TABLE, ['branch' => $b], ['id' => (int) $r['id']]);
                    break;
                }
            }
        }
        \Config::setConfigurationValues(Settings::CONTEXT, ['vault_branch_v1' => '1']);
    }

    /** @return array<string, mixed> dados da tela */
    public static function usersUrl(): string
    {
        return Shell::url('/front/vault.users.php');
    }

    /**
     * Aba Usuarios da Ativa: contas dos colaboradores (Microsoft 365 etc.).
     * A lista nunca traz a senha.
     *
     * @return list<array<string, mixed>>
     */
    public static function users(): array
    {
        global $DB;
        $out = [];
        if (!self::ensureTables()) {
            return $out;
        }
        $vpnFiles = VaultVpn::counts();
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['kind' => 'user'], 'ORDER' => ['date_creation DESC', 'id DESC']]) as $r) {
            $out[] = [
                'id'           => (int) $r['id'],
                'name'         => (string) $r['name'],
                'category'     => (string) $r['category'],
                'username'     => (string) $r['username'],
                'url'          => preg_match('#^https?://#i', (string) $r['url']) === 1 ? (string) $r['url'] : '',
                'ref'          => (string) $r['ref'],
                'branch'       => (string) $r['branch'],
                'branch_color' => self::branchColor((string) $r['branch']),
                'sheet'        => (string) ($r['sheet'] ?? ''),
                'admission'    => (string) ($r['admission'] ?? ''),
                'admission_br' => !empty($r['admission']) ? date('d/m/Y', strtotime((string) $r['admission'])) : '',
                'dismissal'    => (string) ($r['dismissal'] ?? ''),
                'dismissal_br' => !empty($r['dismissal']) ? date('d/m/Y', strtotime((string) $r['dismissal'])) : '',
                'protheus_user' => (string) ($r['protheus_user'] ?? ''),
                'vpn_user'     => (string) ($r['vpn_user'] ?? ''),
                'vpn_files'    => $vpnFiles[(int) $r['id']] ?? 0,
                'has_vpn_password' => !empty($r['vpn_password']),
                'date_mod'     => (string) ($r['date_mod'] ?? $r['date_creation'] ?? ''),
                'has_password' => !empty($r['password']),
                'has_notes'    => !empty($r['notes']),
                'created'      => !empty($r['date_creation']) ? date('d/m/Y', strtotime((string) $r['date_creation'])) : '',
                'updated'      => !empty($r['date_mod']) ? date('d/m/Y', strtotime((string) $r['date_mod'])) : '',
                'updated_by'   => (int) $r['users_id_mod'] > 0 ? TaskApproval::userName((int) $r['users_id_mod']) : '',
                'q'            => mb_strtolower($r['name'] . ' ' . $r['username'] . ' ' . $r['ref'] . ' ' . $r['branch'] . ' ' . $r['category'] . ' ' . ($r['sheet'] ?? '') . ' ' . ($r['protheus_user'] ?? '') . ' ' . ($r['vpn_user'] ?? '')),
            ];
        }
        return $out;
    }

    /** Conta de usuario ja guardada pelo login (e-mail): id ou 0. */
    public static function userByLogin(string $login): int
    {
        global $DB;
        if (!self::ensureTables() || $login === '') {
            return 0;
        }
        $r = $DB->request(['SELECT' => 'id', 'FROM' => self::TABLE, 'WHERE' => ['kind' => 'user', 'username' => $login], 'LIMIT' => 1])->current();
        return (int) ($r['id'] ?? 0);
    }

    public static function data(): array
    {
        global $DB;
        $items = [];
        $branches = [];
        $cats = [];
        if (self::ensureTables()) {
            self::fillBranches();
            // Contas de usuario da Ativa ficam na aba propria (Vault::users)
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['kind' => ''], 'ORDER' => ['name']]) as $r) {
                $cat = (string) $r['category'];
                $info = self::categoryInfo($cat);
                $branch = (string) ($r['branch'] ?? '');
                $bkey = $branch !== '' ? self::norm($branch) : '_none';
                $branches[$bkey] ??= ['key' => $bkey, 'name' => $branch !== '' ? $branch : 'Grupo Ativa', 'color' => self::branchColor($branch), 'count' => 0];
                $branches[$bkey]['count']++;
                $ckey = $cat !== '' ? $cat : 'Sem categoria';
                $cats[$info['group']][$ckey] ??= ['name' => $ckey, 'icon' => $info['icon'], 'count' => 0];
                $cats[$info['group']][$ckey]['count']++;
                $host = (string) (parse_url((string) $r['url'], PHP_URL_HOST) ?: '');
                $items[] = [
                    'id'           => (int) $r['id'],
                    'name'         => (string) $r['name'],
                    'category'     => $cat,
                    'cat_key'      => $ckey,
                    'cat_group'    => $info['group'],
                    'cat_icon'     => $info['icon'],
                    'branch'       => $branch,
                    'branch_key'   => $bkey,
                    'branch_color' => self::branchColor($branch),
                    'url'          => preg_match('#^https?://#i', (string) $r['url']) === 1 ? (string) $r['url'] : '',
                    'url_text'     => (string) $r['url'],
                    'host'         => $host,
                    'username'     => (string) $r['username'],
                    'has_password' => !empty($r['password']),
                    'has_notes'    => !empty($r['notes']),
                    'updated'      => !empty($r['date_mod']) ? date('d/m/Y', strtotime((string) $r['date_mod'])) : '',
                    'updated_by'   => (int) $r['users_id_mod'] > 0 ? TaskApproval::userName((int) $r['users_id_mod']) : '',
                    'pwd_days'     => (int) ($r['pwd_days'] ?? 0),
                    'validity'     => self::validity($r),
                    'q'            => mb_strtolower($r['name'] . ' ' . $cat . ' ' . $branch . ' ' . $r['url'] . ' ' . $r['username']),
                ];
            }
        }
        // Filiais na ordem de Branch::ORDER, "Grupo Ativa" (sem filial, vale para todas) por ultimo
        uasort($branches, static fn (array $a, array $b): int => ($a['key'] === '_none') <=> ($b['key'] === '_none') ?: Branch::compare($a['name'], $b['name']));
        $groups = [];
        foreach (self::CAT_GROUPS as $g => [$label, $icon]) {
            if (!empty($cats[$g])) {
                $list = array_values($cats[$g]);
                usort($list, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
                $groups[] = ['key' => $g, 'label' => $label, 'icon' => $icon, 'cats' => $list];
            }
        }
        $catNames = [];
        foreach ($items as $it) {
            if ($it['category'] !== '') {
                $catNames[$it['category']] = true;
            }
        }
        // Sugestoes da categoria: as usadas + as comuns
        foreach (['Câmera', 'Controle de acesso', 'Firewall', 'Roteador', 'Switch', 'Wi-Fi', 'Telefonia', 'PABX', 'Servidor', 'Sistema', 'Portal web', 'Banco', 'E-mail', 'Impressora', 'Nobreak', 'Outro'] as $c) {
            $catNames[$c] = true;
        }
        $catNames = array_keys($catNames);
        natcasesort($catNames);
        return [
            'items'       => $items,
            // Senhas que passaram da validade (aviso no topo)
            'expired'     => count(array_filter($items, static fn (array $it): bool => ($it['validity']['state'] ?? '') === 'expired')),
            'branches'    => array_values($branches),
            'cat_groups'  => $groups,
            'categories'  => array_values($catNames),
            'branch_options' => self::branchOptions(),
            'can_manage'  => self::canManage(),
            'lock_idle'   => 15,
            'history'     => self::history(0, 60),
            'csrf'        => Session::getNewCSRFToken(),
            'action'      => self::url(),
            'users_url'   => self::usersUrl(),
            'secret_url'  => self::secretUrl(),
            'css_url'     => Shell::assetUrl('css/app.css'),
        ];
    }
}
