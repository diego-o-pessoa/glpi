<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativawallpaper;

use Glpi\DBAL\QueryExpression;
use Throwable;

/**
 * Grupos do wallpaper: Administrativo (todos) e Comercial.
 *
 * Quem e do Comercial vem do setor Comercial do Ativa Ramal (lido no maximo
 * 1x por hora) e de pessoas adicionadas a mao. Pessoa tirada da lista fica
 * marcada (removed = 1) e o Ramal nao a traz de volta.
 *
 * O computador entra no Comercial quando o nome da VPN dele (nome e
 * sobrenome) bate com uma pessoa ativa da lista. O grupo fica gravado no
 * cliente (wp_group) e a API entrega o wallpaper do grupo.
 */
final class Groups
{
    public const ADM = 'adm';
    public const COM = 'com';
    public const LABELS = [self::ADM => 'Administrativo', self::COM => 'Comercial'];

    public const TABLE = 'glpi_plugin_ativawallpaper_commercial';
    private const CLIENTS = 'glpi_plugin_ativawallpaper_clients';
    private const WALLPAPERS = 'glpi_plugin_ativawallpaper_wallpapers';
    private const RAMAL_EVERY = 3600;
    private const SYNC_EVERY = 600;

    private static bool $schemaOk = false;

    /** T.I. (Ativa Central) ou quem configura o GLPI: pode ler o Ramal na hora. */
    public static function isTI(): bool
    {
        if (\Session::haveRight('config', UPDATE)) {
            return true;
        }
        try {
            return class_exists(\GlpiPlugin\Ativacentral\Vault::class) && \GlpiPlugin\Ativacentral\Vault::isTI();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function normalize(?string $group): string
    {
        return $group === self::COM ? self::COM : self::ADM;
    }

    /** Colunas e tabela criadas na hora (marcador groups_v1). */
    public static function ensureSchema(): void
    {
        global $DB;
        if (self::$schemaOk) {
            return;
        }
        self::$schemaOk = true;
        if (ConfigService::get('groups_v1') === '1') {
            return;
        }
        try {
            if (!$DB->fieldExists(self::WALLPAPERS, 'wp_group')) {
                $DB->doQuery('ALTER TABLE `' . self::WALLPAPERS . "` ADD `wp_group` varchar(8) NOT NULL DEFAULT 'adm', ADD KEY `wp_group` (`wp_group`)");
            }
            if (!$DB->fieldExists(self::CLIENTS, 'wp_group')) {
                $DB->doQuery('ALTER TABLE `' . self::CLIENTS . "` ADD `wp_group` varchar(8) NOT NULL DEFAULT 'adm', ADD `vpn_name` varchar(128) DEFAULT NULL, ADD KEY `wp_group` (`wp_group`)");
            }
            $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(128) NOT NULL,
                `name_key` varchar(128) NOT NULL,
                `source` varchar(8) NOT NULL DEFAULT 'ramal',
                `ramal` varchar(32) DEFAULT NULL,
                `removed` tinyint NOT NULL DEFAULT '0',
                `users_id` int unsigned NOT NULL DEFAULT '0',
                `date_creation` datetime DEFAULT NULL,
                `date_mod` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `name_key` (`name_key`),
                KEY `removed` (`removed`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            ConfigService::set(['groups_v1' => '1']);
        } catch (Throwable $e) {
            self::$schemaOk = false;
        }
    }

    /** "Diego Oliveira Pessoa" -> "diego pessoa" (sem acento, nome + ultimo sobrenome). */
    public static function key(string $name): string
    {
        $name = (string) preg_replace('/\(.*?\)|\s-\s.*$/u', ' ', $name);
        $low = mb_strtolower($name, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $low = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($low, \Normalizer::FORM_D));
        }
        $ascii = (string) preg_replace('/[^a-z]+/', ' ', strtr($low, ['ç' => 'c', 'ñ' => 'n']));
        $parts = array_values(array_filter(explode(' ', $ascii), static fn (string $p): bool => strlen($p) >= 2
            && !in_array($p, ['da', 'de', 'do', 'das', 'dos', 'e'], true)));
        if ($parts === []) {
            return '';
        }
        return count($parts) > 1 ? $parts[0] . ' ' . end($parts) : $parts[0];
    }

    /** Nome mostrado: nome + ultimo sobrenome com maiusculas. */
    public static function firstLast(string $name): string
    {
        $name = (string) preg_replace('/\(.*?\)|\s-\s.*$|\d+/u', ' ', $name);
        $parts = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: [], static fn (string $p): bool => mb_strlen($p) >= 2
            && !in_array(mb_strtolower($p), ['da', 'de', 'do', 'das', 'dos'], true)));
        $out = count($parts) > 1 ? $parts[0] . ' ' . end($parts) : ($parts[0] ?? '');
        return mb_convert_case(mb_strtolower($out, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    /** Lista do Comercial (inclusive as tiradas). */
    public static function members(bool $withRemoved = false): array
    {
        global $DB;
        self::ensureSchema();
        $rows = [];
        $where = $withRemoved ? [] : ['removed' => 0];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'name ASC']) as $r) {
            $rows[] = $r;
        }
        return $rows;
    }

