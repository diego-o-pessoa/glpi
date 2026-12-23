<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;

/**
 * Visao geral do programa Ativa Atendimento: os mesmos numeros da Visao geral
 * do Super-Admin (Metrics::dashboard), so de chamados (sem computadores), com
 * o numero proprio dos chamados na fila e a media das notas da entrega.
 */
final class DeskOverview
{
    /** @return array<string, mixed> */
    public static function data(int $days): array
    {
        $d = Metrics::dashboard($days);
        unset($d['kpis']['computers'], $d['can']);

        $ids = array_map(static fn (array $q): int => (int) $q['id'], $d['queue']);
        $numbers = $ids === [] ? [] : TicketNumbers::map($ids);
        foreach ($d['queue'] as &$q) {
            $q['number'] = (int) ($numbers[(int) $q['id']] ?? $q['id']);
            $q['requester'] = UserNames::clean((string) $q['requester']);
            unset($q['url']);
        }
        unset($q);
        foreach ($d['categories'] as &$c) {
            unset($c['url']);
        }
        unset($c);

        $start = strtotime('-' . ((int) $d['days'] - 1) . ' days', strtotime('today'));
        $ratings = self::ratings($start);
        $d['rating'] = self::summary($ratings['all']);
        $me = (int) Session::getLoginUserID();
        $d['me']['rating'] = self::summary($ratings['by'][$me] ?? []);
        foreach ($d['team'] as &$t) {
            $t['name'] = UserNames::clean((string) $t['name']);
            $t['rating'] = self::summary($ratings['by'][(int) ($t['id'] ?? 0)] ?? []);
        }
        unset($t);
        return $d;
    }

    /**
     * Notas da entrega dadas no periodo, no total e por atendente (responsavel
     * do chamado), como no relatorio Notas das entregas.
     * So chamados: a nota das melhorias tem aba propria no relatorio.
     *
     * @return array{all: list<int>, by: array<int, list<int>>}
     */
    private static function ratings(int $start): array
    {
        global $DB;
        $out = ['all' => [], 'by' => []];
        if (!$DB->tableExists(RatingReport::TABLE)) {
            return $out;
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['r.tickets_id', 'r.rating'],
            'FROM'       => RatingReport::TABLE . ' AS r',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'r' => 'tickets_id']]],
            'WHERE'      => ['t.is_deleted' => 0, 'r.rating' => ['>', 0], 'r.date' => ['>=', date('Y-m-d H:i:s', $start)]] + Improvements::excludeCriteria('t'),
        ]) as $r) {
            $rows[(int) $r['tickets_id']] = max(1, min(5, (int) $r['rating']));
        }
        if ($rows === []) {
            return $out;
        }
        $techs = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => array_keys($rows), 'type' => 2], 'ORDER' => 'id']) as $u) {
            $techs[(int) $u['tickets_id']] ??= (int) $u['users_id'];
        }
        foreach ($rows as $id => $n) {
            $out['all'][] = $n;
            if (($techs[$id] ?? 0) > 0) {
                $out['by'][$techs[$id]][] = $n;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $notes
     * @return array{avg: ?float, count: int, dist: list<int>}
     */
    private static function summary(array $notes): array
    {
        $dist = [0, 0, 0, 0, 0];
        foreach ($notes as $n) {
            $dist[$n - 1]++;
        }
        return [
            'avg'   => $notes === [] ? null : round(array_sum($notes) / count($notes), 1),
            'count' => count($notes),
            'dist'  => $dist,
        ];
    }
}
