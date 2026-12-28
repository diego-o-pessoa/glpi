<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * Status em lote das listas de Chamados e de Melhorias: muda varios de uma vez
 * pelas mesmas regras da tela do chamado. O texto (motivo do cancelamento ou
 * solucao) vale para todos. Cada lista so mexe nos itens dela.
 */
final class BulkStatus
{
    /** Status que dao para escolher (Concluido e Cancelado pedem um texto so). */
    private const STATUSES = ['backlog', 'running', 'waiting_user', 'waiting_third', 'waiting_approval', 'done', 'cancelled'];

    /** @return array<string, array{0: string, 1: string}> chave => [nome, cor] */
    public static function options(): array
    {
        return array_intersect_key(Statuses::STATUS, array_flip(self::STATUSES));
    }

    /**
     * Situacao para o status em lote: approved (em aberto), pending (espera o
     * gestor), done (finalizado: reabre ao mudar), cancelled (reabre), locked
     * (cancelado sem ter sido aprovado) ou vazio (melhoria recusada).
     *
     * @param string $approval situacao da aprovacao do gestor: approved, pending ou refused
     */
    public static function state(string $approval, bool $cancelled, int $ticketStatus): string
    {
        return match (true) {
            $approval === 'refused'         => '',
            $cancelled                      => $approval === 'approved' ? 'cancelled' : 'locked',
            $approval !== 'approved'        => 'pending',
            $ticketStatus >= Ticket::SOLVED => 'done',
            default                         => 'approved',
        };
    }

    /** O mesmo para chamado: a aprovacao e a que vem antes do atendimento (quando ha). */
    public static function ticketState(string $openApproval, bool $cancelled, int $ticketStatus): string
    {
        return self::state(in_array($openApproval, ['waiting', 'refused'], true) ? 'pending' : 'approved', $cancelled, $ticketStatus);
    }

    /** POST das listas: faz a mudanca e deixa as mensagens para a proxima tela. */
    public static function handlePost(array $post, bool $improvement): void
    {
        $o = $improvement ? 'a' : 'o';
        $status = (string) ($post['status'] ?? '');
        try {
            $res = self::run((array) ($post['ids'] ?? []), $status, (string) ($post['text'] ?? ''), $improvement);
            $n = $res['done'];
            if ($n > 0) {
                $s = $n === 1 ? '' : 's';
                $what = match ($status) {
                    'cancelled' => 'cancelad' . $o . $s,
                    'done'      => 'finalizad' . $o . $s . ', aguardando o aceite de quem pediu',
                    default     => 'com o status ' . Statuses::STATUS[$status][0],
                };
                Session::addMessageAfterRedirect(htmlescape($n . ' ' . ($improvement ? 'melhoria' : 'chamado') . $s . ' ' . $what . '.'));
            }
            if ($res['skipped'] !== []) {
                Session::addMessageAfterRedirect('Ficaram de fora:<br>' . implode('<br>', array_map('htmlescape', $res['skipped'])), false, WARNING);
            }
        } catch (\InvalidArgumentException $e) {
            Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        }
    }

    /**
     * @param list<int> $ids
     * @return array{done: int, skipped: list<string>} quantos mudaram e, dos outros, "#numero motivo"
     * @throws \InvalidArgumentException
     */
    private static function run(array $ids, string $status, string $text, bool $improvement): array
    {
        $o = $improvement ? 'a' : 'o';
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $text = trim(strip_tags($text));
        if ($ids === []) {
            throw new \InvalidArgumentException($improvement ? 'Nenhuma melhoria selecionada.' : 'Nenhum chamado selecionado.');
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Escolha o novo status.');
        }
        if ($status === 'cancelled' && mb_strlen($text) < 3) {
            throw new \InvalidArgumentException('Informe o motivo do cancelamento.');
        }
        if ($status === 'done' && $text === '') {
            throw new \InvalidArgumentException('Descreva o que foi feito para finalizar.');
        }
        $action = match ($status) {
            'cancelled' => ['ticket_action' => $improvement ? 'improvement_cancel' : 'cancel', 'cancel_reason' => $text],
            'done'      => ['ticket_action' => 'solve', 'solution' => '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</p>'],
            default     => ['ticket_action' => 'status', 'status' => $status],
        };
        // Cada mudanca grava historico, SLA e avisos: muitas de uma vez passam do tempo padrao
        @set_time_limit(0);
        $approvals = $improvement ? [] : OpenApproval::states($ids);
        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $number = '#' . TicketNumbers::of($id);
            try {
                $ticket = new Ticket();
                if (Improvements::isImprovement($id) !== $improvement || !$ticket->getFromDB($id) || (int) $ticket->fields['is_deleted'] === 1 || !$ticket->canUpdateItem()) {
                    throw new \InvalidArgumentException('sem permissão para alterar');
                }
                $cancelled = Statuses::isCancelled($id);
                $now = (int) $ticket->fields['status'];
                $st = $improvement
                    ? self::state((string) Improvements::row($id)['status'], $cancelled, $now)
                    : self::ticketState($approvals[$id] ?? '', $cancelled, $now);
                $why = match (true) {
                    $st === ''                                                              => 'já foi reprovada',
                    $status === 'cancelled' && in_array($st, ['cancelled', 'locked'], true) => 'já está cancelad' . $o,
                    $status === 'done' && $st === 'done'                                    => 'já foi finalizad' . $o,
                    $status !== 'cancelled' && $st === 'locked'                             => 'foi cancelad' . $o . ' antes de o gestor aprovar',
                    $status !== 'cancelled' && $st === 'pending'                            => 'ainda espera a aprovação do gestor',
                    default                                                                 => '',
                };
                if ($why !== '') {
                    throw new \InvalidArgumentException($why);
                }
                if ($status === 'cancelled' && $now >= Ticket::SOLVED) {
                    // Ja finalizado: so passa a contar como cancelado, com o motivo
                    if ($improvement) {
                        Improvements::cancel($id, (int) Session::getLoginUserID(), $text, true);
                    } else {
                        TicketView::cancelTicket($ticket, $text, true);
                    }
                } else {
                    if ($status !== 'cancelled' && in_array($st, ['done', 'cancelled'], true)) {
                        self::reopen($ticket);
                    }
                    TicketView::handle($ticket, $action);
                }
                $done++;
            } catch (\InvalidArgumentException $e) {
                $skipped[] = $number . ' ' . rtrim($e->getMessage(), '.');
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Falha no status em lote do chamado ' . $id . ': ' . $e->getMessage() . "\n");
                $skipped[] = $number . ' não foi possível alterar';
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /** Finalizado ou cancelado volta a ficar aberto, sem aviso (o novo status vem em seguida). */
    private static function reopen(Ticket $ticket): void
    {
        global $DB;
        $id = (int) $ticket->getID();
        $ticket->update(['id' => $id, 'status' => Ticket::ASSIGNED, '_disablenotif' => true]);
        $ticket->getFromDB($id);
        if ((int) $ticket->fields['status'] >= Ticket::SOLVED || !empty($ticket->fields['solvedate']) || !empty($ticket->fields['closedate'])) {
            // Perfil sem a passagem Fechado > Em atendimento: grava direto
            $DB->update('glpi_tickets', ['status' => Ticket::ASSIGNED, 'solvedate' => null, 'closedate' => null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
            $ticket->getFromDB($id);
        }
        Statuses::clearCancelled($id);
    }
}