    /** Pessoas do setor Comercial no Ativa Ramal: nome => ramal. */
    public static function ramalPeople(): array
    {
        if (!class_exists(\GlpiPlugin\Ativaramal\TwApi::class) || !class_exists(\GlpiPlugin\Ativaramal\Dashboard::class)) {
            return [];
        }
        try {
            [$rows] = \GlpiPlugin\Ativaramal\Dashboard::extensionIndex(\GlpiPlugin\Ativaramal\TwApi::extensions(), null);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (stripos((string) ($row['setor'] ?? ''), 'comercial') === false) {
                continue;
            }
            $name = trim((string) ($row['pessoa'] ?? '')) ?: trim((string) ($row['nome'] ?? ''));
            // Ramal sem pessoa ("Ramal 1501", "Comercial 2") nao vale.
            $name = trim((string) preg_replace('/\d+/', '', $name));
            if (self::key($name) === '' || preg_match('/^(ramal|comercial|fila|sala|recep)/i', $name) === 1) {
                continue;
            }
            $out[$name] = (string) ($row['ramal'] ?? '');
        }
        return $out;
    }

    /**
     * Traz do Ramal quem ainda nao esta na lista (no maximo 1x por hora, ou na
     * hora com $force). Quem foi tirado continua tirado.
     */
    public static function pullRamal(bool $force = false): int
    {
        global $DB;
        self::ensureSchema();
        $last = (int) ConfigService::get('groups_ramal_at');
        if (!$force && $last > time() - self::RAMAL_EVERY) {
            return 0;
        }
        ConfigService::set(['groups_ramal_at' => (string) time()]);
        $known = [];
        foreach ($DB->request(['SELECT' => ['name_key'], 'FROM' => self::TABLE]) as $r) {
            $known[(string) $r['name_key']] = true;
        }
        $added = 0;
        $now = ServerClock::now();
        foreach (self::ramalPeople() as $name => $ramal) {
            $key = self::key($name);
            if ($key === '' || isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $DB->insert(self::TABLE, [
                'name' => self::firstLast($name), 'name_key' => $key, 'source' => 'ramal',
                'ramal' => $ramal, 'date_creation' => $now, 'date_mod' => $now,
            ]);
            $added++;
        }
        return $added;
    }

    /** Adiciona a mao (volta quem tinha sido tirado). */
    public static function add(string $name, int $usersId = 0): bool
    {
        global $DB;
        self::ensureSchema();
        $key = self::key($name);
        if ($key === '') {
            return false;
        }
        $now = ServerClock::now();
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['name_key' => $key], 'LIMIT' => 1])->current();
        if (is_array($row)) {
            $DB->update(self::TABLE, ['removed' => 0, 'source' => 'manual', 'users_id' => $usersId, 'date_mod' => $now], ['id' => $row['id']]);
        } else {
            $DB->insert(self::TABLE, [
                'name' => self::firstLast($name), 'name_key' => $key, 'source' => 'manual',
                'users_id' => $usersId, 'date_creation' => $now, 'date_mod' => $now,
            ]);
        }
        return true;
    }

    /** Tira da lista; o Ramal nao traz de novo. */
    public static function remove(int $id): void
    {
        global $DB;
        self::ensureSchema();
        $DB->update(self::TABLE, ['removed' => 1, 'date_mod' => ServerClock::now()], ['id' => $id]);
    }

    /**
     * Nome da VPN (nome + sobrenome) de cada cliente: perfil da VPN do
     * inventario do Ativa Workspace (MachineGuid) ou do Ativa Rede (nome do computador).
     *
     * @return array<int, string> id do cliente => nome
     */
    public static function vpnNames(array $clients): array
    {
        global $DB;
        $byGuid = [];
        $byHost = [];
        $idOf = [];
        foreach ($clients as $c) {
            $g = strtolower(trim((string) $c['machine_guid']));
            if ($g === '') {
                continue;
            }
            $byGuid[$g] = [];
            $idOf[$g] = (int) $c['id'];
            $byHost[strtolower(explode('.', trim((string) $c['hostname']))[0])][] = $g;
        }
        if ($byGuid === []) {
            return [];
        }
        $inv = 'glpi_plugin_ativaworkspace_inventory';
        if ($DB->tableExists($inv)) {
            $vpnExpr = new QueryExpression("IF(JSON_VALID(" . $DB->quoteName('data') . "), JSON_UNQUOTE(JSON_EXTRACT(" . $DB->quoteName('data') . ", '$.network.vpn.profile')), NULL) AS " . $DB->quoteName('vpn'));
            $seen = [];
            foreach (array_chunk(array_keys($byGuid), 300) as $chunk) {
                foreach ($DB->request(['SELECT' => ['machine_guid', $vpnExpr], 'FROM' => $inv, 'WHERE' => ['machine_guid' => $chunk], 'ORDER' => 'reported_at DESC']) as $r) {
                    $g = strtolower(trim((string) $r['machine_guid']));
                    if (isset($seen[$g]) || !isset($byGuid[$g])) {
                        continue;
                    }
                    $seen[$g] = true;
                    $profile = (string) ($r['vpn'] ?? '');
                    foreach (explode(',', $profile === 'null' ? '' : $profile) as $p) {
                        if (trim($p) !== '') {
                            $byGuid[$g][] = trim($p);
                        }
                    }
                }
            }
        }
        $rede = 'glpi_plugin_ativarede_machines';
        if ($DB->tableExists($rede) && $DB->fieldExists($rede, 'vpn_profile')) {
            foreach ($DB->request(['SELECT' => ['hostname', 'vpn_profile'], 'FROM' => $rede, 'WHERE' => ['NOT' => ['vpn_profile' => '']], 'ORDER' => 'last_report DESC']) as $r) {
                $guids = $byHost[strtolower(explode('.', trim((string) $r['hostname']))[0])] ?? [];
                // Nome de computador repetido: nao da para saber qual e qual.
                if (count($guids) !== 1 || $byGuid[$guids[0]] !== []) {
                    continue;
                }
                $byGuid[$guids[0]] = [trim((string) $r['vpn_profile'])];
            }
        }
        $out = [];
        foreach ($byGuid as $g => $profiles) {
            foreach ($profiles as $profile) {
                $name = self::nameFromProfile($profile);
                if ($name !== '') {
                    $out[$idOf[$g]] = self::firstLast($name);
                    break;
                }
            }
        }
        return $out;
    }

    private static function nameFromProfile(string $profile): string
    {
        if (class_exists(\GlpiPlugin\Ativarede\PersonName::class)) {
            return \GlpiPlugin\Ativarede\PersonName::fromVpnProfile($profile);
        }
        $profile = (string) preg_replace('/\.(ovpn|conf)$/i', '', trim(basename(str_replace('\\', '/', $profile))));
        $pos = strrpos($profile, '-');
        $user = $pos === false ? $profile : substr($profile, $pos + 1);
        $tokens = array_values(array_filter(preg_split('/[^a-z]+/', (string) preg_replace('/\d+/', '', strtolower($user))) ?: [], 'strlen'));
        while (count($tokens) > 1 && in_array($tokens[0], ['atv', 'ativa', 'vpn'], true)) {
            array_shift($tokens);
        }
        return count($tokens) > 1 ? implode(' ', $tokens) : '';
    }

    /**
     * Le o Ramal (1x por hora), acha o nome da VPN de cada computador e grava o
     * grupo. Roda no maximo a cada 10 min (ou na hora com $force).
     */
    public static function sync(bool $force = false, bool $withRamal = true): void
    {
        global $DB;
        self::ensureSchema();
        if (!$force && (int) ConfigService::get('groups_sync_at') > time() - self::SYNC_EVERY) {
            return;
        }
        ConfigService::set(['groups_sync_at' => (string) time()]);
        try {
            if ($withRamal) {
                self::pullRamal();
            }
        } catch (Throwable $e) {
            // Sem Ramal a lista atual continua valendo.
        }
        $keys = [];
        foreach (self::members() as $m) {
            $keys[(string) $m['name_key']] = true;
        }
        $clients = [];
        foreach ($DB->request(['SELECT' => ['id', 'machine_guid', 'hostname', 'wp_group', 'vpn_name'], 'FROM' => self::CLIENTS]) as $c) {
            $clients[] = $c;
        }
        $names = self::vpnNames($clients);
        $changed = false;
        foreach ($clients as $c) {
            $id = (int) $c['id'];
            $name = $names[$id] ?? '';
            $group = $name !== '' && isset($keys[self::key($name)]) ? self::COM : self::ADM;
            $update = [];
            if ($group !== (string) $c['wp_group']) {
                $update['wp_group'] = $group;
                // Muda o wallpaper: aplica na proxima checagem.
                $update['force_reapply'] = 1;
                $changed = true;
            }
            if ($name !== '' && $name !== (string) ($c['vpn_name'] ?? '')) {
                $update['vpn_name'] = $name;
            }
            if ($update !== []) {
                $DB->update(self::CLIENTS, $update, ['id' => $id]);
            }
        }
        if ($changed) {
            ConfigService::rotatePublicationRevision();
        }
    }

    /** Computadores de cada grupo. */
    public static function counts(): array
    {
        global $DB;
        self::ensureSchema();
        $out = [self::ADM => 0, self::COM => 0];
        foreach ($DB->request([
            'SELECT' => ['wp_group', new QueryExpression('COUNT(*) AS total')],
            'FROM' => self::CLIENTS, 'WHERE' => ['revoked_at' => null], 'GROUPBY' => ['wp_group'],
        ]) as $r) {
            $out[self::normalize((string) $r['wp_group'])] += (int) $r['total'];
        }
        return $out;
    }

    /**
     * Lista do card "Quem e do Comercial": cada pessoa com o(s) computador(es)
     * achado(s) pelo nome da VPN.
     */
    public static function panel(): array
    {
        global $DB;
        self::ensureSchema();
        $pcs = [];
        foreach ($DB->request(['SELECT' => ['id', 'hostname', 'vpn_name', 'last_check', 'next_check_at'], 'FROM' => self::CLIENTS,
            'WHERE' => ['revoked_at' => null, 'NOT' => ['vpn_name' => null]]]) as $c) {
            $pcs[self::key((string) $c['vpn_name'])][] = [
                'hostname' => (string) $c['hostname'],
                'online'   => DashboardService::isOnline($c),
            ];
        }
        $rows = [];
        foreach (self::members() as $m) {
            $found = $pcs[(string) $m['name_key']] ?? [];
            $rows[] = [
                'id'       => (int) $m['id'],
                'name'     => (string) $m['name'],
                'source'   => (string) $m['source'],
                'ramal'    => (string) ($m['ramal'] ?? ''),
                'computers' => $found,
                'linked'   => $found !== [],
            ];
        }
        $removed = count(self::members(true)) - count($rows);
        return [
            'rows'     => $rows,
            'total'    => count($rows),
            'linked'   => count(array_filter($rows, static fn (array $r): bool => $r['linked'])),
            'manual'   => count(array_filter($rows, static fn (array $r): bool => $r['source'] === 'manual')),
            'removed'  => $removed,
            'ramal_at' => (int) ConfigService::get('groups_ramal_at'),
        ];
    }

    /**
     * Pessoas para "Adicionar pessoas": nomes da VPN dos computadores e usuarios
     * ativos do GLPI (nome + sobrenome), sem repetir.
     *
     * @return list<array{name: string, key: string, in: bool, pc: string}>
     */
    public static function candidates(): array
    {
        global $DB;
        self::ensureSchema();
        $in = [];
        foreach (self::members() as $m) {
            $in[(string) $m['name_key']] = true;
        }
        $list = [];
        foreach ($DB->request(['SELECT' => ['vpn_name', 'hostname'], 'FROM' => self::CLIENTS,
            'WHERE' => ['revoked_at' => null, 'NOT' => ['vpn_name' => null]]]) as $c) {
            $key = self::key((string) $c['vpn_name']);
            if ($key !== '' && !isset($list[$key])) {
                $list[$key] = ['name' => (string) $c['vpn_name'], 'key' => $key, 'in' => isset($in[$key]), 'pc' => (string) $c['hostname']];
            }
        }
        foreach ($DB->request(['SELECT' => ['firstname', 'realname', 'name'], 'FROM' => 'glpi_users',
            'WHERE' => ['is_active' => 1, 'is_deleted' => 0, 'NOT' => ['realname' => ['', null]]]]) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            $full = trim((string) preg_replace('/\s+-\s+.*$/u', '', $full));
            $key = self::key($full);
            if ($key === '' || !str_contains($key, ' ') || isset($list[$key]) || strtolower((string) $u['name']) === 'jarbas') {
                continue;
            }
            $list[$key] = ['name' => self::firstLast($full), 'key' => $key, 'in' => isset($in[$key]), 'pc' => ''];
        }
        $list = array_values($list);
        usort($list, static fn (array $a, array $b): int => strcoll(self::key($a['name']), self::key($b['name'])) ?: strcmp($a['name'], $b['name']));
        return $list;
    }
}
