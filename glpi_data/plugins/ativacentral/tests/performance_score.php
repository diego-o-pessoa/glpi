<?php

// Casos de teste da especificacao do painel de desempenho do T.I.
// Rodar: php glpi_data/plugins/ativacentral/tests/performance_score.php
declare(strict_types=1);

require __DIR__ . '/../src/PerformanceScore.php';

use GlpiPlugin\Ativacentral\PerformanceScore as S;

$fail = 0;
$check = static function (string $name, $got, $want) use (&$fail): void {
    $ok = $got === $want;
    $fail += $ok ? 0 : 1;
    echo($ok ? 'ok    ' : 'FALHOU ') . $name . ': ' . var_export($got, true) . ($ok ? '' : ' (esperado ' . var_export($want, true) . ')') . "\n";
};
$in = static fn (array $open, int $solved, int $tto, int $ttr, int $n, int $sum, int $on, int $due, array $more = []): array => $more + [
    'open' => ['jan' => $open[0], 'fev' => $open[1], 'mar' => $open[2]], 'solved' => $solved, 'team' => 607,
    'tto_in' => $tto, 'tto_base' => $solved, 'ttr_in' => $ttr, 'ttr_base' => $solved, 'rate_n' => $n, 'rate_sum' => $sum,
    'worked' => 62, 'workdays' => 62, 'due_in' => $on, 'due' => $due,
];
$p = S::DEFAULTS;

foreach ([
    'G' => [$in([1, 0, 1], 87, 80, 77, 27, 126, 11, 11), 99.75, 99.75],
    'B' => [$in([2, 1, 1], 90, 81, 78, 26, 119, 12, 13), 96.57, 96.57],
    'F' => [$in([2, 2, 1], 82, 72, 69, 22, 99, 9, 11), 89.54, 89.54],
    'D' => [$in([4, 3, 3], 43, 34, 31, 9, 37, 8, 12), 63.73, 0.0],
] as $k => [$data, $score, $prize]) {
    $r = S::score($data, $p);
    $check("Tecnico $k nota", $r['score'], $score);
    $check("Tecnico $k premio", $r['prize'], $prize);
}

// Menos de 5 avaliacoes: soma das outras / 90 x 100
$r = S::score($in([4, 3, 3], 43, 34, 31, 4, 20, 8, 12), $p);
$check('Poucas avaliacoes: meta fora', $r['goals']['rate']['status'], 'off');
$check('Poucas avaliacoes: nota', $r['score'], round((34 / 43 / .9 * 10 + 31 / 43 / .9 * 15 + 43 / 607 / .1 * 15 + 8 / 12 / .9 * 35) / 90 * 100, 2));
// Ferias: alvo de 10% x 31/62 = 5%
$r = S::score($in([0, 0, 0], 43, 43, 43, 13, 65, 1, 1, ['worked' => 31]), $p);
$check('Metade dos dias: participacao cheia', $r['goals']['share']['points'], 15.0);
// Sem entregas ou sem chamados: sem dados, nao zero
$check('Sem entregas', S::score($in([0, 0, 0], 43, 43, 43, 13, 65, 0, 0), $p)['score'], null);
$check('Sem chamados', S::score($in([0, 0, 0], 0, 0, 0, 0, 0, 3, 3), $p)['score'], null);
// Pesos e corte mudam a conta sem mexer no codigo
$check('Corte 95', S::score($in([2, 2, 1], 82, 72, 69, 22, 99, 9, 11), ['cut' => 95] + $p)['prize'], 0.0);

echo $fail === 0 ? "Tudo certo\n" : "$fail falha(s)\n";
exit($fail === 0 ? 0 : 1);
