<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Computer;
use Glpi\DBAL\QueryExpression;
use Session;
use Toolbox;

/**
 * Lista de Computadores no estilo do Ativa Central (front/computers.php).
 * Cabe na tela (colunas juntas em duas linhas), sem Entidade nem Ultima
 * atualizacao. O usuario vem da VPN da maquina (Workspace ou Ativa Rede),
 * como nos certificados, com link para o usuario do GLPI.
 */
final class ComputersList
{
    public static function url(): string
    {
        return Shell::url('/front/computers.php');
    }

    public static function classicUrl(): string
    {
        return Shell::glpiUrl('/front/computer.php?classic=1');
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        global $DB;
        $where = ['c.is_deleted' => 0, 'c.is_template' => 0];
        $entities = getEntitiesRestrictCriteria('c', '', '', true);
        $rows = [];
        foreach ($DB->request([
            'SELECT'    => [
                'c.id', 'c.name', 'c.serial', 'c.otherserial', 'c.contact', 'c.users_id',
                'm.name AS manufacturer', 'cm.name AS model', 'ct.name AS type',
                's.completename AS state', 'l.completename AS location',
            ],
            'FROM'      => 'glpi_computers AS c',
            'LEFT JOIN' => [
                'glpi_manufacturers AS m'   => ['ON' => ['c' => 'manufacturers_id', 'm' => 'id']],
                'glpi_computermodels AS cm' => ['ON' => ['c' => 'computermodels_id', 'cm' => 'id']],
                'glpi_computertypes AS ct'  => ['ON' => ['c' => 'computertypes_id', 'ct' => 'id']],
                'glpi_states AS s'          => ['ON' => ['c' => 'states_id', 's' => 'id']],
                'glpi_locations AS l'       => ['ON' => ['c' => 'locations_id', 'l' => 'id']],
            ],
            'WHERE'     => $entities === [] ? $where : [$where, $entities],
            'ORDER'     => 'c.name ASC',
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $ids = array_keys($rows) ?: [0];

        // Sistema operacional
        $os = [];
        foreach ($DB->request([
            'SELECT'    => ['io.items_id', 'o.name AS os', 'v.name AS version'],
            'FROM'      => 'glpi_items_operatingsystems AS io',
            'LEFT JOIN' => [
                'glpi_operatingsystems AS o'         => ['ON' => ['io' => 'operatingsystems_id', 'o' => 'id']],
                'glpi_operatingsystemversions AS v' => ['ON' => ['io' => 'operatingsystemversions_id', 'v' => 'id']],
            ],
            'WHERE'     => ['io.itemtype' => 'Computer', 'io.items_id' => $ids],
        ]) as $r) {
            $os[(int) $r['items_id']] ??= self::osName((string) $r['os']);
        }

        // Grupo (setor) do computador
        $groups = [];
        if ($DB->tableExists('glpi_groups_items')) {
            foreach ($DB->request([
                'SELECT'     => ['gi.items_id', 'g.name'],
                'FROM'       => 'glpi_groups_items AS gi',
                'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gi' => 'groups_id', 'g' => 'id']]],
                'WHERE'      => ['gi.itemtype' => 'Computer', 'gi.items_id' => $ids, 'gi.type' => 1],
            ]) as $r) {
                $groups[(int) $r['items_id']][] = (string) $r['name'];
            }
        }

        // Conta do Windows (Guardian) e quando falou por ultimo
        $windows = [];
        $online = [];
        $guardian = 'glpi_plugin_ativaguardian_machines';
        if ($DB->tableExists($guardian) && $DB->fieldExists($guardian, 'computers_id')) {
            foreach ($DB->request(['SELECT' => ['computers_id', 'username', 'last_contact'], 'FROM' => $guardian, 'WHERE' => ['computers_id' => $ids], 'ORDER' => 'last_contact ASC']) as $r) {
                $pc = (int) $r['computers_id'];
                $windows[$pc] = (string) $r['username'];
                $online[$pc] = (string) $r['last_contact'];
            }
        }

        // Sem VPN (tabela diferente, erro no banco) a lista abre assim mesmo
        try {
            $vpn = self::vpnProfiles($rows);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Computadores (VPN): ' . $e->getMessage() . "\n");
            $vpn = [];
        }
        $users = self::userIndex();

        $list = [];
        $kpi = ['total' => 0, 'notebook' => 0, 'desktop' => 0, 'win10' => 0, 'no_user' => 0];
        foreach ($rows as $id => $r) {
            // Usuario pela VPN: nome do perfil -> pessoa do GLPI (so se for uma so)
            $vpnName = '';
            $userId = 0;
            foreach ($vpn[$id] ?? [] as $profile) {
                $v = CertRequests::vpnUser($profile);
                if ($v === '') {
                    continue;
                }
                $vpnName = $v;
                $userId = self::matchUser($users, $v);
                if ($userId > 0) {
                    break;
                }
            }
            $type = (string) $r['type'];
            $isNote = preg_match('/note|lap|port/i', $type) === 1;
            $osName = $os[$id] ?? '';
            $last = $online[$id] ?? '';
            $kpi['total']++;
            $kpi[$isNote ? 'notebook' : 'desktop']++;
            $kpi['win10'] += str_contains($osName, 'Windows 10') ? 1 : 0;
            $kpi['no_user'] += $userId > 0 ? 0 : 1;
            $loc = (string) $r['location'];
            $list[] = [
                'id'        => $id,
                'name'      => (string) $r['name'],
                'url'       => ComputerPage::url($id),
                'type'      => $type,
                'is_note'   => $isNote,
                'inventory' => (string) $r['otherserial'],
                'serial'    => (string) $r['serial'],
                'maker'     => self::makerName((string) $r['manufacturer']),
                'model'     => (string) $r['model'],
                'os'        => $osName,
                'state'     => (string) $r['state'],
                'location'  => $loc !== '' ? trim((string) preg_replace('/^.*>\s*/', '', $loc)) : '',
                'location_full' => str_replace(' > ', ' › ', $loc),
                'group'     => implode(', ', $groups[$id] ?? []),
                'user_id'   => $userId,
                'user_name' => $userId > 0 ? $users['names'][$userId] : '',
                'user_url'  => $userId > 0 ? Shell::glpiUrl('/front/user.form.php?id=' . $userId) : '',
                'vpn'       => $vpnName,
                'windows'   => $windows[$id] ?? (string) $r['contact'],
                'online'    => $last !== '' && strtotime($last) > time() - 3600,
                'last_seen' => $last !== '' ? date('d/m/Y H:i', strtotime($last)) : '',
            ];
        }

        $count = static function (string $key) use ($list): array {
            $out = [];
            foreach ($list as $c) {
                $k = $c[$key] !== '' ? $c[$key] : '(vazio)';
                $out[$k] = ($out[$k] ?? 0) + 1;
            }
            ksort($out);
            return $out;
        };
        return [
            'computers' => $list,
            'kpis'      => $kpi,
            'states'    => $count('state'),
            'oses'      => $count('os'),
            'locations' => Branch::sortedKeys($count('location')),
            'new_url'   => Computer::canCreate() ? Shell::glpiUrl('/front/computer.form.php') : '',
            'classic_url' => self::classicUrl(),
            'css_url'   => Shell::assetUrl('css/app.css'),
        ];
    }

