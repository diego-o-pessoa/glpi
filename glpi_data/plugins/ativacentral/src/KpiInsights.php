<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use GlpiPlugin\Janetia\Recurrence;

/**
 * Indicadores de T.I.: o que se conclui dos numeros (resumo, alertas, recorrentes,
 * cruzamentos e sugestoes). So regras sobre os registros; a IA entra apenas nos
 * grupos de chamados recorrentes, e mesmo ali a quantidade, a tendencia e o
 * criterio sao conferidos aqui. So le: nada e aberto, alterado ou fechado.
 */
final class KpiInsights
{
    /** Criterio de recorrente, em 30 dias. */
    private const SAME = 3;
    private const SAME_ASSET = 2;
    private const SAME_CRITICAL = 2;
    private const DEPLOY_DAYS = 14;

    private const ASSETS = ['Computer' => ['glpi_computers', 'Computador'], 'Monitor' => ['glpi_monitors', 'Monitor'], 'Printer' => ['glpi_printers', 'Impressora'],
        'Phone' => ['glpi_phones', 'Telefone'], 'Peripheral' => ['glpi_peripherals', 'Periférico'], 'NetworkEquipment' => ['glpi_networkequipments', 'Equipamento de rede']];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $assets = null;

    private static function name(int $uid): string
    {
        static $c = [];
        return $uid > 0 ? ($c[$uid] ??= TaskApproval::userName($uid)) : '';
    }

    /** Etiqueta com link: C-12 (chamado). @return array{0: string, 1: string} */
    private static function tick(array $t): array
    {
        return ['C-' . $t['number'], TicketView::url((int) $t['id'])];
    }

    private static function imp(array $i): array
    {
        return ['M-' . ($i['number'] ?: $i['id']), TicketView::url((int) $i['id'])];
    }

    private static function proj(array $p): array
    {
        return ['P-' . $p['id'], $p['url']];
    }

