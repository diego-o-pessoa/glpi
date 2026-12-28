<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use GlpiPlugin\Ativacentral\FirstReply;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\ShiftLog;
use GlpiPlugin\Ativacentral\Sla;
use GlpiPlugin\Ativacentral\Statuses;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\TicketView;
use Session;
use Ticket;

/**
 * Teste da validacao da 1a resposta com 30 chamados antigos: o gestor diz se a
 * resposta vale sem ver a IA, a IA avalia os mesmos textos e a tela compara.
 * Passa se a IA discordar em no maximo 3. Nao muda SLA nem avaliacao nenhuma.
 */
final class ReplyTest
{
    public const TABLE = 'glpi_plugin_janetia_replytests';
    public const SIZE = 30;
    public const MAX_WRONG = 3;

    public static function canUse(): bool
    {
        return Session::getCurrentInterface() === 'central' && (JanetConfig::canConfigure() || ShiftLog::canApprove());
    }

    private static function ensure(): void
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `tickets_id` int unsigned NOT NULL,
                `reply` mediumtext,
                `manager` varchar(10) NOT NULL DEFAULT '',
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `verdict` varchar(10) NOT NULL DEFAULT '',
                `data` text,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    /** Sorteia 30 chamados encerrados com 1a resposta (troca os do teste anterior). */
    public static function draw(): int
    {
        global $DB;
        self::ensure();
        Sla::ensureTables();
        $where = ['glpi_tickets.is_deleted' => 0, 'glpi_tickets.status' => [Ticket::SOLVED, Ticket::CLOSED], ['NOT' => ['s.first_reply_at' => null]]];
        $ex = Improvements::excludeCriteria('glpi_tickets');
        if ($ex !== []) {
            $where[] = $ex;
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT' => ['glpi_tickets.id', 's.first_reply_at'], 'FROM' => 'glpi_tickets',
            'INNER JOIN' => [Sla::STATE_TABLE . ' AS s' => ['ON' => ['s' => 'tickets_id', 'glpi_tickets' => 'id']]],
            'WHERE' => $where, 'ORDER' => 'glpi_tickets.id DESC', 'LIMIT' => 400,
        ]) as $r) {
            $rows[(int) $r['id']] = (string) $r['first_reply_at'];
        }
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        $rows = array_diff_key($rows, Statuses::cancelled(array_keys($rows)));
        $ids = array_keys($rows);
        shuffle($ids);
        $DB->doQuery('DELETE FROM `' . self::TABLE . '`');
        $n = 0;
        foreach ($ids as $id) {
            $item = FirstReply::item($id, $rows[$id]);
            $text = $item !== null && (int) $item['users_id'] !== $jarbas ? FirstReply::text((string) $item['content']) : '';
            if ($text === '') {
                continue;
            }
            $DB->insert(self::TABLE, ['tickets_id' => $id, 'reply' => $text, 'date_mod' => date('Y-m-d H:i:s')]);
            if (++$n >= self::SIZE) {
                break;
            }
        }
        return $n;
    }

    /** O gestor marca Vale/Nao vale (mudar a marca apaga so a comparacao dele, nao a da IA). */
    public static function mark(int $id, string $value): void
    {
        global $DB;
        self::ensure();
        if (!in_array($value, ['valid', 'invalid'], true)) {
            throw new \InvalidArgumentException('Escolha Vale ou Não vale.');
        }
        $DB->update(self::TABLE, ['manager' => $value, 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    /** A IA avalia um chamado ja marcado pelo gestor. @return array<string, mixed> linha para a tela */
    public static function evaluate(int $id): array
    {
        global $DB;
        self::ensure();
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current();
        $t = new Ticket();
        if (!$row || $row['manager'] === '' || !$t->getFromDB((int) $row['tickets_id'])) {
            throw new \InvalidArgumentException('Marque Vale ou Não vale antes.');
        }
        $r = ReplyCheck::evaluate(FirstReply::description($t), (string) $row['reply'], false);
        if ($r['criteria'] === []) {
            throw new \InvalidArgumentException($r['reason']);
        }
        FirstReply::countTest((int) $row['tickets_id'], (string) $row['reply'], $r);
        $DB->update(self::TABLE, ['verdict' => $r['verdict'], 'data' => json_encode(['reason' => $r['reason']], JSON_UNESCAPED_UNICODE), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        return ['verdict' => FirstReply::VERDICTS[$r['verdict']], 'reason' => $r['reason'], 'ok' => $r['verdict'] === $row['manager']];
    }

    /** Apaga as respostas da IA para avaliar de novo (ex.: depois de trocar o modelo). */
    public static function restart(): void
    {
        global $DB;
        self::ensure();
        $DB->doQuery('UPDATE `' . self::TABLE . "` SET `verdict` = '', `data` = NULL");
    }

    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        global $DB;
        self::ensure();
        $list = iterator_to_array($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id']), false);
        $numbers = TicketNumbers::map(array_map('intval', array_column($list, 'tickets_id')));
        $out = [];
        foreach ($list as $r) {
            $id = (int) $r['tickets_id'];
            $t = new Ticket();
            if (!$t->getFromDB($id)) {
                continue;
            }
            $desc = FirstReply::description($t);
            $done = $r['manager'] !== '' && $r['verdict'] !== '';
            $out[] = [
                'id' => (int) $r['id'], 'number' => '#' . ($numbers[$id] ?? $id), 'name' => (string) $t->fields['name'], 'url' => TicketView::url($id),
                'desc' => mb_substr($desc, 0, 700) . (mb_strlen($desc) > 700 ? '…' : ''), 'reply' => (string) $r['reply'], 'manager' => (string) $r['manager'],
                // A opiniao da IA so aparece depois da do gestor
                'verdict' => $done ? FirstReply::VERDICTS[$r['verdict']] : '', 'reason' => $done ? (string) (json_decode((string) $r['data'], true)['reason'] ?? '') : '',
                'ok' => $done ? $r['verdict'] === $r['manager'] : null,
            ];
        }
        return $out;
    }
}