    /**
     * Pessoa de um computador pela VPN (mesma regra da lista), para a tela do
     * computador. Nome aproximado so para mostrar.
     *
     * @return array{user_id: int, name: string, vpn: string, profile: string}
     */
    public static function personFor(int $id, string $name): array
    {
        try {
            $vpn = self::vpnProfiles([$id => ['name' => $name]]);
        } catch (\Throwable $e) {
            $vpn = [];
        }
        $users = self::userIndex();
        $out = ['user_id' => 0, 'name' => '', 'vpn' => '', 'profile' => ''];
        foreach ($vpn[$id] ?? [] as $profile) {
            $v = CertRequests::vpnUser($profile);
            if ($v === '') {
                continue;
            }
            $out['vpn'] = $v;
            $out['profile'] = $profile;
            $uid = self::matchUser($users, $v);
            if ($uid > 0) {
                return ['user_id' => $uid, 'name' => $users['names'][$uid], 'vpn' => $v, 'profile' => $profile];
            }
        }
        return $out;
    }

    /**
     * Pessoa de cada computador pela VPN, de uma vez (0 = nao achou).
     *
     * @param array<int, string> $computers id => nome
     * @return array{users: array<int, int>, names: array<int, string>}
     */
    public static function peopleFor(array $computers): array
    {
        $index = self::userIndex();
        $users = [];
        try {
            $vpn = self::vpnProfiles(array_map(static fn (string $n): array => ['name' => $n], $computers));
        } catch (\Throwable $e) {
            $vpn = [];
        }
        foreach ($vpn as $id => $profiles) {
            foreach ($profiles as $profile) {
                $v = CertRequests::vpnUser($profile);
                $uid = $v === '' ? 0 : self::matchUser($index, $v);
                if ($uid > 0) {
                    $users[$id] = $uid;
                    break;
                }
            }
        }
        return ['users' => $users, 'names' => $index['names']];
    }

