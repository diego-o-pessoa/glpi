<?php

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Relatorio de SLA (Relatorios > SLA dos chamados): 1o atendimento e
 * encerramento por mes, contra a meta de 90%.
 * - 1o atendimento: dentro = 1a resposta (Sla first_reply_at) ate time_to_own;
 *   sem resposta e prazo passado = fora; sem resposta no prazo = nao conta ainda.
 * - Encerramento: so os solucionados contam (solvedate ate time_to_resolve);
 *   em aberto com o prazo passado aparece na lista como "Em aberto · estourado".
 * - Cancelado nao conta em nenhum dos dois (nao ha o que responder nem encerrar).
 * Chamados abertos no mes escolhido, sem melhorias, so os que tem SLA.
 */
final class SlaReport
{
    public const GOAL = 90;

    private const MONTHS = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/sla.report.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('ticket', Ticket::READALL);
    }

    public static function data(array $get): array
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) ($get['month'] ?? '')) ? (string) $get['month'] : date('Y-m');
        $agent = (int) ($get['agent'] ?? 0);
        $now = time();

        // 6 meses ate o escolhido (grafico) num so carregamento
        $first = date('Y-m-01', strtotime($month . '-01 -5 months'));
        $end = date('Y-m-01', strtotime($month . '-01 +1 month'));
        $all = self::tickets($first, $end, $now);
        $agents = [];
        foreach ($all as $t) {
            if ($t['tech_id'] > 0) {
                $agents[$t['tech_id']] = $t['tech'];
            }
        }
        asort($agents, SORT_NATURAL | SORT_FLAG_CASE);

        $inMonth = array_values(array_filter($all, static fn ($t) => $t['month'] === $month));
        $mine = $agent > 0 ? array_values(array_filter($inMonth, static fn ($t) => $t['tech_id'] === $agent)) : $inMonth;

        // Grafico: % por mes (respeita o atendente)
        $chart = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = date('Y-m', strtotime($month . '-01 -' . $i . ' months'));
            $rows = array_filter($all, static fn ($t) => $t['month'] === $m && ($agent === 0 || $t['tech_id'] === $agent));
            $s = self::summary($rows);
            $chart[] = ['label' => mb_substr(self::MONTHS[(int) substr($m, 5)], 0, 3), 'tto' => $s['tto_pct'], 'ttr' => $s['ttr_pct'], 'n' => count($rows)];
        }

        // Por atendente (sempre a equipe toda do mes)
        $byAgent = [];
        foreach ($inMonth as $t) {
            $byAgent[$t['tech_id']][] = $t;
        }
        $agentRows = [];
        foreach ($byAgent as $id => $rows) {
            $s = self::summary($rows);
            $ttoOk = $s['tto_pct'] === null || $s['tto_pct'] >= self::GOAL;
            $ttrOk = $s['ttr_pct'] === null || $s['ttr_pct'] >= self::GOAL;
            $agentRows[] = $s + [
                'id'    => (int) $id,
                'name'  => $id > 0 ? $rows[0]['tech'] : 'Sem responsável',
                'count' => count($rows),
                'goal'  => $ttoOk && $ttrOk ? ['Atingida', 'ok'] : (!$ttoOk && !$ttrOk ? ['Abaixo nos dois', 'bad'] : (!$ttoOk ? ['Abaixo no 1º atend.', 'bad'] : ['Abaixo no encerr.', 'bad'])),
            ];
        }
        usort($agentRows, static fn ($a, $b) => ($a['id'] === 0) <=> ($b['id'] === 0) ?: strnatcasecmp($a['name'], $b['name']));

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months'));
            $months[$m] = self::MONTHS[(int) substr($m, 5)] . ' ' . substr($m, 0, 4);
        }
        usort($mine, static fn ($a, $b) => strcmp($a['date'], $b['date']));

        return [
            'month'      => $month,
            'months'     => $months,
            'agent'      => $agent,
            'agent_name' => $agents[$agent] ?? '',
            'agents'     => $agents,
            'goal'       => self::GOAL,
            'tto_hours'  => Sla::ttoHours(),
            'sum'        => self::summary($mine),
            'chart'      => $chart,
            'by_agent'   => $agentRows,
            'rows'       => $mine,
            'out_tto'    => count(array_filter($mine, static fn ($t) => $t['tto_key'] === 'out')),
            'out_ttr'    => count(array_filter($mine, static fn ($t) => in_array($t['ttr_key'], ['out', 'late'], true))),
            'categories' => self::categories($mine),
        ];
    }

    public static function csv(array $data): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sla-' . $data['month'] . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Chamado', 'Assunto', 'Categoria', 'Atendente', 'Aberto em', '1º atendimento', 'Tempo', 'Encerramento', 'Tempo'], ';');
        foreach ($data['rows'] as $r) {
            fputcsv($out, [$r['number'], $r['name'], $r['category'], $r['tech'] ?: 'Sem responsável', $r['date_txt'], $r['tto_label'], $r['tto_txt'], $r['ttr_label'], $r['ttr_txt']], ';');
        }
        fclose($out);
    }

    /** @return list<array<string, mixed>> */
    public static function tickets(string $from, string $to, int $now): array
    {
        global $DB;
        if (!Sla::ensureTables()) {
            return [];
        }
        $where = [
            'glpi_tickets.is_deleted' => 0,
            ['glpi_tickets.date' => ['>=', $from . ' 00:00:00']],
            ['glpi_tickets.date' => ['<', $to . ' 00:00:00']],
            'NOT' => ['glpi_tickets.time_to_own' => null],
        ];
        $ex = Improvements::excludeCriteria('glpi_tickets');
        if ($ex !== []) {
            $where[] = $ex;
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'    => ['glpi_tickets.id', 'glpi_tickets.name', 'glpi_tickets.date', 'glpi_tickets.solvedate', 'glpi_tickets.status', 'glpi_tickets.priority',
                'glpi_tickets.itilcategories_id', 'glpi_tickets.time_to_own', 'glpi_tickets.time_to_resolve',
                'glpi_itilcategories.completename AS category', 's.start_at', 's.first_reply_at', 's.exec_start_at', 's.paused_secs', 's.paused_at'],
            'FROM'      => 'glpi_tickets',
            'LEFT JOIN' => [
                'glpi_itilcategories' => ['ON' => ['glpi_itilcategories' => 'id', 'glpi_tickets' => 'itilcategories_id']],
                Sla::STATE_TABLE . ' AS s' => ['ON' => ['s' => 'tickets_id', 'glpi_tickets' => 'id']],
            ],
            'WHERE'     => $where,
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        if ($rows === []) {
            return [];
        }
        $techs = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => array_keys($rows), 'type' => 2], 'ORDER' => 'id']) as $u) {
            $techs[(int) $u['tickets_id']] ??= (int) $u['users_id'];
        }
        $names = [];
        $numbers = TicketNumbers::map(array_keys($rows));
        $cancelled = Statuses::cancelled(array_keys($rows));
        $out = [];
        foreach ($rows as $id => $r) {
            $techId = $techs[$id] ?? 0;
            if ($techId > 0 && !isset($names[$techId])) {
                $names[$techId] = UserNames::clean((string) getUserName($techId));
            }
            $hours = Sla::hoursFor((int) $r['itilcategories_id'], (int) $r['priority']);
            $start = strtotime((string) ($r['start_at'] ?: $r['date'])) ?: $now;
            $solved = in_array((int) $r['status'], [Ticket::SOLVED, Ticket::CLOSED], true) && !empty($r['solvedate']);

            // 1o atendimento
            $ttoDue = strtotime((string) $r['time_to_own']);
            $reply = !empty($r['first_reply_at']) ? strtotime((string) $r['first_reply_at']) : 0;
            $ttoLimit = $hours['tto'] !== null ? self::hrs((float) $hours['tto']) : '';
            if (isset($cancelled[$id])) {
                $ttoSecs = null;
                $ttoKey = 'cancelled';
                $ttoTxt = 'Não conta no SLA';
            } elseif ($reply > 0) {
                $ttoSecs = Sla::businessSeconds($start, $reply);
                $ttoKey = $reply <= $ttoDue ? 'in' : 'out';
                $ttoTxt = self::dur($ttoSecs) . ($ttoLimit !== '' ? ' de ' . $ttoLimit : '');
            } elseif ($now > $ttoDue) {
                $ttoSecs = Sla::businessSeconds($start, $now);
                $ttoKey = 'out';
                $ttoTxt = 'Sem resposta · ' . self::dur($ttoSecs) . ($ttoLimit !== '' ? ' de ' . $ttoLimit : '');
            } else {
                $ttoSecs = null;
                $ttoKey = 'wait';
                $ttoTxt = 'Aguardando resposta';
            }

            // Encerramento
            $ttrDue = !empty($r['time_to_resolve']) ? strtotime((string) $r['time_to_resolve']) : 0;
            $exec = !empty($r['exec_start_at']) ? strtotime((string) $r['exec_start_at']) : 0;
            $ttrLimit = $hours['ttr'] !== null ? self::hrs((float) $hours['ttr']) : '';
            $ttrSecs = null;
            if (isset($cancelled[$id])) {
                $ttrKey = 'cancelled';
                $ttrTxt = 'Não conta no SLA';
            } elseif ($ttrDue === 0) {
                $ttrKey = 'none';
                $ttrTxt = $exec === 0 ? 'Não iniciou' : 'Sem prazo cadastrado';
            } elseif ($solved) {
                $end = strtotime((string) $r['solvedate']);
                $ttrSecs = max(0, Sla::businessSeconds($exec ?: $start, $end) - (int) $r['paused_secs']);
                $ttrKey = $end <= $ttrDue ? 'in' : 'out';
                $ttrTxt = self::dur($ttrSecs) . ($ttrLimit !== '' ? ' de ' . $ttrLimit : '');
            } else {
                $paused = (int) $r['paused_secs'] + (!empty($r['paused_at']) ? Sla::businessSeconds(strtotime((string) $r['paused_at']), $now) : 0);
                $elapsed = max(0, Sla::businessSeconds($exec ?: $start, $now) - $paused);
                $ttrKey = $now > $ttrDue ? 'late' : 'open';
                $ttrTxt = self::dur($elapsed) . ' decorridas' . ($ttrLimit !== '' ? ' de ' . $ttrLimit : '');
            }
            $out[] = [
                'id'        => $id,
                'number'    => '#' . ($numbers[$id] ?? $id),
                'name'      => (string) $r['name'],
                'url'       => TicketView::url($id),
                'category'  => str_replace(' > ', ' › ', (string) ($r['category'] ?? '')),
                'cat_id'    => (int) $r['itilcategories_id'],
                'tech_id'   => $techId,
                'tech'      => $names[$techId] ?? '',
                'date'      => (string) $r['date'],
                'date_txt'  => date('d/m H:i', strtotime((string) $r['date'])),
                'month'     => substr((string) $r['date'], 0, 7),
                'tto_key'   => $ttoKey,
                'tto_label' => ['in' => 'Dentro', 'out' => 'Fora', 'wait' => 'Aguardando', 'cancelled' => 'Cancelado'][$ttoKey],
                'tto_secs'  => $reply > 0 ? $ttoSecs : null,
                'tto_txt'   => $ttoTxt,
                'ttr_key'   => $ttrKey,
                'ttr_label' => ['in' => 'Dentro', 'out' => 'Fora', 'late' => 'Em aberto · estourado', 'open' => 'Em aberto', 'none' => 'Sem SLA', 'cancelled' => 'Cancelado'][$ttrKey],
                'ttr_secs'  => $ttrSecs,
                'ttr_txt'   => $ttrTxt,
                'ttr_hours' => $hours['ttr'],
            ];
        }
        return $out;
    }

    /** Totais de uma lista de chamados. */
    public static function summary(iterable $rows): array
    {
        $s = ['tto_in' => 0, 'tto_out' => 0, 'ttr_in' => 0, 'ttr_out' => 0, 'open' => 0, 'cancelled' => 0, 'total' => 0];
        $ttoSecs = [];
        $ttrSecs = [];
        foreach ($rows as $t) {
            $s['total']++;
            if ($t['tto_key'] === 'in' || $t['tto_key'] === 'out') {
                $s['tto_' . $t['tto_key']]++;
            }
            if ($t['tto_secs'] !== null) {
                $ttoSecs[] = $t['tto_secs'];
            }
            if ($t['ttr_key'] === 'in' || $t['ttr_key'] === 'out') {
                $s['ttr_' . $t['ttr_key']]++;
                $ttrSecs[] = (int) $t['ttr_secs'];
            } elseif ($t['ttr_key'] === 'cancelled') {
                $s['cancelled']++;
            } elseif ($t['ttr_key'] !== 'none') {
                $s['open']++;
            }
        }
        $pct = static fn (int $in, int $out): ?float => $in + $out > 0 ? round($in * 100 / ($in + $out), 1) : null;
        $s['tto_pct'] = $pct($s['tto_in'], $s['tto_out']);
        $s['ttr_pct'] = $pct($s['ttr_in'], $s['ttr_out']);
        $s['tto_avg'] = $ttoSecs !== [] ? self::dur((int) (array_sum($ttoSecs) / count($ttoSecs))) : '—';
        $s['ttr_avg'] = $ttrSecs !== [] ? self::dur((int) (array_sum($ttrSecs) / count($ttrSecs))) : '—';
        $s['closed'] = $s['ttr_in'] + $s['ttr_out'];
        return $s;
    }

    /** Encerramento por categoria > subcategoria (so os encerrados com SLA). */
    private static function categories(array $rows): array
    {
        $groups = [];
        foreach ($rows as $t) {
            if ($t['ttr_key'] !== 'in' && $t['ttr_key'] !== 'out') {
                continue;
            }
            $parts = explode(' › ', $t['category'] !== '' ? $t['category'] : 'Sem categoria');
            $top = $parts[0];
            $sub = count($parts) > 1 ? implode(' › ', array_slice($parts, 1)) : '';
            $g = &$groups[$top];
            $g ??= ['name' => $top, 'n' => 0, 'out' => 0, 'subs' => []];
            $g['n']++;
            $g['out'] += $t['ttr_key'] === 'out' ? 1 : 0;
            if ($sub !== '') {
                $sg = &$g['subs'][$sub];
                $sg ??= ['name' => $sub, 'n' => 0, 'out' => 0, 'hours' => []];
                $sg['n']++;
                $sg['out'] += $t['ttr_key'] === 'out' ? 1 : 0;
                if ($t['ttr_hours'] !== null) {
                    $sg['hours'][self::hrs((float) $t['ttr_hours'])] = true;
                }
                unset($sg);
            }
            unset($g);
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        $out = [];
        foreach ($groups as $g) {
            ksort($g['subs'], SORT_NATURAL | SORT_FLAG_CASE);
            $g['pct'] = round(($g['n'] - $g['out']) * 100 / $g['n'], 1);
            $g['subs'] = array_values(array_map(static function ($s) {
                $s['pct'] = round(($s['n'] - $s['out']) * 100 / $s['n'], 1);
                $s['sla'] = implode(' / ', array_keys($s['hours']));
                return $s;
            }, $g['subs']));
            $out[] = $g;
        }
        return $out;
    }

    private static function hrs(float $h): string
    {
        return rtrim(rtrim(number_format($h, 1, ',', ''), '0'), ',') . ' h';
    }

    /** Duracao em horas uteis: "38 min", "1 h 35 min", "6,4 h". */
    private static function dur(int $secs): string
    {
        $m = (int) round($secs / 60);
        if ($m < 60) {
            return $m . ' min';
        }
        if ($m < 240) {
            return intdiv($m, 60) . ' h' . ($m % 60 > 0 ? ' ' . ($m % 60) . ' min' : '');
        }
        return self::hrs(round($m / 60, 1));
    }
}
