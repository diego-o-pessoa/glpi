<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Pendencias por atendente: demandas em aberto de cada atendente (chamados,
 * melhorias e tarefas de projeto) e a carga dele.
 *
 * Carga: melhorias e tarefas de projeto contam as horas estimadas; chamados
 * contam as horas do SLA de encerramento. Para cada prazo, as horas que
 * precisam estar prontas ate aquele dia sao comparadas com as horas uteis de
 * hoje ate ele (8 h por dia, seg a sex; hoje conta inteiro; sem feriados).
 * Vale o prazo mais apertado. Demanda vencida conta como prazo hoje.
 * < 85% Pode receber; 85% a 100% No limite; > 100% Sobrecarregado.
 */
final class AgentLoad
{
    public const HOURS_PER_DAY = 8;
    public const TYPES = ['ticket' => 'Chamado', 'improvement' => 'Melhoria', 'project' => 'Projeto'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/pending.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('ticket', Ticket::READALL);
    }

    /** Horas uteis de hoje ate o dia $date (inclusive). */
    public static function businessHours(string $today, string $date): int
    {
        if ($date < $today) {
            $date = $today;
        }
        $n = 0;
        $d = strtotime($today);
        $end = strtotime($date);
        for ($i = 0; $d <= $end && $i < 800; $i++, $d = strtotime('+1 day', $d)) {
            if ((int) date('N', $d) <= 5) {
                $n++;
            }
        }
        // Fim de semana: ao menos o proximo dia util
        return max(1, $n) * self::HOURS_PER_DAY;
    }

    /** Sexta-feira desta semana (sabado/domingo: a proxima). */
    public static function friday(string $today): string
    {
        $dow = (int) date('N', strtotime($today));
        return date('Y-m-d', strtotime($today . ($dow <= 5 ? ' +' . (5 - $dow) . ' days' : ' +' . (12 - $dow) . ' days')));
    }

    /**
     * Carga de um atendente.
     *
     * @param list<array{hours: float, due: ?string}> $items
     * @return array{pct: int, status: string, label: string, reason: string, pending: float, free_week: float}
     */
    public static function load(array $items, string $today): array
    {
        $pending = 0.0;
        $byDue = [];
        foreach ($items as $it) {
            $h = (float) $it['hours'];
            $pending += $h;
            if ($it['due'] !== null && $h > 0) {
                $d = max($today, $it['due']);
                $byDue[$d] = ($byDue[$d] ?? 0) + $h;
            }
        }
        ksort($byDue);
        $acc = 0.0;
        $worst = null;
        $fri = self::friday($today);
        $needWeek = 0.0;
        foreach ($byDue as $d => $h) {
            $acc += $h;
            $avail = self::businessHours($today, $d);
            $ratio = $acc / $avail;
            if ($worst === null || $ratio > $worst['ratio']) {
                $worst = ['ratio' => $ratio, 'date' => $d, 'need' => $acc, 'avail' => $avail];
            }
            if ($d <= $fri) {
                $needWeek = $acc;
            }
        }
        $free = max(0.0, self::businessHours($today, $fri) - $needWeek);
        if ($worst === null) {
            return ['pct' => 0, 'status' => 'ok', 'label' => 'Pode receber', 'reason' => $pending > 0 ? 'Demandas sem prazo: ' . self::h($pending) . ' pendentes' : 'Sem demandas com prazo',
                'pending' => round($pending, 1), 'free_week' => $free];
        }
        $pct = (int) round($worst['ratio'] * 100);
        $status = $pct > 100 ? 'bad' : ($pct >= 85 ? 'warn' : 'ok');
        $day = date('d/m', strtotime($worst['date']));
        $reason = $worst['need'] > $worst['avail']
            ? 'Até ' . $day . ' precisa de ' . self::h($worst['need']) . ' e tem ' . self::h($worst['avail']) . ': faltam ' . self::h($worst['need'] - $worst['avail'])
            : 'Ponto mais apertado: ' . self::h($worst['need']) . ' de ' . self::h($worst['avail']) . ' até ' . $day;
        return ['pct' => $pct, 'status' => $status, 'label' => ['ok' => 'Pode receber', 'warn' => 'No limite', 'bad' => 'Sobrecarregado'][$status],
            'reason' => $reason, 'pending' => round($pending, 1), 'free_week' => $free];
    }

    public static function h(float $h): string
    {
        $r = round($h, 1);
        return (fmod($r, 1.0) == 0.0 ? (string) (int) $r : str_replace('.', ',', (string) $r)) . ' h';
    }