    /**
     * Perfis da VPN de cada computador, de uma vez: inventario do Workspace
     * (o mais novo) e, sem ele, o Ativa Rede (pelo computador ou pelo nome).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, list<string>>
     */
    private static function vpnProfiles(array $rows): array
    {
        global $DB;
        $out = [];
        $ids = array_keys($rows) ?: [0];
        $inv = 'glpi_plugin_ativaworkspace_inventory';
        if ($DB->tableExists($inv)) {
            $done = [];
            // So o perfil da VPN, lido pelo MySQL: o inventario inteiro (programas,
            // certificados...) de todas as maquinas nao cabe na memoria do PHP.
            $vpnExpr = new QueryExpression("IF(JSON_VALID(" . $DB->quoteName('data') . "), JSON_UNQUOTE(JSON_EXTRACT(" . $DB->quoteName('data') . ", '$.network.vpn.profile')), NULL) AS " . $DB->quoteName('vpn'));
            foreach ($DB->request(['SELECT' => ['computers_id', $vpnExpr], 'FROM' => $inv, 'WHERE' => ['computers_id' => $ids], 'ORDER' => 'reported_at DESC']) as $r) {
                $pc = (int) $r['computers_id'];
                if (isset($done[$pc])) {
                    continue;
                }
                $done[$pc] = true;
                $profile = (string) ($r['vpn'] ?? '');
                foreach (explode(',', $profile === 'null' ? '' : $profile) as $p) {
                    if (trim($p) !== '') {
                        $out[$pc][] = trim($p);
                    }
                }
            }
        }
        $rede = 'glpi_plugin_ativarede_machines';
        if ($DB->tableExists($rede) && $DB->fieldExists($rede, 'vpn_profile')) {
            $byHost = [];
            foreach ($rows as $id => $r) {
                $byHost[mb_strtolower(explode('.', trim((string) $r['name']))[0])] = $id;
            }
            foreach ($DB->request(['SELECT' => ['computers_id', 'hostname', 'vpn_profile'], 'FROM' => $rede, 'WHERE' => ['NOT' => ['vpn_profile' => '']], 'ORDER' => 'last_report DESC']) as $r) {
                $pc = (int) $r['computers_id'];
                if ($pc <= 0 || !isset($rows[$pc])) {
                    $pc = $byHost[mb_strtolower(explode('.', trim((string) $r['hostname']))[0])] ?? 0;
                }
                if ($pc > 0 && !isset($out[$pc]) && trim((string) $r['vpn_profile']) !== '') {
                    $out[$pc] = [trim((string) $r['vpn_profile'])];
                }
            }
        }
        return $out;
    }

