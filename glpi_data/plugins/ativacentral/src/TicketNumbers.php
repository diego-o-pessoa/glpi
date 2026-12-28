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
    /** Correcao unica: importacao desfeita deixou o chamado seguinte em #90 no lugar de #46. */
    private const GAP_MARKER = 'ticket_numbers_gap_v1';
    /** Buraco a fechar: a partir de tantos numeros seguidos (excluir um ou outro nao muda os demais). */
    private const GAP = 5;
    public const LOG_FIELD = 'Número do chamado';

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
            $cfg = Config::getConfigurationValues('plugin:ativacentral', [self::MARKER, self::GAP_MARKER]);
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
            if (empty($cfg[self::GAP_MARKER])) {
                Config::setConfigurationValues('plugin:ativacentral', [self::GAP_MARKER => 1]);
                self::closeGaps();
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
        // Os que viraram melhoria tem outra numeracao: nao empurram a dos chamados
        $imp = self::improvementIds();
        foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => self::TABLE, 'ORDER' => 'number DESC']) as $r) {
            if (!isset($imp[(int) $r['tickets_id']])) {
                break;
            }
            $DB->delete(self::TABLE, ['tickets_id' => (int) $r['tickets_id']]);
        }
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

    // ------------------------------------------------------------------
    // Ordem pela data de abertura (importacao do TomTicket)
    // ------------------------------------------------------------------

    /**
     * Como ficam os numeros com os chamados na ordem da abertura: os numeros em
     * uso sao os mesmos, so mudam de dono (o mais antigo fica com o menor).
     * Melhorias tem numeracao propria e ficam de fora.
     *
     * @param array<string, string> $coming chamados que ainda vao entrar: chave => data de abertura (Y-m-d H:i:s)
     * @return list<array{id:int, key:string, name:string, date:string, old:int, new:int}> na ordem dos numeros
     */
    public static function plan(array $coming = []): array
    {
        global $DB;
        if (!self::ensure()) {
            return [];
        }
        $imp = self::improvementIds();
        // Quem ainda nao apareceu em nenhuma tela recebe o numero agora
        $new = [];
        foreach ($DB->request([
            'SELECT'    => 't.id',
            'FROM'      => 'glpi_tickets AS t',
            'LEFT JOIN' => [self::TABLE . ' AS n' => ['ON' => ['n' => 'tickets_id', 't' => 'id']]],
            'WHERE'     => ['n.tickets_id' => null],
            'ORDER'     => 't.id',
        ]) as $r) {
            if (!isset($imp[(int) $r['id']])) {
                $new[] = (int) $r['id'];
            }
        }
        self::map($new);

        $rows = [];
        $max = 0;
        foreach ($DB->request([
            'SELECT'     => ['n.tickets_id', 'n.number', 't.name', 't.date'],
            'FROM'       => self::TABLE . ' AS n',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['n' => 'tickets_id', 't' => 'id']]],
            'ORDER'      => 'n.number',
        ]) as $r) {
            $max = (int) $r['number'];
            if (!isset($imp[(int) $r['tickets_id']])) {
                $rows[] = ['id' => (int) $r['tickets_id'], 'key' => '', 'name' => (string) $r['name'], 'date' => (string) $r['date'], 'old' => (int) $r['number'], 'new' => 0];
            }
        }
        foreach ($coming as $key => $date) {
            $rows[] = ['id' => 0, 'key' => (string) $key, 'name' => '', 'date' => $date, 'old' => ++$max, 'new' => 0];
        }
        $numbers = array_column($rows, 'old');
        usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['old']] <=> [$b['date'], $b['old']]);
        foreach ($rows as $i => $_) {
            $rows[$i]['new'] = $numbers[$i];
        }
        return $rows;
    }

    /**
     * Troca os numeros pela ordem da abertura. O numero antigo vai para o Log de
     * alteracoes (e dele para a etiqueta "era #N" e a busca).
     *
     * @param list<int> $fresh importados agora: o numero de antes nao chegou a ser usado
     * @return int quantos dos que ja estavam no GLPI mudaram de numero
     */
    public static function reorder(array $fresh = []): int
    {
        return self::locked(static function () use ($fresh): int {
            return self::write(self::plan(), array_flip($fresh));
        });
    }

    /**
     * Fecha os numeros pulados quando uma importacao e desfeita: o chamado
     * aberto depois dela volta a seguir a sequencia (#45, #46). A ordem dos
     * chamados nao muda.
     */
    public static function closeGaps(): int
    {
        global $DB;
        return self::locked(static function () use ($DB): int {
            $imp = self::improvementIds();
            $rows = [];
            $last = 0;
            $skip = 0;
            $from = 0;
            foreach ($DB->request([
                'SELECT'     => ['n.tickets_id', 'n.number'],
                'FROM'       => self::TABLE . ' AS n',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['n' => 'tickets_id', 't' => 'id']]],
                'ORDER'      => 'n.number',
            ]) as $r) {
                if (isset($imp[(int) $r['tickets_id']])) {
                    continue;
                }
                $old = (int) $r['number'];
                $hole = $old - $last - 1;
                if ($hole >= self::GAP) {
                    $skip += $hole;
                    $from = $from ?: $last + 1;
                }
                $last = $old;
                $rows[] = ['id' => (int) $r['tickets_id'], 'old' => $old, 'new' => $old - $skip];
            }
            if ($skip === 0) {
                return 0;
            }
            // Numero guardado de chamado excluido ou que virou melhoria nao pode ocupar o lugar
            $keep = array_column($rows, 'id');
            $DB->delete(self::TABLE, ['number' => ['>=', $from], 'NOT' => ['tickets_id' => $keep]]);
            return self::write($rows, []);
        });
    }

    /** Uma troca de numeros por vez. @param callable(): int $do */
    private static function locked(callable $do): int
    {
        global $DB;
        if (!$DB->getLock('ativacentral_numbers')) {
            throw new \RuntimeException('Os números estão sendo trocados em outra tela. Tente de novo em instantes.');
        }
        try {
            return $do();
        } finally {
            self::$cache = [];
            $DB->releaseLock('ativacentral_numbers');
        }
    }

    /**
     * Grava os numeros novos, com o log e os avisos do sino.
     *
     * @param list<array{id:int, old:int, new:int}> $plan
     * @param array<int, mixed> $fresh ids sem log
     */
    private static function write(array $plan, array $fresh): int
    {
        global $DB;
        $changes = array_values(array_filter($plan, static fn (array $r): bool => $r['old'] !== $r['new']));
        if ($changes === []) {
            return 0;
        }
        $moved = [];
        $DB->beginTransaction();
        try {
            // Dois passos: o numero e unico na tabela
            foreach (array_chunk($changes, 500) as $part) {
                $DB->doQuery('UPDATE `' . self::TABLE . '` SET `number` = `number` + 2000000000 WHERE `tickets_id` IN (' . implode(',', array_column($part, 'id')) . ')');
            }
            foreach (array_chunk($changes, 500) as $part) {
                $case = implode('', array_map(static fn (array $r): string => ' WHEN ' . $r['id'] . ' THEN ' . $r['new'], $part));
                $DB->doQuery('UPDATE `' . self::TABLE . '` SET `number` = CASE `tickets_id`' . $case . ' END WHERE `tickets_id` IN (' . implode(',', array_column($part, 'id')) . ')');
            }
            foreach ($changes as $r) {
                if (!isset($fresh[$r['id']])) {
                    ImprovementLog::add($r['id'], self::LOG_FIELD, '#' . $r['old'], '#' . $r['new']);
                    $moved[$r['id']] = $r;
                }
            }
            NotificationsMenu::renumberFeed($moved);
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        Config::setConfigurationValues('plugin:ativacentral', ['ticket_numbers_at' => date('Y-m-d H:i:s')]);
        return count($moved);
    }

    /** Muda quando os numeros trocam (as listas ao vivo recarregam). */
    public static function stamp(): string
    {
        return (string) (Config::getConfigurationValues('plugin:ativacentral', ['ticket_numbers_at'])['ticket_numbers_at'] ?? '');
    }

    /**
     * Numeros que o chamado ja teve, do mais antigo para o mais novo.
     * @param list<int> $ids
     * @return array<int, list<int>> id do GLPI => numeros
     */
    public static function old(array $ids): array
    {
        global $DB;
        if ($ids === [] || !$DB->tableExists(ImprovementLog::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'old_value'], 'FROM' => ImprovementLog::TABLE, 'WHERE' => ['tickets_id' => $ids, 'field' => self::LOG_FIELD], 'ORDER' => 'id']) as $r) {
            $out[(int) $r['tickets_id']][] = (int) ltrim((string) $r['old_value'], '#');
        }
        $now = self::map(array_keys($out));
        foreach ($out as $id => $list) {
            $out[$id] = array_values(array_diff(array_unique($list), [$now[$id] ?? 0]));
            // Melhoria tem outra numeracao: o numero de quando era chamado nao vale para ela
            if ($out[$id] === [] || Improvements::isImprovement($id)) {
                unset($out[$id]);
            }
        }
        return $out;
    }

    /** "era #12" ou "era #12, #15"; vazio se o numero nunca mudou. */
    public static function was(int $ticketId): string
    {
        $old = self::old([$ticketId])[$ticketId] ?? [];
        return $old !== [] ? 'era #' . implode(', #', $old) : '';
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
