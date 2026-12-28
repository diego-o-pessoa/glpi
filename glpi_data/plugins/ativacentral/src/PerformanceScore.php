<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Nota de desempenho do T.I. (0 a 100): so a conta, sem banco.
 * Seis metas, nenhuma passa do proprio peso; abaixo do alvo rende pontos
 * proporcionais. Nada e arredondado antes do fim. Os casos de teste da
 * especificacao estao em tests/performance_score.php.
 */
final class PerformanceScore
{
    /** Valores iniciais; os que valem ficam em tabela (Performance::params). */
    public const DEFAULTS = [
        'days'          => 30,   // aberto ha mais de N dias
        'open_max'      => 1,    // ate N por mes = pontos cheios
        'open_half'     => 2,    // ate N por mes = metade
        'tto_goal'      => 90,
        'ttr_goal'      => 90,
        'rate_goal'     => 4.5,
        'rate_pct'      => 30,
        'rate_min'      => 5,    // menos avaliacoes que isso tira a meta da conta
        'share_goal'    => 10,
        'delivery_goal' => 90,
        'w_open'        => 15,
        'w_tto'         => 10,
        'w_ttr'         => 15,
        'w_rate'        => 10,
        'w_share'       => 15,
        'w_delivery'    => 35,
        'cut'           => 80,
        'use_imp'       => 1,    // entregas: melhorias com prazo
        'use_tasks'     => 1,    // entregas: tarefas de projeto com prazo
    ];

    /** Metas na ordem da tela: chave => [nome, nome curto da coluna]. */
    public const GOALS = [
        'open'     => ['Abertos há mais de %d dias', 'Abertos +%d dias'],
        'tto'      => ['SLA de 1ª resposta', '1ª resposta'],
        'ttr'      => ['SLA de encerramento', 'Encerramento'],
        'rate'     => ['Avaliação do usuário', 'Avaliação'],
        'share'    => ['Participação', 'Participação'],
        'delivery' => ['Entregas no prazo', 'Entregas'],
    ];

    public const STATUS = [
        'ok'   => 'Cumprida',
        'part' => 'Parcial',
        'zero' => 'Não cumprida',
        'off'  => 'Fora da conta',
        'none' => 'Sem dados',
    ];

