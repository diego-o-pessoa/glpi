<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Planilha do desempenho para o RH (so o que quem esta logado pode ver: Performance::load). */
final class PerformanceExport
{
    public static function send(string $quarter): void
    {
        $book = self::build($quarter);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="desempenho-ti-' . $quarter . '.xlsx"');
        header('Cache-Control: private, no-store');
        (new Xlsx($book))->save('php://output');
    }

    public static function build(string $quarter): Spreadsheet
    {
        $d = Performance::load($quarter);
        $p = $d['p'];
        $keys = array_keys(PerformanceScore::GOALS);
        $r2 = static fn (?float $v) => $v === null ? 'sem dados' : round($v, 2);
        $dt = static fn (string $v): string => $v !== '' ? date('d/m/Y H:i', strtotime($v)) : '';
        $day = static fn (string $v): string => $v !== '' ? date('d/m/Y', strtotime($v)) : '';
        $book = new Spreadsheet();

        $rows = [];
        $detail = [];
        foreach ($d['rows'] as $r) {
            $line = [$r['name']];
            foreach ($keys as $k) {
                $g = $r['goals'][$k];
                $line[] = $g['status'] === 'off' ? 'fora da conta' : $r2($g['points']);
                $detail[] = [$r['name'], $g['title'], $g['measured'], $g['target'], PerformanceScore::STATUS[$g['status']], $g['calc'], $g['status'] === 'off' ? 'fora da conta' : $r2($g['points']), $g['max']];
            }
            $rows[] = [...$line, $r2($r['score']), $r2($r['prize'])];
        }
        self::sheet($book, 'Resultado', ['Técnico', ...array_map(static fn ($k) => PerformanceScore::title($k, $p, true) . ' (' . PerformanceScore::s((float) $p['w_' . $k]) . ')', $keys), 'Nota', '% do prêmio'], $rows,
            'Desempenho da equipe de TI: ' . Performance::quarterLabel($quarter) . ' · gerado em ' . date('d/m/Y H:i'));
        self::sheet($book, 'Detalhamento', ['Técnico', 'Meta', 'O que foi medido', 'Alvo', 'Situação', 'Conta', 'Pontos', 'Máximo'], $detail);

        $sla = ['in' => 'No prazo', 'out' => 'Fora do prazo', 'late' => 'Assumido já vencido (não conta)', 'none' => 'Sem SLA (não conta)'];
        self::sheet($book, 'Chamados resolvidos', ['Técnico', 'Chamado', 'Assunto', 'Categoria', 'Aberto em', 'Assumido em', 'Prazo da 1ª resposta', '1ª resposta', 'SLA 1ª resposta', 'SLA 1ª resposta antes da validação', 'Validação da 1ª resposta', 'Prazo de encerramento', 'Encerrado em', 'SLA encerramento', 'Nota', 'Comentário'],
            array_map(static fn ($t) => [$d['people'][$t['uid']], $t['number'], $t['name'], $t['category'], $dt($t['opened']), $dt($t['assigned']), $dt($t['tto_due']), $dt($t['reply']),
                $t['tto'] !== $t['tto_orig'] ? 'Não atingido: resposta inválida' : $sla[$t['tto']], $sla[$t['tto_orig']], $t['fr'] === null ? '' : FirstReply::label($t['fr'], $t['tto_orig'] === 'in'),
                $dt($t['ttr_due']), $dt($t['solved']), $sla[$t['ttr']], $t['rating'] ?: '', $t['comment']], array_values($d['tickets'])));

        $open = [];
        foreach ($d['months'] as $m => $label) {
            foreach ($d['open']['rows'][$m] ?? [] as $r) {
                $open[] = [$label . '/' . substr($m, 0, 4), $d['people'][$r['uid']], $r['number'], $r['name'], $dt($r['assigned']), $r['days'], $r['pending'] ? 'Pendente (não conta)' : (Performance::isOld($r, $p) ? 'Conta na meta' : 'Dentro do limite')];
            }
        }
        self::sheet($book, 'Abertos no fim do mês', ['Mês', 'Técnico', 'Chamado', 'Assunto', 'Assumido em', 'Dias com o técnico', 'Situação'], $open);

        $del = [];
        foreach ($d['deliveries'] as $x) {
            foreach ($x['uids'] as $u) {
                $del[] = [$d['people'][$u], $x['type_label'], $x['ref'], $x['name'], $x['parent'], $day($x['due']), $day($x['done']), $x['ok'] ? 'No prazo' : ($x['done'] === '' ? 'Não entregue' : 'Fora do prazo')];
            }
        }
        self::sheet($book, 'Entregas', ['Técnico', 'Tipo', 'Número', 'Nome', 'Projeto', 'Prazo', 'Entregue em', 'Situação'], $del);
        $book->setActiveSheetIndex(0);
        return $book;
    }

    private static function sheet(Spreadsheet $book, string $title, array $head, array $rows, string $top = ''): void
    {
        $s = $title === 'Resultado' ? $book->getActiveSheet() : $book->createSheet();
        $s->setTitle($title);
        $line = 1;
        if ($top !== '') {
            $s->setCellValueExplicit([1, $line], $top, DataType::TYPE_STRING);
            $s->getStyle([1, $line, 1, $line])->getFont()->setBold(true)->setSize(14);
            $line += 2;
        }
        $first = $line;
        foreach ([$head, ...$rows] as $r) {
            foreach (array_values($r) as $i => $v) {
                // Texto sempre como texto: assunto comecando com "=" nao vira formula
                $s->setCellValueExplicit([$i + 1, $line], $v, is_int($v) || is_float($v) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                if (is_float($v)) {
                    $s->getStyle([$i + 1, $line, $i + 1, $line])->getNumberFormat()->setFormatCode('0.00');
                }
            }
            $line++;
        }
        $n = count($head);
        $s->getStyle([1, $first, $n, $first])->getFont()->setBold(true);
        $s->getStyle([1, $first, $n, $first])->getFill()->setFillType('solid')->getStartColor()->setRGB('E8F0FC');
        $s->freezePane([1, $first + 1]);
        foreach ($head as $i => $h) {
            $w = mb_strlen((string) $h);
            foreach (array_slice($rows, 0, 200) as $r) {
                $w = max($w, mb_strlen((string) array_values($r)[$i]));
            }
            $s->getColumnDimensionByColumn($i + 1)->setWidth(min(60, $w + 3));
        }
    }
}
