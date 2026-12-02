<?php

/**
 * Status dos chamados como a Ativa usa (Self-Service): 1/2 Backlog,
 * 3 Em execucao, 4 Aguardando usuario/aprovacao/terceiro (motivo de
 * pendencia), 5/6 Concluido ou Cancelado (usuario encerrou).
 */

if (!function_exists('painel_ticket_status')) {
    /**
     * Status do chamado (Backlog, Em execucao, Aguardando usuario/terceiro/
     * aprovacao, Concluido, Cancelado), o mesmo do Super-Admin.
     *
     * @return array{label: string, class: string}
     */
    function painel_ticket_status(int $ticketId, int $status): array
    {
        global $DB;
        $reason = '';
        if ($status === 4) {
            $row = $DB->request([
                'SELECT' => ['r.name'],
                'FROM' => 'glpi_pendingreasons_items AS pi',
                'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
                'WHERE' => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ticketId],
                'LIMIT' => 1,
            ])->current();
            $reason = $row ? (string) $row['name'] : '';
        }
        $St = \GlpiPlugin\Ativacentral\Statuses::class;
        if (!class_exists($St)) {
            return $status >= 5 ? ['label' => 'Concluído', 'class' => 'st-green'] : ['label' => 'Backlog', 'class' => 'st-gray'];
        }
        $key = $St::status($status, $reason, $status >= 5 && $St::isCancelled($ticketId));
        return ['label' => $St::STATUS[$key][0], 'class' => 'st-' . $St::STATUS[$key][1]];
    }
}

if (!function_exists('painel_ticket_kinds')) {
    /** Tipos de chamado da Ativa: chave => [nome, tipo do GLPI]. */
    function painel_ticket_kinds(): array
    {
        return [
            'incident'    => ['Incidente', 1],
            'service'     => ['Serviço', 2],
            'improvement' => ['Melhoria', 2],
            'project'     => ['Projeto', 2],
        ];
    }

    function painel_ticket_kind_save(int $ticketId, string $kind): void
    {
        global $DB;
        if ($ticketId > 0 && isset(painel_ticket_kinds()[$kind]) && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            $DB->updateOrInsert('glpi_plugin_ativacentral_ticketkinds', ['kind' => $kind], ['tickets_id' => $ticketId]);
            // Melhoria: pede a aprovacao do gestor (Ativa Central).
            if (class_exists(\GlpiPlugin\Ativacentral\Improvements::class)) {
                \GlpiPlugin\Ativacentral\Improvements::onKind($ticketId, $kind);
            }
        }
    }

    /** Nome do tipo do chamado (ou Incidente/Requisicao do GLPI, se nao houver). */
    function painel_ticket_kind_label(int $ticketId, int $glpiType): string
    {
        global $DB;
        if ($DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            $row = $DB->request(['SELECT' => 'kind', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['tickets_id' => $ticketId]])->current();
            if ($row && isset(painel_ticket_kinds()[$row['kind']])) {
                return painel_ticket_kinds()[$row['kind']][0];
            }
        }
        return $glpiType === 2 ? 'Requisição' : 'Incidente';
    }
}
