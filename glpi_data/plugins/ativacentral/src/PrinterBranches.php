<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Toolbox;

/**
 * Filial de cada impressora do Ativa Print (abertura guiada de Impressoras).
 *
 * Mais forte: a varredura da rede feita pelo computador do gestor de cada
 * filial (Gestores): uma vez por dia o GLPI pede ao Workspace dele para
 * procurar as impressoras da rede local; quem respondeu e da filial onde a
 * maquina esta agora (roteador da filial no Ativa Rede; em casa nao vale).
 *
 * O agente Ativa Workspace manda as impressoras de rede instaladas em cada
 * maquina (IP); aqui fica quem tem cada IP. A filial da impressora sai, nesta
 * ordem: do local/setor/nome dela; das maquinas que a usam (filial da maquina
 * no Ativa Rede, a mais comum); das maquinas da mesma rede /24 (so se todas
 * forem da mesma filial); das regras de IP do Ativa Rede. O resultado fica na
 * coluna `branch` do Ativa Print, para valer mesmo sem leitura nova.
 */
final class PrinterBranches
{
    public const SEEN = 'glpi_plugin_ativacentral_printerseen';
    public const NET = 'glpi_plugin_ativacentral_printernet';
    /** Uma varredura por dia em cada computador de gestor. */
    private const SCAN_EVERY = 86400;
    private const PRINT = 'glpi_plugin_ativaprint_printers';
    private const MACHINES = 'glpi_plugin_ativarede_machines';

