<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * SLA dos chamados: horas de 1o atendimento e de encerramento por prioridade
 * e categoria/subcategoria, contadas em horario comercial (seg a sex, 8h-18h).
 *
 * - 1o atendimento: um valor so para todos os chamados (Config sla_tto_hours).
 * - Encerramento: glpi_plugin_ativacentral_sla por prioridade e categoria
 *   (categoria 0 = Padrao). Campo vazio herda: subcategoria -> categoria -> Padrao.
 * - Os prazos vao para os campos nativos do chamado: time_to_own (1o
 *   atendimento) e time_to_resolve (encerramento), a partir da abertura.
 * - 1o atendimento cumprido = takeintoaccountdate (atendente assumiu/respondeu).
 *   Encerramento cumprido = solvedate (Finalizar).
 * - Enquanto o chamado esta "Aguardando" (status do GLPI 4) o relogio do
 *   encerramento para: ao sair, o prazo anda o tempo comercial parado.
 * - Melhorias ficam de fora.
 */
final class Sla
{
    public const TABLE = 'glpi_plugin_ativacentral_sla';
    public const STATE_TABLE = 'glpi_plugin_ativacentral_slastate';
    public const DAY_START = 8;
    public const DAY_END = 18;
    /** Prioridades da Ativa (chave do GLPI => nome), da mais alta para a mais baixa. */
    public const PRIORITIES = [5 => 'Urgente', 4 => 'Alta', 3 => 'Normal', 2 => 'Baixa'];
    private const TTO_KEY = 'sla_tto_hours';

    /** Horas do 1o atendimento (igual para todos os chamados); null = sem prazo. */
    public static function ttoHours(): ?float
    {
        static $v = false;
        if ($v === false) {
            $raw = \Config::getConfigurationValues('plugin:ativacentral', [self::TTO_KEY])[self::TTO_KEY] ?? '';
            $v = is_numeric($raw) ? (float) $raw : null;
        }
        return $v;
    }

    public static function url(): string
    {
        return Shell::url('/front/sla.php');
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight('config', READ) || (bool) Session::haveRight('ticket', \Ticket::READALL);
    }

