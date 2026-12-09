<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Ticket;

/**
 * Fases do chamado (barra no topo, como a das melhorias), na tela do
 * atendente (TicketView) e no Self-Service (painel/front/ticket.php):
 * Aberto > Atendente > Em analise > [Aprovacao] > status atual > [Entrega] > Concluido.
 *
 * A fase do status e uma so: recebe o nome e a cor do status escolhido
 * (Em execucao, Aguardando usuario/terceiro/aprovacao) e muda a cada troca.
 * Aprovacao so aparece se o chamado teve pedido de aprovacao (logo depois de
 * Aberto quando foi pedida na abertura, OpenApproval); Entrega so
 * depois que o atendente finaliza.
 *
 * Cada fase: ['label', 'state' => done|cur|todo|no, 'sub', 'tone', 'reason'?].
 */
class TicketPhases
{
    /** Cor da barra da fase atual (mesmos tons dos status). */
    private const TONES = [
        'running'          => 'cyan',
        'waiting_user'     => 'orange',
        'waiting_third'    => 'pink',
        'waiting_approval' => 'purple',
    ];

    /** @return list<array<string, string>>|null null = melhoria (tem barra propria) */
    public static function build(int $ticketId, bool $forUser = false): ?array
    {
        global $DB;
        // Aprovacao antes do atendimento: acerta o chamado (ex.: recusado e ainda aberto)
        if ($ticketId > 0 && OpenApproval::has($ticketId)) {
            OpenApproval::sync($ticketId);
        }
        $ticket = new Ticket();
        if ($ticketId <= 0 || !$ticket->getFromDB($ticketId) || Improvements::isImprovement($ticketId)) {
            return null;
        }
        $t = $ticket->fields;
        $st = (int) $t['status'];
        $dm = static fn (string $d): string => $d !== '' ? date('d/m H:i', strtotime($d)) : '';
        $since = static fn (string $d): string => $d !== '' ? 'desde ' . date('d/m H:i', strtotime($d)) : 'agora';

        // Atendente: o primeiro responsavel (ou o grupo, se nao houver pessoa)
        $tech = '';
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 2], 'ORDER' => 'id ASC', 'LIMIT' => 1]) as $r) {
            $tech = TaskApproval::userName((int) $r['users_id']);
        }
        if ($tech === '') {
            foreach ($DB->request(['SELECT' => 'groups_id', 'FROM' => 'glpi_groups_tickets', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 2], 'LIMIT' => 1]) as $r) {
                $tech = (string) \Dropdown::getDropdownName('glpi_groups', (int) $r['groups_id']);
            }
        }

        // Datas pelos eventos: quando alguem assumiu e as trocas de status
        $techDate = '';
        $statusDates = [];
        $lastStatus = '';
        foreach (Statuses::events($ticketId) as $e) {
            $text = (string) $e['text'];
            if ($techDate === '' && preg_match('/(está atendendo o chamado|é o responsável pelo chamado)$/u', $text)) {
                $techDate = (string) $e['date'];
            } elseif (preg_match('/^Status definido como "(.+)"$/u', $text, $m)) {
                $statusDates[] = (string) $e['date'];
                $lastStatus = $m[1];
            }
        }
        $take = (string) ($t['takeintoaccountdate'] ?? '');
        $techDate = $techDate !== '' ? $techDate : $take;
        $statusStart = $statusDates[0] ?? '';
        $statusLast = $statusDates !== [] ? end($statusDates) : '';

        // Status atual (motivo de pendencia decide o tipo de espera)
        $reason = $DB->request(['SELECT' => ['r.name'], 'FROM' => 'glpi_pendingreasons_items AS pi', 'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]], 'WHERE' => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ticketId]])->current();
        $key = Statuses::status($st, (string) ($reason['name'] ?? ''));

        // Aprovacao (TicketValidation): pendentes primeiro, senao a ultima decidida
        $vals = iterator_to_array($DB->request(['FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => 'id ASC']), false);
        $approval = null;
        if ($vals !== []) {
            $name = static function (array $v): string {
                $target = (int) ($v['items_id_target'] ?: $v['users_id_validate']);
                return ($v['itemtype_target'] ?? '') === 'Group' ? (string) \Dropdown::getDropdownName('glpi_groups', $target) : TaskApproval::userName($target);
            };
            $waiting = array_values(array_filter($vals, static fn ($v) => (int) $v['status'] === 2));
            if ($waiting !== []) {
                $who = implode(', ', array_unique(array_filter(array_map($name, $waiting))));
                $approval = ['label' => 'Aprovação', 'state' => 'cur', 'tone' => 'purple', 'sub' => $since((string) $waiting[0]['submission_date']) . ($who !== '' ? ' · com ' . $who : '')];
            } else {
                $v = end($vals);
                $ok = (int) $v['status'] === 3;
                $who = $name($v);
                $approval = ['label' => $ok ? 'Aprovado' : 'Recusado', 'state' => $ok ? 'done' : 'no', 'tone' => '',
                    'sub' => trim($dm((string) $v['validation_date']) . ($who !== '' ? ' · por ' . $who : ''), ' ·'),
                    'reason' => $ok ? '' : trim(strip_tags((string) $v['comment_validation']))];
            }
        }

        // Fase da vez
        $cancelled = $st >= 5 && Statuses::isCancelled($ticketId);
        $cur = match (true) {
            $st >= 6 => 'end',
            $st === 5 => 'delivery',
            ($approval['state'] ?? '') === 'cur' => 'approval',
            $st === 3 || $st === 4 => 'status',
            $tech !== '' => 'analysis',
            default => 'tech',
        };

        // Nome da fase do status: o atual, ou o ultimo usado se ja passou
        $statusLabel = 'Em andamento';
        $statusTone = '';
        if ($st === 3 || $st === 4) {
            $statusLabel = Statuses::STATUS[$key][0];
            $statusTone = self::TONES[$key] ?? '';
            if ($forUser && $key === 'waiting_user') {
                $statusLabel = 'Aguardando você';
            }
            // Aguardando aprovacao com a fase Aprovacao na barra: nao repete o nome
            if ($key === 'waiting_approval' && $approval !== null) {
                $statusLabel = 'Em andamento';
                $statusTone = '';
            }
        } elseif ($st >= 5 && $lastStatus !== '' && !in_array($lastStatus, ['Backlog', 'Concluído', 'Cancelado', 'Aguardando aprovação'], true)) {
            $statusLabel = $lastStatus;
        } elseif ($st >= 5) {
            $statusLabel = 'Em execução';
        }
        $statusSub = match ($key) {
            'waiting_user'  => $forUser ? ' · responda na conversa' : ' · com o usuário',
            'waiting_third' => ' · com terceiro',
            default         => '',
        };

        $hasDelivery = $st === 5 || ($st >= 6 && (string) ($t['solvedate'] ?? '') !== '');
        $req = '';
        if (!$forUser && $st === 5) {
            foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 1], 'LIMIT' => 1]) as $r) {
                $req = TaskApproval::userName((int) $r['users_id']);
            }
        }

        // Aprovacao antes do atendimento (ex.: liberar rotina do Protheus): fase logo depois de Aberto
        $early = $approval !== null && OpenApproval::has($ticketId);
        if ($early && $approval['state'] === 'cur') {
            $approval['label'] = 'Aguardando aprovação';
        }
        // Encerrado/cancelado sem decisao: a aprovacao nao andou (cinza, "nao decidida")
        $undecided = $approval !== null && $approval['state'] === 'cur' && $st >= 5;
        if ($undecided) {
            $approval = ['label' => 'Aprovação', 'state' => 'skip', 'tone' => '', 'sub' => 'não decidida'];
        }

        $steps = [];
        $steps['open'] = ['label' => 'Aberto', 'sub' => $dm((string) $t['date']) ?: '✓'];
        if ($early) {
            $steps['approval'] = $approval + ['fixed' => true, 'cur_sub' => $approval['sub']];
        }
        $steps['tech'] = $tech !== ''
            ? ['label' => 'Atendente', 'sub' => $tech . ($techDate !== '' ? ' · ' . $dm($techDate) : ''), 'cur_sub' => $tech]
            : ['label' => 'Aguardando atendente', 'sub' => '—', 'cur_sub' => $since((string) $t['date']) . ' · na fila do T.I.', 'tone' => 'gray', 'done_label' => 'Atendente'];
        $steps['analysis'] = ['label' => 'Em análise', 'sub' => $dm($statusStart ?: $techDate) ?: '✓', 'cur_sub' => $since($techDate) . ($tech !== '' ? ' · com ' . $tech : '')];
        if ($approval !== null && !$early) {
            $steps['approval'] = $approval + ['fixed' => true, 'cur_sub' => $approval['sub']];
        }
        $steps['status'] = ['label' => $statusLabel, 'sub' => $dm($statusStart) ?: '✓', 'cur_sub' => $since($statusLast) . $statusSub, 'tone' => $statusTone];
        if ($hasDelivery) {
            $steps['delivery'] = $st === 5
                ? ['label' => $forUser ? 'Sua aprovação' : 'Aprovação da entrega', 'cur_sub' => $since((string) $t['solvedate']) . ($forUser ? ' · confira a entrega' : ($req !== '' ? ' · com ' . $req : '')), 'tone' => 'purple', 'sub' => '']
                : ['label' => 'Entrega aprovada', 'sub' => $dm((string) $t['closedate']) ?: '✓'];
        }
        $steps['end'] = ['label' => 'Concluído', 'sub' => $dm((string) ($t['closedate'] ?? '')) ?: '✓'];

        $out = [];
        $passed = true;
        foreach ($steps as $k => $s) {
            if ($cancelled && ($k === 'delivery' || $k === 'end' || !$passed)) {
                continue;
            }
            if (!empty($s['fixed']) && $s['state'] === 'skip') {
                $out[] = ['label' => $s['label'], 'state' => 'todo', 'sub' => $s['sub'], 'tone' => ''];
                // Antes do atendimento: o chamado parou ali, nao passou pelo T.I.
                if ($early) {
                    $passed = false;
                }
                continue;
            }
            if (!empty($s['fixed']) && $s['state'] !== 'cur') {
                // Aprovacao ja decidida: verde ou vermelha, onde estiver
                $out[] = ['label' => $s['label'], 'state' => $s['state'], 'sub' => $s['sub'], 'tone' => '', 'reason' => $s['reason'] ?? ''];
                // Recusada antes do atendimento: o chamado parou ali (cancelado)
                if ($early && $s['state'] === 'no') {
                    $passed = false;
                }
                continue;
            }
            if ($k === $cur && $k !== 'end') {
                $out[] = ['label' => $s['label'], 'state' => 'cur', 'sub' => $s['cur_sub'] ?? $s['sub'], 'tone' => $s['tone'] ?? ''];
                $passed = false;
                continue;
            }
            $out[] = ['label' => $passed ? ($s['done_label'] ?? $s['label']) : $s['label'], 'state' => $passed ? 'done' : 'todo', 'sub' => $passed ? $s['sub'] : '—', 'tone' => ''];
        }
        if ($cancelled) {
            $out[] = ['label' => 'Cancelado', 'state' => 'no', 'sub' => $dm((string) ($t['closedate'] ?? '')) ?: '—', 'tone' => ''];
        }
        return $out;
    }

    /** Motivo da recusa da aprovacao (vai embaixo da barra). */
    public static function refusal(array $phases): string
    {
        foreach ($phases as $p) {
            if ($p['state'] === 'no' && trim((string) ($p['reason'] ?? '')) !== '') {
                return trim((string) $p['reason']);
            }
        }
        return '';
    }
}