    /** Impressoras instaladas numa maquina (inventario do Workspace). */
    public static function seen(int $computersId, array $printers): void
    {
        global $DB;
        if ($computersId <= 0) {
            return;
        }
        try {
            self::ensure();
            $DB->delete(self::SEEN, ['computers_id' => $computersId]);
            $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
            $done = [];
            foreach (array_slice($printers, 0, 40) as $p) {
                $ip = is_array($p) ? trim((string) ($p['ip'] ?? '')) : '';
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || isset($done[$ip])) {
                    continue;
                }
                $done[$ip] = true;
                $DB->insert(self::SEEN, [
                    'ip' => $ip, 'computers_id' => $computersId,
                    'name' => mb_substr((string) ($p['name'] ?? ''), 0, 120), 'date_mod' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Impressoras do Workspace: ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Filial (Branch::rank) de cada impressora do Ativa Print pelo IP:
     * id => rank (100 = nao sabe). Grava o nome da filial achada no Ativa Print.
     *
     * @param array<int, array{ip: string, text: string, stored: string}> $printers id => dados
     */
    public static function ranks(array $printers): array
    {
        global $DB;
        $byScan = self::scanBranches();
        $byIp = self::agentVotes();
        $bySubnet = self::subnetBranches();
        $out = [];
        foreach ($printers as $id => $p) {
            $name = '';
            $rank = Branch::rank($p['text']);
            // Varredura do gestor: so vale se o IP foi achado numa filial so
            if ($rank === 100 && isset($byScan[$p['ip']]) && count($byScan[$p['ip']]) === 1) {
                $name = (string) array_key_first($byScan[$p['ip']]);
            }
            if ($rank === 100 && $name === '' && isset($byIp[$p['ip']])) {
                arsort($byIp[$p['ip']]);
                $name = (string) array_key_first($byIp[$p['ip']]);
            }
            $net = implode('.', array_slice(explode('.', $p['ip']), 0, 3));
            if ($rank === 100 && $name === '' && isset($bySubnet[$net]) && count($bySubnet[$net]['names']) === 1 && $bySubnet[$net]['count'] >= 2) {
                $name = (string) array_key_first($bySubnet[$net]['names']);
            }
            if ($rank === 100 && $name === '' && class_exists(\GlpiPlugin\Ativarede\Branches::class)) {
                try {
                    $name = \GlpiPlugin\Ativarede\Branches::byIp($p['ip']);
                } catch (\Throwable $e) {
                    $name = '';
                }
            }
            if ($rank === 100 && $name !== '') {
                $rank = Branch::rank($name);
            }
            // Sem nada novo: vale a filial gravada antes
            if ($rank === 100 && $p['stored'] !== '') {
                $rank = Branch::rank($p['stored']);
            }
            $out[$id] = $rank;
            $found = $rank !== 100 ? Branch::ORDER[$rank] : '';
            if ($found !== '' && $found !== $p['stored']) {
                try {
                    $DB->update(self::PRINT, ['branch' => $found], ['id' => (int) $id]);
                } catch (\Throwable $e) {
                    // coluna ainda nao existe: tudo bem
                }
            }
        }
        return $out;
    }

    /** O computador e de um gestor de filial e a ultima varredura tem mais de um dia? */
    public static function wantsScan(int $computersId, $lastScan): bool
    {
        global $DB;
        $at = is_array($lastScan) ? (int) ($lastScan['at'] ?? 0) : 0;
        if ($at > time() - self::SCAN_EVERY) {
            return false;
        }
        return self::managerOf($computersId) > 0;
    }

    /** Gestor (Gestores) que usa o computador: dono no cadastro ou pela VPN; 0 = nenhum. */
    public static function managerOf(int $computersId): int
    {
        global $DB;
        if (!$DB->tableExists(Managers::TABLE)) {
            return 0;
        }
        $pc = $DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_computers', 'WHERE' => ['id' => $computersId], 'LIMIT' => 1])->current();
        $ids = [(int) ($pc['users_id'] ?? 0)];
        try {
            $ids[] = CertRequests::userByVpn($computersId);
        } catch (\Throwable $e) {
        }
        foreach (array_unique(array_filter($ids)) as $uid) {
            if (countElementsInTable(Managers::TABLE, ['users_id' => $uid]) > 0) {
                return $uid;
            }
        }
        return 0;
    }

    /** Ultima varredura do computador (diagnostico): quando, achadas, filial ou motivo. */
    public static function scanStatus(int $computersId): array
    {
        $v = \Config::getConfigurationValues('plugin:ativacentral', ['printer_scan_' . $computersId]);
        $d = json_decode((string) ($v['printer_scan_' . $computersId] ?? ''), true);
        return is_array($d) ? $d : [];
    }

    private static function saveStatus(int $computersId, array $st): void
    {
        \Config::setConfigurationValues('plugin:ativacentral', ['printer_scan_' . $computersId => json_encode($st, JSON_UNESCAPED_UNICODE)]);
    }

    /** Resultado da varredura: IPs achados = filial da rede onde a maquina esta agora. */
    public static function scanned(int $computersId, array $scan): void
    {
        global $DB;
        $at = (int) ($scan['at'] ?? 0);
        if ($at < time() - 3 * 86400 || !$DB->tableExists(self::MACHINES)) {
            return;
        }
        self::ensure();
        $last = $DB->request(['SELECT' => ['scanned_at'], 'FROM' => self::NET, 'WHERE' => ['computers_id' => $computersId], 'ORDER' => 'scanned_at DESC', 'LIMIT' => 1])->current();
        $when = date('Y-m-d H:i:s', $at);
        if (is_array($last) && (string) $last['scanned_at'] >= $when) {
            return; // ja gravada
        }
        // Filial da rede atual: roteador da filial (em casa nao tem nome = nao vale)
        $found = array_values(array_filter(array_map('trim', array_map('strval', (array) ($scan['found'] ?? []))), static fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        // Maquina no Ativa Rede: pelo computador ou pelo nome
        $pc = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_computers', 'WHERE' => ['id' => $computersId], 'LIMIT' => 1])->current();
        $host = $pc ? mb_strtolower(explode('.', trim((string) $pc['name']))[0]) : '';
        $where = $host !== '' ? ['OR' => [['computers_id' => $computersId], ['hostname' => $host], ['hostname' => ['LIKE', $host . '.%']]]] : ['computers_id' => $computersId];
        $m = $DB->request(['SELECT' => ['gateway_mac', 'gateway_ip'], 'FROM' => self::MACHINES, 'WHERE' => $where, 'ORDER' => 'last_report DESC', 'LIMIT' => 1])->current();
        $branch = '';
        if (is_array($m) && class_exists(\GlpiPlugin\Ativarede\Branches::class) && (string) $m['gateway_mac'] !== '') {
            $branch = \GlpiPlugin\Ativarede\Branches::networkBranch((string) $m['gateway_mac'], (string) $m['gateway_ip'], '', '');
        }
        $st = ['at' => $when, 'ip' => (string) ($scan['local_ip'] ?? ''), 'found' => count($found), 'branch' => $branch];
        if ($branch === '') {
            $st['why'] = !is_array($m) ? 'Computador não encontrado no Ativa Rede' : ((string) $m['gateway_mac'] === '' ? 'Ativa Rede sem o roteador desta máquina' : 'Roteador desta rede não é de nenhuma filial (fora da empresa?)');
            self::saveStatus($computersId, $st);
            return;
        }
        self::saveStatus($computersId, $st);
        $DB->delete(self::NET, ['computers_id' => $computersId]);
        foreach (array_slice($found, 0, 100) as $ip) {
            $DB->insert(self::NET, ['ip' => $ip, 'branch' => mb_substr($branch, 0, 64), 'computers_id' => $computersId, 'scanned_at' => $when]);
        }
    }

    /** ip => [filial => true] pelas varreduras dos ultimos 60 dias. */
    private static function scanBranches(): array
    {
        global $DB;
        $out = [];
        try {
            if (!$DB->tableExists(self::NET)) {
                return [];
            }
            foreach ($DB->request([
                'SELECT' => ['ip', 'branch'], 'FROM' => self::NET,
                'WHERE'  => ['scanned_at' => ['>', date('Y-m-d H:i:s', time() - 60 * 86400)]],
            ]) as $r) {
                $out[(string) $r['ip']][(string) $r['branch']] = true;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** Cria a tabela das impressoras vistas e a coluna branch do Ativa Print. */
    public static function ensure(): void
    {
        global $DB;
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (!$DB->tableExists(self::SEEN)) {
            $DB->doQuery('CREATE TABLE `' . self::SEEN . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `ip` varchar(45) NOT NULL DEFAULT '',
                `computers_id` int unsigned NOT NULL DEFAULT '0',
                `name` varchar(120) NOT NULL DEFAULT '',
                `date_mod` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `ip` (`ip`),
                KEY `computers_id` (`computers_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        if (!$DB->tableExists(self::NET)) {
            $DB->doQuery('CREATE TABLE `' . self::NET . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `ip` varchar(45) NOT NULL DEFAULT '',
                `branch` varchar(64) NOT NULL DEFAULT '',
                `computers_id` int unsigned NOT NULL DEFAULT '0',
                `scanned_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `ip` (`ip`),
                KEY `computers_id` (`computers_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        if ($DB->tableExists(self::PRINT) && !$DB->fieldExists(self::PRINT, 'branch')) {
            $DB->doQuery('ALTER TABLE `' . self::PRINT . "` ADD `branch` varchar(64) NOT NULL DEFAULT ''");
        }
    }

    /** ip => [filial => quantas maquinas], pelas maquinas que tem a impressora instalada. */
    private static function agentVotes(): array
    {
        global $DB;
        $out = [];
        try {
            if (!$DB->tableExists(self::SEEN) || !$DB->tableExists(self::MACHINES) || !$DB->fieldExists(self::MACHINES, 'last_known_branch')) {
                return [];
            }
            foreach ($DB->request([
                'SELECT'     => ['s.ip', 'm.last_known_branch'],
                'FROM'       => self::SEEN . ' AS s',
                'INNER JOIN' => [self::MACHINES . ' AS m' => ['ON' => ['m' => 'computers_id', 's' => 'computers_id']]],
                'WHERE'      => ['m.last_known_branch' => ['<>', '']],
            ]) as $r) {
                $b = (string) $r['last_known_branch'];
                $out[(string) $r['ip']][$b] = ($out[(string) $r['ip']][$b] ?? 0) + 1;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** rede /24 => [names => filiais das maquinas nela, count]. */
    private static function subnetBranches(): array
    {
        global $DB;
        $out = [];
        try {
            if (!$DB->tableExists(self::MACHINES) || !$DB->fieldExists(self::MACHINES, 'last_known_branch')) {
                return [];
            }
            foreach ($DB->request([
                'SELECT' => ['ip', 'last_known_branch'],
                'FROM'   => self::MACHINES,
                'WHERE'  => ['last_known_branch' => ['<>', ''], 'ip' => ['<>', '']],
            ]) as $r) {
                $net = implode('.', array_slice(explode('.', (string) $r['ip']), 0, 3));
                $out[$net]['names'][(string) $r['last_known_branch']] = true;
                $out[$net]['count'] = ($out[$net]['count'] ?? 0) + 1;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** Filial (rank) pela maquina do usuario no Ativa Rede; 100 = nao sabe. */
    public static function userMachineRank(int $uid): int
    {
        global $DB;
        try {
            if (!$DB->tableExists(self::MACHINES) || !$DB->fieldExists(self::MACHINES, 'last_known_branch')) {
                return 100;
            }
            foreach ($DB->request([
                'SELECT'     => ['m.last_known_branch'],
                'FROM'       => self::MACHINES . ' AS m',
                'INNER JOIN' => ['glpi_computers AS c' => ['ON' => ['c' => 'id', 'm' => 'computers_id']]],
                'WHERE'      => ['c.users_id' => $uid, 'c.is_deleted' => 0, 'm.last_known_branch' => ['<>', '']],
                'ORDER'      => 'm.last_report DESC',
                'LIMIT'      => 1,
            ]) as $r) {
                return Branch::rank((string) $r['last_known_branch']);
            }
        } catch (\Throwable $e) {
            return 100;
        }
        return 100;
    }
}
