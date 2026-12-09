<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Toolbox;

/**
 * Filial de cada impressora do Ativa Print (abertura guiada de Impressoras).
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
        $byIp = self::agentVotes();
        $bySubnet = self::subnetBranches();
        $out = [];
        foreach ($printers as $id => $p) {
            $name = '';
            $rank = Branch::rank($p['text']);
            if ($rank === 100 && isset($byIp[$p['ip']])) {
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
