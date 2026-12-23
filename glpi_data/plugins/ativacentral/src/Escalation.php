<?php

namespace GlpiPlugin\Ativacentral;

use Config;
use CronTask;
use Session;
use Ticket;
use Toolbox;
use UserEmail;

/**
 * Escalonamento de chamado parado: chamado aberto (nao melhoria) sem
 * nenhuma movimentacao (resposta, tarefa, mudanca de status) ha X horas
 * uteis avisa os gestores do T.I. no sino/Windows e por e-mail (um e-mail
 * por rodada com a lista). O responsavel recebe o aviso no sino.
 * Continua parado: avisa de novo a cada X horas, ate 3 vezes.
 * Configuracao: escalate_hours em Configurar > Plugins > Ativa Central (0 = desligado).
 */
class Escalation
{
    public const TABLE = 'glpi_plugin_ativacentral_escalations';

    private const CRON_KEY = 'escalation_cron_v1';

    private const MAX_LEVEL = 3;

    public static function ensureCron(): void
    {
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::CRON_KEY]);
        if (!empty($config[self::CRON_KEY])) {
            return;
        }
        try {
            CronTask::register(self::class, 'Escalation', 15 * MINUTE_TIMESTAMP, [
                'state'   => CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - avisa os gestores do T.I. sobre chamados parados',
            ]);
            Config::setConfigurationValues(Settings::CONTEXT, [self::CRON_KEY => '1']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao registrar o escalonamento: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'Escalation'
            ? ['description' => 'Ativa Central: avisa os gestores do T.I. quando um chamado fica parado sem resposta']
            : [];
    }

    /** 1 = avisou alguem, 0 = nada parado. */
    public static function cronEscalation(CronTask $task): int
    {
        $hours = (int) (Settings::all()['escalate_hours'] ?? 0);
        if ($hours <= 0 || !self::ensureTable()) {
            return 0;
        }
        $stalled = self::stalled($hours);
        if ($stalled === []) {
            return 0;
        }
        $managers = Managers::improvementApprovers();
        foreach ($stalled as $t) {
            $title = 'Chamado ' . TicketNumbers::label($t['id']) . ' parado há ' . self::fmtHours($t['idle']);
            $sub = $t['name'] . ' · ' . ($t['tech'] !== '' ? 'Responsável: ' . $t['tech'] : 'Sem responsável');
            $url = TicketView::url($t['id']);
            foreach (array_unique(array_merge($managers, $t['tech_id'] > 0 ? [$t['tech_id']] : [])) as $uid) {
                NotificationsMenu::pushFeed((int) $uid, 'ticket', $title, $sub, $url);
            }
        }
        self::mail($managers, $stalled, $hours);
        $task->addVolume(count($stalled));
        return 1;
    }

    /**
     * Chamados parados que precisam de aviso agora (e grava que foram avisados).
     * @return list<array{id:int,name:string,idle:int,since:string,tech:string,tech_id:int,level:int}>
     */
    private static function stalled(int $hours): array
    {
        global $DB;
        $limit = $hours * 3600;
        $now = time();
        $improvements = [];
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']]) as $r) {
                $improvements[(int) $r['tickets_id']] = true;
            }
        }
        // Abertos e com o T.I. (novo, em atendimento, planejado); pendente/aguardando fica de fora
        $tickets = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'date'],
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['is_deleted' => 0, 'status' => [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED]],
        ]) as $r) {
            if (!isset($improvements[(int) $r['id']])) {
                $tickets[(int) $r['id']] = ['name' => (string) $r['name'], 'last' => (string) $r['date']];
            }
        }
        if ($tickets === []) {
            return [];
        }
        $ids = array_keys($tickets);
        // Ultima movimentacao: resposta, tarefa, solucao ou evento de status
        $sources = [
            ['glpi_itilfollowups', 'items_id', 'date', ['itemtype' => 'Ticket']],
            ['glpi_tickettasks', 'tickets_id', 'date', []],
            // A solucao nao tem a coluna date no GLPI
            ['glpi_itilsolutions', 'items_id', 'date_creation', ['itemtype' => 'Ticket']],
            ['glpi_plugin_ativacentral_ticketevents', 'tickets_id', 'date', []],
        ];
        foreach ($sources as [$table, $col, $date, $where]) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            foreach ($DB->request([
                'SELECT'  => [$col . ' AS tid', 'MAX' => $date . ' AS last'],
                'FROM'    => $table,
                'WHERE'   => $where + [$col => $ids],
                'GROUPBY' => $col,
            ]) as $r) {
                $tid = (int) $r['tid'];
                if (isset($tickets[$tid]) && (string) $r['last'] > $tickets[$tid]['last']) {
                    $tickets[$tid]['last'] = (string) $r['last'];
                }
            }
        }
        $state = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $state[(int) $r['tickets_id']] = $r;
        }
        $out = [];
        foreach ($tickets as $id => $t) {
            $last = strtotime($t['last']) ?: $now;
            $idle = Sla::businessSeconds($last, $now);
            if ($idle < $limit) {
                continue;
            }
            $st = $state[$id] ?? null;
            // Mexeram no chamado depois do ultimo aviso: comeca de novo
            $level = $st !== null && (string) $st['activity_at'] === $t['last'] ? (int) $st['level'] : 0;
            if ($level >= self::MAX_LEVEL || $idle < $limit * ($level + 1)) {
                continue;
            }
            $level++;
            $DB->updateOrInsert(self::TABLE, ['activity_at' => $t['last'], 'notified_at' => date('Y-m-d H:i:s'), 'level' => $level], ['tickets_id' => $id]);
            $techId = (int) ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id, 'type' => 2], 'LIMIT' => 1])->current()['users_id'] ?? 0);
            $out[] = [
                'id'      => $id,
                'name'    => $t['name'],
                'idle'    => $idle,
                'since'   => date('d/m/Y H:i', $last),
                'tech'    => $techId > 0 ? UserNames::clean((string) getUserName($techId)) : '',
                'tech_id' => $techId,
                'level'   => $level,
            ];
        }
        usort($out, static fn ($a, $b) => $b['idle'] <=> $a['idle']);
        return $out;
    }

    /** Um e-mail por gestor com a lista dos chamados parados desta rodada. */
    private static function mail(array $managers, array $stalled, int $hours): void
    {
        global $CFG_GLPI;
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $rows = [];
        $text = [];
        foreach ($stalled as $t) {
            $label = TicketNumbers::label($t['id']);
            $link = $base !== '' ? '<a href="' . $e($base . TicketView::url($t['id'])) . '">' . $e($label . ' ' . $t['name']) . '</a>' : $e($label . ' ' . $t['name']);
            $rows[$link] = $e('Parado há ' . self::fmtHours($t['idle']) . ' (desde ' . $t['since'] . ') · ' . ($t['tech'] !== '' ? $t['tech'] : 'sem responsável') . ($t['level'] > 1 ? ' · ' . $t['level'] . 'º aviso' : ''));
            $text[] = $label . ' ' . $t['name'] . ' - parado há ' . self::fmtHours($t['idle']) . ' - ' . ($t['tech'] !== '' ? $t['tech'] : 'sem responsável');
        }
        $n = count($stalled);
        $subject = $n === 1 ? 'Chamado parado: ' . TicketNumbers::label($stalled[0]['id']) . ' ' . $stalled[0]['name'] : $n . ' chamados parados sem resposta';
        $intro = $n === 1 ? 'Este chamado está sem nenhuma movimentação há mais de ' . $hours . ' h úteis:' : 'Estes chamados estão sem nenhuma movimentação há mais de ' . $hours . ' h úteis:';
        $html = Mail::layoutPublic($subject, 'Escalonamento automático · ' . date('d/m/Y H:i'), '<p>' . $intro . '</p>' . self::table($rows), 'Abrir os chamados', $e($base . '/plugins/ativacentral/front/tickets.php'), 'Aviso automático da Central Ativa T.I. O tempo em Configurar > Plugins > Ativa Central.');
        foreach ($managers as $uid) {
            $email = (string) UserEmail::getDefaultForUser((int) $uid);
            if ($email !== '') {
                Mail::queueSystemMail($email, $subject, $html, $intro . "\n\n" . implode("\n", $text), 'ativa_escalation');
            }
        }
    }

    /** Tabela de duas colunas com HTML ja escapado na chave e no valor. */
    private static function table(array $rows): string
    {
        $html = '<table style="border-collapse:collapse;width:100%">';
        foreach ($rows as $k => $v) {
            $html .= '<tr><td style="padding:6px 10px;border:1px solid #e5e7eb;width:45%"><b>' . $k . '</b></td><td style="padding:6px 10px;border:1px solid #e5e7eb;color:#4b5563">' . $v . '</td></tr>';
        }
        return $html . '</table>';
    }

    private static function fmtHours(int $secs): string
    {
        $h = intdiv($secs, 3600);
        return $h >= 1 ? $h . ' h úteis' : intdiv($secs, 60) . ' min';
    }

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                    `tickets_id` INT UNSIGNED NOT NULL,
                    `activity_at` TIMESTAMP NULL DEFAULT NULL,
                    `notified_at` TIMESTAMP NULL DEFAULT NULL,
                    `level` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    PRIMARY KEY (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }
            $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Tabela do escalonamento: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }
}
