<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Glpi\DBAL\QuerySubQuery;
use Session;
use Ticket;

/**
 * Relatorios > Desempenho da equipe de T.I.: nota de 0 a 100 por tecnico e %
 * do premio do trimestre (conta em PerformanceScore, foto mensal em
 * PerformanceSnapshot, planilha em PerformanceExport).
 *
 * Acesso: o gestor do T.I. ve todos; o tecnico so os proprios resultados, e a
 * restricao entra na consulta ($uids), nao so na tela.
 *
 * Fontes: chamados resolvidos no trimestre pela ultima solucao (solvedate), sem
 * melhorias, cancelados e desconsiderados; a mesma lista serve para as metas
 * 2 a 5, entao o total de resolvidos nunca diverge. Entregas = melhorias
 * aprovadas e tarefas de projeto com prazo no trimestre.
 */
final class Performance
{
    public const PARAMS_TABLE = 'glpi_plugin_ativacentral_perfparams';
    public const DAYS_TABLE = 'glpi_plugin_ativacentral_perfdays';
    public const SKIP_TABLE = 'glpi_plugin_ativacentral_perfskips';

    /** O premio comeca no 1o trimestre de 2027; o anterior aparece so para conferencia. */
    public const START = '2027-1';
    private const FIRST = '2026-4';