    /**
     * @param array $in open: [rotulo do mes => quantidade|null]; solved, team;
     *                  tto_in/tto_base, ttr_in/ttr_base; rate_n, rate_sum;
     *                  worked/workdays (dias); due_in, due
     * @return array{goals: array<string, array>, score: ?float, prize: ?float, partial: float}
     */
    public static function score(array $in, array $p): array
    {
        $g = [];
        $solved = (int) $in['solved'];
        $full = 'Meta cumprida: pontos cheios';

        // 1. Abertos ha mais de N dias: media dos meses que tem foto
        $w = (float) $p['w_open'];
        $pts = [];
        $txt = [];
        foreach ($in['open'] as $label => $n) {
            if ($n === null) {
                continue;
            }
            $pts[] = $n <= $p['open_max'] ? $w : ($n <= $p['open_half'] ? $w / 2 : 0.0);
            $txt[] = $label . ': ' . $n;
        }
        $v = $pts !== [] ? array_sum($pts) / count($pts) : null;
        $g['open'] = self::goal('open', $v, $w, $txt !== [] ? implode(' · ', $txt) : 'Nenhuma foto mensal ainda', 'Até ' . (int) $p['open_max'] . ' por mês',
            $v === null ? '—' : ($v >= $w ? $full : 'Média dos meses: (' . implode(' + ', array_map(static fn ($x) => self::n($x, 1), $pts)) . ') ÷ ' . count($pts)), $p);

        // 2 e 3. SLA
        foreach (['tto', 'ttr'] as $k) {
            $w = (float) $p['w_' . $k];
            $base = (int) $in[$k . '_base'];
            $goal = (float) $p[$k . '_goal'];
            $pct = $base > 0 ? $in[$k . '_in'] * 100 / $base : null;
            $out = $solved - $base;
            $g[$k] = self::goal($k, $pct === null ? null : self::cap($pct, $goal) * $w, $w,
                $pct === null ? 'Nenhum chamado para medir' : $in[$k . '_in'] . ' de ' . $base . ' chamados no prazo (' . self::n($pct) . '%)' . ($out > 0 ? ' · ' . $out . ' fora da conta' : ''),
                self::s($goal) . '%', $pct === null ? '—' : ($pct >= $goal ? $full : self::n($pct) . '% ÷ ' . self::s($goal) . '% × ' . self::s($w)), $p);
            $g[$k]['pct'] = $pct;
        }

        // 4. Avaliacao: media x quantos avaliaram; poucas avaliacoes tiram a meta
        $w = (float) $p['w_rate'];
        $n = (int) $in['rate_n'];
        $target = 'Nota ' . self::s((float) $p['rate_goal']) . ' e ' . self::s((float) $p['rate_pct']) . '% avaliados';
        if ($solved === 0) {
            $g['rate'] = self::goal('rate', null, $w, 'Nenhum chamado resolvido', $target, '—', $p);
        } elseif ($n < (int) $p['rate_min']) {
            $g['rate'] = self::goal('rate', null, $w, $n === 0 ? 'Nenhuma avaliação' : $n . ($n === 1 ? ' avaliação' : ' avaliações'), $target,
                'Menos de ' . (int) $p['rate_min'] . ' avaliações: a meta sai da conta', $p);
            $g['rate']['status'] = 'off';
        } else {
            $avg = $in['rate_sum'] / $n;
            $pct = $n * 100 / $solved;
            $a = self::cap($avg, (float) $p['rate_goal']);
            $b = self::cap($pct, (float) $p['rate_pct']);
            $calc = array_filter([
                $a < 1 ? self::n($avg) . ' ÷ ' . self::s((float) $p['rate_goal']) : '',
                $b < 1 ? self::n($pct) . '% ÷ ' . self::s((float) $p['rate_pct']) . '%' : '',
            ]);
            $g['rate'] = self::goal('rate', $a * $b * $w, $w, 'Nota ' . self::n($avg) . ', com ' . $n . ' de ' . $solved . ' chamados avaliados (' . self::n($pct) . '%)', $target,
                $calc === [] ? $full : '(' . implode(') × (', $calc) . ') × ' . self::s($w), $p);
        }

        // 5. Participacao: alvo proporcional aos dias trabalhados
        $w = (float) $p['w_share'];
        $days = (int) $in['workdays'];
        $worked = (int) $in['worked'];
        $ratio = $days > 0 ? min(1.0, $worked / $days) : 0.0;
        $goal = (float) $p['share_goal'] * $ratio;
        $tTxt = $ratio < 1 ? self::n($goal) . '% (' . self::s((float) $p['share_goal']) . '% × ' . $worked . ' ÷ ' . $days . ' dias)' : self::s($goal) . '%';
        if ($solved === 0 || (int) $in['team'] === 0 || $goal <= 0) {
            $g['share'] = self::goal('share', null, $w, $solved === 0 ? 'Nenhum chamado resolvido' : 'Sem dias trabalhados', $goal > 0 ? $tTxt : '—', '—', $p);
        } else {
            $pct = $solved * 100 / (int) $in['team'];
            $g['share'] = self::goal('share', self::cap($pct, $goal) * $w, $w, $solved . ' de ' . $in['team'] . ' chamados da equipe (' . self::n($pct) . '%)', $tTxt,
                $pct >= $goal ? $full : self::n($pct) . '% ÷ ' . ($ratio < 1 ? self::n($goal) : self::s($goal)) . '% × ' . self::s($w), $p);
        }

        // 6. Entregas no prazo
        $w = (float) $p['w_delivery'];
        $due = (int) $in['due'];
        $goal = (float) $p['delivery_goal'];
        $pct = $due > 0 ? $in['due_in'] * 100 / $due : null;
        $g['delivery'] = self::goal('delivery', $pct === null ? null : self::cap($pct, $goal) * $w, $w,
            $pct === null ? 'Nenhuma entrega prevista' : $in['due_in'] . ' de ' . $due . ' entregas no prazo (' . self::n($pct) . '%)', self::s($goal) . '%',
            $pct === null ? '—' : ($pct >= $goal ? $full : self::n($pct) . '% ÷ ' . self::s($goal) . '% × ' . self::s($w)), $p);
        $g['delivery']['pct'] = $pct;

        // Nota: soma sem arredondar; meta fora da conta redistribui o peso
        $sum = 0.0;
        $total = 0.0;
        $weights = 0.0;
        $missing = false;
        foreach ($g as $x) {
            $total += $x['max'];
            if ($x['status'] === 'off') {
                continue;
            }
            $weights += $x['max'];
            $missing = $missing || $x['points'] === null;
            $sum += (float) $x['points'];
        }
        $score = $missing || $weights <= 0 ? null : round($sum / $weights * $total, 2);
        return [
            'goals'  => $g,
            'sum'    => $sum,
            'weights' => $weights,
            'total'  => $total,
            'score'  => $score,
            'prize'  => $score === null ? null : ($score >= (float) $p['cut'] ? $score : 0.0),
        ];
    }

    public static function title(string $key, array $p, bool $short = false): string
    {
        return sprintf(self::GOALS[$key][$short ? 1 : 0], (int) $p['days']);
    }

    /** Numero com virgula e casas fixas. */
    public static function n(float $v, int $dec = 2): string
    {
        return number_format($v, $dec, ',', '.');
    }

    /** Numero com virgula, sem zeros a direita (90; 4,5). */
    public static function s(float $v): string
    {
        return str_replace('.', ',', (string) (float) round($v, 2));
    }

    private static function cap(float $value, float $goal): float
    {
        return $goal > 0 ? min(1.0, $value / $goal) : 1.0;
    }

    private static function goal(string $key, ?float $points, float $max, string $measured, string $target, string $calc, array $p): array
    {
        // 1e-9: 15 calculado como 14,999999... continua cheio
        $status = $points === null ? 'none' : ($points >= $max - 1e-9 ? 'ok' : ($points > 0 ? 'part' : 'zero'));
        return [
            'title'    => self::title($key, $p),
            'points'   => $points,
            'max'      => $max,
            'status'   => $status,
            'measured' => $measured,
            'target'   => $target,
            'calc'     => $calc,
        ];
    }
}
