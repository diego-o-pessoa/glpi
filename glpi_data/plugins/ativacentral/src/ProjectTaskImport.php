<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Project;
use ProjectTask;
use Session;

/**
 * Importacao de tarefas de um projeto por planilha (.xlsx/.xls/.csv).
 * Colunas pelo nome, em qualquer ordem: Tarefa Pai, Nome, Tipo, Data inicio,
 * Data fim, Descricao. Linha sem Tarefa Pai = tarefa principal (tipo Fase);
 * com Tarefa Pai = tarefa filha dessa principal (Tarefa, Validacao ou Marco).
 * A principal e achada na planilha ou entre as que o projeto ja tem (nome sem
 * acento/maiusculas); se nao existir, e criada. Tarefa que ja existe (mesmo
 * nome na mesma principal) so recebe o que veio preenchido.
 * Fluxo igual ao das outras importacoes: enviar -> conferir (nada gravado) -> importar.
 */
final class ProjectTaskImport
{
    /** Nome da coluna (normalizado) => campo. */
    private const HEADERS = [
        'tarefa pai'        => 'parent',
        'pai'               => 'parent',
        'tarefa principal'  => 'parent',
        'principal'         => 'parent',
        'fase'              => 'parent',
        'nome'              => 'name',
        'nome da tarefa'    => 'name',
        'tarefa'            => 'name',
        'titulo'            => 'name',
        'tipo'              => 'type',
        'tipo de tarefa'    => 'type',
        'tipo da tarefa'    => 'type',
        'data inicio'       => 'start',
        'data de inicio'    => 'start',
        'inicio'            => 'start',
        'inicio planejado'  => 'start',
        'data fim'          => 'end',
        'data de fim'       => 'end',
        'data final'        => 'end',
        'data termino'      => 'end',
        'data de termino'   => 'end',
        'fim'               => 'end',
        'fim planejado'     => 'end',
        'termino'           => 'end',
        'prazo'             => 'end',
        'descricao'         => 'content',
        'observacao'        => 'content',
        'observacoes'       => 'content',
        'detalhes'          => 'content',
    ];

    public const LABELS = [
        'parent' => 'Tarefa Pai', 'name' => 'Nome', 'type' => 'Tipo',
        'start' => 'Data início', 'end' => 'Data fim', 'content' => 'Descrição',
    ];

    private const TYPES = ['tarefa' => 'task', 'validacao' => 'validation', 'marco' => 'milestone'];

    /**
     * Tarefa Pai da linha: vazio quando a celula diz que a linha e a propria
     * principal ("Tarefa Pai", "Principal", "Fase", "-", mesmo nome da tarefa).
     */
    private static function parentOf(mixed $parent, mixed $name): string
    {
        $p = ImprovementImport::text($parent);
        $n = ImprovementImport::norm($p);
        if ($n === '' || in_array($n, ['tarefa pai', 'pai', 'principal', 'tarefa principal', 'fase', 'sim', 'x', '-', '--', '---', '—', 'n/a', 'na', 'nenhuma', 'nenhum'], true)
            || $n === ImprovementImport::norm(ImprovementImport::text($name))) {
            return '';
        }
        return $p;
    }

    private static function headerKey(string $label): ?string
    {
        $n = ImprovementImport::norm($label);
        $n = trim((string) preg_replace('/\(.*$/u', '', $n));
        return $n !== '' ? (self::HEADERS[$n] ?? null) : null;
    }