    private const MONTHS = [1 => 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/performance.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    // ------------------------------------------------------------------
    // Acesso
    // ------------------------------------------------------------------

    /** Gestor do T.I. (sem gestor cadastrado, quem administra o GLPI). */
    public static function isManager(): bool
    {
        return ShiftLog::canApprove();
    }

    public static function canView(): bool
    {
        if (Session::getCurrentInterface() !== 'central') {
            return false;
        }
        $me = (int) Session::getLoginUserID();
        return self::isManager() || isset(self::people(self::current())[$me]) || isset(self::people(self::START)[$me]);
    }

    /** Pessoas que quem esta logado pode ver no trimestre. @return array<int, string> */
    private static function visible(string $quarter): array
    {
        $people = self::people($quarter);
        return self::isManager() ? $people : array_intersect_key($people, [(int) Session::getLoginUserID() => true]);
    }

    private static function requireManager(): void
    {
        if (!self::isManager()) {
            throw new \InvalidArgumentException('Só o gestor do T.I. altera o painel de desempenho.');
        }
    }

    // ------------------------------------------------------------------
    // Trimestre
    // ------------------------------------------------------------------

    public static function current(): string
    {
        return date('Y') . '-' . intdiv((int) date('n') + 2, 3);
    }

    public static function quarterOf(mixed $value): string
    {
        $v = (string) $value;
        if (preg_match('/^20\d\d-[1-4]$/', $v) && isset(self::quarters()[$v])) {
            return $v;
        }
        return max(self::FIRST, self::current());
    }

    /** @return array<string, string> do mais novo para o mais antigo */
    public static function quarters(): array
    {
        $out = [];
        [$y, $q] = array_map('intval', explode('-', self::FIRST));
        $end = max(self::START, self::current());
        while ($y . '-' . $q <= $end) {
            $k = $y . '-' . $q;
            $out[$k] = self::quarterLabel($k);
            [$y, $q] = $q === 4 ? [$y + 1, 1] : [$y, $q + 1];
        }
        return array_reverse($out, true);
    }

    public static function quarterLabel(string $quarter): string
    {
        [$y, $q] = explode('-', $quarter);
        return $q . 'º trimestre de ' . $y;
    }

    /** @return array{0: string, 1: string} primeiro dia e primeiro dia do trimestre seguinte */
    public static function range(string $quarter): array
    {
        [$y, $q] = array_map('intval', explode('-', $quarter));
        $from = sprintf('%d-%02d-01', $y, ($q - 1) * 3 + 1);
        return [$from, date('Y-m-d', strtotime($from . ' +3 months'))];
    }

    /** @return array<string, string> 2027-01 => jan */
    public static function months(string $quarter): array
    {
        [$from] = self::range($quarter);
        $out = [];
        for ($i = 0; $i < 3; $i++) {
            $t = strtotime($from . ' +' . $i . ' months');
            $out[date('Y-m', $t)] = self::MONTHS[(int) date('n', $t)];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Parametros, pessoas e dias (tabelas mantidas pelo gestor)
    // ------------------------------------------------------------------

    /** Alvos, pesos e pessoas do trimestre; sem linha propria vale a do ultimo trimestre anterior. */
    public static function params(string $quarter): array
    {
        global $DB;
        $data = [];
        $out = ['people' => null, 'workdays' => null, 'updated' => ''];
        if (self::ensureTables()) {
            foreach ($DB->request(['FROM' => self::PARAMS_TABLE, 'WHERE' => ['quarter' => ['<=', $quarter]], 'ORDER' => 'quarter DESC', 'LIMIT' => 1]) as $r) {
                $data = json_decode((string) $r['data'], true) ?: [];
                if ($r['quarter'] === $quarter) {
                    $out['workdays'] = $r['workdays'] !== null ? (int) $r['workdays'] : null;
                    $out['updated'] = self::name((int) $r['updated_by']) . ' em ' . date('d/m/Y H:i', strtotime((string) $r['updated_at']));
                }
            }
        }
        $out['people'] = isset($data['people']) && is_array($data['people']) ? array_map('intval', $data['people']) : null;
        $out['auto_workdays'] = self::weekdays($quarter);
        $out['workdays'] ??= $out['auto_workdays'];
        return $out + array_intersect_key($data, PerformanceScore::DEFAULTS) + PerformanceScore::DEFAULTS;
    }

    /** Tecnicos avaliados: os escolhidos pelo gestor, senao o setor do T.I. sem os gestores. @return array<int, string> */
    public static function people(string $quarter): array
    {
        $ids = self::params($quarter)['people'] ?? array_keys(ShiftSchedule::team());
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = self::name($id);
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    private static function weekdays(string $quarter): int
    {
        [$from, $to] = self::range($quarter);
        $n = 0;
        for ($d = $from; $d < $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $n += (int) date('N', strtotime($d)) <= 5 ? 1 : 0;
        }
        return $n;
    }

    /** @return array<int, array{days: int, note: string}> */
    private static function workedDays(string $quarter, array $uids): array
    {
        global $DB;
        $out = [];
        if ($uids !== [] && self::ensureTables()) {
            foreach ($DB->request(['FROM' => self::DAYS_TABLE, 'WHERE' => ['quarter' => $quarter, 'users_id' => $uids]]) as $r) {
                $out[(int) $r['users_id']] = ['days' => (int) $r['days'], 'note' => (string) $r['note']];
            }
        }
        return $out;
    }

    /** Grava o que mudou, mantendo o resto do trimestre. */
    private static function storeParams(string $quarter, array $change, int|false|null $workdays = false): void
    {
        global $DB;
        $p = self::params($quarter);
        $data = array_intersect_key($p, PerformanceScore::DEFAULTS) + ['people' => $p['people']];
        $row = [
            'data'       => json_encode(array_replace($data, $change)),
            'updated_by' => (int) Session::getLoginUserID(),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($workdays !== false) {
            $row['workdays'] = $workdays;
        }
        $DB->updateOrInsert(self::PARAMS_TABLE, $row, ['quarter' => $quarter]);
    }

    /** Alvos e pesos (vale deste trimestre em diante). */
    public static function saveParams(string $quarter, array $post): void
    {
        self::requireManager();
        $num = static function (string $k) use ($post): float {
            $v = str_replace(',', '.', trim((string) ($post[$k] ?? '')));
            if (!is_numeric($v) || (float) $v < 0) {
                throw new \InvalidArgumentException('Preencha todos os alvos e pesos com números.');
            }
            return round((float) $v, 2);
        };
        $new = [];
        foreach (PerformanceScore::DEFAULTS as $k => $_) {
            $new[$k] = in_array($k, ['use_imp', 'use_tasks'], true) ? (int) !empty($post[$k]) : $num($k);
        }
        foreach (['days', 'open_max', 'open_half', 'rate_min'] as $k) {
            $new[$k] = (int) $new[$k];
        }
        $sum = $new['w_open'] + $new['w_tto'] + $new['w_ttr'] + $new['w_rate'] + $new['w_share'] + $new['w_delivery'];
        if (abs($sum - 100) > 0.001) {
            throw new \InvalidArgumentException('Os pesos precisam somar 100. Agora somam ' . PerformanceScore::s($sum) . '.');
        }
        foreach (['tto_goal', 'ttr_goal', 'rate_goal', 'rate_pct', 'share_goal', 'delivery_goal'] as $k) {
            if ($new[$k] <= 0 || $new[$k] > ($k === 'rate_goal' ? 5 : 100)) {
                throw new \InvalidArgumentException($k === 'rate_goal' ? 'A nota alvo vai de 0 a 5.' : 'Os alvos em % vão de 0 a 100.');
            }
        }
        if ($new['cut'] > 100 || $new['open_half'] < $new['open_max'] || $new['rate_min'] < 1 || $new['days'] < 1) {
            throw new \InvalidArgumentException('Confira a nota mínima, os limites de chamados abertos e o mínimo de avaliações.');
        }
        if (!$new['use_imp'] && !$new['use_tasks']) {
            throw new \InvalidArgumentException('Escolha o que conta como entrega: melhorias, tarefas de projeto ou as duas.');
        }
        self::storeParams($quarter, $new);
    }

    /** Quem e avaliado, dias uteis do trimestre e dias trabalhados de cada um. */
    public static function savePeople(string $quarter, array $post): void
    {
        global $DB;
        self::requireManager();
        $options = self::peopleOptions($quarter);
        $ids = array_values(array_intersect(array_map('intval', (array) ($post['people'] ?? [])), array_keys($options)));
        if ($ids === []) {
            throw new \InvalidArgumentException('Escolha pelo menos um técnico.');
        }
        $auto = self::weekdays($quarter);
        $work = trim((string) ($post['workdays'] ?? '')) === '' ? $auto : (int) $post['workdays'];
        if ($work < 1 || $work > 92) {
            throw new \InvalidArgumentException('Confira os dias úteis do trimestre.');
        }
        $days = (array) ($post['days'] ?? []);
        $rows = [];
        foreach ($ids as $id) {
            $v = trim((string) ($days[$id] ?? ''));
            if ($v === '' || (int) $v === $work) {
                continue;
            }
            if (!ctype_digit($v) || (int) $v > $work) {
                throw new \InvalidArgumentException('Dias trabalhados de ' . $options[$id] . ': use um número de 0 a ' . $work . '.');
            }
            $rows[$id] = ['days' => (int) $v, 'note' => mb_substr(trim((string) (((array) ($post['note'] ?? []))[$id] ?? '')), 0, 255)];
        }
        self::storeParams($quarter, ['people' => $ids], $work === $auto ? null : $work);
        $DB->delete(self::DAYS_TABLE, ['quarter' => $quarter]);
        foreach ($rows as $id => $r) {
            $DB->insert(self::DAYS_TABLE, $r + ['quarter' => $quarter, 'users_id' => $id, 'updated_by' => (int) Session::getLoginUserID(), 'updated_at' => date('Y-m-d H:i:s')]);
        }
    }

    /** Opcoes da lista de tecnicos: T.I., gestores, ja escolhidos e quem resolveu chamado no trimestre. @return array<int, string> */
    private static function peopleOptions(string $quarter): array
    {
        $out = self::people($quarter);
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        foreach ([...array_keys(ShiftSchedule::team()), ...Managers::improvementApprovers(), ...array_values(self::resolvedBy($quarter))] as $id) {
            if ($id > 0 && $id !== $jarbas) {
                $out[$id] ??= self::name($id);
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    // ------------------------------------------------------------------
    // Chamado desconsiderado (com justificativa; o registro fica guardado)
    // ------------------------------------------------------------------

    public static function skip(int $ticketId, string $reason): void
    {
        global $DB;
        self::requireManager();
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \InvalidArgumentException('Escreva a justificativa para desconsiderar o chamado.');
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId) || !in_array((int) $ticket->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true) || Improvements::isImprovement($ticketId)) {
            throw new \InvalidArgumentException('Só dá para desconsiderar chamado já encerrado.');
        }
        self::ensureTables();
        if (countElementsInTable(self::SKIP_TABLE, ['tickets_id' => $ticketId, 'undone_at' => null]) === 0) {
            $DB->insert(self::SKIP_TABLE, ['tickets_id' => $ticketId, 'reason' => $reason, 'users_id' => (int) Session::getLoginUserID(), 'date' => date('Y-m-d H:i:s')]);
        }
    }

    public static function unskip(int $ticketId): void
    {
        global $DB;
        self::requireManager();
        self::ensureTables();
        $DB->update(self::SKIP_TABLE, ['undone_at' => date('Y-m-d H:i:s'), 'undone_by' => (int) Session::getLoginUserID()], ['tickets_id' => $ticketId, 'undone_at' => null]);
    }

    /** @return array<int, array> chamados desconsiderados, com quem e por que */
    private static function skipped(): array
    {
        global $DB;
        $out = [];
        if (self::ensureTables()) {
            foreach ($DB->request(['FROM' => self::SKIP_TABLE, 'WHERE' => ['undone_at' => null], 'ORDER' => 'id']) as $r) {
                $out[(int) $r['tickets_id']] = $r;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Consultas
    // ------------------------------------------------------------------

    /** Criterio unico de "resolvido no trimestre" (pela ultima solucao), sem melhorias. */
    private static function resolvedWhere(string $quarter): array
    {
        [$from, $to] = self::range($quarter);
        $where = [
            'glpi_tickets.is_deleted' => 0,
            'glpi_tickets.status'     => [Ticket::SOLVED, Ticket::CLOSED],
            ['glpi_tickets.solvedate' => ['>=', $from . ' 00:00:00']],
            ['glpi_tickets.solvedate' => ['<', $to . ' 00:00:00']],
        ];
        $ex = Improvements::excludeCriteria('glpi_tickets');
        if ($ex !== []) {
            $where[] = $ex;
        }
        return $where;
    }

    private static function assignedTo(array $uids): array
    {
        return ['glpi_tickets.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => CommonITILActor::ASSIGN, 'users_id' => $uids]])];
    }

    /** Responsavel de cada chamado (o primeiro). @return array<int, int> */
    public static function techs(array $ticketIds): array
    {
        global $DB;
        $out = [];
        if ($ticketIds !== []) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketIds, 'type' => CommonITILActor::ASSIGN], 'ORDER' => 'id']) as $r) {
                $out[(int) $r['tickets_id']] ??= (int) $r['users_id'];
            }
        }
        return $out;
    }

    /** Todo chamado resolvido no trimestre => responsavel (0 = ninguem), sem os cancelados. @return array<int, int> */
    private static function resolvedBy(string $quarter): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => 'glpi_tickets.id', 'FROM' => 'glpi_tickets', 'WHERE' => self::resolvedWhere($quarter)]) as $r) {
            $ids[] = (int) $r['id'];
        }
        $techs = self::techs($ids);
        $out = [];
        foreach (array_diff($ids, array_keys(Statuses::cancelled($ids))) as $id) {
            $out[$id] = $techs[$id] ?? 0;
        }
        return $out;
    }

    /** Quando o responsavel atual assumiu (historico do GLPI). @param array<int, int> $techs @return array<int, string> */
    public static function assignedAt(array $techs): array
    {
        global $DB;
        $out = [];
        if ($techs === []) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT' => ['items_id', 'new_value', 'date_mod'],
            'FROM'   => 'glpi_logs',
            'WHERE'  => ['itemtype' => 'Ticket', 'items_id' => array_keys($techs), 'itemtype_link' => 'User', 'linked_action' => \Log::HISTORY_ADD_RELATION, 'id_search_option' => 5],
            'ORDER'  => 'id',
        ]) as $r) {
            $id = (int) $r['items_id'];
            if (preg_match('/\((\d+)\)\s*$/', (string) $r['new_value'], $m) && (int) $m[1] === $techs[$id]) {
                $out[$id] = (string) $r['date_mod'];
            }
        }
        return $out;
    }

    /** Chamados resolvidos das pessoas pedidas, ja com a situacao em cada meta. @return array<int, array> */
    private static function tickets(string $quarter, array $uids): array
    {
        global $DB;
        if ($uids === []) {
            return [];
        }
        Sla::ensureTables();
        $rows = [];
        foreach ($DB->request([
            'SELECT'    => ['glpi_tickets.id', 'glpi_tickets.name', 'glpi_tickets.date', 'glpi_tickets.solvedate', 'glpi_tickets.time_to_own', 'glpi_tickets.time_to_resolve', 'c.completename AS category', 's.first_reply_at'],
            'FROM'      => 'glpi_tickets',
            'LEFT JOIN' => [
                'glpi_itilcategories AS c'  => ['ON' => ['c' => 'id', 'glpi_tickets' => 'itilcategories_id']],
                Sla::STATE_TABLE . ' AS s'  => ['ON' => ['s' => 'tickets_id', 'glpi_tickets' => 'id']],
            ],
            'WHERE'     => array_merge(self::resolvedWhere($quarter), [self::assignedTo($uids)]),
            'ORDER'     => 'glpi_tickets.solvedate',
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $ids = array_keys($rows);
        $techs = array_intersect(self::techs($ids), $uids);
        $rows = array_intersect_key($rows, $techs);
        $rows = array_diff_key($rows, Statuses::cancelled($ids), self::skipped());
        $ids = array_keys($rows);
        // Validacao da 1a resposta: "Nao vale" do gestor tira do prazo; o SLA original fica ao lado
        $replies = FirstReply::map($ids, array_map(static fn ($r) => (string) ($r['first_reply_at'] ?? ''), $rows));
        $at = self::assignedAt(array_intersect_key($techs, $rows));
        $numbers = TicketNumbers::map($ids);
        $ratings = [];
        if ($ids !== [] && $DB->tableExists(RatingReport::TABLE)) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'rating', 'comment', 'date'], 'FROM' => RatingReport::TABLE, 'WHERE' => ['tickets_id' => $ids, 'rating' => ['>', 0]]]) as $r) {
                $ratings[(int) $r['tickets_id']] = $r;
            }
        }
        $out = [];
        foreach ($rows as $id => $r) {
            $assigned = $at[$id] ?? (string) $r['date'];
            $orig = self::slaState((string) ($r['time_to_own'] ?? ''), (string) ($r['first_reply_at'] ?? ''), $assigned);
            $fr = $replies[$id] ?? null;
            $out[$id] = [
                'id'       => $id,
                'uid'      => $techs[$id],
                'number'   => '#' . ($numbers[$id] ?? $id),
                'name'     => (string) $r['name'],
                'url'      => TicketView::url($id),
                'category' => str_replace(' > ', ' › ', (string) ($r['category'] ?? '')),
                'opened'   => (string) $r['date'],
                'assigned' => $assigned,
                'solved'   => (string) $r['solvedate'],
                'month'    => substr((string) $r['solvedate'], 0, 7),
                'reply'    => (string) ($r['first_reply_at'] ?? ''),
                'tto_due'  => (string) ($r['time_to_own'] ?? ''),
                'ttr_due'  => (string) ($r['time_to_resolve'] ?? ''),
                'tto'      => $orig === 'in' && ($fr['decision'] ?? '') === 'invalid' ? 'out' : $orig,
                'tto_orig' => $orig,
                'fr'       => $fr,
                'fr_state' => FirstReply::state($fr, $orig === 'in'),
                'ttr'      => self::slaState((string) ($r['time_to_resolve'] ?? ''), (string) $r['solvedate'], $assigned),
                'rating'   => isset($ratings[$id]) ? max(1, min(5, (int) $ratings[$id]['rating'])) : 0,
                'rated_at' => (string) ($ratings[$id]['date'] ?? ''),
                'comment'  => trim((string) ($ratings[$id]['comment'] ?? '')),
            ];
        }
        return $out;
    }

    /** in = no prazo; out = fora; late = assumido ja vencido (nao conta); none = chamado sem SLA (nao conta). */
    private static function slaState(string $due, string $done, string $assigned): string
    {
        if ($due === '') {
            return 'none';
        }
        if ($assigned > $due) {
            return 'late';
        }
        return $done !== '' && $done <= $due ? 'in' : 'out';
    }

    /** Entregas com prazo no trimestre, ja entregues ou com o prazo vencido. @return list<array> */
    private static function deliveries(string $quarter, array $uids, array $p): array
    {
        global $DB;
        if ($uids === []) {
            return [];
        }
        [$from, $to] = self::range($quarter);
        $today = date('Y-m-d');
        $out = [];
        $add = static function (array $it) use (&$out, $from, $to, $today): void {
            if ($it['due'] < $from || $it['due'] >= $to || ($it['done'] === '' && $it['due'] >= $today)) {
                return;
            }
            $out[] = $it + ['ok' => $it['done'] !== '' && $it['done'] <= $it['due'], 'month' => substr($it['due'], 0, 7)];
        };

        // Melhorias aprovadas (prazo = Previsao T.I., senao o prazo do chamado), como em Entregas no prazo
        if (!empty($p['use_imp']) && $DB->tableExists(Improvements::TABLE) && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            $rows = [];
            foreach ($DB->request([
                'SELECT'     => ['glpi_tickets.id', 'glpi_tickets.name', 'glpi_tickets.status', 'glpi_tickets.solvedate', 'glpi_tickets.closedate', 'glpi_tickets.time_to_resolve', 'i.number', 'i.it_due_date'],
                'FROM'       => 'glpi_tickets',
                'INNER JOIN' => [
                    Improvements::TABLE . ' AS i' => ['ON' => ['i' => 'tickets_id', 'glpi_tickets' => 'id']],
                    'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 'glpi_tickets' => 'id']],
                ],
                'WHERE'      => ['i.status' => 'approved', 'k.kind' => 'improvement', 'glpi_tickets.is_deleted' => 0, self::assignedTo($uids)],
            ]) as $r) {
                $rows[(int) $r['id']] = $r;
            }
            $techs = array_intersect(self::techs(array_keys($rows)), $uids);
            $rows = array_diff_key(array_intersect_key($rows, $techs), Statuses::cancelled(array_keys($rows)));
            foreach ($rows as $id => $r) {
                $done = (int) $r['status'] >= Ticket::SOLVED ? (string) ($r['solvedate'] ?: $r['closedate']) : '';
                $add([
                    'type' => 'imp', 'type_label' => 'Melhoria', 'ref' => '#' . ((int) $r['number'] ?: $id), 'name' => (string) $r['name'], 'parent' => '',
                    'due'  => substr((string) ($r['it_due_date'] ?: $r['time_to_resolve']), 0, 10), 'done' => substr($done, 0, 10),
                    'uids' => [$techs[$id]], 'url' => TicketView::url($id),
                ]);
            }
        }

        // Tarefas de projeto (sem fases; sem ninguem na equipe = gerente do projeto)
        if (!empty($p['use_tasks'])) {
            $states = [];
            foreach ($DB->request(['SELECT' => ['id', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $s) {
                $states[(int) $s['id']] = (bool) $s['is_finished'];
            }
            $rows = [];
            foreach ($DB->request([
                'SELECT'     => ['t.id', 't.name', 't.plan_end_date', 't.real_end_date', 't.projectstates_id', 't.percent_done', 't.date_mod', 'p.name AS project', 'p.users_id AS manager'],
                'FROM'       => 'glpi_projecttasks AS t',
                'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['p' => 'id', 't' => 'projects_id']]],
                'WHERE'      => [
                    't.is_deleted' => 0, 't.is_template' => 0, 'p.is_deleted' => 0, 'p.is_template' => 0,
                    ['t.plan_end_date' => ['>=', $from . ' 00:00:00']],
                    ['t.plan_end_date' => ['<', $to . ' 00:00:00']],
                    ['OR' => [
                        't.id'       => new QuerySubQuery(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'items_id' => $uids]]),
                        'p.users_id' => $uids,
                    ]],
                ],
            ]) as $r) {
                $rows[(int) $r['id']] = $r;
            }
            if ($rows !== []) {
                $team = [];
                foreach ($DB->request(['SELECT' => ['projecttasks_id', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => array_keys($rows), 'itemtype' => 'User']]) as $m) {
                    $team[(int) $m['projecttasks_id']][] = (int) $m['items_id'];
                }
                $skip = [];
                foreach ($DB->request(['SELECT' => 'projecttasks_id', 'DISTINCT' => true, 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projecttasks_id' => array_keys($rows), 'is_deleted' => 0]]) as $c) {
                    $skip[(int) $c['projecttasks_id']] = true;
                }
                if ($DB->tableExists(ProjectClosure::TABLE)) {
                    foreach ($DB->request(['SELECT' => 'phase_id', 'FROM' => ProjectClosure::TABLE, 'WHERE' => ['phase_id' => array_keys($rows)]]) as $c) {
                        $skip[(int) $c['phase_id']] = true;
                    }
                }
                foreach (array_diff_key($rows, $skip) as $id => $r) {
                    $who = array_values(array_intersect(array_unique($team[$id] ?? [(int) $r['manager']]), $uids));
                    if ($who === []) {
                        continue;
                    }
                    $finished = ($states[(int) $r['projectstates_id']] ?? false) || (int) $r['percent_done'] >= 100;
                    $add([
                        'type' => 'task', 'type_label' => 'Tarefa', 'ref' => '', 'name' => (string) $r['name'], 'parent' => (string) $r['project'],
                        'due'  => substr((string) $r['plan_end_date'], 0, 10),
                        'done' => !empty($r['real_end_date']) ? substr((string) $r['real_end_date'], 0, 10) : ($finished ? substr((string) $r['date_mod'], 0, 10) : ''),
                        'uids' => $who, 'url' => TaskForm::editUrl($id),
                    ]);
                }
            }
        }
        usort($out, static fn ($a, $b) => strcmp($a['due'], $b['due']));
        return $out;
    }

    // ------------------------------------------------------------------
    // Tela
    // ------------------------------------------------------------------

    /** Dados do trimestre ja restritos a quem esta logado; base da tela, das listas e da planilha. */
    public static function load(string $quarter): array
    {
        $p = self::params($quarter);
        $people = self::visible($quarter);
        $uids = array_keys($people);
        $all = array_keys(self::people($quarter));
        $months = self::months($quarter);

        // Total da equipe: so a contagem sai daqui (o tecnico nao recebe os chamados dos outros)
        $by = self::resolvedBy($quarter);
        $kept = array_diff_key($by, self::skipped());
        $team = count(array_intersect($kept, $all));
        $outside = [
            'none'    => count(array_keys($kept, 0, true)),
            'others'  => count(array_filter(array_diff($kept, $all))),
            'skipped' => count($by) - count($kept),
        ];

        $tickets = self::tickets($quarter, $uids);
        $deliveries = self::deliveries($quarter, $uids, $p);
        $open = PerformanceSnapshot::forMonths(array_keys($months), $uids);
        $worked = self::workedDays($quarter, $uids);

        $rows = [];
        foreach ($people as $uid => $name) {
            $mine = array_filter($tickets, static fn ($t) => $t['uid'] === $uid);
            $dl = array_filter($deliveries, static fn ($d) => in_array($uid, $d['uids'], true));
            $s = self::sum($mine);
            $late = [];
            foreach ($months as $m => $label) {
                $late[$label] = isset($open['photos'][$m]) ? count(array_filter($open['rows'][$m] ?? [], static fn ($r) => $r['uid'] === $uid && self::isOld($r, $p))) : null;
            }
            $rows[$uid] = ['uid' => $uid, 'name' => $name, 'note' => $worked[$uid]['note'] ?? ''] + PerformanceScore::score($s + [
                'open'     => $late,
                'team'     => $team,
                'worked'   => $worked[$uid]['days'] ?? $p['workdays'],
                'workdays' => $p['workdays'],
                'due'      => count($dl),
                'due_in'   => count(array_filter($dl, static fn ($d) => $d['ok'])),
            ], $p) + ['solved' => $s['solved'], 'fr_todo' => $s['fr_todo'],
                // SLA da 1a resposta antes da validacao, so quando a decisao do gestor mudou o numero
                'tto_before' => $s['tto_orig'] !== $s['tto_in'] ? self::ratio($s['tto_orig'], $s['tto_base']) : ''];
        }
        // Maior nota primeiro; sem dados por ultimo
        uasort($rows, static fn ($a, $b) => [$b['score'] !== null, $b['score'] ?? $b['sum']] <=> [$a['score'] !== null, $a['score'] ?? $a['sum']] ?: strnatcasecmp($a['name'], $b['name']));

        return compact('quarter', 'p', 'people', 'months', 'team', 'outside', 'tickets', 'deliveries', 'open', 'rows');
    }

    /** Chamado conta na meta 1: mais de N dias com o tecnico e fora de pendente. */
    public static function isOld(array $r, array $p): bool
    {
        return !$r['pending'] && $r['days'] > (int) $p['days'];
    }

    /** "33 de 33 (100,00%)" */
    private static function ratio(int $n, int $base): string
    {
        return $n . ' de ' . $base . ($base > 0 ? ' (' . number_format($n * 100 / $base, 2, ',', '.') . '%)' : '');
    }

    private static function sum(iterable $tickets): array
    {
        $s = ['solved' => 0, 'tto_orig' => 0, 'fr_todo' => 0, 'tto_in' => 0, 'tto_base' => 0, 'ttr_in' => 0, 'ttr_base' => 0, 'rate_n' => 0, 'rate_sum' => 0];
        foreach ($tickets as $t) {
            $s['solved']++;
            foreach (['tto', 'ttr'] as $k) {
                $s[$k . '_base'] += in_array($t[$k], ['in', 'out'], true) ? 1 : 0;
                $s[$k . '_in'] += $t[$k] === 'in' ? 1 : 0;
            }
            $s['tto_orig'] += $t['tto_orig'] === 'in' ? 1 : 0;
            $s['fr_todo'] += $t['fr_state'] === 'todo' ? 1 : 0;
            $s['rate_n'] += $t['rating'] > 0 ? 1 : 0;
            $s['rate_sum'] += $t['rating'];
        }
        return $s;
    }

    public static function data(array $get): array
    {
        $quarter = self::quarterOf($get['q'] ?? '');
        $d = self::load($quarter);
        $p = $d['p'];
        [$from, $to] = self::range($quarter);
        $today = date('Y-m-d');
        $manager = self::isManager();

        $s = self::sum($d['tickets']);
        $scores = array_filter(array_column($d['rows'], 'score'), static fn ($v) => $v !== null);
        $on = count(array_filter($d['deliveries'], static fn ($x) => $x['ok']));
        $pct = static fn (int $a, int $b): ?float => $b > 0 ? $a * 100 / $b : null;

        $chart = [];
        foreach ($d['months'] as $m => $label) {
            $ms = self::sum(array_filter($d['tickets'], static fn ($t) => $t['month'] === $m));
            $chart[] = ['label' => $label, 'tto' => $pct($ms['tto_in'], $ms['tto_base']), 'ttr' => $pct($ms['ttr_in'], $ms['ttr_base']), 'n' => $ms['solved']];
        }
        $pick = (int) ($get['tech'] ?? 0);
        if (!isset($d['rows'][$pick])) {
            $pick = (int) (array_key_first($d['rows']) ?? 0);
        }

        $photos = [];
        foreach ($d['months'] as $m => $label) {
            $ph = $d['open']['photos'][$m] ?? null;
            $photos[] = ['label' => $label, 'text' => $ph === null ? ($m > date('Y-m') ? 'ainda não chegou' : 'sem foto')
                : ($ph['live'] ? 'situação de agora, a foto sai no último dia do mês' : 'foto de ' . date('d/m/Y H:i', strtotime($ph['taken_at'])) . ($ph['late'] ? ' (tirada depois do fim do mês)' : ''))];
        }

        return [
            'quarter'   => $quarter,
            'quarters'  => self::quarters(),
            'label'     => self::quarterLabel($quarter),
            'state'     => $quarter < self::START ? 'test' : ($today < $from ? 'future' : ($today < $to ? 'running' : 'done')),
            'from_br'   => date('d/m/Y', strtotime($from)),
            'until_br'  => date('d/m/Y', strtotime($to . ' -1 day')),
            'manager'   => $manager,
            'p'         => $p,
            'goals'     => array_map(static fn ($k) => ['key' => $k, 'title' => PerformanceScore::title($k, $p), 'short' => PerformanceScore::title($k, $p, true), 'w' => $p['w_' . $k]], array_keys(PerformanceScore::GOALS)),
            'status'    => PerformanceScore::STATUS,
            'rows'      => $d['rows'],
            'pick'      => $pick,
            'winners'   => count(array_filter($scores, static fn ($v) => $v >= $p['cut'])),
            'avg'       => $scores !== [] ? array_sum($scores) / count($scores) : null,
            'tto'       => $pct($s['tto_in'], $s['tto_base']),
            'ttr'       => $pct($s['ttr_in'], $s['ttr_base']),
            'rate'      => $s['rate_n'] > 0 ? $s['rate_sum'] / $s['rate_n'] : null,
            'rate_pct'  => $pct($s['rate_n'], $s['solved']),
            'delivery'  => $pct($on, count($d['deliveries'])),
            'chart'     => $chart,
            'team'      => $d['team'],
            'outside'   => $manager ? $d['outside'] : null,
            'photos'    => $photos,
            'admin'     => $manager ? self::admin($quarter, $p) : null,
            'now'       => date('d/m/Y H:i'),
        ];
    }

    /** Cadastros do gestor. */
    private static function admin(string $quarter, array $p): array
    {
        $on = self::people($quarter);
        $opts = self::peopleOptions($quarter);
        $days = self::workedDays($quarter, array_keys($opts));
        $people = [];
        foreach ($opts as $id => $name) {
            $people[] = ['id' => $id, 'name' => $name, 'on' => isset($on[$id]), 'days' => $days[$id]['days'] ?? null, 'note' => $days[$id]['note'] ?? ''];
        }
        usort($people, static fn ($a, $b) => $b['on'] <=> $a['on'] ?: strnatcasecmp($a['name'], $b['name']));
        // Desconsiderados deste trimestre
        $skips = [];
        $mine = array_intersect_key(self::skipped(), self::resolvedBy($quarter));
        $numbers = TicketNumbers::map(array_keys($mine));
        foreach ($mine as $id => $r) {
            $t = new Ticket();
            $t->getFromDB($id);
            $skips[] = ['id' => $id, 'number' => '#' . ($numbers[$id] ?? $id), 'name' => (string) ($t->fields['name'] ?? ''), 'url' => TicketView::url($id),
                'reason' => (string) $r['reason'], 'by' => self::name((int) $r['users_id']), 'date' => date('d/m/Y H:i', strtotime((string) $r['date']))];
        }
        return ['people' => $people, 'skips' => $skips, 'updated' => $p['updated']];
    }

    /**
     * Lista que formou um numero do detalhamento.
     * @return array{title: string, cols: list<string>, rows: list<array>}
     */
    public static function items(string $quarter, int $uid, string $goal): array
    {
        $d = self::load($quarter);
        if (!isset($d['rows'][$uid]) || !isset(PerformanceScore::GOALS[$goal])) {
            throw new \InvalidArgumentException('Sem acesso a esses dados.');
        }
        $p = $d['p'];
        $dt = static fn (string $v): string => $v !== '' ? date('d/m/Y H:i', strtotime($v)) : '—';
        $day = static fn (string $v): string => $v !== '' ? date('d/m/Y', strtotime($v)) : '—';
        $rows = [];
        $tabs = ['in' => 'No prazo', 'out' => 'Fora do prazo', 'off' => 'Não contam'];
        $mine = array_reverse(array_filter($d['tickets'], static fn ($t) => $t['uid'] === $uid));
        $base = static fn (array $t): array => ['id' => $t['id'], 'ref' => $t['number'], 'name' => $t['name'], 'sub' => $t['category'], 'url' => $t['url']];

        if ($goal === 'open') {
            $cols = ['Foto', 'Assumido em', 'Dias', 'Situação'];
            $tabs = ['out' => 'Mais de ' . $p['days'] . ' dias', 'in' => 'Até ' . $p['days'] . ' dias', 'off' => 'Não contam'];
            foreach ($d['months'] as $m => $label) {
                foreach ($d['open']['rows'][$m] ?? [] as $r) {
                    if ($r['uid'] !== $uid) {
                        continue;
                    }
                    $set = $r['pending'] ? 'off' : (self::isOld($r, $p) ? 'out' : 'in');
                    $rows[] = $base($r) + ['set' => $set, 'cells' => [$label, $day($r['assigned']), (string) $r['days'],
                        $r['pending'] ? 'Aguardando usuário, terceiro ou aprovação' : ($set === 'out' ? 'Conta na meta' : 'Dentro do limite')]];
                }
            }
        } elseif ($goal === 'tto' || $goal === 'ttr') {
            $cols = ['Assumido em', 'Prazo', $goal === 'tto' ? '1ª resposta' : 'Encerrado em', 'Situação'];
            $label = ['in' => 'No prazo', 'out' => 'Fora do prazo', 'late' => 'Assumido já vencido', 'none' => 'Sem SLA'];
            // Validacao da 1a resposta (so aparece quando ela esta ligada ou ja tem avaliacao)
            $check = $goal === 'tto' && (FirstReply::mode() !== 'off' || array_filter(array_column($mine, 'fr')) !== []);
            if ($check) {
                $cols[] = 'Validação';
                $tabs = ['in' => 'No prazo', 'out' => 'Fora do prazo', 'bad' => 'Resposta inválida', 'todo' => 'A decidir', 'off' => 'Não contam'];
            }
            foreach ($mine as $t) {
                $row = $base($t) + ['set' => in_array($t[$goal], ['in', 'out'], true) ? $t[$goal] : 'off',
                    'cells' => [$dt($t['assigned']), $dt($t[$goal . '_due']), $dt($goal === 'tto' ? $t['reply'] : $t['solved']), $label[$t[$goal]]]];
                if ($check) {
                    if ($t['tto'] !== $t['tto_orig']) {
                        $row['set'] = 'bad';
                        $row['cells'][3] = 'Não atingido: resposta inválida';
                    }
                    $row['cells'][] = FirstReply::label($t['fr'], $t['tto_orig'] === 'in');
                    $row['todo'] = $t['fr_state'] === 'todo';
                    $row['fr'] = ['state' => $t['fr_state'], 'can' => $t['tto_orig'] === 'in'] + (FirstReply::details($t['fr'], $t['tto_orig'] === 'in') ?? []);
                }
                $rows[] = $row;
            }
        } elseif ($goal === 'rate') {
            $cols = ['Encerrado em', 'Avaliado em', 'Nota', 'Comentário'];
            $tabs = ['in' => 'Avaliados', 'off' => 'Sem avaliação'];
            foreach ($mine as $t) {
                $rows[] = $base($t) + ['set' => $t['rating'] > 0 ? 'in' : 'off', 'cells' => [$dt($t['solved']), $dt($t['rated_at']), $t['rating'] > 0 ? (string) $t['rating'] : '—', $t['comment'] ?: '—']];
            }
        } elseif ($goal === 'share') {
            $cols = ['Aberto em', 'Assumido em', 'Encerrado em'];
            $tabs = [];
            foreach ($mine as $t) {
                $rows[] = $base($t) + ['set' => 'in', 'cells' => [$dt($t['opened']), $dt($t['assigned']), $dt($t['solved'])]];
            }
        } else {
            $cols = ['Prazo', 'Entregue em', 'Situação'];
            unset($tabs['off']);
            foreach ($d['deliveries'] as $x) {
                if (in_array($uid, $x['uids'], true)) {
                    $rows[] = ['id' => 0, 'ref' => trim($x['type_label'] . ' ' . $x['ref']), 'name' => $x['name'], 'sub' => $x['parent'], 'url' => $x['url'], 'set' => $x['ok'] ? 'in' : 'out',
                        'cells' => [$day($x['due']), $day($x['done']), $x['ok'] ? 'No prazo' : ($x['done'] === '' ? 'Não entregue' : 'Fora do prazo')]];
                }
            }
        }
        $g = $d['rows'][$uid]['goals'][$goal];
        $note = '';
        if (!empty($check)) {
            $s = self::sum($mine);
            // Contagem pelo que a IA disse, mesmo depois da decisao do gestor
            $by = ['first' => 0, 'fixed' => 0, 'sent' => 0, 'late' => 0];
            foreach ($mine as $t) {
                if (($t['fr']['verdict'] ?? '') !== '') {
                    $by[$t['fr']['verdict'] === 'valid' ? ((int) $t['fr']['warned'] === 1 ? 'fixed' : 'first') : ($t['tto_orig'] === 'in' ? 'sent' : 'late')]++;
                }
            }
            $total = array_sum($by);
            $note = $total === 0 ? 'Nenhuma primeira resposta avaliada ainda.' : $total . ($total === 1 ? ' avaliada' : ' avaliadas') . ' · ' . $by['first'] . ($by['first'] === 1 ? ' válida' : ' válidas') . ' na primeira · '
                . $by['fixed'] . ($by['fixed'] === 1 ? ' corrigida' : ' corrigidas') . ' após o aviso · ' . $by['sent'] . ($by['sent'] === 1 ? ' enviada' : ' enviadas') . ' ao gestor'
                . ($by['late'] > 0 ? ' · ' . $by['late'] . ' sem decisão, porque já estavam fora do SLA' : '');
        }
        return [
            'title' => $g['title'],
            'sub'   => $d['rows'][$uid]['name'] . ' · ' . self::quarterLabel($quarter) . ' · ' . $g['measured']
                . (!empty($check) && $s['tto_base'] > 0 ? ' · antes da validação: ' . self::ratio($s['tto_orig'], $s['tto_base']) : ''),
            'note'  => $note,
            'decide' => !empty($check) && self::isManager(),
            'cols'  => $cols,
            'tabs'  => $tabs,
            'rows'  => $rows,
            'skip'  => self::isManager() && in_array($goal, ['tto', 'ttr', 'rate', 'share'], true),
        ];
    }

    public static function name(int $id): string
    {
        $n = $id > 0 ? UserNames::clean(TaskApproval::userName($id)) : '';
        return $n !== '' ? $n : 'Usuário #' . $id;
    }

    public static function ensureTables(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::PARAMS_TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::PARAMS_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `quarter` varchar(6) NOT NULL,
                    `data` text,
                    `workdays` int DEFAULT NULL,
                    `updated_by` int unsigned NOT NULL DEFAULT 0,
                    `updated_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), UNIQUE KEY `quarter` (`quarter`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::DAYS_TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::DAYS_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `quarter` varchar(6) NOT NULL,
                    `users_id` int unsigned NOT NULL,
                    `days` int NOT NULL DEFAULT 0,
                    `note` varchar(255) NOT NULL DEFAULT '',
                    `updated_by` int unsigned NOT NULL DEFAULT 0,
                    `updated_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), UNIQUE KEY `person` (`quarter`, `users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::SKIP_TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::SKIP_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `tickets_id` int unsigned NOT NULL,
                    `reason` text,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `date` timestamp NULL DEFAULT NULL,
                    `undone_by` int unsigned NOT NULL DEFAULT 0,
                    `undone_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), KEY `tickets_id` (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Desempenho (tabelas): ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
