<?php

namespace GlpiPlugin\Ativacentral;

use Config;
use CronTask;
use Ticket;
use Toolbox;
use UserEmail;

/**
 * Lembrete da nota: a cada 2 dias, as 9h de segunda a sexta, um e-mail por
 * solicitante com os chamados e as melhorias finalizados que ainda esperam a
 * nota dele (so numero e assunto, em blocos separados). Para sozinho quando a
 * pessoa responde ou o chamado fecha (People::AUTOCLOSE_DAYS). A mesma acao
 * fecha os vencidos, sem esperar a do GLPI (closeticket, a cada 12 h).
 */
class AcceptReminder
{
    public const TABLE = 'glpi_plugin_ativacentral_acceptreminders';

    private const CRON_KEY = 'acceptreminder_cron_v1';

    /** Dias entre um lembrete e outro (e entre a finalizacao e o primeiro). */
    private const EVERY = 2;

    /** Sai a partir das 9h; se o servidor estava parado, ate as 18h do mesmo dia. */
    private const HOUR_FROM = 9;
    private const HOUR_TO = 18;

    public static function ensureCron(): void
    {
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::CRON_KEY]);
        if (!empty($config[self::CRON_KEY])) {
            return;
        }
        try {
            CronTask::register(self::class, 'AcceptReminder', 15 * MINUTE_TIMESTAMP, [
                'state'   => CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - lembra o solicitante de dar a nota dos chamados finalizados',
            ]);
            Config::setConfigurationValues(Settings::CONTEXT, [self::CRON_KEY => '1']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao registrar o lembrete da nota: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'AcceptReminder'
            ? ['description' => 'Ativa Central: e-mail a cada 2 dias para quem ainda não deu a nota do chamado finalizado']
            : [];
    }

    /** 1 = enviou algum, 0 = nada a enviar. */
    public static function cronAcceptReminder(CronTask $task): int
    {
        $done = self::closeOverdue(time()) + self::run(time());
        if ($done > 0) {
            $task->addVolume($done);
        }
        return $done > 0 ? 1 : 0;
    }

    /**
     * Fecha o que passou do prazo da entidade sem resposta do solicitante.
     * @return int chamados e melhorias fechados
     */
    public static function closeOverdue(int $now): int
    {
        global $DB;
        $closed = 0;
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', 'solvedate', 'date_mod'],
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['status' => Ticket::SOLVED, 'is_deleted' => 0],
        ]) as $r) {
            $delay = (int) \Entity::getUsedConfig('autoclose_delay', (int) $r['entities_id'], '', People::AUTOCLOSE_DAYS);
            // Negativo = "Nunca" escolhido na entidade depois da migracao
            if ($delay < 0 || strtotime((string) ($r['solvedate'] ?: $r['date_mod'])) + $delay * DAY_TIMESTAMP >= $now) {
                continue;
            }
            try {
                if ((new Ticket())->update(['id' => (int) $r['id'], 'status' => Ticket::CLOSED, '_auto_update' => true])) {
                    $closed++;
                } else {
                    Toolbox::logInFile('ativacentral', 'Nao foi possivel fechar o chamado ' . $r['id'] . " sem nota\n");
                }
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Fechar o chamado ' . $r['id'] . ' sem nota: ' . $e->getMessage() . "\n");
            }
        }
        return $closed;
    }

    /** @return int e-mails colocados na fila */
    public static function run(int $now): int
    {
        global $DB;
        $hour = (int) date('G', $now);
        if ((int) date('N', $now) > 5 || $hour < self::HOUR_FROM || $hour >= self::HOUR_TO || !self::ensureTable()) {
            return 0;
        }
        // Conta por dia do calendario: finalizado (ou lembrado) ate este dia ja completou os 2 dias
        $limit = date('Y-m-d', strtotime('-' . self::EVERY . ' days', $now));
        $last = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $r) {
            $last[(int) $r['users_id']] = substr((string) $r['sent_at'], 0, 10);
        }
        $sent = 0;
        foreach (self::waiting() as $uid => $tickets) {
            if (isset($last[$uid]) && $last[$uid] > $limit) {
                continue;
            }
            if (min(array_column($tickets, 'since')) > $limit) {
                continue;
            }
            $email = (string) UserEmail::getDefaultForUser($uid);
            if ($email === '') {
                continue;
            }
            try {
                [$subject, $html, $text] = self::message($uid, $tickets);
                // Grava antes de enviar: um erro no meio nao vira e-mail repetido a cada 15 min
                $DB->updateOrInsert(self::TABLE, ['sent_at' => date('Y-m-d H:i:s', $now)], ['users_id' => $uid]);
                Mail::queueSystemMail($email, $subject, $html, $text, 'ativa_accept_reminder');
                $sent++;
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Lembrete da nota (usuario ' . $uid . '): ' . $e->getMessage() . "\n");
            }
        }
        return $sent;
    }

    /** @return array<int, list<array{id:int,number:string,title:string,improvement:bool,since:string}>> por solicitante */
    private static function waiting(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 't.solvedate', 't.date_mod', 'tu.users_id', 'c.completename AS category'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => [
                'glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']],
                'glpi_users AS u'          => ['ON' => ['u' => 'id', 'tu' => 'users_id']],
            ],
            'LEFT JOIN'  => ['glpi_itilcategories AS c' => ['ON' => ['c' => 'id', 't' => 'itilcategories_id']]],
            'WHERE'      => [
                't.status' => Ticket::SOLVED, 't.is_deleted' => 0,
                'tu.type'  => \CommonITILActor::REQUESTER,
                'u.is_active' => 1, 'u.is_deleted' => 0,
            ],
            'ORDER'      => 't.id ASC',
        ]) as $r) {
            $id = (int) $r['id'];
            $improvement = Improvements::isImprovement($id);
            $title = TicketsList::shortTitle((string) $r['name'], (string) $r['category'] . ($improvement ? ' > Melhoria > Melhorias' : ''), TicketCategories::module($id));
            $out[(int) $r['users_id']][] = [
                'id'          => $id,
                'number'      => TicketNumbers::label($id),
                'title'       => $title,
                'improvement' => $improvement,
                'since'       => substr((string) ($r['solvedate'] ?: $r['date_mod']), 0, 10),
            ];
        }
        return $out;
    }

    /**
     * @param list<array{id:int,number:string,title:string,improvement:bool,since:string}> $tickets
     * @return array{0:string,1:string,2:string} assunto, HTML e texto
     */
    private static function message(int $uid, array $tickets): array
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $groups = [
            ['chamado', 'chamados', array_values(array_filter($tickets, static fn (array $t): bool => !$t['improvement']))],
            ['melhoria', 'melhorias', array_values(array_filter($tickets, static fn (array $t): bool => $t['improvement']))],
        ];
        $counts = [];
        $list = '';
        $lines = [];
        foreach ($groups as [$one, $many, $items]) {
            $n = count($items);
            if ($n === 0) {
                continue;
            }
            $counts[] = $n . ' ' . ($n === 1 ? $one : $many);
            $list .= '<p style="margin:16px 0 4px;font-size:13px;color:#6b7280;font-weight:600">' . ucfirst($n === 1 ? $one : $many) . '</p>'
                . '<div style="border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin:6px 0 14px">';
            $lines[] = ucfirst($n === 1 ? $one : $many) . ':';
            foreach ($items as $i => $t) {
                $list .= '<div style="padding:10px 14px;' . ($i > 0 ? 'border-top:1px solid #e5e7eb;' : '') . '"><a href="' . $e(self::ticketUrl($t['id']))
                    . '" style="color:#0b5cad;font-weight:600;text-decoration:none">' . $e($t['number']) . '</a> &nbsp; ' . $e($t['title']) . '</div>';
                $lines[] = $t['number'] . ' ' . $t['title'];
            }
            $list .= '</div>';
            $lines[] = '';
        }
        $single = count($tickets) === 1 ? $tickets[0] : null;
        $counted = implode(' e ', $counts);
        // getUserName segue a ordem configurada no GLPI (pode vir o sobrenome na frente)
        $user = new \User();
        $user->getFromDB($uid);
        $first = explode(' ', trim(UserNames::clean(trim(($user->fields['firstname'] ?? '') . ' ' . ($user->fields['realname'] ?? '')))))[0];
        $hello = $first !== '' ? 'Olá, ' . $first . '!' : 'Olá!';
        if ($single !== null) {
            $kind = $single['improvement'] ? 'melhoria' : 'chamado';
            $subject = 'Falta a sua nota ' . ($single['improvement'] ? 'na melhoria ' : 'no chamado ') . $single['number'];
            $title = 'Falta a sua nota';
            $sub = ($single['improvement'] ? 'Uma melhoria' : 'Um chamado') . ' esperando você';
            $intro = 'O T.I. finalizou ' . ($single['improvement'] ? 'a sua ' : 'o seu ') . $kind . '. Falta só a sua nota de 1 a 5 para '
                . ($single['improvement'] ? 'ela ser encerrada.' : 'ele ser encerrado.');
        } else {
            $subject = 'Faltam as suas notas: ' . $counted;
            $title = 'Faltam as suas notas';
            $sub = $counted . ' esperando você';
            $intro = 'O T.I. finalizou os atendimentos abaixo. Falta só a sua nota de 1 a 5 para eles serem encerrados.';
        }
        $end = 'Sem a sua nota, o atendimento é encerrado sozinho ' . People::AUTOCLOSE_DAYS . ' dias depois de finalizado.';
        $url = $single !== null ? self::ticketUrl($single['id']) : self::portal('/plugins/painel/front/overview.php');
        $html = Mail::layoutPublic(
            $title,
            $sub,
            $e($hello) . '<br>' . $intro . $list . '<p style="margin:0;font-size:13px;color:#6b7280">' . $end . '</p>',
            $single !== null ? 'Dar a nota' : 'Dar as notas',
            $e($url),
            // Sem o travessao: Mail::beforeQueued tira " — Ativa Locação" (sufixo dos nomes)
            'Não responda este e-mail. Equipe de T.I. da Ativa Locação.'
        );
        return [$subject, $html, $hello . "\n" . $intro . "\n\n" . implode("\n", $lines) . "\n" . $end . "\n" . $url];
    }

    private static function ticketUrl(int $id): string
    {
        return self::portal('/plugins/painel/front/ticket.php?id=' . $id);
    }

    /** Pelo index.php: quem nao esta logado entra e cai direto na tela. */
    private static function portal(string $path): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/index.php?redirect=' . rawurlencode($path);
    }

    private static function ensureTable(): bool
    {
        global $DB;
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                    `users_id` INT UNSIGNED NOT NULL,
                    `sent_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }
            return true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Tabela do lembrete da nota: ' . $e->getMessage() . "\n");
            return false;
        }
    }
}