    /** Dia util N dias depois de hoje (hoje nao conta). */
    public static function addBusinessDays(string $today, int $n): string
    {
        $d = strtotime($today);
        while ($n > 0) {
            $d = strtotime('+1 day', $d);
            if ((int) date('N', $d) <= 5) {
                $n--;
            }
        }
        return date('Y-m-d', $d);
    }

    /** Tarefas (sem fases) de cada projeto: total e entregues, para a barra do projeto. */
    private static array $projSummary = [];

    public const WEEKDAYS = [1 => 'segunda', 2 => 'terça', 3 => 'quarta', 4 => 'quinta', 5 => 'sexta', 6 => 'sábado', 7 => 'domingo'];

    /** @return array<string, mixed> dados da tela */
    public static function data(array $get): array
    {
        $today = date('Y-m-d');
        $soonLimit = self::addBusinessDays($today, 3);
        $type = isset(self::TYPES[$get['type'] ?? '']) ? (string) $get['type'] : '';
        $agent = (int) ($get['agent'] ?? 0);

        $items = array_merge(self::tickets(), self::projectTasks());
        foreach ($items as &$it) {
            $it['late'] = $it['due'] !== null && $it['due'] < $today;
            $it['soon'] = $it['due'] !== null && !$it['late'] && $it['due'] <= $soonLimit;
            $it['due_txt'] = $it['due'] !== null ? date('d/m/Y', strtotime($it['due'])) : '';
            if ($it['due'] === null) {
                $it['when'] = '';
            } else {
                $days = (int) round((strtotime($it['due']) - strtotime($today)) / 86400);
                $it['when'] = $days < 0 ? 'Vencida há ' . -$days . ($days == -1 ? ' dia' : ' dias')
                    : ($days === 0 ? 'Vence hoje' : 'Vence em ' . $days . ($days === 1 ? ' dia' : ' dias'));
            }
        }
        unset($it);

        $agents = [];
        foreach (Managers::improvementTeam() as $u) {
            $agents[$u] = [];
        }
        foreach ($items as $it) {
            foreach ($it['agents'] as $u) {
                $agents[$u][] = $it;
            }
        }
        unset($agents[0]);
        $names = [];
        foreach (array_keys($agents) as $u) {
            $names[$u] = self::name($u);
        }

        // Cartoes: carga real (todos os tipos); so o filtro de atendente nao muda os cartoes
        $cards = [];
        foreach ($agents as $u => $list) {
            $load = self::load($list, $today);
            $n = ['ticket' => 0, 'improvement' => 0];
            $projects = [];
            $late = 0;
            $soon = 0;
            foreach ($list as $it) {
                if ($it['type'] === 'project') {
                    $projects[$it['project_id']] = true;
                } else {
                    $n[$it['type']]++;
                }
                $late += $it['late'] ? 1 : 0;
                $soon += $it['soon'] ? 1 : 0;
            }
            $mix = [];
            $mix[] = $n['ticket'] . ($n['ticket'] === 1 ? ' chamado' : ' chamados');
            $mix[] = $n['improvement'] . ($n['improvement'] === 1 ? ' melhoria' : ' melhorias');
            $mix[] = count($projects) . (count($projects) === 1 ? ' projeto' : ' projetos');
            $cards[] = ['id' => $u, 'name' => $names[$u], 'count' => count($list), 'mix' => implode(' · ', $mix), 'late' => $late, 'soon' => $soon] + $load;
        }
        usort($cards, static fn ($a, $b) => $a['name'] <=> $b['name']);
        $free = array_values(array_filter($cards, static fn ($c) => $c['status'] === 'ok'));

        // Lista e numeros do topo seguem os filtros
        $rows = [];
        $kpi = ['total' => 0, 'overdue' => 0, 'soon' => 0, 'hours' => 0.0];
        // Cada numero do topo tambem separado: chamados, melhorias e tarefas de projeto
        $zero = ['ticket' => 0, 'improvement' => 0, 'project' => 0];
        $by = ['total' => $zero, 'late' => $zero, 'soon' => $zero];
        foreach ($items as $it) {
            if ($type !== '' && $it['type'] !== $type) {
                continue;
            }
            if ($agent > 0 && !in_array($agent, $it['agents'], true)) {
                continue;
            }
            $kpi['total']++;
            $kpi['hours'] += $it['hours'];
            $kpi['overdue'] += $it['late'] ? 1 : 0;
            $kpi['soon'] += $it['soon'] ? 1 : 0;
            $by['total'][$it['type']]++;
            $by['late'][$it['type']] += $it['late'] ? 1 : 0;
            $by['soon'][$it['type']] += $it['soon'] ? 1 : 0;
            $rows[] = $it;
        }
        // Todas as linhas vao para a tela: os filtros sao aplicados no navegador
        // (sem recarregar); $rows (filtrado) fica para o CSV.
        $allRows = [];
        foreach ($items as $it) {
            $allRows[] = $it;
        }
        // Ordem: sem prazo primeiro, depois a vencer (mais dias primeiro: 5, 4...
        // hoje), por ultimo vencidas (pela data: mais atrasada primeiro).
        $key = static function (array $r): array {
            if ($r['due'] === null) {
                return [0, 0, $r['type'], $r['id']];
            }
            $ts = strtotime($r['due']);
            return $r['late'] ? [2, $ts, $r['type'], $r['id']] : [1, -$ts, $r['type'], $r['id']];
        };
        $withWho = static function (array $list) use ($names): array {
            foreach ($list as &$r) {
                $r['who'] = implode(', ', array_map(static fn (int $u) => $names[$u] ?? self::name($u), $r['agents']));
                $r['agents_attr'] = ',' . implode(',', $r['agents']) . ',';
            }
            return $list;
        };
        usort($rows, static fn ($a, $b) => $key($a) <=> $key($b));
        usort($allRows, static fn ($a, $b) => $key($a) <=> $key($b));
        $rows = $withWho($rows);
        $allRows = $withWho($allRows);
        $list = self::grouped($allRows, $names, $key);
        $kpi['hours_txt'] = self::h($kpi['hours']);
        $kpi['by'] = $by;

        $agentOpts = [];
        foreach ($cards as $c) {
            $agentOpts[$c['id']] = $c['name'];
        }
        $t = strtotime($today);
        $sl = strtotime($soonLimit);
        return ['cards' => $cards, 'rows' => $rows, 'all_rows' => $allRows, 'list' => $list, 'kpi' => $kpi, 'type' => $type, 'agent' => $agent, 'types' => self::TYPES,
            'agents' => $agentOpts, 'h' => self::HOURS_PER_DAY,
            'today_txt' => self::WEEKDAYS[(int) date('N', $t)] . ' ' . date('d/m', $t),
            'soon_txt' => (self::WEEKDAYS[(int) date('N', $sl)]) . ', ' . date('d/m', $sl),
            'free_count' => count($free), 'free_names' => implode(', ', array_column($free, 'name'))];
    }

