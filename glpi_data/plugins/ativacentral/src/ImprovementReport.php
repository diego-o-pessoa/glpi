<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Relatorios > Melhorias: fila das melhorias aprovadas numa data, resultado do
 * ano, graficos e tabelas mes a mes / por ano.
 * - Pendente na data: aberta ate a data e sem entrega (solucao) ate ela.
 * - Entrega: data de solucao (ou de fechamento, se nao tiver solucao).
 * - Prazo: Previsao T.I. (it_due_date) ou o "tempo para solucao" do chamado.
 * - Atrasada: pendente com prazo antes da data.
 * - Planejada: tem Previsao T.I.; nao prevista: sem Previsao T.I.
 * - Plano do mes: planejadas com Previsao T.I. no mes; cumprido = entregue ate
 *   o fim do mes do prazo.
 * Canceladas, reprovadas e aguardando aprovacao ficam de fora.
 */
final class ImprovementReport
{
    private const MONTHS = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/improvement.report.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('ticket', Ticket::READALL);
    }

    /** @return list<array<string, mixed>> melhorias aprovadas (uma por chamado) */
    private static function items(): array
    {
        global $DB;
        if (!$DB->tableExists(Improvements::TABLE) || !$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            return [];
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['i.tickets_id', 'i.number', 'i.tool', 'i.module', 'i.it_due_date', 't.name', 't.date', 't.solvedate', 't.closedate', 't.time_to_resolve'],
            'FROM'       => Improvements::TABLE . ' AS i',
            'INNER JOIN' => [
                'glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']],
                'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
            ],
            'WHERE'      => ['t.is_deleted' => 0, 'k.kind' => 'improvement', 'i.status' => 'approved'],
        ]) as $r) {
            $id = (int) $r['tickets_id'];
            $done = (string) ($r['solvedate'] ?: $r['closedate'] ?: '');
            $planned = !empty($r['it_due_date']);
            $due = $planned ? (string) $r['it_due_date'] : (string) ($r['time_to_resolve'] ?? '');
            $rows[$id] = [
                'id'      => $id,
                'number'  => (int) $r['number'],
                'name'    => (string) $r['name'],
                'tool'    => (string) $r['tool'],
                'module'  => (string) $r['module'],
                'open'    => substr((string) $r['date'], 0, 10),
                'done'    => $done !== '' ? substr($done, 0, 10) : '',
                'due'     => $due !== '' ? substr($due, 0, 10) : '',
                'planned' => $planned,
            ];
        }
        if ($rows !== []) {
            // Atendente = primeiro responsavel (tecnico) do chamado
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => array_keys($rows), 'type' => 2], 'ORDER' => 'id']) as $u) {
                $tid = (int) $u['tickets_id'];
                if (isset($rows[$tid]) && !isset($rows[$tid]['tech'])) {
                    $rows[$tid]['tech'] = (int) $u['users_id'];
                }
            }
            foreach (array_keys(Statuses::cancelled(array_keys($rows))) as $id) {
                unset($rows[(int) $id]);
            }
        }
        return array_values(array_filter($rows, static fn (array $r): bool => $r['open'] !== ''));
    }

    private static function pendingAt(array $r, string $d): bool
    {
        return $r['open'] <= $d && ($r['done'] === '' || $r['done'] > $d);
    }

    private static function lateAt(array $r, string $d): bool
    {
        return self::pendingAt($r, $d) && $r['due'] !== '' && $r['due'] < $d;
    }

    private static function onTime(array $r): bool
    {
        return $r['done'] !== '' && $r['due'] !== '' && $r['done'] <= $r['due'];
    }

    /** Plano cumprido: entregue ate o fim do mes da Previsao T.I. */
    private static function planKept(array $r): bool
    {
        return $r['done'] !== '' && $r['done'] <= date('Y-m-t', (int) strtotime($r['due']));
    }

    private static function pct(int $part, int $total): ?int
    {
        return $total > 0 ? (int) round($part * 100 / $total) : null;
    }

    public static function data(array $get): array
    {
        $today = date('Y-m-d');
        $pos = (string) ($get['date'] ?? '');
        $pos = preg_match('/^\d{4}-\d{2}-\d{2}$/', $pos) && checkdate((int) substr($pos, 5, 2), (int) substr($pos, 8, 2), (int) substr($pos, 0, 4)) && $pos <= $today ? $pos : $today;
        $items = self::items();

        // Atendentes com melhorias (para o filtro) e filtro aplicado em tudo
        $agents = [];
        foreach ($items as $r) {
            $t = (int) ($r['tech'] ?? 0);
            if ($t > 0 && !isset($agents[$t])) {
                $agents[$t] = UserNames::clean((string) getUserName($t));
            }
        }
        asort($agents, SORT_NATURAL | SORT_FLAG_CASE);
        $agent = (int) ($get['agent'] ?? 0);
        if ($agent === -1) {
            $items = array_values(array_filter($items, static fn ($r) => (int) ($r['tech'] ?? 0) === 0));
        } elseif ($agent > 0) {
            $items = array_values(array_filter($items, static fn ($r) => (int) ($r['tech'] ?? 0) === $agent));
        }

        $firstYear = (int) date('Y');
        foreach ($items as $r) {
            $firstYear = min($firstYear, (int) substr($r['open'], 0, 4));
        }
        $years = range((int) date('Y'), $firstYear);
        $year = (int) ($get['year'] ?? substr($pos, 0, 4));
        if (!in_array($year, $years, true)) {
            $year = (int) substr($pos, 0, 4);
        }

        // Posicao na data escolhida
        $monthStart = substr($pos, 0, 7) . '-01';
        $pending = array_values(array_filter($items, static fn ($r) => self::pendingAt($r, $pos)));
        $position = [
            'pending'   => count($pending),
            // Entregues no ano da data (ate ela) com entrega ate o prazo
            'early'     => count(array_filter($items, static fn ($r) => $r['done'] !== '' && $r['done'] >= substr($pos, 0, 4) . '-01-01' && $r['done'] <= $pos && $r['due'] !== '' && $r['done'] <= $r['due'])),
            'late'      => count(array_filter($pending, static fn ($r) => $r['due'] !== '' && $r['due'] < $pos)),
            'planned'   => count(array_filter($pending, static fn ($r) => $r['planned'])),
            'unplanned' => count(array_filter($pending, static fn ($r) => !$r['planned'])),
            'in_month'  => count(array_filter($items, static fn ($r) => $r['open'] >= $monthStart && $r['open'] <= $pos)),
            'out_month' => count(array_filter($items, static fn ($r) => $r['done'] !== '' && $r['done'] >= $monthStart && $r['done'] <= $pos)),
        ];

        // Lista das pendentes: pelo prazo (atrasadas primeiro), sem prazo por ultimo
        usort($pending, static fn ($a, $b) => [$a['due'] === '' ? 1 : 0, $a['due'], $a['open'], $a['number']] <=> [$b['due'] === '' ? 1 : 0, $b['due'], $b['open'], $b['number']]);
        $list = [];
        foreach ($pending as $r) {
            $list[] = [
                'number' => $r['number'] > 0 ? '#' . $r['number'] : '—',
                'name'   => $r['name'],
                'title'  => $r['name'],
                'url'    => TicketView::url($r['id']),
                'tool'   => $r['tool'],
                'module' => $r['module'],
                'origin' => $r['planned'] ? 'Planejada' : 'Não prevista',
                'open'   => self::br($r['open']),
                'due'    => self::br($r['due']),
                'days'   => (int) floor((strtotime($pos) - strtotime($r['open'])) / 86400),
                'state'  => $r['due'] === '' ? 'none' : ($r['due'] < $pos ? 'late' : 'ok'),
            ];
        }

        // Mes a mes no ano escolhido (mes corrente = posicao de hoje; meses futuros vazios)
        $months = [];
        foreach (range(1, 12) as $m) {
            $ms = sprintf('%04d-%02d-01', $year, $m);
            $me = date('Y-m-t', (int) strtotime($ms));
            if ($ms > $today) {
                $months[] = ['label' => self::MONTHS[$m - 1], 'name' => self::MONTHS[$m - 1] . '/' . substr((string) $year, 2), 'future' => true];
                continue;
            }
            $end = min($me, $today);
            $before = date('Y-m-d', (int) strtotime($ms . ' -1 day'));
            $in = array_filter($items, static fn ($r) => $r['open'] >= $ms && $r['open'] <= $end);
            $out = array_filter($items, static fn ($r) => $r['done'] !== '' && $r['done'] >= $ms && $r['done'] <= $end);
            $plan = array_filter($items, static fn ($r) => $r['planned'] && $r['due'] >= $ms && $r['due'] <= $me);
            $kept = count(array_filter($plan, [self::class, 'planKept']));
            $months[] = [
                'label'       => self::MONTHS[$m - 1],
                'name'        => self::MONTHS[$m - 1] . '/' . substr((string) $year, 2),
                'future'      => false,
                'partial'     => $me > $today,
                'start'       => count(array_filter($items, static fn ($r) => self::pendingAt($r, $before))),
                'in'          => count($in),
                'in_unplan'   => count(array_filter($in, static fn ($r) => !$r['planned'])),
                'out'         => count($out),
                'out_plan'    => count(array_filter($out, static fn ($r) => $r['planned'])),
                'out_unplan'  => count(array_filter($out, static fn ($r) => !$r['planned'])),
                'ontime'      => count(array_filter($out, [self::class, 'onTime'])),
                'end'         => count(array_filter($items, static fn ($r) => self::pendingAt($r, $end))),
                'late'        => count(array_filter($items, static fn ($r) => self::lateAt($r, $end))),
                'plan'        => count($plan),
                'kept'        => $kept,
                'plan_pct'    => self::pct($kept, count($plan)),
            ];
        }

        // Por ano
        $byYear = [];
        foreach (array_reverse($years) as $y) {
            $ys = $y . '-01-01';
            $ye = min($y . '-12-31', $today);
            $in = array_filter($items, static fn ($r) => $r['open'] >= $ys && $r['open'] <= $ye);
            $out = array_filter($items, static fn ($r) => $r['done'] !== '' && $r['done'] >= $ys && $r['done'] <= $ye);
            // Plano do ano: planejadas com prazo no ano que ja venceu
            $plan = array_filter($items, static fn ($r) => $r['planned'] && $r['due'] >= $ys && $r['due'] <= $y . '-12-31' && $r['due'] <= $today);
            $kept = count(array_filter($plan, [self::class, 'planKept']));
            $ontime = count(array_filter($out, [self::class, 'onTime']));
            $byYear[$y] = [
                'year'       => $y,
                'in'         => count($in),
                'in_unplan'  => count(array_filter($in, static fn ($r) => !$r['planned'])),
                'out'        => count($out),
                'ontime'     => $ontime,
                'ontime_pct' => self::pct($ontime, count($out)),
                'plan'       => count($plan),
                'kept'       => $kept,
                'plan_pct'   => self::pct($kept, count($plan)),
                'end'        => count(array_filter($items, static fn ($r) => self::pendingAt($r, $ye))),
                'late'       => count(array_filter($items, static fn ($r) => self::lateAt($r, $ye))),
            ];
        }
        $yearSum = $byYear[$year] ?? ['in' => 0, 'out' => 0, 'ontime_pct' => null, 'plan_pct' => null];

        return [
            'date'       => $pos,
            'date_br'    => self::br($pos),
            'today'      => $today,
            'is_today'   => $pos === $today,
            'year'       => $year,
            'agent'      => $agent,
            'agents'     => $agents,
            'years'      => $years,
            'position'   => $position,
            'list'       => $list,
            'months'     => $months,
            'by_year'    => array_values($byYear),
            'year_sum'   => $yearSum,
            'charts'     => self::charts($months),
        ];
    }

    /**
     * Graficos do ano (desenhados no template em SVG): colunas e linhas ja com
     * as coordenadas na area 0..W x 0..H.
     */
    private static function charts(array $months): array
    {
        $w = 600;
        $h = 200;
        $step = $w / 12;
        $nice = static function (int $max): int {
            foreach ([5, 10, 15, 20, 25, 30, 40, 50, 60, 80, 100, 150, 200, 300, 500, 1000] as $n) {
                if ($max <= $n) {
                    return $n;
                }
            }
            return (int) (ceil($max / 500) * 500);
        };
        $ticks = static function (int $top): array {
            $parts = $top <= 5 ? $top : 5;
            return array_map(static fn ($i) => (int) round($top * $i / $parts), range(0, $parts));
        };
        $x = static fn (int $i): float => round($step * $i + $step / 2, 1);
        $y = static fn (float $v, int $top): float => round($h - ($top > 0 ? $v / $top : 0) * $h, 1);

        $maxFlow = 1;
        $maxQueue = 1;
        foreach ($months as $m) {
            if (!$m['future']) {
                $maxFlow = max($maxFlow, $m['in'], $m['out']);
                $maxQueue = max($maxQueue, $m['end'], $m['late']);
            }
        }
        $topFlow = $nice($maxFlow);
        $topQueue = $nice($maxQueue);

        $flow = [];
        $stack = [];
        $queue = ['end' => [], 'late' => []];
        $plan = [];
        $cols = [];
        foreach ($months as $i => $m) {
            $cx = $x($i);
            if ($m['future']) {
                continue;
            }
            $bw = 16;
            $flow[] = [
                ['x' => $cx - $bw - 1, 'y' => $y($m['in'], $topFlow), 'h' => $h - $y($m['in'], $topFlow), 'v' => $m['in'], 'w' => $bw, 'c' => 'in', 'i' => $i],
                ['x' => $cx + 1, 'y' => $y($m['out'], $topFlow), 'h' => $h - $y($m['out'], $topFlow), 'v' => $m['out'], 'w' => $bw, 'c' => 'out', 'i' => $i],
            ];
            $pY = $y($m['out_plan'], $topFlow);
            $tY = $y($m['out'], $topFlow);
            $stack[] = ['x' => $cx - 15, 'w' => 30, 'plan_y' => $pY, 'plan_h' => $h - $pY, 'un_y' => $tY, 'un_h' => $pY - $tY, 'total' => $m['out'], 'top' => $tY, 'i' => $i];
            $queue['end'][] = ['x' => $cx, 'y' => $y($m['end'], $topQueue), 'v' => $m['end'], 'i' => $i];
            $queue['late'][] = ['x' => $cx, 'y' => $y($m['late'], $topQueue), 'v' => $m['late'], 'i' => $i];
            $cols[] = ['x' => round($cx - $step / 2, 1), 'w' => round($step, 1), 'i' => $i];
            if ($m['plan_pct'] !== null) {
                $plan[] = ['x' => $cx, 'y' => $y($m['plan_pct'], 100), 'v' => $m['plan_pct'], 'i' => $i];
            }
        }
        $pts = static fn (array $list): string => implode(' ', array_map(static fn ($p) => $p['x'] . ',' . $p['y'], $list));
        $grid = static fn (array $t, int $top): array => array_map(static fn ($v) => ['v' => $v, 'y' => $y($v, $top)], $t);

        return [
            'w'       => $w,
            'h'       => $h,
            'labels'  => array_map(static fn ($i) => ['x' => $x($i), 't' => self::MONTHS[$i]], range(0, 11)),
            'cols'    => $cols,
            'flow'    => $flow,
            'stack'   => $stack,
            'flow_grid' => $grid($ticks($topFlow), $topFlow),
            'queue'   => $queue + ['end_pts' => $pts($queue['end']), 'late_pts' => $pts($queue['late'])],
            'queue_grid' => $grid($ticks($topQueue), $topQueue),
            'plan'    => $plan,
            'plan_pts' => $pts($plan),
            'plan_grid' => $grid([0, 20, 40, 60, 80, 100], 100),
        ];
    }

    private static function br(string $ymd): string
    {
        return $ymd !== '' ? date('d/m/Y', (int) strtotime($ymd)) : '';
    }
}
