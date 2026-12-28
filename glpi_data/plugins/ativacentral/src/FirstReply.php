<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonDBTM;
use Session;
use Ticket;
use Toolbox;

/**
 * Validacao da 1a resposta do chamado: a primeira resposta so vale no SLA se for
 * coerente. A Janet IA (plugin janetia, ReplyCheck) avalia antes do envio e
 * orienta o tecnico, sem travar; o gestor do T.I. confirma os casos reprovados.
 *
 * So a decisao do gestor muda alguma coisa, e o SLA do GLPI (time_to_own e
 * first_reply_at) nunca e alterado: o SLA ajustado e o original menos os
 * "Nao vale" gravados aqui, e quem le e o painel de desempenho (meta 2).
 *
 * TABLE = uma linha por 1a resposta enviada (vale a mais nova do chamado);
 * CHECK_TABLE = cada consulta a IA (rascunhos, limite por resposta e gasto);
 * LOG_TABLE = todas as decisoes do gestor.
 */
final class FirstReply
{
    public const TABLE = 'glpi_plugin_ativacentral_firstreplies';
    public const CHECK_TABLE = 'glpi_plugin_ativacentral_firstreplychecks';
    public const LOG_TABLE = 'glpi_plugin_ativacentral_firstreplylogs';

    /** Avaliacoes por resposta. */
    public const MAX_CHECKS = 3;

    /** Criterios: [pergunta curta, o que dizer ao tecnico quando falta]. O 5 so orienta. */
    public const CRITERIA = [
        1 => ['Cita o problema do usuário', 'citar o problema que o usuário relatou'],
        2 => ['Diz a próxima ação', 'dizer o que você vai fazer agora'],
        3 => ['Diz quando haverá retorno', 'dizer quando você dará retorno'],
        4 => ['Pergunta o que falta saber', 'perguntar exatamente o que você precisa saber'],
        5 => ['É clara e cordial', ''],
    ];

    public const VERDICTS = ['valid' => 'Válida', 'invalid' => 'Inválida', 'review' => 'Revisar'];

    // ------------------------------------------------------------------
    // Antes do envio
    // ------------------------------------------------------------------

    /** 'ai' = avalia, 'notice' = so o aviso fixo, 'off' = desligado (aba 1a resposta da Janet IA). */
    public static function mode(): string
    {
        try {
            if (class_exists(\GlpiPlugin\Janetia\ReplyCheck::class) && (new \Plugin())->isActivated('janetia')) {
                return \GlpiPlugin\Janetia\JanetConfig::replyMode();
            }
        } catch (\Throwable) {
        }
        return 'off';
    }

    /** A proxima resposta publica deste chamado e a 1a? (chamado com SLA, aberto, ainda sem resposta) */
    public static function pending(Ticket $ticket): bool
    {
        global $DB;
        $id = (int) $ticket->getID();
        if ($id <= 0 || !empty($ticket->fields['is_deleted']) || (int) $ticket->fields['status'] >= Ticket::SOLVED || !Sla::ensureTables() || Improvements::isImprovement($id)) {
            return false;
        }
        $s = $DB->request(['SELECT' => 'first_reply_at', 'FROM' => Sla::STATE_TABLE, 'WHERE' => ['tickets_id' => $id]])->current();
        return $s && empty($s['first_reply_at']) && !empty($ticket->fields['time_to_own']);
    }

    /** Aviso e avaliacao na caixa de resposta de quem esta logado ('' = nao mostra). */
    public static function composer(Ticket $ticket): string
    {
        $mode = self::mode();
        if ($mode === 'off' || !self::pending($ticket)) {
            return '';
        }
        // Quem so abriu o chamado nao esta dando a 1a resposta
        $types = self::roles((int) $ticket->getID(), (int) Session::getLoginUserID());
        return in_array(1, $types, true) && !in_array(2, $types, true) ? '' : $mode;
    }

