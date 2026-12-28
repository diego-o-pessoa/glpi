<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Log;
use Session;
use Ticket;

/**
 * Log de alteracoes da melhoria (aba propria na tela da melhoria):
 * junta o historico nativo do chamado (status, prioridade, categoria,
 * pessoas, titulo...) com os campos da melhoria que ficam no plugin
 * (horas, ferramenta, modulo, previsao, situacao da aprovacao...),
 * gravados em glpi_plugin_ativacentral_improvementlog a cada mudanca.
 */
final class ImprovementLog
{
    public const TABLE = 'glpi_plugin_ativacentral_improvementlog';

    /** Campos da melhoria que entram no log: coluna => nome. */
    private const FIELDS = [
        'status'      => 'Aprovação',
        'approver_id' => 'Aprovador',
        'hours'       => 'Horas estimadas',
        'priority'    => 'Prioridade (melhoria)',
        'tool'        => 'Ferramenta',
        'module'      => 'Módulo',
        'it_due_date' => 'Previsão T.I.',
        'comment'     => 'Comentário da aprovação',
        'number'      => 'Número da melhoria',
    ];

    private const STATUS = ['pending' => 'Aguardando aprovação', 'approved' => 'Aprovada', 'refused' => 'Reprovada', 'converted' => 'Virou chamado', '' => '—'];