    /**
     * Lista da tela: chamados e melhorias soltos; tarefas de projeto dentro do
     * projeto (linha do projeto com "Ver tarefas"). Prazo do projeto = o da
     * tarefa mais urgente (vencida mais antiga, senao a que vence primeiro).
     *
     * @param list<array<string, mixed>> $rows linhas ja ordenadas e com 'who'
     * @return list<array<string, mixed>>
     */
    private static function grouped(array $rows, array $names, callable $key): array
    {
        $out = [];
        $at = [];
        foreach ($rows as $r) {
            if ($r['type'] !== 'project') {
                $out[] = $r + ['tasks' => []];
                continue;
            }
            $pid = (int) $r['project_id'];
            if (!isset($at[$pid])) {
                $at[$pid] = count($out);
                $out[] = ['type' => 'project', 'id' => $pid, 'code' => 'P-' . $pid, 'ref' => '#' . $pid, 'title' => (string) $r['project'],
                    'url' => ProjectPage::url($pid), 'tasks' => [], 'summary' => self::$projSummary[$pid] ?? null];
            }
            $out[$at[$pid]]['tasks'][] = $r;
        }
        foreach ($out as &$g) {
            if ($g['type'] !== 'project') {
                continue;
            }
            $tasks = $g['tasks'];
            // Tarefas do projeto: mais urgente primeiro (vencida mais antiga, depois a que vence antes)
            usort($tasks, static fn (array $a, array $b): int => [$a['due'] === null, (string) $a['due']] <=> [$b['due'] === null, (string) $b['due']]);
            $rep = $tasks[0];
            // urg = posicao por urgencia (a tela usa a mais urgente para o prazo do projeto)
            foreach ($tasks as $i => &$t) {
                $t['urg'] = $i;
            }
            unset($t);
            $agents = [];
            $hours = 0.0;
            $late = $soon = $started = 0;
            foreach ($tasks as $t) {
                $agents = array_merge($agents, $t['agents']);
                $hours += (float) $t['hours'];
                $late += $t['late'] ? 1 : 0;
                $soon += $t['soon'] ? 1 : 0;
                $started += $t['situation'] === 'Em andamento' ? 1 : 0;
            }
            $agents = array_values(array_unique($agents));
            $n = count($tasks);
            $g += [
                'agents'      => $agents,
                'agents_attr' => ',' . implode(',', $agents) . ',',
                'who'         => implode(', ', array_map(static fn (int $u) => $names[$u] ?? self::name($u), $agents)),
                'hours'       => $hours,
                'hours_txt'   => $hours > 0 ? self::h($hours) . ' est.' : 'sem estimativa',
                'due'         => $rep['due'],
                'due_txt'     => $rep['due_txt'],
                'when'        => $rep['when'],
                'late'        => $rep['late'],
                'soon'        => $rep['soon'],
                'situation'   => $n . ($n === 1 ? ' tarefa em aberto' : ' tarefas em aberto') . ($started ? ' · ' . $started . ' em andamento' : ''),
                'n_late'      => $late,
                'n_soon'      => $soon,
            ];
            // Tarefas dentro do projeto: a que vence primeiro em cima (vencidas
            // mais antigas antes, sem prazo por ultimo), a ordem de urgencia
            $g['tasks'] = $tasks;
        }
        unset($g);
        usort($out, static fn (array $a, array $b): int => $key($a) <=> $key($b));
        return $out;
    }

