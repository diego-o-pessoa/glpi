<?php

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Relatorio de avaliacoes (Relatorios > Notas das entregas): media das notas
 * de 1 a 5 que o solicitante da ao aprovar a entrega (People::saveRating).
 * Conta pela data da avaliacao; chamados e melhorias em abas separadas (nunca
 * na mesma media), filtro por atendente.
 * Taxa de resposta = avaliados / finalizados no mes (sem os cancelados).
 */
final class RatingReport
{
    public const TABLE = 'glpi_plugin_ativacentral_ticketratings';
    /** Media boa a partir de 4 (Muito bom) */
    public const GOAL = 4.0;

    private const MONTHS = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
    private const KINDS = ['ticket' => 'Chamados', 'imp' => 'Melhorias'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/rating.report.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('ticket', Ticket::READALL);
    }

    public static function data(array $get): array
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) ($get['month'] ?? '')) ? (string) $get['month'] : date('Y-m');
        $agent = (int) ($get['agent'] ?? 0);
        $kind = isset(self::KINDS[(string) ($get['kind'] ?? '')]) ? (string) ($get['kind'] ?? '') : 'ticket';

        $first = date('Y-m-01', strtotime($month . '-01 -5 months'));
        $end = date('Y-m-01', strtotime($month . '-01 +1 month'));
        $all = array_values(array_filter(self::ratings($first, $end), static fn ($r) => $r['kind'] === $kind));
        $agents = [];
        foreach ($all as $r) {
            if ($r['tech_id'] > 0) {
                $agents[$r['tech_id']] = $r['tech'];
            }
        }
        asort($agents, SORT_NATURAL | SORT_FLAG_CASE);
        $mineFn = static fn ($r) => $agent === 0 || $r['tech_id'] === $agent;

        $inMonth = array_values(array_filter($all, static fn ($r) => $r['month'] === $month));
        $mine = array_values(array_filter($inMonth, $mineFn));
        usort($mine, static fn ($a, $b) => strcmp($b['date'], $a['date']));

        // Evolucao: media por mes (respeita atendente e tipo)
        $chart = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = date('Y-m', strtotime($month . '-01 -' . $i . ' months'));
            $rows = array_filter($all, static fn ($r) => $r['month'] === $m && $mineFn($r));
            $s = self::summary($rows);
            $chart[] = ['label' => mb_substr(self::MONTHS[(int) substr($m, 5)], 0, 3), 'avg' => $s['avg'], 'n' => $s['n']];
        }

        // Por atendente (a equipe toda do mes)
        $by = [];
        foreach ($inMonth as $r) {
            $by[$r['tech_id']][] = $r;
        }
        $agentRows = [];
        foreach ($by as $id => $rows) {
            $agentRows[] = self::summary($rows) + ['id' => (int) $id, 'name' => $id > 0 ? $rows[0]['tech'] : 'Sem responsável'];
        }
        usort($agentRows, static fn ($a, $b) => ($a['id'] === 0) <=> ($b['id'] === 0) ?: ($b['avg'] <=> $a['avg']) ?: strnatcasecmp($a['name'], $b['name']));

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months'));
            $months[$m] = self::MONTHS[(int) substr($m, 5)] . ' ' . substr($m, 0, 4);
        }
        $sum = self::summary($mine);
        $finished = self::finished($month, $agent, $kind);
        $sum['finished'] = $finished;
        $sum['rate'] = $finished > 0 ? (int) round(min($sum['n'], $finished) * 100 / $finished) : null;

        return [
            'month'      => $month,
            'months'     => $months,
            'agent'      => $agent,
            'agent_name' => $agents[$agent] ?? '',
            'agents'     => $agents,
            'kind'       => $kind,
            'kinds'      => self::KINDS,
            'goal'       => self::GOAL,
            'scale'      => ProjectClosure::RATINGS,
            'sum'        => $sum,
            'chart'      => $chart,
            'by_agent'   => $agentRows,
            'rows'       => $mine,
            'low'        => count(array_filter($mine, static fn ($r) => $r['rating'] <= 3)),
            'commented'  => count(array_filter($mine, static fn ($r) => $r['comment'] !== '')),
            'categories' => self::categories($mine),
        ];
    }

    public static function csv(array $data): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="notas-' . ($data['kind'] === 'imp' ? 'melhorias' : 'chamados') . '-' . $data['month'] . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Número', 'Tipo', 'Assunto', 'Categoria', 'Atendente', 'Solicitante', 'Avaliado em', 'Nota', 'Comentário'], ';');
        foreach ($data['rows'] as $r) {
            fputcsv($out, [$r['number'], $r['kind'] === 'imp' ? 'Melhoria' : 'Chamado', $r['name'], $r['category'], $r['tech'] ?: 'Sem responsável',
                $r['requester'], $r['date_txt'], $r['rating'], $r['comment']], ';');
        }
        fclose($out);
    }

    /** @return list<array<string, mixed>> avaliacoes no periodo (pela data da avaliacao) */
    public static function ratings(string $from, string $to): array
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['r.tickets_id', 'r.users_id', 'r.rating', 'r.comment', 'r.date', 't.name', 't.itilcategories_id', 'c.completename AS category'],
            'FROM'       => self::TABLE . ' AS r',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'r' => 'tickets_id']]],
            'LEFT JOIN'  => ['glpi_itilcategories AS c' => ['ON' => ['c' => 'id', 't' => 'itilcategories_id']]],
            'WHERE'      => ['t.is_deleted' => 0, 'r.rating' => ['>', 0], ['r.date' => ['>=', $from . ' 00:00:00']], ['r.date' => ['<', $to . ' 00:00:00']]],
        ]) as $r) {
            $rows[(int) $r['tickets_id']] = $r;
        }
        if ($rows === []) {
            return [];
        }
        $ids = array_keys($rows);
        $techs = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids, 'type' => 2], 'ORDER' => 'id']) as $u) {
            $techs[(int) $u['tickets_id']] ??= (int) $u['users_id'];
        }
        $imps = [];
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['tickets_id' => $ids, 'kind' => 'improvement']]) as $k) {
                $imps[(int) $k['tickets_id']] = true;
            }
        }
        $numbers = TicketNumbers::map($ids);
        $names = [];
        $name = static function (int $uid) use (&$names): string {
            return $uid > 0 ? ($names[$uid] ??= UserNames::clean((string) getUserName($uid))) : '';
        };
        $out = [];
        foreach ($rows as $id => $r) {
            $n = max(1, min(5, (int) $r['rating']));
            $techId = $techs[$id] ?? 0;
            $out[] = [
                'id'        => $id,
                'number'    => '#' . ($numbers[$id] ?? $id),
                'kind'      => isset($imps[$id]) ? 'imp' : 'ticket',
                'name'      => (string) $r['name'],
                'url'       => TicketView::url($id),
                'category'  => str_replace(' > ', ' › ', (string) ($r['category'] ?? '')),
                'tech_id'   => $techId,
                'tech'      => $name($techId),
                'requester' => $name((int) $r['users_id']),
                'rating'    => $n,
                'label'     => ProjectClosure::RATINGS[$n][0],
                'comment'   => trim((string) ($r['comment'] ?? '')),
                'date'      => (string) $r['date'],
                'date_txt'  => date('d/m/Y H:i', strtotime((string) $r['date'])),
                'month'     => substr((string) $r['date'], 0, 7),
            ];
        }
        return $out;
    }

    /** Finalizados no mes (solucionados/fechados, sem os cancelados), para a taxa de resposta. */
    private static function finished(string $month, int $agent, string $kind): int
    {
        global $DB;
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-01', strtotime($month . '-01 +1 month')) . ' 00:00:00';
        $where = ['t.is_deleted' => 0, 't.status' => [Ticket::SOLVED, Ticket::CLOSED], ['t.solvedate' => ['>=', $from]], ['t.solvedate' => ['<', $to]]];
        $join = [];
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketclosed')) {
            $join['glpi_plugin_ativacentral_ticketclosed AS x'] = ['ON' => ['x' => 'tickets_id', 't' => 'id']];
            $where['x.tickets_id'] = null;
        }
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            $join['glpi_plugin_ativacentral_ticketkinds AS k'] = ['ON' => ['k' => 'tickets_id', 't' => 'id']];
            if ($kind === 'imp') {
                $where['k.kind'] = 'improvement';
            } else {
                $where[] = ['OR' => [['k.kind' => null], ['NOT' => ['k.kind' => 'improvement']]]];
            }
        }
        if ($agent > 0) {
            $where[] = ['t.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => 2, 'users_id' => $agent]])];
        }
        $q = ['SELECT' => ['COUNT DISTINCT' => 't.id AS n'], 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where];
        if ($join !== []) {
            $q['LEFT JOIN'] = $join;
        }
        try {
            return (int) ($DB->request($q)->current()['n'] ?? 0);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Relatorio de notas (finalizados): ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    /** Media, total e distribuicao de 1 a 5. */
    public static function summary(iterable $rows): array
    {
        $dist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $n = 0;
        $total = 0;
        foreach ($rows as $r) {
            $dist[$r['rating']]++;
            $n++;
            $total += $r['rating'];
        }
        $good = $dist[4] + $dist[5];
        return [
            'n'        => $n,
            'avg'      => $n > 0 ? round($total / $n, 1) : null,
            'dist'     => $dist,
            'dist_pct' => array_map(static fn ($v) => $n > 0 ? round($v * 100 / $n) : 0, $dist),
            'good'     => $good,
            'good_pct' => $n > 0 ? (int) round($good * 100 / $n) : null,
            'low'      => $dist[1] + $dist[2] + $dist[3],
        ];
    }

    /** Media por categoria > subcategoria. */
    private static function categories(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $parts = explode(' › ', $r['category'] !== '' ? $r['category'] : 'Sem categoria');
            $top = $parts[0];
            $sub = count($parts) > 1 ? implode(' › ', array_slice($parts, 1)) : '';
            $groups[$top]['rows'][] = $r;
            if ($sub !== '') {
                $groups[$top]['subs'][$sub][] = $r;
            }
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        $out = [];
        foreach ($groups as $name => $g) {
            $subs = [];
            $list = $g['subs'] ?? [];
            ksort($list, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($list as $sn => $sr) {
                $subs[] = self::summary($sr) + ['name' => $sn];
            }
            $out[] = self::summary($g['rows']) + ['name' => $name, 'subs' => $subs];
        }
        return $out;
    }
}
