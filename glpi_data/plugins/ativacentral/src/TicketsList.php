<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Tela "Chamados" do Super-Admin: cards por situacao e a fila de chamados
 * abertos (e os finalizados recentes) com filtro por situacao.
 */
final class TicketsList
{
    private const FINISHED_LIMIT = 200;

    /** Na tela do navegador (com filtro por data) vao mais encerrados. */
    public const PAGE_LIMIT = 1000;

    /** Grupo do SLA no filtro da coluna: chave de Sla::part => nome. */
    private const SLA_GROUPS = ['late' => 'Estourado', 'missed' => 'Estourado', 'soon' => 'Vencendo', 'ok' => 'No prazo', 'paused' => 'Pausado', 'met' => 'Cumprido'];

    public static function url(): string
    {
        return Shell::url('/front/tickets.php');
    }

    /**
     * Carimbo dos chamados (quantos, ultima alteracao, ultima resposta e evento):
     * a lista aberta no navegador consulta e recarrega quando muda.
     */
    public static function stamp(): string
    {
        global $DB;
        $r = $DB->request(['SELECT' => ['COUNT' => 'id AS n', 'MAX' => 'date_mod AS m'], 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0]])->current();
        $parts = [(int) ($r['n'] ?? 0) . '@' . (string) ($r['m'] ?? '')];
        foreach (['glpi_itilfollowups', 'glpi_plugin_ativacentral_ticketevents'] as $table) {
            if ($DB->tableExists($table)) {
                $parts[] = (string) ($DB->request(['SELECT' => ['MAX' => 'id AS m'], 'FROM' => $table])->current()['m'] ?? 0);
            }
        }
        $parts[] = DeskJanet::triageStamp();
        $parts[] = TicketNumbers::stamp();
        return md5(implode('|', $parts));
    }

    /** @return array<string, mixed> */
    public static function data(int $limit = self::FINISHED_LIMIT): array
    {
        global $DB;
        $me = (int) Session::getLoginUserID();
        $where = ['t.is_deleted' => 0];
        // Melhorias ficam na tela propria (Melhorias), fora de Chamados.
        $noImprovements = Improvements::excludeCriteria('t');
        if ($noImprovements !== []) {
            $where[] = $noImprovements;
        }
        $entities = getEntitiesRestrictCriteria('t');
        if ($entities !== []) {
            $where[] = $entities;
        }
        if (!Session::haveRight('ticket', Ticket::READALL)) {
            // Sem "ver todos": so os chamados em que a pessoa (ou o grupo dela) atua.
            $groups = array_map('intval', (array) ($_SESSION['glpigroups'] ?? []));
            $or = ['t.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $me]])];
            if ($groups !== []) {
                $or[] = ['t.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_groups_tickets', 'WHERE' => ['groups_id' => $groups]])];
            }
            $where[] = ['OR' => $or];
        }

        $rows = [];
        TicketCategories::ensure();
        foreach ([[1, 2, 3, 4], [5, 6]] as $i => $statuses) {
            $req = [
                'SELECT'    => ['t.id', 't.name', 't.status', 't.priority', 't.date', 't.date_mod', 't.solvedate', 't.closedate', 't.time_to_own', 't.time_to_resolve', 't.takeintoaccountdate', 'c.completename AS category'],
                'FROM'      => 'glpi_tickets AS t',
                'LEFT JOIN' => ['glpi_itilcategories AS c' => ['ON' => ['t' => 'itilcategories_id', 'c' => 'id']]],
                'WHERE'     => $where + ['t.status' => $statuses],
                'ORDER'     => $i === 0 ? 't.date DESC' : 't.date_mod DESC',
            ];
            if ($i === 1) {
                $req['LIMIT'] = $limit;
            }
            foreach ($DB->request($req) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        $ids = array_keys($rows);

        $actors = [];
        $reasons = [];
        $modules = [];
        if ($ids !== []) {
            foreach ($DB->request(['FROM' => TicketCategories::MODULE_TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $m) {
                $modules[(int) $m['tickets_id']] = (string) $m['module'];
            }
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids]]) as $a) {
                $actors[(int) $a['tickets_id']][(int) $a['type']][] = (int) $a['users_id'];
            }
            foreach ($DB->request([
                'SELECT'     => ['pi.items_id', 'r.name'],
                'FROM'       => 'glpi_pendingreasons_items AS pi',
                'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
                'WHERE'      => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ids],
            ]) as $r) {
                $reasons[(int) $r['items_id']] = (string) $r['name'];
            }
        }

        $names = [];
        $name = static function (int $id) use (&$names): string {
            if (!isset($names[$id])) {
                $names[$id] = trim(preg_replace('/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu', '', (string) getUserName($id)) ?? '');
            }
            return $names[$id];
        };

        $tickets = [];
        $kpis = ['new' => 0, 'assigned' => 0, 'waiting' => 0, 'finished' => 0, 'mine' => 0];
        $counts = array_fill_keys(array_keys(Statuses::SITUATIONS), 0);
        $stCounts = array_fill_keys(array_keys(Statuses::STATUS), 0);
        $cancelled = Statuses::cancelled($ids);
        $approvals = OpenApproval::states($ids);
        $slaStates = Sla::states($ids);
        $slaCount = ['late' => 0, 'soon' => 0];
        $tabs = ['new' => 0, 'doing' => 0, 'waiting' => 0, 'paused' => 0, 'finished' => 0];
        $finished = 0;
        $numbers = TicketNumbers::map(array_keys($rows));
        $tomticket = TomTicket::protocols(array_keys($rows));
        $oldNumbers = TicketNumbers::old(array_keys($rows));
        $suggest = DeskJanet::triageNames(array_values(array_filter($ids, static fn ($i) => (int) $rows[$i]['status'] < 5 && empty($actors[$i][2]))));
        foreach ($rows as $id => $row) {
            $status = (int) $row['status'];
            $techs = $actors[$id][2] ?? [];
            $mine = in_array($me, $techs, true);
            // Situacao = quem esta com o chamado; Status = em que pe esta o trabalho.
            $sit = Statuses::situation($status, $techs !== [] || $status !== 1);
            $st = Statuses::status($status, $reasons[$id] ?? '', isset($cancelled[$id]));
            $counts[$sit]++;
            $stCounts[$st]++;
            if ($sit === 'waiting_tech') {
                $kpis['new']++;
            } elseif ($sit === 'finished') {
                $kpis['finished']++;
            } elseif ($status === 4) {
                $kpis['waiting']++;
            } else {
                $kpis['assigned']++;
            }
            if ($mine && $status < 5) {
                $kpis['mine']++;
            }
            $catName = (string) ($row['category'] ?? '');
            // Cancelado nao tem prazo a cumprir: fica sem SLA
            $sla = isset($cancelled[$id]) ? null : Sla::info($row, $slaStates[$id] ?? null);
            $slaKey = $sla === null ? '' : ($sla['late'] ? 'late' : ($sla['soon'] ? 'soon' : 'ok'));
            if ($status < 5 && isset($slaCount[$slaKey])) {
                $slaCount[$slaKey]++;
            }
            // Abas da tela: cada chamado fica em uma so
            $tab = $sit === 'waiting_tech' ? 'new' : (str_starts_with($st, 'waiting_') ? 'waiting' : ($status >= 5 ? 'finished' : 'doing'));
            $tabs[$tab]++;
            $finished += $status >= 5 ? 1 : 0;
            $main = $sla['main'] ?? null;
            $paused = $status < 5 && ($main['key'] ?? '') === 'paused';
            $tabs['paused'] += $paused ? 1 : 0;
            $prio = min(5, max(2, (int) $row['priority']));
            $ts = (int) strtotime((string) $row['date']);
            $due = $main !== null ? (int) strtotime((string) $main['due']) : 0;
            $tickets[] = [
                'tab'        => $tab,
                'paused'     => $paused,
                'prio'       => $prio,
                'prio_label' => TicketForm::PRIORITIES[$prio],
                'day'        => date('d/m/Y', $ts),
                'when'       => date(date('Y', $ts) === date('Y') ? 'd/m · H:i' : 'd/m/Y · H:i', $ts),
                'iso'        => (string) $row['date'],
                'sla_group'  => $main !== null ? (self::SLA_GROUPS[$main['key']] ?? 'No prazo') : 'Sem SLA',
                'sla_text'   => $main !== null ? (in_array($main['key'], ['soon', 'ok'], true) ? 'Faltam ' . $main['big'] : $main['label']) : '',
                // Ordem do SLA: em aberto pelo prazo, depois os encerrados e por ultimo sem SLA
                'sla_sort'   => $due === 0 ? 90000000000 : $due + ($status >= 5 ? 10000000000 : 0),
                'sla'        => $main,
                'sla_key'    => $slaKey,
                'id'         => $id,
                'number'     => $numbers[$id] ?? $id,
                'was'        => isset($oldNumbers[$id]) ? 'era #' . implode(', #', $oldNumbers[$id]) : '',
                'tomticket'  => $tomticket[$id] ?? 0,
                'name'       => (string) $row['name'],
                'short'      => self::shortTitle((string) $row['name'], $catName, (string) ($modules[$id] ?? '')),
                'category'   => str_replace(' > ', ' › ', $catName),
                'cat_root'   => trim(explode(' > ', $catName)[0]),
                'module'     => $modules[$id] ?? '',
                'priority'   => (int) $row['priority'],
                'priority_label' => Ticket::getPriorityName((int) $row['priority']),
                'requester'  => implode(', ', array_map($name, $actors[$id][1] ?? [])),
                'techs'      => implode(', ', array_map($name, $techs)),
                'suggest'    => $suggest[$id] ?? '',
                'mine'       => $mine,
                'watching'   => in_array($me, $actors[$id][3] ?? [], true),
                'ts'         => (int) strtotime((string) $row['date']),
                'open'       => $status < 5,
                // Status em lote: o que da para fazer com cada um
                'bulk'       => BulkStatus::ticketState($approvals[$id] ?? '', isset($cancelled[$id]), $status),
                'situation'  => $sit,
                'sit_label'  => Statuses::SITUATIONS[$sit][0],
                'sit_tone'   => Statuses::SITUATIONS[$sit][1],
                'st'         => $st,
                'st_label'   => Statuses::STATUS[$st][0],
                'st_tone'    => Statuses::STATUS[$st][1],
                'date'       => \Html::convDateTime((string) $row['date']),
                'age'        => self::age((string) ($status < 5 ? $row['date'] : ($row['closedate'] ?: $row['solvedate'] ?: $row['date_mod']))),
                'url'        => TicketView::url($id),
            ];
        }

        $catCounts = [];
        foreach ($tickets as $t) {
            if ($t['open'] && $t['cat_root'] !== '') {
                $catCounts[$t['cat_root']] = ($catCounts[$t['cat_root']] ?? 0) + 1;
            }
        }
        $categories = [];
        foreach (TicketCategories::CATEGORIES as $cname => [, $ti]) {
            $categories[] = ['key' => $cname, 'icon' => $ti, 'count' => $catCounts[$cname] ?? 0];
        }

        // Do ultimo aberto para o primeiro, pelo numero do chamado (#17, #16 ... #1)
        usort($tickets, static fn (array $a, array $b): int => [(int) $b['number'], $b['id']] <=> [(int) $a['number'], $a['id']]);

        $prioCounts = [];
        foreach ($tickets as $t) {
            if ($t['open']) {
                // So 4 prioridades na Ativa: Muito alta conta como Urgente e Muito baixa como Baixa.
                $p = min(5, max(2, (int) $t['priority']));
                $prioCounts[$p] = ($prioCounts[$p] ?? 0) + 1;
            }
        }
        $priorities = [];
        foreach ([5, 4, 3, 2] as $p) {
            $priorities[] = ['key' => $p, 'label' => TicketForm::PRIORITIES[$p], 'count' => $prioCounts[$p] ?? 0];
        }

        $situations = [];
        foreach (Statuses::SITUATIONS as $key => [$label, $tone]) {
            $situations[] = ['key' => $key, 'label' => $label, 'tone' => $tone, 'count' => $counts[$key]];
        }
        $statuses = [];
        foreach (Statuses::STATUS as $key => [$label, $tone]) {
            $statuses[] = ['key' => $key, 'label' => $label, 'tone' => $tone, 'count' => $stCounts[$key]];
        }

        return [
            'tickets'    => $tickets,
            'can_delete' => Session::haveRight('ticket', PURGE),
            'delete_url' => Shell::url('/front/tickets.delete.php'),
            'back_url'   => self::url(),
            'del_csrf'   => Session::getNewCSRFToken(),
            'can_edit'   => Session::haveRight('ticket', UPDATE),
            'bulk_statuses' => BulkStatus::options(),
            'csrf'       => Session::getNewCSRFToken(),
            'kpis'       => $kpis,
            'situations' => $situations,
            'statuses'   => $statuses,
            'priorities' => $priorities,
            'sla_count'  => $slaCount,
            'categories' => $categories,
            'open_count' => count(array_filter($tickets, static fn (array $t): bool => $t['open'])),
            'new_url'    => Session::haveRight('ticket', CREATE) ? TicketForm::newUrl() : '',
            'tomticket_url' => TomTicket::canUse() ? TomTicket::url() : '',
            'more_url'   => Shell::glpiUrl(Nav::hubUrl('helpdesk')),
            'finished_limit' => $limit,
            'finished_cut' => $finished >= $limit,
            'tabs'       => $tabs,
            'status_order' => implode('|', array_column(Statuses::STATUS, 0)),
            'colfilter_url' => Shell::assetUrl('js/colfilter.js'),
            'css_url'    => Shell::assetUrl('css/app.css'),
        ];
    }

    /** "há 5 min", "há 3 h", "há 2 dias". */
    /**
     * Assunto sem o comeco que repete a categoria, subcategoria e modulo mostrados
     * logo abaixo ("[Protheus] Erro Operacional – 94-Rental – Texto" vira "Texto").
     */
    public static function shortTitle(string $name, string $category, string $module): string
    {
        $norm = static fn (string $t): string => trim((string) preg_replace('/\s+/', ' ', mb_strtolower(strtr($t, ['–' => '-', '—' => '-']))));
        $known = [];
        foreach (explode(' > ', $category) as $c) {
            if (trim($c) !== '') {
                $known[$norm($c)] = true;
            }
        }
        if ($module !== '') {
            $known[$norm($module)] = true;
            $known[$norm((string) preg_replace('/^\d+\s*-\s*/', '', $module))] = true;
        }
        $rest = trim($name);
        // "[Protheus] " no comeco
        if (preg_match('/^\[([^\]]+)\]\s*(.*)$/u', $rest, $m) && isset($known[$norm($m[1])])) {
            $rest = trim($m[2]);
        }
        // partes separadas por " – " / " - " que sao categoria, subcategoria ou modulo
        $parts = preg_split('/\s+[–—-]\s+/u', $rest) ?: [$rest];
        while (count($parts) > 1 && isset($known[$norm($parts[0])])) {
            array_shift($parts);
        }
        while (count($parts) > 1 && isset($known[$norm($parts[count($parts) - 1])])) {
            array_pop($parts);
        }
        $short = trim(implode(' – ', $parts));
        return $short !== '' ? $short : $name;
    }

    private static function age(string $date): string
    {
        $ts = strtotime($date);
        if (!$ts) {
            return '';
        }
        $diff = max(0, time() - $ts);
        if ($diff < 3600) {
            return 'há ' . max(1, intdiv($diff, 60)) . ' min';
        }
        if ($diff < 86400) {
            return 'há ' . intdiv($diff, 3600) . ' h';
        }
        $days = intdiv($diff, 86400);
        return 'há ' . $days . ($days === 1 ? ' dia' : ' dias');
    }
}