    /**
     * @return array{sheet: string, header_row: int, columns: list<string>, rows: list<array<string, mixed>>}
     * @throws \InvalidArgumentException
     */
    public static function read(string $path, string $name): array
    {
        $book = ImprovementImport::load($path, $name);
        foreach ($book->getAllSheets() as $sheet) {
            $data = $sheet->toArray(null, true, false, false);
            // Cabecalho: a linha (das 20 primeiras) com mais colunas reconhecidas, com Nome.
            $best = -1;
            $bestMap = [];
            foreach (array_slice($data, 0, 20, true) as $i => $row) {
                $map = [];
                foreach ((array) $row as $c => $label) {
                    $key = is_string($label) ? self::headerKey($label) : null;
                    if ($key !== null && !in_array($key, $map, true)) {
                        $map[$c] = $key;
                    }
                }
                if (in_array('name', $map, true) && count($map) >= 2 && count($map) > count($bestMap)) {
                    $best = (int) $i;
                    $bestMap = $map;
                }
            }
            if ($best < 0) {
                continue;
            }
            $rows = [];
            foreach (array_slice($data, $best + 1, null, true) as $i => $row) {
                $item = ['_line' => (int) $i + 1];
                foreach ($bestMap as $c => $key) {
                    $item[$key] = $row[$c] ?? null;
                }
                $rows[] = $item;
            }
            return ['sheet' => $sheet->getTitle(), 'header_row' => $best + 1, 'columns' => array_values($bestMap), 'rows' => $rows];
        }
        throw new \InvalidArgumentException('Não achei o cabeçalho na planilha. Ela precisa de uma linha com os nomes das colunas, incluindo "Nome" (e "Tarefa Pai" para as tarefas filhas).');
    }