    private static function pl(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    // ------------------------------------------------------------------
    // Ativos
    // ------------------------------------------------------------------

    /** Ativos ligados aos chamados carregados. @return array<string, array<string, mixed>> */
    private static function assets(array $l): array
    {
        global $DB;
        if (self::$assets !== null) {
            return self::$assets;
        }
        $out = [];
        $ids = array_keys(array_filter($l['tickets'], static fn ($t) => !$t['cancelled']));
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request(['SELECT' => ['itemtype', 'items_id', 'tickets_id'], 'FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $chunk, 'itemtype' => array_keys(self::ASSETS)]]) as $r) {
                $out[$r['itemtype'] . ':' . $r['items_id']]['tickets'][(int) $r['tickets_id']] = (int) $r['tickets_id'];
            }
        }
        foreach (self::ASSETS as $type => [$table, $label]) {
            $ids = [];
            foreach (array_keys($out) as $k) {
                [$t, $id] = explode(':', $k);
                if ($t === $type) {
                    $ids[] = (int) $id;
                }
            }
            if ($ids === []) {
                continue;
            }
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => ['id' => $ids]]) as $r) {
                $k = $type . ':' . $r['id'];
                $out[$k] += ['id' => (int) $r['id'], 'type' => $type, 'label' => $label, 'name' => (string) $r['name'], 'end' => '', 'life' => '',
                    'url' => match ($type) {
                        'Computer' => ComputerPage::url((int) $r['id']),
                        'Phone'    => PhonePage::url((int) $r['id']),
                        default    => $type::getFormURLWithID((int) $r['id']),
                    }];
            }
            foreach ($DB->request(['SELECT' => ['items_id', 'buy_date', 'use_date', 'warranty_date', 'warranty_duration', 'sink_time'], 'FROM' => 'glpi_infocoms', 'WHERE' => ['itemtype' => $type, 'items_id' => $ids]]) as $r) {
                $k = $type . ':' . $r['items_id'];
                $from = (string) ($r['warranty_date'] ?: $r['buy_date'] ?: '');
                if ($from !== '' && (int) $r['warranty_duration'] > 0) {
                    $out[$k]['end'] = date('Y-m-d', (int) strtotime($from . ' +' . (int) $r['warranty_duration'] . ' months'));
                }
                $used = (string) ($r['use_date'] ?: $r['buy_date'] ?: '');
                if ($used !== '' && (int) $r['sink_time'] > 0) {
                    $out[$k]['life'] = date('Y-m-d', (int) strtotime($used . ' +' . (int) $r['sink_time'] . ' years'));
                }
            }
        }
        // Ativo apagado do GLPI nao aparece
        return self::$assets = array_filter($out, static fn ($a) => isset($a['name']));
    }

    /** Ativos com chamado no mes, com garantia, custo e o que fazer. */
    private static function assetRows(array $l): array
    {
        global $DB;
        $rows = [];
        $day = substr($l['ref'], 0, 10);
        foreach (self::assets($l) as $a) {
            $list = array_intersect_key($l['tickets'], $a['tickets']);
            $in = array_filter($list, static fn ($t) => substr($t['date'], 0, 7) === $l['month']);
            if ($in === []) {
                continue;
            }
            $inc = count(array_filter($in, static fn ($t) => $t['incident']));
            $year = array_filter($list, static fn ($t) => substr($t['date'], 0, 4) === $l['year'] && $t['date'] <= $l['ref']);
            $incYear = count(array_filter($year, static fn ($t) => $t['incident']));
            $expired = $a['end'] !== '' && $a['end'] < $day;
            $old = $a['life'] !== '' && $a['life'] < $day;
            [$do, $tone] = match (true) {
                $incYear >= 3 && ($expired || $old) => ['Avaliar substituição', 'bad'],
                $inc >= 2 && $a['end'] !== '' && !$expired => ['Reparar pela garantia', 'warn'],
                $inc >= 2 => ['Reparar', 'warn'],
                default => ['Manter', 'ok'],
            };
            $rows[] = ['name' => $a['name'], 'label' => $a['label'], 'url' => $a['url'], 'inc' => $inc, 'total' => count($in), 'inc_year' => $incYear, 'ids' => array_keys($year),
                'refs' => array_values(array_map([self::class, 'tick'], $in)), 'expired' => $expired, 'old' => $old,
                'warranty' => $a['end'] === '' ? 'N/D' : ($expired ? 'Vencida em ' : 'Até ') . date('d/m/Y', (int) strtotime($a['end'])),
                'life' => $a['life'] === '' ? '' : ($old ? 'Vida útil terminou em ' : 'Vida útil até ') . date('m/Y', (int) strtotime($a['life'])),
                'do' => $do, 'tone' => $tone, 'cost' => null];
        }
        usort($rows, static fn ($a, $b) => [$b['inc'], $b['total'], $b['inc_year']] <=> [$a['inc'], $a['total'], $a['inc_year']]);
        $rows = array_slice($rows, 0, 10);
        $ids = array_merge([], ...array_column($rows, 'ids'));
        if ($ids !== []) {
            $cost = [];
            foreach ($DB->request(['SELECT' => ['tickets_id', 'actiontime', 'cost_time', 'cost_fixed', 'cost_material'], 'FROM' => 'glpi_ticketcosts', 'WHERE' => ['tickets_id' => $ids]]) as $c) {
                $cost[(int) $c['tickets_id']] = ($cost[(int) $c['tickets_id']] ?? 0) + (int) $c['actiontime'] / 3600 * (float) $c['cost_time'] + (float) $c['cost_fixed'] + (float) $c['cost_material'];
            }
            foreach ($rows as &$r) {
                $mine = array_intersect_key($cost, array_flip($r['ids']));
                $r['cost'] = $mine === [] ? null : KpiReport::fmt(array_sum($mine), 'money');
            }
        }
        return $rows;
    }

    // ------------------------------------------------------------------
    // Recorrentes
    // ------------------------------------------------------------------

    private static function ai(): bool
    {
        return class_exists(Recurrence::class) && \Plugin::isPluginActive('janetia');
    }

    /** Inicio da janela lida: 60 dias ate a data (30 de comparacao). */
    public static function windowStart(string $month, string $ref): string
    {
        return min(date('Y-m-d 00:00:00', (int) strtotime($month . '-01 -30 days')), date('Y-m-d 00:00:00', (int) strtotime($ref . ' -60 days')));
    }

    /**
     * Confere o criterio de um grupo no mes: a maior quantidade em 30 dias
     * (com pelo menos um chamado do mes) e a tendencia. null = nao e recorrente.
     *
     * @param list<int> $ids
     */
    private static function check(array $ids, array $l, string $month, string $ref): ?array
    {
        $from = self::windowStart($month, $ref);
        $list = array_filter(array_intersect_key($l['tickets'], array_flip($ids)), static fn ($t) => !$t['cancelled'] && $t['date'] >= $from && $t['date'] <= $ref);
        uasort($list, static fn ($a, $b) => strcmp($a['date'], $b['date']));
        $best = ['rank' => 0];
        foreach ($list as $end) {
            $start = date('Y-m-d H:i:s', (int) strtotime($end['date'] . ' -30 days'));
            $win = array_filter($list, static fn ($t) => $t['date'] > $start && $t['date'] <= $end['date']);
            if (array_filter($win, static fn ($t) => substr($t['date'], 0, 7) === $month) === []) {
                continue;
            }
            $asset = 0;
            foreach (self::assets($l) as $a) {
                $asset = max($asset, count(array_intersect_key($win, $a['tickets'])));
            }
            $crit = [];
            foreach ($win as $t) {
                if ($t['critical']) {
                    $crit[$t['cat'] . '|' . $t['module']] = ($crit[$t['cat'] . '|' . $t['module']] ?? 0) + 1;
                }
            }
            $c = max([0, ...$crit]);
            $n = count($win);
            $rule = $n >= self::SAME ? $n . ' do mesmo problema em 30 dias' : ($c >= self::SAME_CRITICAL ? $c . ' críticos no mesmo sistema em 30 dias' : ($asset >= self::SAME_ASSET ? $asset . ' no mesmo ativo em 30 dias' : ''));
            if ($rule !== '' && $n > $best['rank']) {
                $best = ['rank' => $n, 'rule' => $rule];
            }
        }
        if ($best['rank'] === 0) {
            return null;
        }
        $cut = date('Y-m-d H:i:s', (int) strtotime($ref . ' -30 days'));
        $now = count(array_filter($list, static fn ($t) => $t['date'] > $cut));
        $prev = count($list) - $now;
        return ['n' => count($list), 'list' => $list, 'rule' => $best['rule'],
            'trend' => [$now > $prev ? 'Subindo' : ($now < $prev ? 'Caindo' : 'Estável'), $now > $prev ? 'bad' : ($now < $prev ? 'ok' : ''), $now . ' nos últimos 30 dias, ' . $prev . ' nos 30 anteriores']];
    }

    /** Problemas recorrentes confirmados nos outros meses ja lidos. @return array<int, int> mes => quantidade */
    public static function recurringHistory(array $l): array
    {
        $out = [];
        if (self::ai()) {
            foreach (Recurrence::months($l['year']) as $month => $groups) {
                if ($month <= $l['month']) {
                    $ref = min($l['ref'], date('Y-m-t 23:59:59', (int) strtotime($month . '-01')));
                    $out[(int) substr($month, 5)] = count(array_filter($groups, static fn ($g) => self::check($g['ids'], $l, $month, $ref) !== null));
                }
            }
        }
        return $out;
    }

    /**
     * Grupos do mes: os que a IA juntou pelo significado e, sem precisar dela,
     * os de mesmo ativo e os criticos do mesmo sistema.
     */
    public static function recurring(array $l): array
    {
        $state = self::ai() ? Recurrence::state($l['month']) : ['status' => 'none'];
        $groups = [];
        $covered = [];
        $imps = array_column($l['improvements'], null, 'number');
        foreach ($state['groups'] ?? [] as $g) {
            $c = self::check($g['ids'], $l, $l['month'], $l['ref']);
            if ($c === null) {
                continue;
            }
            $covered[] = array_keys($c['list']);
            $links = [];
            foreach ($g['related'] as $code) {
                $id = (int) substr($code, 2);
                if ($code[0] === 'M' && isset($imps[$id])) {
                    $i = $imps[$id];
                    $links[] = [...self::imp($i), $i['name'], $i['done'] !== '' ? 'Entregue em ' . date('d/m/Y', (int) strtotime($i['done'])) : 'Em aberto'];
                } elseif ($code[0] === 'P' && isset($l['projects'][$id])) {
                    $p = $l['projects'][$id];
                    $links[] = [...self::proj($p), $p['name'], $p['done'] !== '' ? 'Concluído' : 'Em andamento'];
                }
            }
            $groups[] = ['ai' => true, 'links' => $links] + $c + $g + ['refs' => array_values(array_map([self::class, 'tick'], $c['list']))];
        }
        $recent = array_filter($l['tickets'], static fn ($t) => !$t['cancelled'] && $t['incident'] && $t['date'] >= self::windowStart($l['month'], $l['ref']));
        $byRule = [];
        foreach (self::assets($l) as $a) {
            $byRule[] = [array_keys(array_intersect_key($recent, $a['tickets'])), 'Incidentes repetidos em ' . $a['name'], $a['label'] . ' ' . $a['name'], self::SAME_ASSET];
        }
        $crit = [];
        foreach ($recent as $id => $t) {
            if ($t['critical']) {
                $crit[$t['cat'] . ($t['module'] !== '' ? ' › ' . $t['module'] : '')][] = $id;
            }
        }
        foreach ($crit as $where => $ids) {
            $byRule[] = [$ids, 'Incidentes críticos repetidos em ' . $where, $where, self::SAME_CRITICAL];
        }
        foreach ($byRule as [$ids, $title, $where, $min]) {
            if (count($ids) < $min || ($c = self::check($ids, $l, $l['month'], $l['ref'])) === null) {
                continue;
            }
            // Ja contado num grupo lido pela IA
            foreach ($covered as $seen) {
                if (array_diff(array_keys($c['list']), $seen) === []) {
                    continue 2;
                }
            }
            $groups[] = ['ai' => false, 'links' => [], 'problem' => $title, 'where' => $where, 'cause' => '', 'workaround' => '', 'solution' => '', 'relation' => '', 'register' => '', 'effort' => 'medio',
                'urgency' => str_contains($title, 'críticos') ? 'alta' : 'media'] + $c + ['refs' => array_values(array_map([self::class, 'tick'], $c['list']))];
        }
        $rank = ['alta' => 0, 'media' => 1, 'baixa' => 2];
        usort($groups, static fn ($a, $b) => [$rank[$a['urgency']] ?? 1, -$a['n']] <=> [$rank[$b['urgency']] ?? 1, -$b['n']]);
        unset($state['groups']);
        return ['groups' => $groups, 'can_run' => self::ai() && Recurrence::available(), 'on' => self::ai()] + $state;
    }

    // ------------------------------------------------------------------
    // Resumo, alertas, destaques, cruzamentos e sugestoes
    // ------------------------------------------------------------------

    public static function build(array $l, array $rec, array $goals): array
    {
        $ref = $l['ref'];
        $day = substr($ref, 0, 10);
        $cur = $l['cells'][$l['last']] ?? [];
        $before = $l['cells'][$l['last'] - 1] ?? [];
        $v = static fn (string $k, ?array $c = null): ?float => isset(($c ?? $cur)[$k]['v']) ? (float) ($c ?? $cur)[$k]['v'] : null;
        $txt = static fn (string $k): string => $cur[$k]['t'] ?? 'N/D';
        $refs = static fn (array $list): array => array_values(array_map([self::class, 'tick'], $list));
        $live = array_filter($l['tickets'], static fn ($t) => !$t['cancelled']);
        $inMonth = array_filter($live, static fn ($t) => substr($t['date'], 0, 7) === $l['month']);
        $open = array_filter($live, static fn ($t) => KpiReport::openAt($t, $ref));

        $critOpen = array_filter($open, static fn ($t) => $t['critical']);
        $secOpen = array_filter($open, static fn ($t) => $t['security']);
        $late = array_filter($open, static fn ($t) => $t['ttr_due'] !== '' && $t['ttr_due'] < $ref);
        $mute = array_filter($open, static fn ($t) => $t['tto_due'] !== '' && $t['tto_due'] < $ref && ($t['reply'] === '' || $t['reply'] > $ref));
        $imps = array_filter($l['improvements'], static fn ($i) => $i['open'] <= $day && ($i['done'] === '' || $i['done'] > $day));
        $impLate = array_filter($imps, static fn ($i) => $i['due'] !== '' && $i['due'] < $day);
        $impOld = array_filter($imps, static fn ($i) => KpiReport::days($i['open'], $day) > KpiReport::OLD_DAYS);
        $running = array_filter($l['projects'], static fn ($p) => $p['start'] <= $day && ($p['done'] === '' || $p['done'] > $day));
        $prjLate = array_filter($running, static fn ($p) => $p['due'] !== '' && $p['due'] < $day);
        $byDue = static fn (array $list): array => (static function () use ($list) {
            usort($list, static fn ($a, $b) => strcmp($a['due'], $b['due']));
            return $list;
        })();
        $impLate = $byDue($impLate);
        $prjLate = $byDue($prjLate);
        $assets = self::assetRows($l);

        // Alertas
        $alerts = [];
        $alert = static function (string $tone, string $title, string $do, array $r) use (&$alerts): void {
            $alerts[] = ['tone' => $tone, 'title' => $title, 'do' => $do, 'refs' => $r];
        };
        if ($critOpen !== []) {
            $alert('bad', self::pl(count($critOpen), 'incidente crítico em aberto', 'incidentes críticos em aberto'), 'Definir responsável e resolver hoje.', $refs($critOpen));
        }
        if ($secOpen !== []) {
            $alert('bad', self::pl(count($secOpen), 'incidente de segurança em aberto', 'incidentes de segurança em aberto'), 'Isolar o equipamento e concluir a análise.', $refs($secOpen));
        }
        if ($mute !== []) {
            $alert('warn', self::pl(count($mute), 'chamado sem a 1ª resposta e com o prazo vencido', 'chamados sem a 1ª resposta e com o prazo vencido'), 'Responder ao solicitante.', $refs($mute));
        }
        if ($late !== []) {
            $alert(count($late) * 10 >= count($open) * 3 ? 'bad' : 'warn', self::pl(count($late), 'chamado em aberto com o SLA de resolução estourado', 'chamados em aberto com o SLA de resolução estourado') . ' (de ' . count($open) . ' em aberto)', 'Redistribuir ou combinar novo prazo com o solicitante.', $refs($late));
        }
        foreach ($rec['groups'] as $g) {
            if ($g['urgency'] === 'alta') {
                $alert('bad', 'Problema recorrente: ' . $g['problem'], 'Ver a parte 4 e tratar a causa, não só cada chamado.', $g['refs']);
            }
        }
        if ($prjLate !== []) {
            $alert('warn', self::pl(count($prjLate), 'projeto com o prazo vencido', 'projetos com o prazo vencido'), 'Replanejar a data ou cortar o que falta.', array_map([self::class, 'proj'], $prjLate));
        }
        if ($impLate !== []) {
            $alert('warn', self::pl(count($impLate), 'melhoria com o prazo vencido', 'melhorias com o prazo vencido'), 'Confirmar nova Previsão T.I. com quem pediu.', array_map([self::class, 'imp'], $impLate));
        }
        foreach (['sla_tto' => 'SLA de 1ª resposta', 'sla_ttr' => 'SLA de resolução'] as $k => $n) {
            if (isset($goals[$k]) && $v($k) !== null && $v($k) < $goals[$k]) {
                $alert($v($k) < $goals[$k] - 10 ? 'bad' : 'warn', $n . ' em ' . $txt($k) . ' (' . $cur[$k]['n'] . '), abaixo da meta de ' . KpiReport::fmt($goals[$k], 'pct'), 'Ver os chamados fora do prazo.',
                    $refs(array_filter($inMonth, static fn ($t) => isset(self::slaOut($l, $k === 'sla_tto' ? 'tto' : 'ttr')[$t['id']]))));
            }
        }
        usort($alerts, static fn ($a, $b) => ($a['tone'] === 'bad' ? 0 : 1) <=> ($b['tone'] === 'bad' ? 0 : 1));

        $bad = count(array_filter($alerts, static fn ($a) => $a['tone'] === 'bad'));
        $level = $bad > 0 ? 'bad' : ($alerts !== [] ? 'warn' : 'ok');
        $overall = ['tone' => $level, 'label' => ['bad' => 'Vermelho', 'warn' => 'Amarelo', 'ok' => 'Verde'][$level],
            'why' => $bad > 0 ? self::pl($bad, 'alerta grave', 'alertas graves') . (count($alerts) > $bad ? ' e ' . self::pl(count($alerts) - $bad, 'ponto de atenção', 'pontos de atenção') : '') : ($alerts !== [] ? self::pl(count($alerts), 'ponto de atenção, nenhum grave', 'pontos de atenção, nenhum grave') : 'Nenhum alerta')];

        // Resumo executivo (ate 5 pontos), chamados e melhorias sempre separados
        $solved = array_filter($live, static fn ($t) => $t['done'] !== '' && substr($t['done'], 0, 7) === $l['month'] && $t['done'] <= $ref);
        $summary = [];
        $b0 = $v('backlog', $before);
        $summary[] = 'Chamados: ' . self::pl(count($inMonth), 'aberto', 'abertos') . ' e ' . self::pl(count($solved), 'resolvido', 'resolvidos') . ' no mês; ' . count($open) . ' em aberto' . ($b0 !== null ? ' (eram ' . (int) $b0 . ' no fim do mês anterior)' : '') . '.';
        $summary[] = 'SLA: 1ª resposta em ' . $txt('sla_tto') . (isset($cur['sla_tto']) ? ' (' . $cur['sla_tto']['n'] . ')' : '') . ' e resolução em ' . $txt('sla_ttr') . (isset($cur['sla_ttr']) ? ' (' . $cur['sla_ttr']['n'] . ')' : '') . '. Satisfação: ' . $txt('csat') . (isset($cur['csat']) ? ' de 5 (' . $cur['csat']['n'] . ')' : '') . '.';
        $summary[] = $rec['groups'] !== [] ? self::pl(count($rec['groups']), 'problema recorrente', 'problemas recorrentes') . '; o principal é "' . $rec['groups'][0]['problem'] . '" (' . $rec['groups'][0]['n'] . ' chamados).'
            : (($rec['status'] ?? '') === 'done' ? 'Nenhum problema recorrente no mês.' : 'Recorrentes: a leitura dos chamados com a IA ainda não foi feita neste mês.');
        $summary[] = isset($cur['imp_done']) ? 'Melhorias: ' . str_replace(' / ', ' entregues e ', $cur['imp_done']['t']) . ' pendentes, ' . count($impLate) . ' com o prazo vencido e ' . count($impOld) . ' há mais de ' . KpiReport::OLD_DAYS . ' dias.' : 'Melhorias: N/D (nenhuma aprovada).';
        $summary[] = $l['projects'] === [] ? 'Projetos: N/D (nenhum cadastrado).' : 'Projetos: ' . count($running) . ' em andamento, ' . count($prjLate) . ' com o prazo vencido; SPI ' . $txt('spi') . '.';

        // Divisao do mes
        $group = static function (array $list, callable $key) {
            $out = [];
            foreach ($list as $t) {
                $out[$key($t)][] = $t;
            }
            uasort($out, static fn ($a, $b) => count($b) <=> count($a));
            return $out;
        };
        $kinds = ['incident' => 'Incidente', 'service' => 'Serviço', 'project' => 'Projeto'];
        $split = static function (array $groups) use ($refs): array {
            $max = max([1, ...array_map('count', array_values($groups))]);
            return array_map(static fn ($n, $list) => ['name' => (string) $n, 'n' => count($list), 'pct' => (int) round(count($list) * 100 / $max), 'refs' => $refs($list)], array_keys($groups), $groups);
        };
        $erp = array_filter($inMonth, static fn ($t) => $t['incident'] && $t['cat'] === TicketCategories::PROTHEUS);
        $breakdown = [
            ['title' => 'Por técnico', 'sub' => 'chamados resolvidos no mês', 'rows' => $split($group($solved, static fn ($t) => self::name($t['tech']) ?: 'Sem responsável'))],
            ['title' => 'Por tipo', 'sub' => 'chamados abertos no mês', 'rows' => $split($group($inMonth, static fn ($t) => $kinds[$t['kind']] ?? 'Serviço'))],
            ['title' => 'Por categoria', 'sub' => 'incidentes abertos no mês', 'rows' => $split($group(array_filter($inMonth, static fn ($t) => $t['incident']), static fn ($t) => $t['cat'] . ($t['sub'] !== '' ? ' › ' . $t['sub'] : '')))],
            ['title' => 'Por módulo do ERP', 'sub' => 'incidentes do Protheus no mês', 'rows' => $split($group($erp, static fn ($t) => $t['module'] !== '' ? $t['module'] : 'Módulo não informado'))],
        ];

        $deploys = self::deploys($l, $live);
        $disputes = self::disputes($prjLate, $inMonth, $day);
        $list = static fn (array $rows, callable $ref): array => array_map(static fn ($r) => ['ref' => $ref($r), 'name' => $r['name'], 'due' => $r['due'] !== '' ? date('d/m/Y', (int) strtotime($r['due'])) : 'Sem prazo',
            'late' => $r['due'] !== '' && $r['due'] < $day ? KpiReport::days($r['due'], $day) : 0, 'open' => KpiReport::days($r['open'] ?? $r['start'], $day)], array_slice($rows, 0, 10));
        // Atrasadas primeiro, depois as mais antigas
        $impList = array_column([...$impLate, ...array_values($impOld)], null, 'id');
        $prjList = array_column([...$prjLate, ...array_values($running)], null, 'id');

        return [
            'summary'     => $summary,
            'overall'     => $overall,
            'alerts'      => $alerts,
            'breakdown'   => $breakdown,
            'imp_list'    => $list(array_values($impList), [self::class, 'imp']),
            'imp_total'   => count($impList),
            'prj_list'    => $list(array_values($prjList), [self::class, 'proj']),
            'prj_total'   => count($prjList),
            'assets'      => $assets,
            'deploys'     => $deploys,
            'disputes'    => $disputes,
            'suggestions' => self::suggestions(compact('l', 'cur', 'goals', 'rec', 'inMonth', 'solved', 'open', 'late', 'mute', 'imps', 'impLate', 'impOld', 'prjLate', 'assets', 'deploys', 'b0', 'refs')),
        ];
    }

    /** Chamados fora do SLA pelo relatorio de SLA. @return array<int, true> */
    private static function slaOut(array $l, string $which): array
    {
        static $c = [];
        return $c[$which] ??= array_fill_keys(array_column(array_filter($l['sla'], static fn ($t) => $t['month'] === $l['month'] && $t[$which . '_key'] === 'out'), 'id'), true);
    }

    /** Chamados do mesmo modulo (ou ferramenta) antes e depois de cada melhoria entregue no mes. */
    private static function deploys(array $l, array $live): array
    {
        $out = [];
        $day = substr($l['ref'], 0, 10);
        foreach ($l['improvements'] as $i) {
            if (substr($i['done'], 0, 7) !== $l['month'] || $i['done'] > $day || ($i['tool'] === '' && $i['module'] === '')) {
                continue;
            }
            $same = array_filter($live, static fn ($t) => $i['module'] !== '' ? $t['module'] === $i['module'] : $t['cat'] === $i['tool']);
            // Mesma quantidade de dias dos dois lados, para a comparacao ser justa
            $days = min(self::DEPLOY_DAYS, KpiReport::days($i['done'], $day));
            if ($days < 3) {
                continue;
            }
            $from = date('Y-m-d', (int) strtotime($i['done'] . ' -' . $days . ' days'));
            $to = date('Y-m-d', (int) strtotime($i['done'] . ' +' . $days . ' days'));
            $before = count(array_filter($same, static fn ($t) => substr($t['date'], 0, 10) >= $from && substr($t['date'], 0, 10) < $i['done']));
            $after = array_filter($same, static fn ($t) => substr($t['date'], 0, 10) > $i['done'] && substr($t['date'], 0, 10) <= $to);
            $out[] = ['ref' => self::imp($i), 'name' => $i['name'], 'where' => $i['module'] ?: $i['tool'], 'done' => date('d/m', (int) strtotime($i['done'])), 'days' => $days, 'before' => $before, 'after' => count($after),
                'up' => count($after) >= 3 && count($after) > $before, 'refs' => array_values(array_map([self::class, 'tick'], $after))];
        }
        usort($out, static fn ($a, $b) => ($b['after'] - $b['before']) <=> ($a['after'] - $a['before']));
        return array_slice($out, 0, 10);
    }

    /** Projetos atrasados cuja equipe tambem atende chamados no mes. */
    private static function disputes(array $late, array $inMonth, string $day): array
    {
        $load = array_count_values(array_filter(array_column($inMonth, 'tech')));
        $avg = $load === [] ? 0 : array_sum($load) / count($load);
        $out = [];
        foreach ($late as $p) {
            $left = array_filter($p['tasks'], static fn ($t) => $t['done'] === '' || $t['done'] > $day);
            $people = array_unique(array_merge([$p['uid']], ...array_column($left, 'users')));
            $shared = array_intersect_key($load, array_flip($people));
            arsort($shared);
            $out[] = ['ref' => self::proj($p), 'name' => $p['name'], 'late' => KpiReport::days($p['due'], $day), 'left' => count($left),
                'people' => array_map(static fn ($u, $n) => self::name((int) $u) . ': ' . self::pl($n, 'chamado', 'chamados'), array_keys($shared), $shared),
                'read' => $shared === [] ? 'A equipe do projeto não recebeu chamados no mês' : (max($shared) >= $avg * 0.75 ? 'Provável disputa: a carga de chamados está perto ou acima da média da equipe (' . number_format($avg, 1, ',', '.') . ' por técnico)' : 'Mesma equipe, com menos chamados que a média (' . number_format($avg, 1, ',', '.') . ' por técnico)')];
        }
        return array_slice($out, 0, 10);
    }

    /** Ate 10, por impacto e esforco. Cada uma sai de um registro que existe. */
    private static function suggestions(array $x): array
    {
        $all = [];
        $refs = $x['refs'];
        $add = static function (int $impact, string $effort, string $do, string $why, array $r, string $gain, string $who, string $kpi) use (&$all): void {
            $all[] = ['score' => $impact * 10 - ['baixo' => 0, 'medio' => 3, 'alto' => 6][$effort], 'impact' => ['', 'Baixo', 'Médio', 'Alto'][$impact], 'effort' => ['baixo' => 'Baixo', 'medio' => 'Médio', 'alto' => 'Alto'][$effort],
                'do' => $do, 'why' => $why, 'refs' => $r, 'gain' => $gain, 'who' => $who, 'kpi' => $kpi];
        };
        $boss = 'Gestor do T.I.';
        // Quem mais resolve naquela lista de chamados
        $expert = static function (array $list) use ($boss): string {
            $n = array_count_values(array_filter(array_column($list, 'tech')));
            arsort($n);
            return $n === [] ? $boss : self::name((int) array_key_first($n));
        };

        // Repeticao num ativo que ja tem sugestao propria (trocar ou acionar a garantia)
        $own = array_map(static fn ($a) => $a['label'] . ' ' . $a['name'], array_filter($x['assets'], static fn ($a) => $a['tone'] === 'bad' || $a['do'] === 'Reparar pela garantia'));
        foreach ($x['rec']['groups'] as $g) {
            if (!$g['ai'] && in_array($g['where'], $own, true)) {
                continue;
            }
            $done = $g['links'] !== [];
            $add(['alta' => 3, 'media' => 2, 'baixa' => 1][$g['urgency']] ?? 2, $g['effort'],
                $g['solution'] !== '' ? $g['solution'] : 'Investigar a causa de "' . $g['problem'] . '"',
                $g['problem'] . ': ' . $g['rule'], $g['refs'],
                $done ? 'Evita novos chamados; já existe ' . implode(', ', array_column($g['links'], 0)) : 'Evita novos chamados do mesmo problema', $expert($g['list']), 'Problemas recorrentes, Incidentes abertos');
        }
        foreach ($x['assets'] as $a) {
            if ($a['tone'] === 'bad') {
                $add(2, 'alto', 'Avaliar a troca de ' . $a['name'], self::pl($a['inc_year'], 'incidente', 'incidentes') . ' no ano; garantia: ' . mb_strtolower($a['warranty']), $a['refs'], 'Menos paradas e fim do gasto com reparo', $boss, 'Incidentes abertos');
            } elseif ($a['tone'] === 'warn' && $a['do'] === 'Reparar pela garantia') {
                $add(2, 'baixo', 'Acionar a garantia de ' . $a['name'], self::pl($a['inc'], 'incidente', 'incidentes') . ' no mês com a garantia válida', $a['refs'], 'Reparo sem custo', $expert(array_intersect_key($x['inMonth'], array_flip($a['ids']))), 'Incidentes abertos');
            }
        }
        if ($x['mute'] !== []) {
            $add(3, 'baixo', 'Responder os chamados sem 1ª resposta e pôr alguém de olho na fila', count($x['mute']) . ' com o prazo da 1ª resposta vencido', $refs($x['mute']), 'O solicitante sabe que foi atendido', $boss, 'SLA de atendimento');
        }
        if ($x['late'] !== []) {
            $add(3, 'medio', 'Fazer um mutirão nos chamados com o SLA estourado, do mais antigo ao mais novo', count($x['late']) . ' de ' . count($x['open']) . ' em aberto', $refs($x['late']), 'Baixa o backlog e tira os atrasados da fila', $boss, 'SLA de resolução, Backlog');
        }
        $backlog = count($x['open']);
        if ($x['b0'] !== null && $x['b0'] >= 5 && $backlog > $x['b0'] * 1.2) {
            $add(2, 'medio', 'Rever a divisão dos chamados na tela Pendências', 'O backlog passou de ' . (int) $x['b0'] . ' para ' . $backlog, [], 'Fila volta a cair', $boss, 'Backlog de chamados');
        }
        // Duvida e erro de uso se resolvem ensinando
        $teach = [];
        foreach ($x['inMonth'] as $t) {
            if (in_array($t['sub'], ['Dúvidas', 'Erro Operacional'], true)) {
                $teach[$t['module'] !== '' ? $t['module'] : $t['cat'] . ' › ' . $t['sub']][] = $t;
            }
        }
        uasort($teach, static fn ($a, $b) => count($b) <=> count($a));
        if ($teach !== [] && count(reset($teach)) >= 3) {
            $t = reset($teach);
            $add(2, 'baixo', 'Escrever artigo na base de conhecimento e treinar os usuários de ' . key($teach), count($t) . ' dúvidas ou erros de uso no mês', $refs($t), 'O usuário resolve sozinho', $expert($t), 'Incidentes abertos, Resolvidos no primeiro contato');
        }
        // Acesso e senha sao o caso classico de automacao
        $pass = array_filter($x['inMonth'], static fn ($t) => $t['sub'] === 'Acessos e Senhas');
        if (count($pass) >= 5) {
            $add(2, 'alto', 'Automatizar a liberação de acessos e a troca de senha', count($pass) . ' chamados de Acessos e Senhas no mês', $refs($pass), 'Libera tempo da equipe', $boss, 'Chamados por técnico, TMR');
        }
        foreach ($x['deploys'] as $d) {
            if ($d['up']) {
                $add(2, 'medio', 'Revisar a entrega ' . $d['ref'][0] . ' (' . $d['where'] . ')', 'Os chamados de ' . $d['where'] . ' foram de ' . $d['before'] . ' para ' . $d['after'] . ' em ' . $d['days'] . ' dias; relação ainda não confirmada', [$d['ref'], ...$d['refs']], 'Corrige cedo um possível efeito da entrega', $boss, 'Falhas pós-deploy');
                break;
            }
        }
        if ($x['impLate'] !== []) {
            $add(2, 'baixo', 'Confirmar nova data das melhorias atrasadas', count($x['impLate']) . ' com o prazo vencido', array_map([self::class, 'imp'], $x['impLate']), 'Quem pediu passa a ter uma data real', $boss, 'Melhorias entregues no prazo');
        }
        $forgotten = array_filter($x['impOld'], static fn ($i) => $i['due'] === '');
        if ($forgotten !== []) {
            $add(1, 'baixo', 'Dar prazo ou cancelar as melhorias paradas', count($forgotten) . ' há mais de ' . KpiReport::OLD_DAYS . ' dias e sem prazo', array_values(array_map([self::class, 'imp'], $forgotten)), 'Fila só com o que vai ser feito', $boss, 'Pendentes há mais de ' . KpiReport::OLD_DAYS . ' dias');
        }
        if ($x['prjLate'] !== []) {
            $add(3, 'medio', 'Replanejar os projetos atrasados e separar horas da equipe para eles', self::pl(count($x['prjLate']), 'projeto', 'projetos') . ' com o prazo vencido', array_map([self::class, 'proj'], $x['prjLate']), 'Datas confiáveis e entrega dos projetos', $boss, 'Projetos entregues no prazo, SPI');
        }
        if ($x['solved'] !== [] && !isset($x['cur']['tma'])) {
            $add(1, 'baixo', 'Registrar a duração nas tarefas do chamado', 'Nenhum dos ' . count($x['solved']) . ' chamados resolvidos no mês tem tempo trabalhado', [], 'Passa a existir TMA', 'Equipe do T.I.', 'Tempo médio de atendimento');
        }
        usort($all, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($all, 0, 10);
    }
}
