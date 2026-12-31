<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * SLA dos chamados: horas de 1a resposta e de execucao por prioridade e
 * categoria/subcategoria, contadas em horario comercial (seg a sex, 8h-18h).
 *
 * - 1a resposta: um valor so para todos os chamados (Config sla_tto_hours),
 *   conta da abertura ate a primeira resposta publica de quem nao e o
 *   solicitante (acompanhamento ou solucao). Prazo em time_to_own.
 * - Execucao: glpi_plugin_ativacentral_sla (coluna ttr) por prioridade e
 *   categoria (categoria 0 = Padrao; vazio herda subcategoria -> categoria ->
 *   Padrao). Comeca na 1a resposta (quando o SLA da 1a resposta para);
 *   termina em solvedate (Finalizar). Prazo em
 *   time_to_resolve (vazio ate comecar).
 * - So "Aguardando usuario" e "Aguardando terceiro" pausam a execucao (nao
 *   "Aguardando aprovacao"): ao sair, o prazo anda o tempo comercial parado.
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
            // 1a resposta e inicio da execucao (versao com execucao)
            $backfill = false;
            if (!$DB->fieldExists(self::STATE_TABLE, 'exec_start_at')) {
                $DB->doQuery("ALTER TABLE `" . self::STATE_TABLE . "` ADD `first_reply_at` timestamp NULL DEFAULT NULL, ADD `exec_start_at` timestamp NULL DEFAULT NULL");
                $backfill = true;
            }
            $ok = true;
            // Uma vez: execucao passou a comecar so na 1a resposta (antes valia assumir)
            $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['sla_exec_reply_v2']);
            if (empty($cfg['sla_exec_reply_v2'])) {
                \Config::setConfigurationValues('plugin:ativacentral', ['sla_exec_reply_v2' => '1']);
                $DB->update(self::STATE_TABLE, ['exec_start_at' => null, 'first_reply_at' => null], [new \Glpi\DBAL\QueryExpression('1=1')]);
                $backfill = true;
            }
            // Uma vez: execucao passou a comecar na abertura (junto com a 1a resposta);
            // so os chamados ainda em aberto sao recalculados, os encerrados ficam como estao.
            $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['sla_exec_open_v3']);
            if (empty($cfg['sla_exec_open_v3']) && !$backfill) {
                \Config::setConfigurationValues('plugin:ativacentral', ['sla_exec_open_v3' => '1']);
                $st = self::STATE_TABLE;
                $open = $DB->doQuery("SELECT s.tickets_id FROM `$st` s JOIN `glpi_tickets` t ON t.id = s.tickets_id
                    WHERE t.status NOT IN (5, 6) AND t.is_deleted = 0");
                $ids = [];
                foreach ($open as $r) {
                    $ids[] = (int) $r['tickets_id'];
                }
                if ($ids !== []) {
                    $DB->update($st, ['exec_start_at' => null, 'paused_at' => null, 'paused_secs' => 0], ['tickets_id' => $ids]);
                    foreach ($ids as $tid) {
                        self::sync($tid);
                    }
                }
            }
            // Uma vez: SLA guardado de chamado excluido caiu num chamado novo com o
            // mesmo numero (resposta antes da abertura): apaga o que nao tem chamado
            // e recalcula os chamados com datas de antes da abertura.
            $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['sla_stale_v1']);
            if (empty($cfg['sla_stale_v1']) && !$backfill) {
                \Config::setConfigurationValues('plugin:ativacentral', ['sla_stale_v1' => '1']);
                $st = self::STATE_TABLE;
                $DB->doQuery("DELETE s FROM `$st` s LEFT JOIN `glpi_tickets` t ON t.id = s.tickets_id WHERE t.id IS NULL");
                $bad = $DB->doQuery("SELECT s.tickets_id FROM `$st` s JOIN `glpi_tickets` t ON t.id = s.tickets_id
                    WHERE s.first_reply_at < t.date - INTERVAL 1 MINUTE OR s.exec_start_at < t.date - INTERVAL 1 MINUTE OR s.start_at < t.date - INTERVAL 1 MINUTE");
                foreach ($bad as $r) {
                    self::sync((int) $r['tickets_id']);
                }
            }
            if ($backfill) {
                // Uma vez: acha a 1a resposta e o inicio da execucao dos chamados que ja tem SLA
                foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => self::STATE_TABLE]) as $r) {
                    self::sync((int) $r['tickets_id']);
                }
            }
            return $ok;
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
        static $parents = [];
        $chain = [];
        $id = $categoryId;
        for ($i = 0; $i < 6 && $id > 0; $i++) {
            $chain[] = $id;
            $id = $parents[$id] ??= (int) ($DB->request(['SELECT' => 'itilcategories_id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['id' => $id]])->current()['itilcategories_id'] ?? 0);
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
            $t = $DB->request(['SELECT' => ['id', 'date', 'priority', 'itilcategories_id', 'status', 'is_deleted', 'takeintoaccountdate'], 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $ticketId]])->current();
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
            // Estado de outro chamado (id reaproveitado depois de excluir de vez):
            // resposta ou execucao antes da abertura nao vale, conta de novo.
            if ($state && !$restart) {
                $opened = strtotime((string) $t['date']) ?: 0;
                foreach (['first_reply_at', 'exec_start_at', 'start_at'] as $col) {
                    if (!empty($state[$col]) && strtotime((string) $state[$col]) < $opened - 60) {
                        $state = null;
                        break;
                    }
                }
            }
            if ($restart) {
                $state = null;
            }
            $h = self::hoursFor((int) $t['itilcategories_id'], (int) $t['priority']);
            $startAt = $restart ? date('Y-m-d H:i:s') : ($state['start_at'] ?? null);
            $openTxt = (string) ($startAt ?: $t['date']);
            $open = strtotime($openTxt) ?: time();

            // 1a resposta (guardada; senao procura no chamado)
            $reply = (string) ($state['first_reply_at'] ?? '') ?: (string) self::firstReply($ticketId, date('Y-m-d H:i:s', $open));
            // Execucao: comeca junto com a 1a resposta, na abertura do chamado
            $exec = (string) ($state['exec_start_at'] ?? '') ?: date('Y-m-d H:i:s', $open);
            $started = $exec !== '' && empty($state['exec_start_at']);
            $paused = (int) ($state['paused_secs'] ?? 0);
            $pausedAt = $state['paused_at'] ?? null;
            if ($started || $exec === '') {
                // Pausa so conta depois que a execucao comecou
                $paused = 0;
                $pausedAt = $exec !== '' && self::shouldPause($ticketId, (int) $t['status']) ? date('Y-m-d H:i:s', max(strtotime($exec), time() - 1)) : null;
            }
            $fields = [
                'time_to_own'     => $h['tto'] !== null ? date('Y-m-d H:i:s', self::addBusiness($open, (int) round($h['tto'] * 3600))) : null,
                'time_to_resolve' => $h['ttr'] !== null && $exec !== '' ? date('Y-m-d H:i:s', self::addBusiness(strtotime($exec), (int) round($h['ttr'] * 3600) + $paused)) : null,
            ];
            $DB->update('glpi_tickets', $fields, ['id' => $ticketId]);
            $DB->updateOrInsert(self::STATE_TABLE, [
                'start_at'       => $startAt,
                'first_reply_at' => $reply !== '' ? $reply : null,
                'exec_start_at'  => $exec !== '' ? $exec : null,
                'paused_at'      => $pausedAt,
                'paused_secs'    => $paused,
                'date_mod'       => date('Y-m-d H:i:s'),
            ], ['tickets_id' => $ticketId]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'SLA (sync #' . $ticketId . '): ' . $e->getMessage() . "\n");
        }
    }

    /** Primeira resposta publica de quem nao e solicitante (acompanhamento ou solucao). */
    private static function firstReply(int $ticketId, string $since): ?string
    {
        global $DB;
        // Solicitante nao conta, a nao ser que tambem seja o responsavel (atendente)
        $requesters = $techs = [];
        foreach ($DB->request(['SELECT' => ['users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => [1, 2]]]) as $r) {
            if ((int) $r['type'] === 1) {
                $requesters[] = (int) $r['users_id'];
            } else {
                $techs[] = (int) $r['users_id'];
            }
        }
        $requesters = array_values(array_diff($requesters, $techs));
        $best = null;
        foreach (['glpi_itilfollowups' => ['is_private' => 0], 'glpi_itilsolutions' => []] as $table => $extra) {
            $where = ['itemtype' => 'Ticket', 'items_id' => $ticketId, 'date_creation' => ['>=', $since], 'users_id' => ['>', 0]] + $extra;
            if ($requesters !== []) {
                $where[] = ['NOT' => ['users_id' => $requesters]];
            }
            $row = $DB->request(['SELECT' => ['MIN' => 'date_creation AS d'], 'FROM' => $table, 'WHERE' => $where])->current();
            if (!empty($row['d']) && ($best === null || $row['d'] < $best)) {
                $best = (string) $row['d'];
            }
        }
        return $best;
    }

    /** Pausa a execucao? So em "Aguardando usuario" e "Aguardando terceiro". */
    private static function shouldPause(int $ticketId, int $status): bool
    {
        global $DB;
        if ($status !== Ticket::WAITING) {
            return false;
        }
        $row = $DB->request([
            'SELECT'     => ['r.name'],
            'FROM'       => 'glpi_pendingreasons_items AS pi',
            'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
            'WHERE'      => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ticketId],
        ])->current();
        return Statuses::status(Ticket::WAITING, (string) ($row['name'] ?? '')) !== 'waiting_approval';
    }

    /**
     * Liga/desliga a pausa da execucao conforme o status e o motivo atuais
     * (chamado tambem depois de trocar o motivo de pendencia).
     */
    public static function refreshPause(int $id): void
    {
        global $DB;
        if ($id <= 0 || !self::ensureTables()) {
            return;
        }
        try {
            $state = $DB->request(['FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $id]])->current();
            if (!$state || empty($state['exec_start_at'])) {
                return;
            }
            $row = $DB->request(['SELECT' => ['status', 'time_to_resolve'], 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $id]])->current();
            if (!$row) {
                return;
            }
            $pause = self::shouldPause($id, (int) $row['status']);
            $due = !empty($row['time_to_resolve']) ? strtotime((string) $row['time_to_resolve']) : 0;
            // Execucao ja estourada nao pausa: aguardar o usuario/terceiro nao devolve o prazo perdido.
            // (pausa ligada antes do estouro continua valendo; o prazo so anda quando ela termina)
            if ($pause && $due > 0 && $due < time() && empty($state['paused_at'])) {
                return;
            }
            if (!empty($state['paused_at']) && $due > 0 && strtotime((string) $state['paused_at']) >= $due) {
                // Pausa ligada depois do estouro (antes desta regra): so desliga, sem empurrar o prazo.
                $DB->update(self::STATE_TABLE, ['paused_at' => null], ['tickets_id' => $id]);
                return;
            }
            if ($pause && empty($state['paused_at'])) {
                $DB->update(self::STATE_TABLE, ['paused_at' => date('Y-m-d H:i:s')], ['tickets_id' => $id]);
            } elseif (!$pause && !empty($state['paused_at'])) {
                // Voltou a andar: o prazo da execucao anda o tempo parado.
                $secs = self::businessSeconds(strtotime((string) $state['paused_at']), time());
                $DB->update(self::STATE_TABLE, ['paused_at' => null, 'paused_secs' => (int) $state['paused_secs'] + $secs], ['tickets_id' => $id]);
                if ($secs > 0 && !empty($row['time_to_resolve'])) {
                    $DB->update('glpi_tickets', ['time_to_resolve' => date('Y-m-d H:i:s', self::addBusiness(strtotime((string) $row['time_to_resolve']), $secs))], ['id' => $id]);
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'SLA (pausa #' . $id . '): ' . $e->getMessage() . "\n");
        }
    }

    /** Gancho item_add de Ticket. */
    public static function onTicketAdd(Ticket $ticket): void
    {
        // Id reaproveitado de chamado excluido: tira o que ficou dele
        Desk::forget((int) $ticket->getID(), true);
        self::sync((int) $ticket->getID());
        // E-mail para o T.I. inteiro (enviado no fim da requisicao)
        NewTicketMail::onTicketAdd($ticket);
        // Nota privada do Jarbas com o diagnostico do computador (fim da requisicao)
        TicketDiagnosis::onTicketAdd($ticket);
    }

    /** Resposta ou solucao no chamado: fecha a 1a resposta e comeca a execucao. */
    public static function onReply(\CommonDBTM $item): void
    {
        global $DB;
        if (($item->fields['itemtype'] ?? '') !== 'Ticket' || !self::ensureTables()) {
            return;
        }
        $id = (int) ($item->fields['items_id'] ?? 0);
        $state = $DB->request(['SELECT' => ['first_reply_at', 'exec_start_at'], 'FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $id]])->current();
        if ($state && (empty($state['first_reply_at']) || empty($state['exec_start_at']))) {
            self::sync($id);
            // Esta mensagem foi a 1a resposta: guarda a avaliacao da Janet IA
            if (empty($state['first_reply_at'])) {
                $sent = (string) ($DB->request(['SELECT' => 'first_reply_at', 'FROM' => self::STATE_TABLE, 'WHERE' => ['tickets_id' => $id]])->current()['first_reply_at'] ?? '');
                if ($sent !== '' && $sent === (string) ($item->fields['date_creation'] ?? '')) {
                    FirstReply::onSent($item, $sent);
                }
            }
        }
    }

    /** Gancho item_update de Ticket: prioridade/categoria recalculam; status pausa. */
    public static function onTicketUpdate(Ticket $ticket): void
    {
        global $DB;
        $updates = $ticket->updates ?? [];
        $id = (int) $ticket->getID();
        if ($id <= 0 || !self::ensureTables()) {
            return;
        }
        try {
            if (array_intersect(['priority', 'itilcategories_id'], $updates) !== []) {
                self::sync($id);
            }
            if (in_array('status', $updates, true)) {
                self::refreshPause($id);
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
        return $h . 'h' . ($r > 0 ? ' ' . $r . 'm' : '');
    }

    /**
     * Situacao de um prazo.
     *
     * @return array{key: string, label: string, tone: string, due: string, pct: int}|null
     */
    private static function part(?string $due, ?string $metAt, int $now, bool $paused, string $start, string $what, int $pausedSecs = 0, string $pausedAt = ''): ?array
    {
        if (empty($due)) {
            return null;
        }
        $d = strtotime($due);
        $s = strtotime($start) ?: $d;
        $total = max(1, self::businessSeconds($s, $d));
        // Prazo de verdade: o tempo parado (pausas ja encerradas) empurrou o prazo,
        // entao nao conta como tempo usado na barra.
        $budget = max(1, $total - max(0, $pausedSecs));
        $dueTxt = date('d/m H:i', $d);
        $doneVerb = str_starts_with($what, '1') ? 'respondido' : 'executado';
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
        // Pausa ligada com o prazo ja estourado nao vale: continua Estourou.
        if ($paused && $pausedAt !== '' && strtotime($pausedAt) >= $d) {
            $paused = false;
        }
        if ($paused) {
            return ['key' => 'paused', 'label' => 'Pausado', 'tone' => 'mute', 'due' => $due, 'pct' => (int) max(0, min(100, round(($budget - self::businessSeconds(($pausedAt !== '' ? strtotime($pausedAt) : $now) ?: $now, $d)) * 100 / $budget))), 'note' => 'aguardando', 'total' => self::fmt($budget), 'used' => self::fmt(max(0, $budget - self::businessSeconds(($pausedAt !== '' ? strtotime($pausedAt) : $now) ?: $now, $d))) . ' de ' . self::fmt($budget),
                'chip' => 'Pausado', 'card' => 'mute', 'big' => 'Pausado', 'sub' => 'aguardando · prazo ' . $dueTxt];
        }
        if ($now > $d) {
            $late = self::fmt(self::businessSeconds($d, $now));
            return ['key' => 'late', 'label' => 'Estourou há ' . $late, 'tone' => 'bad', 'due' => $due, 'pct' => 100, 'note' => '',
                'chip' => 'Estourou', 'card' => 'bad', 'big' => 'há ' . $late, 'sub' => 'atrasado · prazo ' . $dueTxt];
        }
        $left = self::businessSeconds($now, $d);
        $used = (int) max(0, min(100, round(($budget - $left) * 100 / $budget)));
        $soon = $left <= 3600 || $used >= 75;
        return ['key' => $soon ? 'soon' : 'ok', 'label' => $what . ' em ' . self::fmt($left), 'tone' => $soon ? 'warn' : 'ok', 'due' => $due, 'pct' => $used, 'note' => '', 'total' => self::fmt($budget), 'used' => self::fmt(max(0, $budget - $left)) . ' de ' . self::fmt($budget),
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
        $start = (string) ($state['start_at'] ?: $t['date']);
        // 1a resposta: so a resposta de quem atende (finalizar sem responder tambem fecha)
        $reply = (string) ($state['first_reply_at'] ?? '') ?: $solved;
        // Finalizado sem a execucao ter comecado (sem resposta antes): conta da abertura
        $exec = (string) ($state['exec_start_at'] ?? '') ?: ($solved !== '' ? $start : '');
        $tto = self::part($t['time_to_own'] ?? null, $reply ?: null, $now, false, $start, '1ª resp.');
        $ttr = $exec !== '' ? self::part($t['time_to_resolve'] ?? null, $solved ?: null, $now, !empty($state['paused_at']), $exec, 'Executar', (int) ($state['paused_secs'] ?? 0), (string) ($state['paused_at'] ?? '')) : null;
        // Na lista: o que importa agora (1a resposta ate responder; depois, execucao).
        $main = ($tto !== null && $reply === '') ? $tto : ($ttr ?? $tto);
        if ($main !== null && $main['key'] === 'met' && $tto !== null && $tto['key'] === 'missed') {
            $main = $tto;
        }
        return ['tto' => $tto, 'ttr' => $ttr, 'main' => $main,
            // Execucao ainda nao comecou / comecou sem horas cadastradas (card da tela do chamado)
            'exec_wait' => $exec === '' && $solved === '', 'exec_nohours' => $exec !== '' && empty($t['time_to_resolve']), 'late' => in_array($main['key'] ?? '', ['late', 'missed'], true), 'soon' => ($main['key'] ?? '') === 'soon'];
    }
}
