<?php

namespace GlpiPlugin\Ativacentral;

use Config;
use Toolbox;

/**
 * Numero proprio dos chamados (#1, #2...), como o das melhorias.
 *
 * As melhorias tambem sao chamados do GLPI e ocupam os IDs; o protocolo
 * mostrado nas telas e nos e-mails e este numero, o ID do GLPI continua
 * por baixo (links, banco). Melhoria mostra o numero da melhoria.
 */
class TicketNumbers
{
    public const TABLE = 'glpi_plugin_ativacentral_ticketnumbers';

    private const MARKER = 'ticket_numbers_v1';

    /** @var array<int, int> */
    private static array $cache = [];

    /** Cria a tabela e numera uma vez os chamados que ja existem (pela ordem do ID). */
    public static function ensure(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                    `tickets_id` INT UNSIGNED NOT NULL,
                    `number` INT UNSIGNED NOT NULL,
                    PRIMARY KEY (`tickets_id`),
                    UNIQUE KEY `number` (`number`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }
            $ok = true;
            $cfg = Config::getConfigurationValues('plugin:ativacentral', [self::MARKER]);
            if (empty($cfg[self::MARKER])) {
                $n = (int) ($DB->request(['SELECT' => ['MAX' => 'number AS n'], 'FROM' => self::TABLE])->current()['n'] ?? 0);
                $imp = self::improvementIds();
                foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'ORDER' => 'id']) as $r) {
                    $id = (int) $r['id'];
                    if (isset($imp[$id]) || countElementsInTable(self::TABLE, ['tickets_id' => $id]) > 0) {
                        continue;
                    }
                    $DB->insert(self::TABLE, ['tickets_id' => $id, 'number' => ++$n]);
                }
                Config::setConfigurationValues('plugin:ativacentral', [self::MARKER => 1]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Numeracao dos chamados: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }

    /** Numero mostrado do chamado (melhoria = numero da melhoria). */
    public static function of(int $ticketId): int
    {
        return self::map([$ticketId])[$ticketId] ?? $ticketId;
    }

    /** "#12" */
    public static function label(int $ticketId): string
    {
        return '#' . self::of($ticketId);
    }

    /** "Chamado #12" ou "Melhoria #3" (avisos, e-mails). */
    public static function title(int $ticketId): string
    {
        return (Improvements::isImprovement($ticketId) ? 'Melhoria ' : 'Chamado ') . self::label($ticketId);
    }

    /**
     * Numeros de varios chamados de uma vez (listas). Chamado ainda sem
     * numero recebe o proximo.
     * @param iterable<int|string> $ids
     * @return array<int, int> id do GLPI => numero mostrado
     */
    public static function map(iterable $ids): array
    {
        global $DB;
        $want = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $want[$id] = true;
            }
        }
        $out = [];
        foreach (array_keys($want) as $id) {
            if (isset(self::$cache[$id])) {
                $out[$id] = self::$cache[$id];
                unset($want[$id]);
            }
        }
        if ($want === []) {
            return $out;
        }
        if (!self::ensure()) {
            foreach (array_keys($want) as $id) {
                $out[$id] = $id;
            }
            return $out;
        }
        $ids = array_keys($want);
        // Melhorias: numero proprio da melhoria
        foreach (self::improvementIds($ids) as $id => $num) {
            $out[$id] = $num > 0 ? $num : $id;
            unset($want[$id]);
        }
        if ($want !== []) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'number'], 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => array_keys($want)]]) as $r) {
                $out[(int) $r['tickets_id']] = (int) $r['number'];
                unset($want[(int) $r['tickets_id']]);
            }
            foreach (array_keys($want) as $id) {
                $out[$id] = self::assign($id) ?: $id;
            }
        }
        foreach ($out as $id => $num) {
            self::$cache[$id] = $num;
        }
        return $out;
    }

    /** ID do GLPI pelo numero digitado (chamado; melhoria pelo numero da melhoria nao entra). 0 = nao achou. */
    public static function idOf(int $number): int
    {
        global $DB;
        if ($number <= 0 || !self::ensure()) {
            return 0;
        }
        $r = $DB->request([
            'SELECT'     => 'n.tickets_id',
            'FROM'       => self::TABLE . ' AS n',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['n' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => ['n.number' => $number],
            'LIMIT'      => 1,
        ])->current();
        $id = (int) ($r['tickets_id'] ?? 0);
        return $id > 0 && !isset(self::improvementIds([$id])[$id]) ? $id : 0;
    }

    /**
     * Virou melhoria logo depois de aberto: devolve o numero se for o ultimo
     * dado, para a numeracao dos chamados nao ficar com buraco.
     *
     * @return int numero que ele tinha como chamado (0 = nenhum)
     */
    public static function release(int $ticketId): int
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensure()) {
            return 0;
        }
        $max = (int) ($DB->request(['SELECT' => ['MAX' => 'number AS n'], 'FROM' => self::TABLE])->current()['n'] ?? 0);
        $mine = $DB->request(['SELECT' => 'number', 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId]])->current();
        if ($mine && (int) $mine['number'] === $max) {
            $DB->delete(self::TABLE, ['tickets_id' => $ticketId]);
        }
        unset(self::$cache[$ticketId]);
        return (int) ($mine['number'] ?? 0);
    }

    /** Chamado apagado de vez: tira o numero. */
    public static function forget(int $ticketId): void
    {
        global $DB;
        if ($ticketId > 0 && self::ensure()) {
            $DB->delete(self::TABLE, ['tickets_id' => $ticketId]);
        }
        unset(self::$cache[$ticketId]);
    }

    /** Proximo numero para o chamado (seguro contra duas aberturas ao mesmo tempo). */
    private static function assign(int $ticketId): int
    {
        global $DB;
        if (countElementsInTable('glpi_tickets', ['id' => $ticketId]) === 0) {
            return 0;
        }
        // Numeros de chamados apagados de vez (fora do GLPI) ficam livres
        $DB->doQuery('DELETE n FROM `' . self::TABLE . '` n LEFT JOIN `glpi_tickets` t ON t.id = n.tickets_id WHERE t.id IS NULL');
        for ($try = 0; $try < 5; $try++) {
            $next = (int) ($DB->request(['SELECT' => ['MAX' => 'number AS n'], 'FROM' => self::TABLE])->current()['n'] ?? 0) + 1;
            $DB->doQuery('INSERT IGNORE INTO `' . self::TABLE . '` (`tickets_id`, `number`) VALUES (' . $ticketId . ', ' . $next . ')');
            $r = $DB->request(['SELECT' => 'number', 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId]])->current();
            if ($r) {
                return (int) $r['number'];
            }
        }
        return 0;
    }

    /**
     * @param list<int>|null $ids
     * @return array<int, int> chamados que sao melhoria => numero da melhoria
     */
    private static function improvementIds(?array $ids = null): array
    {
        global $DB;
        if (!$DB->tableExists('glpi_plugin_ativacentral_ticketkinds') || $ids === []) {
            return [];
        }
        $where = ['k.kind' => 'improvement'];
        if ($ids !== null) {
            $where['k.tickets_id'] = $ids;
        }
        $req = ['SELECT' => ['k.tickets_id'], 'FROM' => 'glpi_plugin_ativacentral_ticketkinds AS k', 'WHERE' => $where];
        if ($DB->tableExists(Improvements::TABLE)) {
            $req['SELECT'][] = 'i.number';
            $req['LEFT JOIN'] = [Improvements::TABLE . ' AS i' => ['ON' => ['k' => 'tickets_id', 'i' => 'tickets_id']]];
        }
        $out = [];
        foreach ($DB->request($req) as $r) {
            $out[(int) $r['tickets_id']] = (int) ($r['number'] ?? 0);
        }
        return $out;
    }

    /** Gancho item_get_datas dos e-mails: ##ticket.id## vira o numero; ##ticket.glpiid## = ID do GLPI. */
    public static function onNotificationData(\NotificationTarget $target): void
    {
        $item = $target->obj ?? null;
        if (!$item instanceof \Ticket || (int) $item->getID() <= 0) {
            return;
        }
        $id = (int) $item->getID();
        $target->data['##ticket.glpiid##'] = (string) $id;
        $target->data['##ticket.id##'] = (string) self::of($id);
        // Marcas de lado da conversa (USER_REPLY/ATENDENTE_REPLY) nunca aparecem no e-mail
        foreach (['followups', 'solutions', 'tasks'] as $list) {
            foreach ((array) ($target->data[$list] ?? []) as $i => $row) {
                foreach ((array) $row as $tag => $value) {
                    if (is_string($value) && stripos($value, '_REPLY') !== false) {
                        $target->data[$list][$i][$tag] = trim((string) preg_replace(
                            '/(?:<|&(?:amp;)*lt;)!--\s*(?:USER|ATENDENTE)_REPLY\s*--(?:>|&(?:amp;)*gt;)/i',
                            '',
                            $value
                        ));
                    }
                }
            }
        }
    }
}