    /** Compara a linha antiga com o que vai ser gravado e registra o que mudou. */
    public static function diff(int $ticketId, array $old, array $new): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        $isNew = (int) ($old['id'] ?? 0) <= 0;
        $user = (int) Session::getLoginUserID();
        $now = date('Y-m-d H:i:s');
        foreach (self::FIELDS as $col => $label) {
            if (!array_key_exists($col, $new)) {
                continue;
            }
            $a = self::show($col, $old[$col] ?? null);
            $b = self::show($col, $new[$col]);
            if ($a === $b || ($isNew && $b === '—')) {
                continue;
            }
            $DB->insert(self::TABLE, [
                'tickets_id' => $ticketId,
                'users_id'   => $user,
                'field'      => $label,
                'old_value'  => mb_substr($isNew ? '—' : $a, 0, 255),
                'new_value'  => mb_substr($b, 0, 255),
                'date'       => $now,
            ]);
        }
    }

    /** Registra uma mudanca avulsa (ex.: numero do chamado). */
    public static function add(int $ticketId, string $field, string $old, string $new): void
    {
        global $DB;
        if (self::ensureTable()) {
            $DB->insert(self::TABLE, ['tickets_id' => $ticketId, 'users_id' => (int) Session::getLoginUserID(), 'field' => $field,
                'old_value' => $old, 'new_value' => $new, 'date' => date('Y-m-d H:i:s')]);
        }
    }

    /** Valor como aparece na tela. */
    private static function show(string $col, mixed $v): string
    {
        if ($v === null || $v === '' || ($col !== 'number' && $col !== 'priority' && (string) $v === '0')) {
            return $col === 'status' ? self::STATUS[''] : '—';
        }
        return match ($col) {
            'status'      => self::STATUS[(string) $v] ?? (string) $v,
            'approver_id' => TaskApproval::userName((int) $v),
            'hours'       => rtrim(rtrim(number_format((float) $v, 1, ',', ''), '0'), ',') . ' h',
            'priority'    => (string) (Ticket::getPriorityName((int) $v) ?: $v),
            'it_due_date' => date('d/m/Y', strtotime((string) $v)),
            'comment'     => mb_strlen(trim((string) $v)) > 120 ? mb_substr(trim((string) $v), 0, 117) . '…' : trim((string) $v),
            default       => (string) $v,
        };
    }

    /**
     * Tudo que mudou na melhoria, do mais novo para o mais antigo.
     *
     * @return list<array{date: string, date_txt: string, user: string, field: string, change: string, old: string, new: string, source: string}>
     */
    public static function entries(Ticket $ticket): array
    {
        global $DB;
        $out = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => (int) $ticket->getID()]]) as $r) {
                $isNumber = $r['field'] === TicketNumbers::LOG_FIELD;
                $out[] = [
                    'date'   => (string) $r['date'],
                    'user'   => (int) $r['users_id'] > 0 ? TaskApproval::userName((int) $r['users_id']) : 'Sistema',
                    'field'  => (string) $r['field'],
                    'change' => $isNumber ? 'Mudou de ' . $r['old_value'] . ' para ' . $r['new_value'] . ', na ordem da data de abertura' : '',
                    'old'    => self::STATUS[(string) $r['old_value']] ?? (string) $r['old_value'],
                    'new'    => self::STATUS[(string) $r['new_value']] ?? (string) $r['new_value'],
                    'source' => $isNumber ? 'event' : 'imp',
                ];
            }
        }
        try {
            foreach (Log::getHistoryData($ticket) as $h) {
                if (empty($h['display_history'])) {
                    continue;
                }
                $out[] = [
                    'date'   => (string) $h['date_mod'],
                    'user'   => self::cleanUser((string) $h['user_name']),
                    'field'  => ($fld = trim(strip_tags(html_entity_decode((string) $h['field'])))) !== '' ? $fld
                        : (preg_match('/aprova/iu', (string) $h['change']) ? 'Aprovação' : 'Chamado'),
                    'change' => self::cleanUser2(strip_tags(html_entity_decode((string) $h['change']))),
                    'old'    => '',
                    'new'    => '',
                    'source' => 'glpi',
                ];
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Log da melhoria: ' . $e->getMessage() . "\n");
        }
        // Eventos do atendimento (status, quem assumiu, tipo) e aprovacoes do chamado
        $id = (int) $ticket->getID();
        try {
            foreach (Statuses::events($id) as $e) {
                $text = trim((string) $e['text']);
                if ($text === '' || str_starts_with($text, 'Status removido')) {
                    continue;
                }
                // "... por Fulano": quem fez ja esta na coluna Quem
                $text = (string) preg_replace('/\s+por\s+[^;]+$/u', '', $text);
                $field = 'Atendimento';
                if (preg_match('/^Status definido como "(.+)"$/u', $text, $m)) {
                    [$field, $text] = ['Status', 'Status definido como ' . $m[1]];
                } elseif (preg_match('/(?:está atendendo o chamado|é o responsável pelo chamado)$/u', $text)) {
                    $field = 'Responsável';
                } elseif (str_starts_with($text, 'Tipo alterado')) {
                    $field = 'Tipo';
                } elseif (preg_match('/aprova|recusa|rejeita/iu', $text)) {
                    $field = 'Aprovação';
                }
                $out[] = ['date' => (string) $e['date'], 'user' => (int) $e['users_id'] > 0 ? TaskApproval::userName((int) $e['users_id']) : 'Sistema',
                    'field' => $field, 'change' => $text, 'old' => '', 'new' => '', 'source' => 'event'];
            }
            foreach ($DB->request(['FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $id]]) as $r) {
                $target = (int) ($r['items_id_target'] ?: $r['users_id_validate']);
                $who = $r['itemtype_target'] === 'Group' ? (string) \Dropdown::getDropdownName('glpi_groups', $target) : TaskApproval::userName($target);
                $ask = trim(strip_tags((string) $r['comment_submission']));
                $out[] = ['date' => (string) $r['submission_date'], 'user' => (int) $r['users_id'] > 0 ? TaskApproval::userName((int) $r['users_id']) : 'Sistema',
                    'field' => 'Aprovação', 'change' => 'Pediu aprovação a ' . $who . ($ask !== '' ? ': ' . $ask : ''), 'old' => '', 'new' => '', 'source' => 'event'];
                if ((int) $r['status'] !== \CommonITILValidation::WAITING && $r['validation_date']) {
                    $ans = trim(strip_tags((string) $r['comment_validation']));
                    $out[] = ['date' => (string) $r['validation_date'], 'user' => $who,
                        'field' => 'Aprovação', 'change' => ((int) $r['status'] === \CommonITILValidation::ACCEPTED ? 'Aprovou' : 'Recusou') . ($ans !== '' ? ': ' . $ans : ''), 'old' => '', 'new' => '', 'source' => 'event'];
                }
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Log do chamado (eventos): ' . $e->getMessage() . "\n");
        }
        // Melhoria importada da planilha: o que foi gravado na importacao aparece
        // como feito pelo responsavel (senao o solicitante), nao por quem importou.
        if (str_contains((string) $ticket->fields['content'], 'Importado da planilha')) {
            $importer = (int) $ticket->fields['users_id_recipient'];
            $importerName = $importer > 0 ? TaskApproval::userName($importer) : '';
            $limit = strtotime((string) ($ticket->fields['date_creation'] ?: $ticket->fields['date'])) + 600;
            $owner = 0;
            foreach ([\CommonITILActor::ASSIGN, \CommonITILActor::REQUESTER] as $type) {
                foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => (int) $ticket->getID(), 'type' => $type], 'ORDER' => 'id', 'LIMIT' => 1]) as $r) {
                    $owner = (int) $r['users_id'];
                }
                if ($owner > 0) {
                    break;
                }
            }
            if ($importerName !== '' && $owner > 0 && $owner !== $importer) {
                $ownerName = TaskApproval::userName($owner);
                foreach ($out as &$o) {
                    if ($o['date'] !== '' && strtotime($o['date']) <= $limit && self::cleanUser($o['user']) === self::cleanUser($importerName)) {
                        $o['user'] = $ownerName;
                    }
                }
                unset($o);
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
        foreach ($out as &$o) {
            $o['date_txt'] = $o['date'] !== '' ? date('d/m/Y H:i', strtotime($o['date'])) : '';
        }
        unset($o);
        return $out;
    }

    /** Tira o " - Ativa Locacao" dos nomes no meio do texto do historico. */
    private static function cleanUser2(string $text): string
    {
        return trim((string) preg_replace('/\s*-\s*Ativa Loca[cç][aã]o(\s*\(\d+\))?/iu', '', $text));
    }

    /** "Fulano - Ativa Locacao (12)" -> "Fulano". */
    private static function cleanUser(string $name): string
    {
        $name = trim((string) preg_replace('/\s*\(\d+\)\s*$/', '', $name));
        $name = trim((string) preg_replace('/\s*-\s*Ativa.*$/iu', '', $name));
        return $name !== '' ? $name : 'Sistema';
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
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `tickets_id` int unsigned NOT NULL,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `field` varchar(100) NOT NULL DEFAULT '',
                    `old_value` varchar(255) NOT NULL DEFAULT '',
                    `new_value` varchar(255) NOT NULL DEFAULT '',
                    `date` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `tickets_id` (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            }
            $ok = true;
        } catch (\Throwable $e) {
            $ok = false;
        }
        return $ok;
    }
}