    /** CSV da lista (respeita os filtros). */
    public static function csv(array $data): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="pendencias-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Demanda', 'Título', 'Tipo', 'Atendente', 'Situação', 'Horas', 'Prazo', 'Vencimento'], ';');
        foreach ($data['rows'] as $r) {
            fputcsv($out, [$r['code'], $r['title'], self::TYPES[$r['type']], $r['who'], $r['situation'], $r['hours_txt'], $r['due_txt'], $r['when']], ';');
        }
        fclose($out);
    }

    /** Chamados e melhorias em aberto. @return list<array<string, mixed>> */
    private static function tickets(): array
    {
        global $DB;
        $impr = [];
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']]) as $r) {
                $impr[(int) $r['tickets_id']] = ['hours' => null, 'due' => null, 'status' => '', 'number' => 0];
            }
        }
        if ($impr !== [] && $DB->tableExists(Improvements::TABLE)) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'hours', 'it_due_date', 'status', 'number'], 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => array_keys($impr)]]) as $r) {
                $impr[(int) $r['tickets_id']] = ['hours' => $r['hours'], 'due' => $r['it_due_date'], 'status' => (string) $r['status'], 'number' => (int) $r['number']];
            }
        }
        $rows = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'status', 'priority', 'itilcategories_id', 'time_to_resolve', 'takeintoaccountdate'], 'FROM' => 'glpi_tickets',
            'WHERE' => ['is_deleted' => 0, 'status' => [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED, Ticket::WAITING]]]) as $t) {
            $rows[(int) $t['id']] = $t;
        }
        if ($rows === []) {
            return [];
        }
        $techs = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => 2, 'tickets_id' => array_keys($rows)]]) as $r) {
            $techs[(int) $r['tickets_id']][] = (int) $r['users_id'];
        }
        $slaCache = [];
        $out = [];
        foreach ($rows as $id => $t) {
            $isImp = isset($impr[$id]);
            if ($isImp && $impr[$id]['status'] !== 'approved') {
                continue; // melhoria ainda nao aprovada (ou recusada) nao e demanda do T.I.
            }
            if ($isImp) {
                $hours = (float) ($impr[$id]['hours'] ?? 0);
                $due = $impr[$id]['due'] ?: ($t['time_to_resolve'] ?: null);
                $hLabel = $impr[$id]['hours'] !== null ? self::h($hours) . ' est.' : 'sem estimativa';
            } else {
                $k = (int) $t['itilcategories_id'] . '-' . (int) $t['priority'];
                $slaCache[$k] ??= Sla::hoursFor((int) $t['itilcategories_id'], (int) $t['priority'])['ttr'];
                $hours = (float) ($slaCache[$k] ?? 0);
                $due = $t['time_to_resolve'] ?: null;
                $hLabel = $slaCache[$k] !== null ? 'SLA ' . self::h($hours) : 'sem SLA';
            }
            $out[] = [
                'type'   => $isImp ? 'improvement' : 'ticket',
                'id'     => $id,
                'code'   => $isImp ? 'M-' . str_pad((string) ($impr[$id]['number'] ?: $id), 4, '0', STR_PAD_LEFT) : 'C-' . TicketNumbers::of($id),
                'ref'    => '#' . ($isImp ? ($impr[$id]['number'] ?: $id) : TicketNumbers::of($id)),
                'situation' => (int) $t['status'] === Ticket::WAITING ? 'Aguardando'
                    : ((int) $t['status'] === Ticket::INCOMING || empty($t['takeintoaccountdate']) ? 'Não iniciada' : 'Em andamento'),
                'title'  => (string) $t['name'],
                'agents' => array_values(array_unique($techs[$id] ?? [])),
                'hours'  => $hours,
                'hours_txt' => $hLabel,
                'due'    => $due ? substr((string) $due, 0, 10) : null,
                'url'    => TicketView::url($id),
            ];
        }
        return $out;
    }

    /** Tarefas de projeto em aberto (sem fases), com quem esta na equipe da tarefa. @return list<array<string, mixed>> */
    private static function projectTasks(): array
    {
        global $DB;
        $tasks = [];
        $parents = [];
        $all = [];
        foreach ($DB->request(['SELECT' => ['t.id', 't.name', 't.projects_id', 't.projecttasks_id', 't.planned_duration', 't.plan_end_date', 't.percent_done', 't.real_start_date', 't.real_end_date', 'p.name AS project', 'p.users_id AS manager'],
            'FROM' => 'glpi_projecttasks AS t', 'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['t' => 'projects_id', 'p' => 'id']]],
            'WHERE' => ['p.is_deleted' => 0, 'p.is_template' => 0, 't.is_deleted' => 0, 't.is_template' => 0]]) as $r) {
            $parents[(int) $r['projecttasks_id']] = true;
            $done = (int) $r['percent_done'] >= 100 || !empty($r['real_end_date']);
            $all[(int) $r['id']] = [(int) $r['projects_id'], $done];
            if ($done) {
                continue;
            }
            $tasks[(int) $r['id']] = $r;
        }
        foreach (array_keys($parents) as $p) {
            unset($tasks[$p], $all[$p]); // fase (tarefa com filhas) nao conta
        }
        // Barra do projeto: tarefas entregues de todas as tarefas (sem fases)
        self::$projSummary = [];
        foreach ($all as [$pid, $done]) {
            self::$projSummary[$pid] ??= ['total' => 0, 'done' => 0, 'pct' => 0];
            self::$projSummary[$pid]['total']++;
            self::$projSummary[$pid]['done'] += $done ? 1 : 0;
        }
        foreach (self::$projSummary as &$sum) {
            $sum['pct'] = $sum['total'] > 0 ? (int) round($sum['done'] * 100 / $sum['total']) : 0;
        }
        unset($sum);
        if ($tasks === []) {
            return [];
        }
        $team = [];
        foreach ($DB->request(['SELECT' => ['projecttasks_id', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'projecttasks_id' => array_keys($tasks)]]) as $r) {
            $team[(int) $r['projecttasks_id']][] = (int) $r['items_id'];
        }
        $out = [];
        foreach ($tasks as $id => $r) {
            $hours = round(((int) $r['planned_duration']) / 3600, 1);
            $agents = $team[$id] ?? ((int) $r['manager'] > 0 ? [(int) $r['manager']] : []);
            $out[] = [
                'type'   => 'project',
                'id'     => $id,
                'code'   => 'P-' . $id,
                'title'  => (string) $r['project'] . ' · ' . (string) $r['name'],
                'task'   => (string) $r['name'],
                'project' => (string) $r['project'],
                'project_id' => (int) $r['projects_id'],
                'situation' => ((int) $r['percent_done'] > 0 || !empty($r['real_start_date'])) ? 'Em andamento' : 'Não iniciada',
                'agents' => array_values(array_unique($agents)),
                'hours'  => $hours,
                'hours_txt' => $hours > 0 ? self::h($hours) . ' est.' : 'sem estimativa',
                'due'    => $r['plan_end_date'] ? substr((string) $r['plan_end_date'], 0, 10) : null,
                'url'    => Shell::url('/front/task.form.php?id=' . $id),
            ];
        }
        return $out;
    }

    /** "Diego Oliveira Pessoa - Ativa Locacao" -> "Diego Pessoa". */
    private static function name(int $id): string
    {
        global $DB;
        $u = $DB->request(['SELECT' => ['name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $id]])->current();
        if (!$u) {
            return 'Usuário #' . $id;
        }
        $full = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', trim($u['firstname'] . ' ' . $u['realname'])));
        if ($full === '') {
            $full = (string) $u['name'];
        }
        $p = preg_split('/\s+/u', $full) ?: [$full];
        return count($p) > 1 ? $p[0] . ' ' . end($p) : $full;
    }
}