    public static function canEdit(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    public static function ensureTables(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `itilcategories_id` int unsigned NOT NULL DEFAULT 0,
                    `priority` tinyint NOT NULL,
                    `tto` decimal(6,2) NULL,
                    `ttr` decimal(6,2) NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `cat_prio` (`itilcategories_id`, `priority`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::STATE_TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::STATE_TABLE . "` (
                    `tickets_id` int unsigned NOT NULL,
                    `start_at` timestamp NULL DEFAULT NULL,
                    `paused_at` timestamp NULL DEFAULT NULL,
                    `paused_secs` int unsigned NOT NULL DEFAULT 0,
                    `date_mod` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'SLA (tabelas): ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    // ------------------------------------------------------------------
    // Horario comercial
    // ------------------------------------------------------------------

    /** Leva o instante para dentro do expediente (ou o comeco do proximo). */
    private static function normalize(int $ts): int
    {
        for ($i = 0; $i < 15; $i++) {
            $dow = (int) date('N', $ts);
            $start = strtotime(date('Y-m-d', $ts) . sprintf(' %02d:00:00', self::DAY_START));
            $end = strtotime(date('Y-m-d', $ts) . sprintf(' %02d:00:00', self::DAY_END));
            if ($dow >= 6 || $ts >= $end) {
                $ts = strtotime(date('Y-m-d', $ts) . ' +1 day ' . sprintf('%02d:00:00', self::DAY_START));
                continue;
            }
            return max($ts, $start);
        }
        return $ts;
    }

    /** Soma segundos de horario comercial a um instante. */
    public static function addBusiness(int $ts, int $secs): int
    {
        $ts = self::normalize($ts);
        for ($i = 0; $i < 5000 && $secs > 0; $i++) {
            $end = strtotime(date('Y-m-d', $ts) . sprintf(' %02d:00:00', self::DAY_END));
            $left = $end - $ts;
            if ($secs <= $left) {
                return $ts + $secs;
            }
            $secs -= $left;
            $ts = self::normalize($end);
        }
        return $ts;
    }

    /** Segundos de horario comercial entre dois instantes (0 se b <= a). */
    public static function businessSeconds(int $a, int $b): int
    {
        if ($b <= $a) {
            return 0;
        }
        $total = 0;
        $ts = self::normalize($a);
        for ($i = 0; $i < 5000 && $ts < $b; $i++) {
            $end = strtotime(date('Y-m-d', $ts) . sprintf(' %02d:00:00', self::DAY_END));
            $total += min($end, $b) - $ts;
            $ts = self::normalize($end);
        }
        return $total;
    }

    // ------------------------------------------------------------------
    // Cadastro
    // ------------------------------------------------------------------

    /** @return array<int, array<int, array{tto: ?float, ttr: ?float}>> [categoria][prioridade] */
    public static function rules(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        if (!self::ensureTables()) {
            return $cache;
        }
        foreach ($DB->request(['FROM' => self::TABLE]) as $r) {
            $cache[(int) $r['itilcategories_id']][(int) $r['priority']] = [
                'tto' => $r['tto'] !== null ? (float) $r['tto'] : null,
                'ttr' => $r['ttr'] !== null ? (float) $r['ttr'] : null,
            ];
        }
        return $cache;
    }

    public static function priorityKey(int $priority): int
    {
        // So 4 prioridades na Ativa: Muito alta conta como Urgente e Muito baixa como Baixa.
        return min(5, max(2, $priority));
    }

    /** @return array{tto: ?float, ttr: ?float} horas da categoria/prioridade, com heranca */
    public static function hoursFor(int $categoryId, int $priority): array
    {
        global $DB;
        $p = self::priorityKey($priority);
        $rules = self::rules();
        $chain = [];
        $id = $categoryId;
        for ($i = 0; $i < 6 && $id > 0; $i++) {
            $chain[] = $id;
            $row = $DB->request(['SELECT' => 'itilcategories_id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['id' => $id]])->current();
            $id = (int) ($row['itilcategories_id'] ?? 0);
        }
        $chain[] = 0;
        $out = ['tto' => self::ttoHours(), 'ttr' => null];
        foreach (['ttr'] as $k) {
            foreach ($chain as $c) {
                if (isset($rules[$c][$p][$k])) {
                    $out[$k] = $rules[$c][$p][$k];
                    break;
                }
            }
        }
        return $out;
    }

    /** Linhas da tela: Padrao, categorias e subcategorias. */
    public static function viewData(): array
    {
        global $DB;
        $rules = self::rules();
        $cats = [];
        $children = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'itilcategories_id', 'level'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['level' => [1, 2]], 'ORDER' => 'name']) as $c) {
            if ((int) $c['level'] === 1) {
                $cats[(int) $c['id']] = (string) $c['name'];
            } else {
                $children[(int) $c['itilcategories_id']][(int) $c['id']] = (string) $c['name'];
            }
        }
        // Mesma ordem das categorias do Self-Service; as outras depois.
        $order = array_flip(array_keys(TicketCategories::CATEGORIES));
        uksort($cats, static fn (int $a, int $b): int => [$order[$cats[$a]] ?? 99, $cats[$a]] <=> [$order[$cats[$b]] ?? 99, $cats[$b]]);

        $cell = static function (int $cat, array $inherit) use ($rules): array {
            $out = [];
            foreach (array_keys(self::PRIORITIES) as $p) {
                $out[$p] = [
                    'tto' => $rules[$cat][$p]['tto'] ?? null,
                    'ttr' => $rules[$cat][$p]['ttr'] ?? null,
                    'tto_ph' => $inherit[$p]['tto'] ?? null,
                    'ttr_ph' => $inherit[$p]['ttr'] ?? null,
                ];
            }
            return $out;
        };
        $eff = static function (array $cells): array {
            $out = [];
            foreach ($cells as $p => $c) {
                $out[$p] = ['tto' => $c['tto'] ?? $c['tto_ph'], 'ttr' => $c['ttr'] ?? $c['ttr_ph']];
            }
            return $out;
        };

        $defCells = $cell(0, []);
        $rows = [['id' => 0, 'name' => 'Padrão (qualquer chamado)', 'kind' => 'default', 'cells' => $defCells]];
        foreach ($cats as $id => $name) {
            $cells = $cell($id, $eff($defCells));
            $info = TicketCategories::CATEGORIES[$name] ?? null;
            $rows[] = ['id' => $id, 'name' => $name, 'kind' => 'cat', 'icon' => $info[1] ?? 'ti-folder', 'color' => TicketCategories::CATEGORY_COLORS[$name] ?? '#64748b', 'cells' => $cells];
            foreach ($children[$id] ?? [] as $sid => $sname) {
                $rows[] = ['id' => $sid, 'name' => $sname, 'kind' => 'sub', 'cells' => $cell($sid, $eff($cells))];
            }
        }
        $tto = self::ttoHours();
        return ['rows' => $rows, 'priorities' => self::PRIORITIES, 'can_edit' => self::canEdit(), 'tto_all' => $tto === null ? '' : rtrim(rtrim(number_format($tto, 2, ',', ''), '0'), ',')];
    }

    /** Grava a tabela inteira da tela. */
    public static function save(array $post): void
    {
        global $DB;
        if (!self::canEdit() || !self::ensureTables()) {
            throw new \InvalidArgumentException('Sem permissão para alterar o SLA.');
        }
        $num = static function ($v): ?float {
            $v = trim(str_replace(',', '.', (string) $v));
            if ($v === '' || !is_numeric($v)) {
                return null;
            }
            return max(0.0, min(9999.0, round((float) $v, 2)));
        };
        $tto = $num($post['tto_all'] ?? '');
        \Config::setConfigurationValues('plugin:ativacentral', [self::TTO_KEY => $tto === null ? '' : (string) $tto]);
        foreach ((array) ($post['sla'] ?? []) as $cat => $byPrio) {
            foreach ((array) $byPrio as $prio => $v) {
                $prio = (int) $prio;
                if (!isset(self::PRIORITIES[$prio])) {
                    continue;
                }
                $ttr = $num($v['ttr'] ?? '');
                $where = ['itilcategories_id' => (int) $cat, 'priority' => $prio];
                if ($ttr === null) {
                    $DB->delete(self::TABLE, $where);
                } else {
                    $DB->updateOrInsert(self::TABLE, ['tto' => null, 'ttr' => $ttr], $where);
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Prazos no chamado
    // ------------------------------------------------------------------

    /**
     * Calcula e grava os prazos do chamado (ou tira, se for melhoria).
     * $restart = conta a partir de agora (melhoria que virou chamado).
     */
    public static function sync(int $ticketId, bool $restart = false): void
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensureTables()) {
            return;
        }
        try {
            $t = $DB->request(['SELECT' => ['id', 'date', 'priority', 'itilcategories_id', 'status', 'is_deleted'], 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $ticketId]])->current();
            if (!$t) {
                return;
            }
            $state = $DB->request(['FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $ticketId]])->current();
            if (Improvements::isImprovement($ticketId)) {
                // Melhoria nao tem SLA: tira so o que o SLA gravou.
                if ($state) {
                    $DB->update('glpi_tickets', ['time_to_own' => null, 'time_to_resolve' => null], ['id' => $ticketId]);
                    $DB->delete(self::STATE_TABLE, ['tickets_id' => $ticketId]);
                }
                return;
            }
            $h = self::hoursFor((int) $t['itilcategories_id'], (int) $t['priority']);
            $startAt = $restart ? date('Y-m-d H:i:s') : ($state['start_at'] ?? null);
            $open = strtotime((string) ($startAt ?: $t['date'])) ?: time();
            $paused = $restart ? 0 : (int) ($state['paused_secs'] ?? 0);
            $fields = [
                'time_to_own'     => $h['tto'] !== null ? date('Y-m-d H:i:s', self::addBusiness($open, (int) round($h['tto'] * 3600))) : null,
                'time_to_resolve' => $h['ttr'] !== null ? date('Y-m-d H:i:s', self::addBusiness($open, (int) round($h['ttr'] * 3600) + $paused)) : null,
            ];
            $DB->update('glpi_tickets', $fields, ['id' => $ticketId]);
            $pausedAt = $restart ? null : ($state['paused_at'] ?? null);
            if ((!$state || $restart) && (int) $t['status'] === Ticket::WAITING) {
                $pausedAt = date('Y-m-d H:i:s');
            }
            $DB->updateOrInsert(self::STATE_TABLE, ['start_at' => $startAt, 'paused_at' => $pausedAt, 'paused_secs' => $paused, 'date_mod' => date('Y-m-d H:i:s')], ['tickets_id' => $ticketId]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'SLA (sync #' . $ticketId . '): ' . $e->getMessage() . "\n");
        }
    }

    /** Gancho item_add de Ticket. */
    public static function onTicketAdd(Ticket $ticket): void
    {
        self::sync((int) $ticket->getID());
    }

    /** Gancho item_update de Ticket: prioridade/categoria recalculam; "Aguardando" pausa. */
    public static function onTicketUpdate(Ticket $ticket): void
    {
        global $DB;
        $updates = $ticket->updates ?? [];
        $id = (int) $ticket->getID();
        if ($id <= 0 || !self::ensureTables()) {
            return;
        }
        try {
            if (in_array('status', $updates, true)) {
                $state = $DB->request(['FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $id]])->current();
                if ($state) {
                    $status = (int) $ticket->fields['status'];
                    if ($status === Ticket::WAITING && empty($state['paused_at'])) {
                        $DB->update(self::STATE_TABLE, ['paused_at' => date('Y-m-d H:i:s')], ['tickets_id' => $id]);
                    } elseif ($status !== Ticket::WAITING && !empty($state['paused_at'])) {
                        // Saiu de "Aguardando": o prazo do encerramento anda o tempo parado.
                        $secs = self::businessSeconds(strtotime((string) $state['paused_at']), time());
                        $DB->update(self::STATE_TABLE, ['paused_at' => null, 'paused_secs' => (int) $state['paused_secs'] + $secs], ['tickets_id' => $id]);
                        if ($secs > 0) {
                            $row = $DB->request(['SELECT' => 'time_to_resolve', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $id]])->current();
                            if (!empty($row['time_to_resolve'])) {
                                $DB->update('glpi_tickets', ['time_to_resolve' => date('Y-m-d H:i:s', self::addBusiness(strtotime((string) $row['time_to_resolve']), $secs))], ['id' => $id]);
                            }
                        }
                    }
                }
            }
            if (array_intersect(['priority', 'itilcategories_id'], $updates) !== []) {
                self::sync($id);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'SLA (update #' . $id . '): ' . $e->getMessage() . "\n");
        }
    }

    /** Recalcula todos os chamados abertos (botao da tela). @return int quantos */
    public static function recalcOpen(): int
    {
        global $DB;
        $n = 0;
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0, 'status' => [1, 2, 3, 4]]]) as $r) {
            self::sync((int) $r['id']);
            $n++;
        }
        return $n;
    }

    // ------------------------------------------------------------------
    // Situacao para as telas
    // ------------------------------------------------------------------

    /** @param list<int> $ids @return array<int, array<string, mixed>> */
    public static function states(array $ids): array
    {
        global $DB;
        if ($ids === [] || !self::ensureTables()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']] = $r;
        }
        return $out;
    }

    private static function fmt(int $secs): string
    {
        $m = (int) round($secs / 60);
        if ($m < 60) {
            return max(1, $m) . ' min';
        }
        $h = intdiv($m, 60);
        $r = $m % 60;
        return $h . 'h' . ($r > 0 && $h < 10 ? ' ' . $r : '');
    }

    /**
     * Situacao de um prazo.
     *
     * @return array{key: string, label: string, tone: string, due: string, pct: int}|null
     */
    private static function part(?string $due, ?string $metAt, int $now, bool $paused, string $start, string $what): ?array
    {
        if (empty($due)) {
            return null;
        }
        $d = strtotime($due);
        $s = strtotime($start) ?: $d;
        $total = max(1, self::businessSeconds($s, $d));
        $dueTxt = date('d/m H:i', $d);
        $doneVerb = str_starts_with($what, '1') ? 'atendido' : 'encerrado';
        // big/sub/chip: card do SLA na tela do chamado (blocos com contagem grande)
        if (!empty($metAt)) {
            $m = strtotime($metAt);
            $ok = $m <= $d;
            $took = self::fmt(self::businessSeconds($s, $m));
            $over = self::fmt(self::businessSeconds($d, $m));
            return ['key' => $ok ? 'met' : 'missed', 'label' => $ok ? 'Cumprido' : 'Estourou', 'tone' => $ok ? 'ok' : 'bad', 'due' => $due,
                'pct' => 100, 'note' => $ok ? 'em ' . $took : $over . ' depois do prazo',
                'chip' => $ok ? 'Cumprido' : 'Estourou', 'card' => $ok ? 'done' : 'bad',
                'big' => $ok ? 'em ' . $took : '+' . $over,
                'sub' => $doneVerb . ' ' . date('d/m H:i', $m) . ($ok ? '' : ' · prazo ' . $dueTxt)];
        }
        if ($paused) {
            return ['key' => 'paused', 'label' => 'Pausado', 'tone' => 'mute', 'due' => $due, 'pct' => (int) min(100, round(self::businessSeconds($s, $now) * 100 / $total)), 'note' => 'aguardando',
                'chip' => 'Pausado', 'card' => 'mute', 'big' => 'Pausado', 'sub' => 'aguardando · prazo ' . $dueTxt];
        }
        if ($now > $d) {
            $late = self::fmt(self::businessSeconds($d, $now));
            return ['key' => 'late', 'label' => 'Estourou há ' . $late, 'tone' => 'bad', 'due' => $due, 'pct' => 100, 'note' => '',
                'chip' => 'Estourou', 'card' => 'bad', 'big' => 'há ' . $late, 'sub' => 'atrasado · prazo ' . $dueTxt];
        }
        $left = self::businessSeconds($now, $d);
        $used = (int) min(100, round(self::businessSeconds($s, $now) * 100 / $total));
        $soon = $left <= 3600 || $used >= 75;
        return ['key' => $soon ? 'soon' : 'ok', 'label' => $what . ' em ' . self::fmt($left), 'tone' => $soon ? 'warn' : 'ok', 'due' => $due, 'pct' => $used, 'note' => '',
            'chip' => $soon ? 'Vence logo' : 'No prazo', 'card' => $soon ? 'warn' : 'ok', 'big' => self::fmt($left), 'sub' => 'restam · até ' . $dueTxt];
    }

    /**
     * Situacao do SLA de um chamado (null = sem SLA).
     *
     * @param array<string, mixed> $t linha de glpi_tickets (date, status, time_to_own, time_to_resolve, takeintoaccountdate, solvedate, closedate)
     * @return array<string, mixed>|null
 * @param array<string, mixed>|null $state linha de slastate (null = chamado sem SLA)
     */
    public static function info(array $t, ?array $state): ?array
    {
        if ($state === null || (empty($t['time_to_own']) && empty($t['time_to_resolve']))) {
            return null;
        }
        $now = time();
        $status = (int) $t['status'];
        $solved = $status >= Ticket::SOLVED ? (string) ($t['solvedate'] ?: $t['closedate'] ?: '') : '';
        $taken = (string) ($t['takeintoaccountdate'] ?? '') ?: $solved;
        $start = (string) ($state['start_at'] ?: $t['date']);
        if (!empty($state['start_at']) && $taken !== '' && $taken < $start) {
            $taken = '';
        }
        $tto = self::part($t['time_to_own'] ?? null, $taken ?: null, $now, false, $start, '1º atend.');
        $ttr = self::part($t['time_to_resolve'] ?? null, $solved ?: null, $now, $status === Ticket::WAITING, $start, 'Encerrar');
        // Na lista: o que importa agora (1o atendimento ate alguem assumir; depois, encerramento).
        $main = ($tto !== null && $taken === '') ? $tto : ($ttr ?? $tto);
        if ($main !== null && $main['key'] === 'met' && $tto !== null && $tto['key'] === 'missed') {
            $main = $tto;
        }
        return ['tto' => $tto, 'ttr' => $ttr, 'main' => $main, 'late' => in_array($main['key'] ?? '', ['late', 'missed'], true), 'soon' => ($main['key'] ?? '') === 'soon'];
    }
}