    /**
     * Nomes possiveis de cada pessoa ativa (mesma regra de CertRequests::userByVpn).
     *
     * @return array{by_name: array<string, list<int>>, names: array<int, string>}
     */
    public static function userIndex(): array
    {
        global $DB;
        $by = [];
        $names = [];
        $norm = static function (string $t): string {
            // Igual a CertRequests::norm
            if (str_contains($t, '\\')) {
                $t = substr($t, strrpos($t, '\\') + 1);
            }
            $t = explode('@', $t)[0];
            $t = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t);
            return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($t));
        };
        foreach ($DB->request(['SELECT' => ['id', 'name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1, 'is_deleted' => 0]]) as $u) {
            $id = (int) $u['id'];
            $first = (string) $u['firstname'];
            $last = (string) $u['realname'];
            $keys = [$norm((string) $u['name']), $norm(trim($first . ' ' . $last)), $norm(trim($last . ' ' . $first))];
            $tokens = array_values(array_filter(preg_split('/\s+/u', trim($first . ' ' . $last)) ?: []));
            for ($i = 1; $i < count($tokens); $i++) {
                $keys[] = $norm($tokens[0] . ' ' . $tokens[$i]);
            }
            foreach (array_unique(array_filter($keys)) as $k) {
                $by[$k][] = $id;
            }
            // Nome e sobrenome, sem o " - Ativa Locacao"
            $full = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', trim($first . ' ' . $last)));
            if ($full === '') {
                $full = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', (string) $u['name']));
            }
            $parts = preg_split('/\s+/u', $full) ?: [$full];
            $names[$id] = count($parts) > 1 ? $parts[0] . ' ' . end($parts) : $full;
        }
        return ['by_name' => $by, 'names' => $names];
    }

    /**
     * Pessoa do GLPI pelo nome da VPN (ja normalizado): igual primeiro; se nao
     * achar, aceita grafia parecida ("ednapedroso" = "Edna Pedrozo": s/z, y/i,
     * letra dobrada, ph/f, k/c, w/v e ate 1 letra diferente), so se der uma
     * pessoa so. Usado so para mostrar o nome, nunca em checagem de seguranca.
     *
     * @param array{by_name: array<string, list<int>>, names: array<int, string>} $users
     */
    public static function matchUser(array $users, string $key): int
    {
        if ($key === '') {
            return 0;
        }
        $hits = array_values(array_unique($users['by_name'][$key] ?? []));
        if (count($hits) === 1) {
            return $hits[0];
        }
        if ($hits !== [] || strlen($key) < 6) {
            return 0;
        }
        $sound = self::soundKey($key);
        $found = [];
        foreach ($users['by_name'] as $k => $ids) {
            $k = (string) $k;
            if (abs(strlen($k) - strlen($key)) > 2 || $k[0] !== $key[0]) {
                continue;
            }
            $ks = self::soundKey($k);
            if ($ks === $sound || levenshtein($ks, $sound) <= 1) {
                foreach ($ids as $id) {
                    $found[$id] = true;
                }
            }
        }
        return count($found) === 1 ? (int) array_key_first($found) : 0;
    }

    /** Forma "falada" do nome: junta grafias que soam igual. */
    private static function soundKey(string $t): string
    {
        $t = strtr($t, ['ph' => 'f', 'th' => 't', 'ch' => 'x', 'sh' => 'x', 'z' => 's', 'y' => 'i', 'w' => 'v', 'k' => 'c', 'q' => 'c']);
        return (string) preg_replace('/(.)\1+/', '$1', $t);
    }

    /** "Microsoft Windows 11 Pro" -> "Windows 11 Pro". */
    private static function osName(string $os): string
    {
        return trim((string) preg_replace('/^Microsoft\s+/i', '', $os));
    }

    /** "Dell Inc." -> "Dell"; "LENOVO" -> "Lenovo". */
    private static function makerName(string $m): string
    {
        $m = trim((string) preg_replace('/[,\s]+(inc|corp|corporation|ltd|co)\.?$/i', '', trim($m)));
        return $m === mb_strtoupper($m) && mb_strlen($m) > 3 ? mb_convert_case($m, MB_CASE_TITLE) : $m;
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('computer', READ);
    }
}
