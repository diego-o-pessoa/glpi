<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Ticket;

/**
 * Foto mensal dos chamados abertos de cada tecnico (meta 1 do desempenho).
 * No ultimo dia do mes a acao automatica grava a cada hora e a ultima do dia e
 * a que fica. Servidor parado nesse dia: a foto e refeita ate o dia 5 do mes
 * seguinte com o que da para saber e fica marcada como atrasada.
 */
final class PerformanceSnapshot
{
    public const TABLE = 'glpi_plugin_ativacentral_perfphotos';
    public const ROWS = 'glpi_plugin_ativacentral_perfphotorows';

    public static function ensureCron(): void
    {
        if (!empty(\Config::getConfigurationValues('plugin:ativacentral', ['perf_cron_v1'])['perf_cron_v1'])) {
            return;
        }
        try {
            \CronTask::register(self::class, 'PerformanceSnapshot', HOUR_TIMESTAMP, [
                'state'   => \CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - foto mensal dos chamados abertos (Desempenho da equipe de T.I.)',
            ]);
            \Config::setConfigurationValues('plugin:ativacentral', ['perf_cron_v1' => '1']);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Falha ao registrar a foto mensal do desempenho: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'PerformanceSnapshot' ? ['description' => 'Ativa Central: foto mensal dos chamados abertos (Desempenho da equipe de T.I.)'] : [];
    }

    public static function cronPerformanceSnapshot(\CronTask $task): int
    {
        // Aproveita a mesma acao: medicao do dia dos Indicadores de T.I.
        try {
            KpiReport::capture();
        } catch (\Throwable $e) {
            // Falha na medicao nao pode impedir a foto do desempenho
            \Toolbox::logInFile('ativacentral', 'Indicadores, medicao do dia: ' . $e->getMessage() . "\n");
        }
        $n = self::run(time());
        $task->addVolume($n);
        return $n > 0 ? 1 : 0;
    }

    /** @return int fotos gravadas */
    public static function run(int $now): int
    {
        if (!self::ensureTables()) {
            return 0;
        }
        if (date('Y-m-d', $now) === date('Y-m-t', $now)) {
            return self::save(date('Y-m', $now), $now, false) ? 1 : 0;
        }
        $prev = date('Y-m', strtotime(date('Y-m-01', $now) . ' -1 day'));
        if ((int) date('j', $now) <= 5 && countElementsInTable(self::TABLE, ['month' => $prev]) === 0) {
            return self::save($prev, strtotime(date('Y-m-01', $now) . ' 00:00:00') - 1, true, $now) ? 1 : 0;
        }
        return 0;
    }

    private static function save(string $month, int $ref, bool $late, ?int $now = null): bool
    {
        global $DB;
        $rows = self::openAt($ref, null, $late);
        $DB->beginTransaction();
        try {
            $DB->delete(self::ROWS, ['month' => $month]);
            foreach ($rows as $r) {
                $DB->insert(self::ROWS, ['month' => $month, 'tickets_id' => $r['id'], 'users_id' => $r['uid'], 'status' => $r['status'],
                    'is_pending' => (int) $r['pending'], 'assigned_at' => $r['assigned'], 'days' => $r['days']]);
            }
            $DB->updateOrInsert(self::TABLE, ['taken_at' => date('Y-m-d H:i:s', $now ?? $ref), 'is_late' => (int) $late], ['month' => $month]);
            $DB->commit();
            return true;
        } catch (\Throwable $e) {
            $DB->rollBack();
            \Toolbox::logInFile('ativacentral', 'Foto mensal do desempenho (' . $month . '): ' . $e->getMessage() . "\n");
            return false;
        }
    }

    /**
     * Chamados abertos com responsavel no momento pedido (sem melhorias).
     * $past = momento ja passou: entram tambem os solucionados depois dele.
     */
    private static function openAt(int $ref, ?array $uids, bool $past = false): array
    {
        global $DB;
        $open = ['glpi_tickets.status' => [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED, Ticket::WAITING]];
        $where = [
            'glpi_tickets.is_deleted' => 0,
            ['glpi_tickets.date' => ['<=', date('Y-m-d H:i:s', $ref)]],
            $past ? ['OR' => [$open, ['glpi_tickets.solvedate' => ['>', date('Y-m-d H:i:s', $ref)]]]] : $open,
            ['glpi_tickets.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users',
                'WHERE' => ['type' => \CommonITILActor::ASSIGN, 'users_id' => $uids ?? ['>', 0]]])],
        ];
        $ex = Improvements::excludeCriteria('glpi_tickets');
        if ($ex !== []) {
            $where[] = $ex;
        }
        $rows = [];
        foreach ($DB->request(['SELECT' => ['glpi_tickets.id', 'glpi_tickets.date', 'glpi_tickets.status'], 'FROM' => 'glpi_tickets', 'WHERE' => $where]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $techs = Performance::techs(array_keys($rows));
        if ($uids !== null) {
            $techs = array_intersect($techs, $uids);
        }
        $at = Performance::assignedAt($techs);
        $cancelled = Statuses::cancelled(array_keys($rows));
        $out = [];
        foreach ($rows as $id => $r) {
            if (!isset($techs[$id]) || isset($cancelled[$id])) {
                continue;
            }
            $assigned = $at[$id] ?? (string) $r['date'];
            $out[] = [
                'id'       => $id,
                'uid'      => $techs[$id],
                'status'   => (int) $r['status'],
                'pending'  => (int) $r['status'] === Ticket::WAITING,
                'assigned' => $assigned,
                'days'     => max(0, (int) floor(($ref - strtotime($assigned)) / DAY_TIMESTAMP)),
            ];
        }
        return $out;
    }

    /**
     * Fotos dos meses, so das pessoas pedidas; o mes atual sem foto mostra a situacao de agora.
     * @return array{photos: array<string, array>, rows: array<string, list<array>>}
     */
    public static function forMonths(array $months, array $uids): array
    {
        global $DB;
        $photos = [];
        $rows = [];
        if (!self::ensureTables()) {
            return compact('photos', 'rows');
        }
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['month' => $months]]) as $r) {
            $photos[$r['month']] = ['taken_at' => (string) $r['taken_at'], 'late' => (bool) $r['is_late'], 'live' => false];
        }
        if ($uids !== [] && $photos !== []) {
            foreach ($DB->request(['FROM' => self::ROWS, 'WHERE' => ['month' => array_keys($photos), 'users_id' => $uids], 'ORDER' => 'days DESC']) as $r) {
                $rows[$r['month']][] = ['id' => (int) $r['tickets_id'], 'uid' => (int) $r['users_id'], 'pending' => (bool) $r['is_pending'], 'assigned' => (string) $r['assigned_at'], 'days' => (int) $r['days']];
            }
        }
        $now = date('Y-m');
        if (in_array($now, $months, true) && !isset($photos[$now])) {
            $photos[$now] = ['taken_at' => date('Y-m-d H:i:s'), 'late' => false, 'live' => true];
            $rows[$now] = $uids !== [] ? self::openAt(time(), $uids) : [];
            usort($rows[$now], static fn ($a, $b) => $b['days'] <=> $a['days']);
        }
        // Dados do chamado para a lista
        $ids = array_values(array_unique(array_merge([], ...array_map(static fn ($l) => array_column($l, 'id'), array_values($rows)))));
        if ($ids !== []) {
            $info = [];
            foreach ($DB->request(['SELECT' => ['t.id', 't.name', 'c.completename'], 'FROM' => 'glpi_tickets AS t',
                'LEFT JOIN' => ['glpi_itilcategories AS c' => ['ON' => ['c' => 'id', 't' => 'itilcategories_id']]], 'WHERE' => ['t.id' => $ids]]) as $t) {
                $info[(int) $t['id']] = $t;
            }
            $numbers = TicketNumbers::map(array_keys($info));
            foreach ($rows as &$list) {
                foreach ($list as &$r) {
                    $t = $info[$r['id']] ?? null;
                    $r += ['number' => '#' . ($numbers[$r['id']] ?? $r['id']), 'name' => (string) ($t['name'] ?? 'Chamado excluído'),
                        'category' => str_replace(' > ', ' › ', (string) ($t['completename'] ?? '')), 'url' => $t !== null ? TicketView::url($r['id']) : ''];
                }
                unset($r);
            }
            unset($list);
        }
        return compact('photos', 'rows');
    }

    private static function ensureTables(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `month` varchar(7) NOT NULL,
                    `taken_at` timestamp NULL DEFAULT NULL,
                    `is_late` tinyint NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`), UNIQUE KEY `month` (`month`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            if (!$DB->tableExists(self::ROWS)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::ROWS . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `month` varchar(7) NOT NULL,
                    `tickets_id` int unsigned NOT NULL,
                    `users_id` int unsigned NOT NULL,
                    `status` int NOT NULL DEFAULT 0,
                    `is_pending` tinyint NOT NULL DEFAULT 0,
                    `assigned_at` timestamp NULL DEFAULT NULL,
                    `days` int NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`), KEY `person` (`month`, `users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Desempenho (tabelas da foto): ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