    /**
     * Tarefas que o projeto ja tem: principais por nome e filhas por principal + nome.
     *
     * @return array{roots: array<string, int>, children: array<string, int>, names: array<int, string>}
     */
    private static function existing(int $projectId): array
    {
        global $DB;
        $roots = [];
        $children = [];
        $names = [];
        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id', 'name', 'projecttasks_id'],
            'FROM'   => 'glpi_projecttasks',
            'WHERE'  => ['projects_id' => $projectId, 'is_deleted' => 0],
            'ORDER'  => 'id ASC',
        ]), false);
        foreach ($rows as $r) {
            $names[(int) $r['id']] = (string) $r['name'];
            if ((int) $r['projecttasks_id'] === 0) {
                $roots[ImprovementImport::norm((string) $r['name'])] ??= (int) $r['id'];
            }
        }
        foreach ($rows as $r) {
            $pid = (int) $r['projecttasks_id'];
            if ($pid > 0) {
                $children[$pid . '|' . ImprovementImport::norm((string) $r['name'])] ??= (int) $r['id'];
            }
        }
        return ['roots' => $roots, 'children' => $children, 'names' => $names];
    }

    /**
     * Conferencia: cada linha com a acao (create/update), principal e avisos.
     * Nada e gravado aqui.
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>}
     */
    public static function plan(Project $project, array $read): array
    {
        $have = self::existing((int) $project->getID());
        $items = [];
        $roots = [];      // principais da planilha (nome normalizado => true)
        $seen = [];       // linhas repetidas na planilha
        $autoRoots = [];  // principais que serao criadas so porque aparecem como pai

        // 1a passada: principais da planilha (para achar o pai mesmo se vier depois da filha)
        foreach ($read['rows'] as $row) {
            $name = ImprovementImport::text($row['name'] ?? null);
            if ($name !== '' && self::parentOf($row['parent'] ?? null, $name) === '') {
                $roots[ImprovementImport::norm($name)] = true;
            }
        }

        foreach ($read['rows'] as $row) {
            $name = ImprovementImport::text($row['name'] ?? null);
            $parent = self::parentOf($row['parent'] ?? null, $name);
            $typeRaw = ImprovementImport::text($row['type'] ?? null);
            $content = ImprovementImport::text($row['content'] ?? null);
            $startRaw = $row['start'] ?? null;
            $endRaw = $row['end'] ?? null;
            if ($parent === '' && $name === '' && $typeRaw === '' && $content === '' && ImprovementImport::text($startRaw) === '' && ImprovementImport::text($endRaw) === '') {
                continue; // linha vazia
            }
            $it = [
                'line'     => (int) $row['_line'],
                'parent'   => $parent,
                'name'     => mb_substr($name, 0, 255),
                'content'  => $content,
                'start'    => ImprovementImport::dateOf($startRaw),
                'end'      => ImprovementImport::dateOf($endRaw),
                'warnings' => [],
                'result'   => 'ok',
            ];
            $it['start_label'] = ImprovementImport::br($it['start']);
            $it['end_label'] = ImprovementImport::br($it['end']);
            if (ImprovementImport::text($startRaw) !== '' && $it['start'] === '') {
                $it['warnings'][] = 'Data de início "' . ImprovementImport::text($startRaw) . '" não reconhecida (fica de fora).';
            }
            if (ImprovementImport::text($endRaw) !== '' && $it['end'] === '') {
                $it['warnings'][] = 'Data de fim "' . ImprovementImport::text($endRaw) . '" não reconhecida (fica de fora).';
            }
            if ($it['start'] !== '' && $it['end'] !== '' && $it['start'] > $it['end']) {
                $it['warnings'][] = 'Início depois do fim: as datas foram trocadas.';
                [$it['start'], $it['end']] = [$it['end'], $it['start']];
                [$it['start_label'], $it['end_label']] = [$it['end_label'], $it['start_label']];
            }

            if ($name === '') {
                $it = ['result' => 'skip', 'reason' => 'sem nome', 'kind' => $parent === '' ? 'phase' : 'task', 'type_label' => '—', 'action' => ''] + $it;
                $items[] = $it;
                continue;
            }

            if ($parent === '') {
                // Principal: o tipo e sempre Fase.
                $key = ImprovementImport::norm($name);
                $it['kind'] = 'phase';
                $it['type'] = 'phase';
                $it['type_label'] = TaskTypes::PHASE;
                if ($typeRaw !== '' && !in_array(ImprovementImport::norm($typeRaw), ['fase', 'principal', 'tarefa principal'], true)) {
                    $it['warnings'][] = 'Sem Tarefa Pai é principal: o tipo "' . $typeRaw . '" vira Fase.';
                }
                if (isset($seen['r|' . $key])) {
                    $it['result'] = 'skip';
                    $it['reason'] = 'principal repetida na planilha (linha ' . $seen['r|' . $key] . ')';
                    $items[] = $it;
                    continue;
                }
                $seen['r|' . $key] = $it['line'];
                $it['task_id'] = $have['roots'][$key] ?? 0;
                $it['action'] = $it['task_id'] > 0 ? 'update' : 'create';
                if ($it['task_id'] > 0 && ProjectClosure::isStageTask($it['task_id'])) {
                    $it['result'] = 'skip';
                    $it['reason'] = 'a etapa de encerramento não muda pela importação';
                    $items[] = $it;
                    continue;
                }
            } else {
                $pkey = ImprovementImport::norm($parent);
                $nkey = ImprovementImport::norm($name);
                $it['kind'] = 'task';
                $tkey = ImprovementImport::norm($typeRaw);
                $type = self::TYPES[$tkey] ?? 'task';
                if ($typeRaw !== '' && !isset(self::TYPES[$tkey])) {
                    $it['warnings'][] = 'Tipo "' . $typeRaw . '" não existe: entra como Tarefa (tipos: Tarefa, Validação, Marco).';
                }
                $it['type'] = $typeRaw === '' ? '' : $type;
                $it['type_label'] = TaskTypes::CHOICES[$type][0] ?? 'Tarefa';
                if ($type === 'validation') {
                    $it['warnings'][] = 'Validação: defina o aprovador depois, na tarefa (Equipe da tarefa).';
                }
                $parentId = $have['roots'][$pkey] ?? 0;
                if ($parentId === 0 && !isset($roots[$pkey]) && !isset($autoRoots[$pkey])) {
                    $autoRoots[$pkey] = true;
                    $it['warnings'][] = 'A principal "' . $parent . '" não existe: será criada.';
                }
                if ($parentId > 0 && ProjectClosure::isStageTask($parentId)) {
                    $it['warnings'][] = 'Entra na fase de encerramento (Finalização), antes do Aceite e encerramento.';
                }
                if (isset($seen['c|' . $pkey . '|' . $nkey])) {
                    $it['result'] = 'skip';
                    $it['reason'] = 'repetida na planilha (linha ' . $seen['c|' . $pkey . '|' . $nkey] . ')';
                    $items[] = $it;
                    continue;
                }
                $seen['c|' . $pkey . '|' . $nkey] = $it['line'];
                $it['task_id'] = $parentId > 0 ? ($have['children'][$parentId . '|' . $nkey] ?? 0) : 0;
                $it['action'] = $it['task_id'] > 0 ? 'update' : 'create';
                if ($it['task_id'] > 0 && ProjectClosure::isStageTask($it['task_id'])) {
                    $it['result'] = 'skip';
                    $it['reason'] = 'a etapa de encerramento não muda pela importação';
                    $items[] = $it;
                    continue;
                }
                if (!isset(TaskTypes::CHOICES[$type])) {
                    $it['type_label'] = 'Tarefa';
                }
            }
            if ($it['action'] === 'update' && $it['start'] === '' && $it['end'] === '' && $it['content'] === '' && ($it['kind'] === 'phase' || $it['type'] === '')) {
                $it['result'] = 'skip';
                $it['reason'] = 'já existe no projeto e a linha não traz nada para atualizar';
                $items[] = $it;
                continue;
            }
            if ($it['warnings'] !== []) {
                $it['result'] = 'warn';
            }
            $items[] = $it;
        }

        $counts = ['total' => count($items), 'ok' => 0, 'warn' => 0, 'skip' => 0, 'create' => 0, 'update' => 0, 'import' => 0];
        foreach ($items as $it) {
            $counts[$it['result']]++;
            if ($it['result'] !== 'skip') {
                $counts[$it['action']]++;
                $counts['import']++;
            }
        }
        return ['items' => $items, 'counts' => $counts];
    }

    /**
     * Grava o que foi conferido: principais primeiro, depois as filhas, na
     * ordem da planilha (a ordem das tarefas segue a de criacao).
     *
     * @return array{created: int, updated: int, failed: list<string>}
     */
    public static function run(Project $project, array $plan): array
    {
        @set_time_limit(0);
        $projectId = (int) $project->getID();
        $have = self::existing($projectId);
        $base = [
            'projects_id'  => $projectId,
            'entities_id'  => (int) $project->fields['entities_id'],
            'is_recursive' => (int) $project->fields['is_recursive'],
            'users_id'     => (int) Session::getLoginUserID(),
            'percent_done' => 0,
            'is_milestone' => 0,
        ];
        $out = ['created' => 0, 'updated' => 0, 'failed' => []];
        $items = array_values(array_filter($plan['items'], static fn (array $it): bool => $it['result'] !== 'skip'));
        $roots = $have['roots'];

        $save = static function (array $it, array $fields) use (&$out, $base): int {
            $task = new ProjectTask();
            if ((int) $it['task_id'] > 0) {
                if (!$task->getFromDB((int) $it['task_id'])) {
                    $out['failed'][] = 'Linha ' . $it['line'] . ' · ' . $it['name'] . ': tarefa não encontrada.';
                    return 0;
                }
                if ($fields === [] || $task->update(['id' => (int) $it['task_id']] + $fields)) {
                    $out['updated']++;
                    return (int) $it['task_id'];
                }
                $out['failed'][] = 'Linha ' . $it['line'] . ' · ' . $it['name'] . ': não foi possível atualizar.';
                return 0;
            }
            $id = (int) $task->add($base + $fields);
            if ($id > 0) {
                $out['created']++;
                return $id;
            }
            $out['failed'][] = 'Linha ' . $it['line'] . ' · ' . $it['name'] . ': não foi possível criar.';
            return 0;
        };

        // Principais (da planilha)
        foreach ($items as $it) {
            if ($it['kind'] !== 'phase') {
                continue;
            }
            $fields = self::fields($it);
            if ((int) $it['task_id'] === 0) {
                $fields += ['name' => $it['name'], 'projecttasks_id' => 0, 'projecttasktypes_id' => TaskTypes::id('phase')];
            }
            $id = $save($it, $fields);
            if ($id > 0) {
                $roots[ImprovementImport::norm($it['name'])] = $id;
            }
        }

        // Filhas
        $children = $have['children'];
        foreach ($items as $it) {
            if ($it['kind'] !== 'task') {
                continue;
            }
            $pkey = ImprovementImport::norm($it['parent']);
            $parentId = $roots[$pkey] ?? 0;
            if ($parentId === 0) {
                // Principal que so aparece como pai: criada agora (sem datas, tipo Fase).
                $parentId = (int) (new ProjectTask())->add($base + ['name' => mb_substr($it['parent'], 0, 255), 'projecttasks_id' => 0, 'projecttasktypes_id' => TaskTypes::id('phase')]);
                if ($parentId <= 0) {
                    $out['failed'][] = 'Linha ' . $it['line'] . ' · ' . $it['name'] . ': não foi possível criar a principal "' . $it['parent'] . '".';
                    continue;
                }
                $out['created']++;
                $roots[$pkey] = $parentId;
            }
            $ckey = $parentId . '|' . ImprovementImport::norm($it['name']);
            // Principal criada agora ou tarefa criada antes nesta importacao
            $it['task_id'] = (int) ($it['task_id'] ?: ($children[$ckey] ?? 0));
            $fields = self::fields($it);
            if ($it['type'] !== '' || (int) $it['task_id'] === 0) {
                $fields['projecttasktypes_id'] = TaskTypes::id($it['type'] !== '' ? $it['type'] : 'task');
            }
            if ((int) $it['task_id'] === 0) {
                $fields += ['name' => $it['name'], 'projecttasks_id' => $parentId];
            }
            $id = $save($it, $fields);
            if ($id > 0) {
                $children[$ckey] = $id;
            }
        }
        return $out;
    }

    /** Campos preenchidos da linha (vazio nao apaga o que a tarefa ja tem). */
    private static function fields(array $it): array
    {
        $f = [];
        if ($it['start'] !== '') {
            $f['plan_start_date'] = $it['start'] . ' 00:00:00';
        }
        if ($it['end'] !== '') {
            $f['plan_end_date'] = $it['end'] . ' 00:00:00';
        }
        if ($it['content'] !== '') {
            $f['content'] = '<p>' . nl2br(htmlspecialchars($it['content'], ENT_NOQUOTES, 'UTF-8'), false) . '</p>';
        }
        return $f;
    }

    /** Planilha modelo (CSV com ; para abrir direto no Excel). */
    public static function modelCsv(): string
    {
        $rows = [
            ['Tarefa Pai', 'Nome', 'Tipo', 'Data início', 'Data fim', 'Descrição'],
            ['', 'Preparação', '', '05/01/2027', '15/01/2027', 'Levantamento e planejamento'],
            ['Preparação', 'Levantar requisitos', 'Tarefa', '05/01/2027', '08/01/2027', 'Conversar com as áreas'],
            ['Preparação', 'Validar escopo', 'Validação', '11/01/2027', '12/01/2027', ''],
            ['Preparação', 'Escopo aprovado', 'Marco', '15/01/2027', '15/01/2027', ''],
        ];
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $r) {
            $out .= implode(';', array_map(static fn (string $v): string => '"' . str_replace('"', '""', $v) . '"', $r)) . "\r\n";
        }
        return $out;
    }
}