    /** @return list<int> 1 = solicitante, 2 = responsavel, 3 = visualizador */
    private static function roles(int $ticketId, int $userId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => 'type', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'users_id' => $userId]]) as $r) {
            $out[] = (int) $r['type'];
        }
        return $out;
    }

    /**
     * Avalia o rascunho antes do envio. Nunca impede: 'send' = pode enviar,
     * 'warn' = mostrar o que faltou.
     *
     * @return array{state: string, title?: string, improve?: string, last?: bool}
     */
    public static function check(Ticket $ticket, string $html, bool $files): array
    {
        global $DB;
        try {
            if (self::composer($ticket) !== 'ai' || !self::ensureTables()) {
                return ['state' => 'send'];
            }
            $id = (int) $ticket->getID();
            // Prazo no ultimo minuto: conferir faria a resposta sair atrasada (a IA avalia depois do envio)
            $left = strtotime((string) $ticket->fields['time_to_own']) - time();
            if ($left >= 0 && $left < 60) {
                return ['state' => 'send'];
            }
            $text = self::text($html);
            $hash = self::hash($text);
            $old = self::drafts($id);
            $row = null;
            foreach ($old as $c) {
                if ($c['hash'] === $hash && $c['verdict'] !== '') {
                    $row = $c;
                }
            }
            if ($row === null) {
                if (count($old) >= self::MAX_CHECKS) {
                    return ['state' => 'send'];
                }
                $r = \GlpiPlugin\Janetia\ReplyCheck::evaluate(self::description($ticket), $text, $files || self::hasImage($html));
                $row = self::storeCheck($id, 'draft', $text, $r, (int) Session::getLoginUserID());
                $old[] = $row;
            }
            if ($row['verdict'] !== 'invalid') {
                return ['state' => 'send'];
            }
            $DB->update(self::CHECK_TABLE, ['warned' => 1], ['id' => (int) $row['id']]);
            $d = self::decode($row);
            return [
                'state'   => 'warn',
                'title'   => self::missingText($d['criteria']) . ' Quer ajustar?',
                'improve' => $d['improve'],
                'last'    => count($old) >= self::MAX_CHECKS,
            ];
        } catch (\Throwable $e) {
            // IA fora do ar nunca segura a resposta
            self::log('conferir #' . $ticket->getID(), $e);
            return ['state' => 'send'];
        }
    }

    /**
     * Ativa Atendimento antigo (antes da 1.11.18) nao pergunta antes de enviar: o
     * servidor segura uma vez e diz o que faltou; o mesmo texto de novo passa.
     * '' = pode enviar.
     */
    public static function hold(Ticket $ticket, string $html, bool $files): string
    {
        try {
            if (self::composer($ticket) !== 'ai' || !self::ensureTables()) {
                return '';
            }
            $hash = self::hash(self::text($html));
            foreach (self::drafts((int) $ticket->getID()) as $c) {
                if ($c['hash'] === $hash && (int) $c['warned'] === 1) {
                    return '';
                }
            }
        } catch (\Throwable $e) {
            self::log('segurar #' . $ticket->getID(), $e);
            return '';
        }
        $r = self::check($ticket, $html, $files);
        return $r['state'] !== 'warn' ? '' : 'Ainda não enviada. ' . str_replace(' Quer ajustar?', '', (string) $r['title']) . ' Ajuste ou envie de novo para mandar assim mesmo.';
    }

    /** A regra ficou mais tolerante: refaz a conta do que ja foi avaliado, sem nova consulta e sem mexer no que o gestor decidiu. */
    private static function relaxOnce(): void
    {
        global $DB;
        if (!class_exists(\GlpiPlugin\Janetia\ReplyCheck::class) || (\Config::getConfigurationValues('plugin:ativacentral', ['reply_rule'])['reply_rule'] ?? '') === '2') {
            return;
        }
        foreach ([self::TABLE => ['decision' => ''], self::CHECK_TABLE => []] as $table => $where) {
            foreach ($DB->request(['SELECT' => ['id', 'verdict', 'data'], 'FROM' => $table, 'WHERE' => ['verdict' => ['invalid', 'review']] + $where]) as $r) {
                $c = self::decode($r)['criteria'];
                if ($c !== [] && \GlpiPlugin\Janetia\ReplyCheck::verdict($c, '') === 'valid') {
                    $DB->update($table, ['verdict' => 'valid'], ['id' => (int) $r['id']]);
                }
            }
        }
        // O teste dos 30 guarda so o resultado da regra antiga: avaliar de novo
        if ($DB->tableExists('glpi_plugin_janetia_replytests')) {
            $DB->update('glpi_plugin_janetia_replytests', ['verdict' => '', 'data' => null], ['id' => ['>', 0]]);
        }
        \Config::setConfigurationValues('plugin:ativacentral', ['reply_rule' => '2']);
    }

    /** "Faltou dizer quando você dará retorno." @param array<int, string> $criteria */
    public static function missingText(array $criteria): string
    {
        $m = [];
        foreach ([1, 2, 3, 4] as $n) {
            if (($criteria[$n] ?? '') === 'nao') {
                $m[] = self::CRITERIA[$n][1];
            }
        }
        if ($m === []) {
            return 'A resposta está genérica.';
        }
        $last = array_pop($m);
        return 'Faltou ' . ($m !== [] ? implode(', ', $m) . ' e ' : '') . $last . '.';
    }

    // ------------------------------------------------------------------
    // No envio
    // ------------------------------------------------------------------

    /**
     * 1a resposta gravada (Sla::onReply): guarda o texto original e a avaliacao da
     * versao enviada. Sem conferencia antes (programa antigo, prazo no fim), a IA
     * avalia em segundo plano; sem IA ou sem limite, fica "revisar".
     */
    public static function onSent(CommonDBTM $item, string $repliedAt): void
    {
        global $DB;
        try {
            $mode = self::mode();
            $id = (int) ($item->fields['items_id'] ?? 0);
            $author = (int) ($item->fields['users_id'] ?? 0);
            if ($mode !== 'ai' || !empty($item->input['_disablenotif']) || !self::ensureTables() || Statuses::isCancelled($id)
                || $author === (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0)) {
                return;
            }
            $ticket = new Ticket();
            if (!$ticket->getFromDB($id) || empty($ticket->fields['time_to_own'])) {
                return;
            }
            $html = (string) $item->fields['content'];
            $text = self::text($html);
            $hash = self::hash($text);
            $drafts = self::drafts($id);
            $match = null;
            $warned = $sameWarned = false;
            foreach ($drafts as $c) {
                $warned = $warned || (int) $c['warned'] === 1;
                if ($c['hash'] === $hash) {
                    $match = $c;
                    $sameWarned = (int) $c['warned'] === 1;
                }
            }
            $DB->insert(self::TABLE, [
                'tickets_id'    => $id,
                'users_id'      => $author,
                'itemtype'      => $item::class,
                'items_id'      => (int) $item->getID(),
                'reply'         => $html,
                'replied_at'    => $repliedAt,
                'warned'        => $warned ? 1 : 0,
                'outcome'       => !$warned ? '' : ($sameWarned ? 'sent' : 'fixed'),
                'verdict'       => 'review',
                'data'          => json_encode(['reason' => 'A IA ainda está avaliando esta resposta.'], JSON_UNESCAPED_UNICODE),
                'date_creation' => date('Y-m-d H:i:s'),
            ]);
            $rowId = (int) $DB->insertId();
            if ($drafts !== []) {
                $DB->update(self::CHECK_TABLE, ['firstreplies_id' => $rowId], ['id' => array_column($drafts, 'id')]);
            }
            if ($match !== null) {
                self::apply($rowId, ['verdict' => $match['verdict'] ?: 'review'] + self::decode($match));
            } elseif (count($drafts) >= self::MAX_CHECKS) {
                self::apply($rowId, ['verdict' => 'review', 'reason' => 'Resposta mudada depois das ' . self::MAX_CHECKS . ' conferências permitidas.']);
            } else {
                $why = \GlpiPlugin\Janetia\ReplyCheck::launch($rowId, self::description($ticket), $text, self::hasImage($html) || self::hasDocs($item));
                if ($why !== '') {
                    self::apply($rowId, ['verdict' => 'review', 'reason' => $why]);
                }
            }
        } catch (\Throwable $e) {
            self::log('envio', $e);
        }
    }

    /** Resultado da avaliacao feita em segundo plano (bin/learn.php). @param array<string, mixed> $r */
    public static function onEvaluated(int $rowId, array $r): void
    {
        global $DB;
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $rowId]])->current();
        if (!$row) {
            return;
        }
        $check = self::storeCheck((int) $row['tickets_id'], 'sent', self::text((string) $row['reply']), $r, (int) $row['users_id'], $rowId);
        self::apply($rowId, ['verdict' => $check['verdict'] ?: 'review'] + self::decode($check));
    }

    /** @param array<string, mixed> $d */
    private static function apply(int $rowId, array $d): void
    {
        global $DB;
        $DB->update(self::TABLE, [
            'verdict' => isset(self::VERDICTS[$d['verdict'] ?? '']) ? $d['verdict'] : 'review',
            'data'    => json_encode(array_intersect_key($d, ['criteria' => 1, 'excerpt' => 1, 'reason' => 1, 'improve' => 1, 'model' => 1]), JSON_UNESCAPED_UNICODE),
        ], ['id' => $rowId]);
    }

    /** Guarda a consulta (texto, resultado e custo). @param array<string, mixed> $r @return array<string, mixed> linha gravada */
    private static function storeCheck(int $ticketId, string $kind, string $text, array $r, int $userId, int $rowId = 0): array
    {
        global $DB;
        $row = [
            'tickets_id'      => $ticketId,
            'firstreplies_id' => $rowId,
            'users_id'        => $userId,
            'kind'            => $kind,
            'hash'            => self::hash($text),
            'reply'           => $text,
            'verdict'         => (string) $r['verdict'],
            'data'            => (string) json_encode(array_intersect_key($r, ['criteria' => 1, 'excerpt' => 1, 'reason' => 1, 'improve' => 1, 'model' => 1]), JSON_UNESCAPED_UNICODE),
            'cost'            => sprintf('%.6F', (float) ($r['cost'] ?? 0)),
            'warned'          => 0,
            'date_creation'   => date('Y-m-d H:i:s'),
        ];
        $DB->insert(self::CHECK_TABLE, $row);
        $row['id'] = (int) $DB->insertId();
        \GlpiPlugin\Janetia\ReplyCheck::alert();
        return $row;
    }

    /** Conferencias do rascunho que ainda nao foi enviado. @return list<array<string, mixed>> */
    private static function drafts(int $ticketId): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::CHECK_TABLE, 'WHERE' => ['tickets_id' => $ticketId, 'firstreplies_id' => 0, 'kind' => 'draft'], 'ORDER' => 'id']), false);
    }

    /** Teste dos 30 chamados: a consulta entra no gasto do mes. @param array<string, mixed> $r */
    public static function countTest(int $ticketId, string $text, array $r): void
    {
        if (self::ensureTables()) {
            self::storeCheck($ticketId, 'test', $text, $r, (int) Session::getLoginUserID());
        }
    }

    /** Gasto do mes em US$ e quantas avaliacoes. @return array{cost: float, n: int} */
    public static function spentMonth(): array
    {
        global $DB;
        if (!self::ensureTables()) {
            return ['cost' => 0.0, 'n' => 0];
        }
        $r = $DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`cost`), 0) AS c'), new \Glpi\DBAL\QueryExpression('COUNT(*) AS n')],
            'FROM' => self::CHECK_TABLE, 'WHERE' => ['date_creation' => ['>=', date('Y-m-01 00:00:00')]]])->current();
        return ['cost' => (float) ($r['c'] ?? 0), 'n' => (int) ($r['n'] ?? 0)];
    }

    // ------------------------------------------------------------------
    // Decisao do gestor
    // ------------------------------------------------------------------

    /**
     * Vale / Nao vale. So o gestor do T.I., so resposta enviada no prazo; motivo
     * obrigatorio sempre que o SLA muda. Cada decisao fica no historico.
     */
    public static function decide(int $ticketId, string $decision, string $reason): string
    {
        global $DB;
        if (!ShiftLog::canApprove()) {
            throw new \InvalidArgumentException('Só o gestor do T.I. decide se a primeira resposta vale.');
        }
        $ticket = new Ticket();
        if (!in_array($decision, ['valid', 'invalid'], true) || !self::ensureTables() || !$ticket->getFromDB($ticketId) || Improvements::isImprovement($ticketId)) {
            throw new \InvalidArgumentException('Chamado não encontrado.');
        }
        $sent = self::sent($ticketId);
        if ($sent === null || empty($ticket->fields['time_to_own']) || $sent > (string) $ticket->fields['time_to_own']) {
            throw new \InvalidArgumentException('Só dá para decidir sobre primeira resposta enviada no prazo.');
        }
        $row = self::map([$ticketId], [$ticketId => $sent])[$ticketId] ?? null;
        $before = ($row['decision'] ?? '') === 'invalid' ? 'out' : 'in';
        $after = $decision === 'invalid' ? 'out' : 'in';
        $reason = trim(strip_tags($reason));
        if (($decision === 'invalid' || $before !== $after) && mb_strlen($reason) < 5) {
            throw new \InvalidArgumentException('Escreva o motivo da decisão.');
        }
        $now = date('Y-m-d H:i:s');
        $me = (int) Session::getLoginUserID();
        if ($row === null) {
            // Resposta que a IA nao avaliou (antes da validacao, ou so com o aviso fixo)
            $item = self::item($ticketId, $sent);
            if ($item === null) {
                throw new \InvalidArgumentException('Não achei a primeira resposta deste chamado.');
            }
            $DB->insert(self::TABLE, ['tickets_id' => $ticketId, 'users_id' => (int) $item['users_id'], 'itemtype' => $item['itemtype'], 'items_id' => (int) $item['id'],
                'reply' => (string) $item['content'], 'replied_at' => $sent, 'verdict' => '', 'data' => '{}', 'date_creation' => $now]);
            $row = ['id' => (int) $DB->insertId()];
        }
        $DB->update(self::TABLE, ['decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $me, 'decided_at' => $now, 'sla_before' => 'in', 'sla_after' => $after], ['id' => $row['id']]);
        $DB->insert(self::LOG_TABLE, ['firstreplies_id' => $row['id'], 'tickets_id' => $ticketId, 'decision' => $decision, 'reason' => $reason,
            'sla_before' => $before, 'sla_after' => $after, 'users_id' => $me, 'date' => $now]);
        return $decision === 'invalid' ? 'A primeira resposta não vale: o SLA deste chamado passou para não atingido.' : 'A primeira resposta vale: o SLA deste chamado fica atingido.';
    }

    /** Hora da 1a resposta pelo SLA do GLPI. */
    private static function sent(int $ticketId): ?string
    {
        global $DB;
        Sla::ensureTables();
        $s = $DB->request(['SELECT' => 'first_reply_at', 'FROM' => Sla::STATE_TABLE, 'WHERE' => ['tickets_id' => $ticketId]])->current();
        return !empty($s['first_reply_at']) ? (string) $s['first_reply_at'] : null;
    }

    /** Mensagem que foi a 1a resposta. @return array<string, mixed>|null */
    public static function item(int $ticketId, string $sent): ?array
    {
        global $DB;
        foreach (['ITILFollowup' => ['is_private' => 0], 'ITILSolution' => []] as $type => $extra) {
            $r = $DB->request(['SELECT' => ['id', 'users_id', 'content'], 'FROM' => $type::getTable(), 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticketId, 'date_creation' => $sent] + $extra, 'ORDER' => 'id', 'LIMIT' => 1])->current();
            if ($r) {
                return $r + ['itemtype' => $type];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Leitura
    // ------------------------------------------------------------------

    /**
     * Avaliacao da 1a resposta atual de cada chamado. Resposta de antes de o SLA
     * recomecar (chamado reaberto) nao vale: $sent confere a hora.
     *
     * @param list<int> $ids
     * @param array<int, string> $sent chamado => first_reply_at
     * @return array<int, array<string, mixed>>
     */
    public static function map(array $ids, array $sent): array
    {
        global $DB;
        $out = [];
        if ($ids === [] || !self::ensureTables()) {
            return $out;
        }
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ids], 'ORDER' => 'id']) as $r) {
            $id = (int) $r['tickets_id'];
            if ((string) $r['replied_at'] === ($sent[$id] ?? '')) {
                $out[$id] = $r;
            }
        }
        return $out;
    }

    /** Situacao de uma linha: valid, fixed, todo, yes, no, late (nao precisa de decisao) ou none. */
    public static function state(?array $row, bool $onTime): string
    {
        if ($row === null) {
            return 'none';
        }
        if ($row['decision'] !== '') {
            return $row['decision'] === 'invalid' ? 'no' : 'yes';
        }
        if ($row['verdict'] === 'valid') {
            return (int) $row['warned'] === 1 ? 'fixed' : 'valid';
        }
        return $onTime ? 'todo' : 'late';
    }

    /** Texto da coluna Validacao. */
    public static function label(?array $row, bool $onTime): string
    {
        return match (self::state($row, $onTime)) {
            'none'  => 'Sem avaliação',
            'valid' => 'Válida',
            'fixed' => 'Válida após o aviso',
            'todo'  => 'A decidir',
            'yes'   => 'Vale' . ($row['decision_reason'] !== '' ? ': ' . $row['decision_reason'] : ', decisão do gestor'),
            'no'    => 'Não vale: ' . $row['decision_reason'],
            default => $row['verdict'] === 'invalid' ? 'Inválida (já fora do SLA)' : 'Revisar (já fora do SLA)',
        };
    }

    /** Detalhes para a tela. @return array<string, mixed>|null */
    public static function details(?array $row, bool $onTime): ?array
    {
        global $DB;
        if ($row === null) {
            return null;
        }
        $d = self::decode($row);
        $criteria = [];
        foreach (self::CRITERIA as $n => [$label]) {
            if (isset($d['criteria'][$n])) {
                $criteria[] = ['label' => $label, 'value' => ['sim' => 'Sim', 'nao' => 'Não', 'na' => 'Não se aplica'][$d['criteria'][$n]] ?? '', 'key' => $d['criteria'][$n]];
            }
        }
        $history = [];
        $sla = ['in' => 'atingido', 'out' => 'não atingido'];
        foreach ($DB->request(['FROM' => self::LOG_TABLE, 'WHERE' => ['firstreplies_id' => (int) $row['id']], 'ORDER' => 'id DESC']) as $l) {
            $history[] = [
                'date'     => date('d/m/Y H:i', strtotime((string) $l['date'])),
                'who'      => Performance::name((int) $l['users_id']),
                'decision' => $l['decision'] === 'invalid' ? 'Não vale' : 'Vale',
                'reason'   => (string) $l['reason'],
                'sla'      => $l['sla_before'] === $l['sla_after'] ? 'SLA continua ' . $sla[$l['sla_after']] : 'SLA de ' . $sla[$l['sla_before']] . ' para ' . $sla[$l['sla_after']],
            ];
        }
        return [
            'state'    => self::state($row, $onTime),
            'label'    => self::label($row, $onTime),
            'verdict'  => self::VERDICTS[$row['verdict']] ?? '',
            'reply'    => self::text((string) $row['reply']) ?: '(só anexo ou imagem)',
            'who'      => Performance::name((int) $row['users_id']),
            'date'     => date('d/m/Y H:i', strtotime((string) $row['replied_at'])),
            'criteria' => $criteria,
            'excerpt'  => $d['excerpt'],
            'reason'   => $d['reason'],
            'improve'  => $d['improve'],
            'warning'  => ['' => $row['verdict'] === '' ? '' : 'O aviso não apareceu.', 'fixed' => 'O aviso apareceu e o técnico mudou a resposta.', 'sent' => 'O aviso apareceu e o técnico enviou assim mesmo.'][$row['outcome']] ?? '',
            'decision' => (string) $row['decision'],
            'decision_reason' => (string) $row['decision_reason'],
            'history'  => $history,
        ];
    }

    /** Card da tela do chamado: so o gestor, o responsavel e quem respondeu. @return array<string, mixed>|null */
    public static function card(Ticket $ticket): ?array
    {
        try {
            $id = (int) $ticket->getID();
            if (!self::ensureTables() || countElementsInTable(self::TABLE, ['tickets_id' => $id]) === 0 || ($sent = self::sent($id)) === null) {
                return null;
            }
            $row = self::map([$id], [$id => $sent])[$id] ?? null;
            $me = (int) Session::getLoginUserID();
            $manager = ShiftLog::canApprove();
            if ($row === null || (!$manager && (int) $row['users_id'] !== $me && !in_array(2, self::roles($id, $me), true))) {
                return null;
            }
            $onTime = !empty($ticket->fields['time_to_own']) && $sent <= (string) $ticket->fields['time_to_own'];
            return self::details($row, $onTime) + ['can_decide' => $manager && $onTime && !Statuses::isCancelled($id)];
        } catch (\Throwable $e) {
            self::log('card #' . $ticket->getID(), $e);
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Apoio
    // ------------------------------------------------------------------

    /** Descricao do usuario em texto. */
    public static function description(Ticket $ticket): string
    {
        return self::text((string) $ticket->fields['content']);
    }

    public static function text(string $html): string
    {
        return DeskApi::text((string) preg_replace('/<!--.*?-->/s', '', $html));
    }

    /** O mesmo texto da tela e do banco, sem espacos, pontuacao e formatacao. */
    private static function hash(string $text): string
    {
        return sha1(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text)) . (preg_match('/[\p{L}\p{N}]/u', $text) ? '' : trim($text)));
    }

    private static function hasImage(string $html): bool
    {
        return stripos($html, '<img') !== false;
    }

    private static function hasDocs(CommonDBTM $item): bool
    {
        return !empty($item->input['_filename']) || countElementsInTable('glpi_documents_items', ['itemtype' => $item::class, 'items_id' => (int) $item->getID()]) > 0;
    }

    /** @return array{criteria: array<int, string>, excerpt: string, reason: string, improve: string, model: string} */
    private static function decode(array $row): array
    {
        $d = json_decode((string) ($row['data'] ?? ''), true) ?: [];
        $c = [];
        foreach ((array) ($d['criteria'] ?? []) as $n => $v) {
            $c[(int) $n] = (string) $v;
        }
        return ['criteria' => $c, 'excerpt' => (string) ($d['excerpt'] ?? ''), 'reason' => (string) ($d['reason'] ?? ''), 'improve' => (string) ($d['improve'] ?? ''), 'model' => (string) ($d['model'] ?? '')];
    }

    private static function log(string $what, \Throwable $e): void
    {
        Toolbox::logInFile('ativacentral', '1a resposta (' . $what . '): ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    }

    public static function ensureTables(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $tail = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `tickets_id` int unsigned NOT NULL,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `itemtype` varchar(50) NOT NULL DEFAULT '',
                    `items_id` int unsigned NOT NULL DEFAULT 0,
                    `reply` mediumtext,
                    `replied_at` timestamp NULL DEFAULT NULL,
                    `verdict` varchar(10) NOT NULL DEFAULT '',
                    `data` text,
                    `warned` tinyint NOT NULL DEFAULT 0,
                    `outcome` varchar(10) NOT NULL DEFAULT '',
                    `decision` varchar(10) NOT NULL DEFAULT '',
                    `decision_reason` text,
                    `decided_by` int unsigned NOT NULL DEFAULT 0,
                    `decided_at` timestamp NULL DEFAULT NULL,
                    `sla_before` varchar(5) NOT NULL DEFAULT '',
                    `sla_after` varchar(5) NOT NULL DEFAULT '',
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), KEY `tickets_id` (`tickets_id`)" . $tail);
            }
            if (!$DB->tableExists(self::CHECK_TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::CHECK_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `tickets_id` int unsigned NOT NULL,
                    `firstreplies_id` int unsigned NOT NULL DEFAULT 0,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `kind` varchar(10) NOT NULL DEFAULT '',
                    `hash` char(40) NOT NULL DEFAULT '',
                    `reply` mediumtext,
                    `verdict` varchar(10) NOT NULL DEFAULT '',
                    `data` text,
                    `cost` decimal(12,6) NOT NULL DEFAULT 0,
                    `warned` tinyint NOT NULL DEFAULT 0,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), KEY `tickets_id` (`tickets_id`, `firstreplies_id`), KEY `date_creation` (`date_creation`)" . $tail);
            }
            if (!$DB->tableExists(self::LOG_TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::LOG_TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `firstreplies_id` int unsigned NOT NULL,
                    `tickets_id` int unsigned NOT NULL,
                    `decision` varchar(10) NOT NULL DEFAULT '',
                    `reason` text,
                    `sla_before` varchar(5) NOT NULL DEFAULT '',
                    `sla_after` varchar(5) NOT NULL DEFAULT '',
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `date` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`), KEY `firstreplies_id` (`firstreplies_id`)" . $tail);
            }
            self::relaxOnce();
            $ok = true;
        } catch (\Throwable $e) {
            self::log('tabelas', $e);
            $ok = false;
        }
        return $ok;
    }
}
