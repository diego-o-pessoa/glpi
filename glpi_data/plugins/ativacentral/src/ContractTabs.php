<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonDBTM;
use Contract;
use Contract_Item;
use ContractCost;
use Dropdown;
use ManualLink;
use Session;
use Ticket;
use Ticket_Contract;
use Toolbox;

/**
 * Abas Custos, Itens, Chamados e Links do contrato no estilo novo
 * (antes eram as abas nativas do GLPI carregadas por ajax). Todos os campos
 * do GLPI continuam: custo (nome, valor, orcamento, datas, comentarios),
 * item (tipo + item), chamado ligado e link manual (nome, url, icone,
 * nova aba, comentarios).
 */
final class ContractTabs
{
    /** Icones dos links: valor gravado no GLPI (ti-*) => nome. */
    public const LINK_ICONS = [
        'ti-world'         => 'Site',
        'ti-link'          => 'Link',
        'ti-headset'       => 'Suporte',
        'ti-lock'          => 'Acesso',
        'ti-cloud'         => 'Nuvem',
        'ti-file-text'     => 'Documento',
        'ti-chart-bar'     => 'Painel',
        'ti-shopping-cart' => 'Loja',
    ];

    public const TABS = ['costs', 'items', 'tickets', 'links'];

    /** @return array<string, mixed> */
    public static function data(Contract $contract, string $tab): array
    {
        return match ($tab) {
            'costs'   => self::costs($contract),
            'items'   => self::items($contract),
            'tickets' => self::tickets($contract),
            'links'   => self::links($contract),
            default   => [],
        };
    }

    /**
     * Acao enviada por uma das abas. Devolve a mensagem de sucesso.
     *
     * @throws \InvalidArgumentException
     */
    public static function action(Contract $contract, array $post): string
    {
        $action = (string) ($post['tab_action'] ?? '');
        return match ($action) {
            'cost_save'     => self::costSave($contract, $post),
            'cost_delete'   => self::costDelete($contract, (int) ($post['cost_id'] ?? 0)),
            'item_link'     => self::itemLink($contract, $post),
            'item_unlink'   => self::itemUnlink($contract, (int) ($post['link_id'] ?? 0)),
            'ticket_link'   => self::ticketLink($contract, (int) preg_replace('/\D/', '', (string) ($post['tickets_id'] ?? ''))),
            'ticket_unlink' => self::ticketUnlink($contract, (int) ($post['link_id'] ?? 0)),
            'link_save'     => self::linkSave($contract, $post),
            'link_delete'   => self::linkDelete($contract, (int) ($post['link_id'] ?? 0)),
            default         => throw new \InvalidArgumentException('Ação inválida.'),
        };
    }

    public static function money(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }

    private static function date(?string $value): string
    {
        $value = substr((string) $value, 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 && $value !== '0000-00-00' ? date('d/m/Y', strtotime($value)) : '';
    }

    private static function postDate(array $post, string $key): ?string
    {
        $value = trim((string) ($post[$key] ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? $value : null;
    }

    /** "6.452,90", "6452.90", "R$ 6452,9" => 6452.9 */
    private static function parseMoney(string $raw): float
    {
        $raw = preg_replace('/[^\d,.\-]/', '', $raw) ?? '';
        if ($raw === '') {
            return 0.0;
        }
        if (str_contains($raw, ',')) {
            $raw = str_replace(['.', ','], ['', '.'], $raw);
        } elseif (substr_count($raw, '.') > 1) {
            $raw = str_replace('.', '', $raw);
        }
        return round((float) $raw, 2);
    }

    // ------------------------------------------------------------------
    // Custos
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function costs(Contract $contract): array
    {
        global $DB;
        $id = (int) $contract->getID();
        $budgets = [];
        $where = ['is_deleted' => 0];
        $entities = getEntitiesRestrictCriteria('glpi_budgets', '', '', true);
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_budgets', 'WHERE' => $entities === [] ? $where : [$where, $entities], 'ORDER' => 'name']) as $b) {
            $budgets[(int) $b['id']] = (string) $b['name'];
        }
        $rows = [];
        $total = 0.0;
        foreach ($DB->request(['FROM' => 'glpi_contractcosts', 'WHERE' => ['contracts_id' => $id], 'ORDER' => ['begin_date', 'id']]) as $r) {
            $cost = (float) $r['cost'];
            $total += $cost;
            $begin = self::date($r['begin_date'] ?? null);
            $end = self::date($r['end_date'] ?? null);
            $budgetId = (int) $r['budgets_id'];
            $rows[] = [
                'id'          => (int) $r['id'],
                'name'        => (string) $r['name'],
                'cost'        => $cost,
                'cost_text'   => self::money($cost),
                'cost_input'  => number_format($cost, 2, ',', '.'),
                'period'      => $begin !== '' ? $begin . ($end !== '' && $end !== $begin ? ' → ' . $end : '') : '',
                'begin_date'  => $begin !== '' ? substr((string) $r['begin_date'], 0, 10) : '',
                'end_date'    => $end !== '' ? substr((string) $r['end_date'], 0, 10) : '',
                'budgets_id'  => $budgetId,
                'budget'      => $budgetId > 0 ? ($budgets[$budgetId] ?? Dropdown::getDropdownName('glpi_budgets', $budgetId)) : '',
                'comment'     => (string) ($r['comment'] ?? ''),
            ];
        }
        $duration = (int) ($contract->fields['duration'] ?? 0);
        return [
            'costs'          => $rows,
            'budgets'        => $budgets,
            'cost_total'     => self::money($total),
            'cost_estimate'  => $duration > 0 && $total > 0 ? self::money($total * $duration) : '',
            'cost_duration'  => $duration,
        ];
    }

    private static function costSave(Contract $contract, array $post): string
    {
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Dê um nome ao custo.');
        }
        $input = [
            'name'       => $name,
            'cost'       => self::parseMoney((string) ($post['cost'] ?? '')),
            'begin_date' => self::postDate($post, 'begin_date') ?? 'NULL',
            'end_date'   => self::postDate($post, 'end_date') ?? 'NULL',
            'budgets_id' => max(0, (int) ($post['budgets_id'] ?? 0)),
            'comment'    => trim((string) ($post['comment'] ?? '')),
        ];
        $cost = new ContractCost();
        $costId = (int) ($post['cost_id'] ?? 0);
        if ($costId > 0) {
            self::ownCost($cost, $contract, $costId);
            if (!$cost->update(['id' => $costId] + $input)) {
                throw new \InvalidArgumentException('Não foi possível salvar o custo.');
            }
            return 'Custo salvo.';
        }
        $ok = $cost->add($input + [
            'contracts_id' => (int) $contract->getID(),
            'entities_id'  => (int) $contract->getEntityID(),
            'is_recursive' => (int) ($contract->fields['is_recursive'] ?? 0),
        ]);
        if (!$ok) {
            throw new \InvalidArgumentException('Não foi possível adicionar o custo.');
        }
        return 'Custo adicionado.';
    }

    private static function costDelete(Contract $contract, int $costId): string
    {
        $cost = new ContractCost();
        self::ownCost($cost, $contract, $costId);
        $cost->delete(['id' => $costId], true);
        return 'Custo excluído.';
    }

    private static function ownCost(ContractCost $cost, Contract $contract, int $costId): void
    {
        if ($costId <= 0 || !$cost->getFromDB($costId) || (int) $cost->fields['contracts_id'] !== (int) $contract->getID()) {
            throw new \InvalidArgumentException('Custo não encontrado neste contrato.');
        }
    }

    // ------------------------------------------------------------------
    // Itens
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function items(Contract $contract): array
    {
        global $DB, $CFG_GLPI;
        $id = (int) $contract->getID();
        $rows = [];
        $used = [];
        foreach ($DB->request(['FROM' => 'glpi_contracts_items', 'WHERE' => ['contracts_id' => $id], 'ORDER' => ['itemtype', 'id']]) as $r) {
            $type = (string) $r['itemtype'];
            $used[$type][] = (int) $r['items_id'];
            $row = [
                'link_id'  => (int) $r['id'],
                'type'     => $type,
                'name'     => 'Item #' . (int) $r['items_id'],
                'url'      => '',
                'icon'     => 'ti ti-package',
                'serial'   => '',
                'inventory' => '',
                'location' => '',
                'state'    => '',
            ];
            if (is_a($type, CommonDBTM::class, true)) {
                $item = new $type();
                $row['type'] = $type::getTypeName(1);
                $icon = (string) $type::getIcon();
                $row['icon'] = $icon !== '' ? $icon : 'ti ti-package';
                if ($item->getFromDB((int) $r['items_id'])) {
                    $row['name'] = (string) $item->getName();
                    $row['url'] = $item->canViewItem() ? (string) $item->getLinkURL() : '';
                    $row['serial'] = (string) ($item->fields['serial'] ?? '');
                    $row['inventory'] = (string) ($item->fields['otherserial'] ?? '');
                    if (!empty($item->fields['locations_id'])) {
                        $row['location'] = (string) Dropdown::getDropdownName('glpi_locations', (int) $item->fields['locations_id']);
                    }
                    if (!empty($item->fields['states_id'])) {
                        $row['state'] = (string) Dropdown::getDropdownName('glpi_states', (int) $item->fields['states_id']);
                    }
                }
            }
            $rows[] = $row;
        }
        $max = (int) ($contract->fields['max_links_allowed'] ?? 0);
        $full = $max > 0 && count($rows) >= $max;
        $picker = '';
        if (!$full && $contract->can($id, UPDATE)) {
            $picker = (string) Dropdown::showSelectItemFromItemtypes([
                'itemtypes'       => $CFG_GLPI['contract_types'],
                'entity_restrict' => $contract->fields['is_recursive'] ? getSonsOf('glpi_entities', (int) $contract->getEntityID()) : (int) $contract->getEntityID(),
                'checkright'      => true,
                'used'            => $used,
                'width'           => '100%',
                'display'         => false,
            ]);
        }
        return [
            'items'        => $rows,
            'items_max'    => $max,
            'items_full'   => $full,
            'item_picker'  => $picker,
        ];
    }

    private static function itemLink(Contract $contract, array $post): string
    {
        global $CFG_GLPI;
        $type = (string) ($post['itemtype'] ?? '');
        $itemId = (int) ($post['items_id'] ?? 0);
        if (!in_array($type, $CFG_GLPI['contract_types'], true) || $itemId <= 0) {
            throw new \InvalidArgumentException('Escolha o tipo e o item.');
        }
        $input = ['contracts_id' => (int) $contract->getID(), 'itemtype' => $type, 'items_id' => $itemId];
        if (countElementsInTable('glpi_contracts_items', $input) > 0) {
            return 'Item já vinculado a este contrato.';
        }
        $link = new Contract_Item();
        if (!$link->can(-1, CREATE, $input)) {
            throw new \InvalidArgumentException('Não foi possível vincular: sem permissão ou o contrato já atingiu o máximo de itens.');
        }
        if (!$link->add($input)) {
            throw new \InvalidArgumentException('Não foi possível vincular o item.');
        }
        return 'Item vinculado ao contrato.';
    }

    private static function itemUnlink(Contract $contract, int $linkId): string
    {
        $link = new Contract_Item();
        if ($linkId <= 0 || !$link->getFromDB($linkId) || (int) $link->fields['contracts_id'] !== (int) $contract->getID()) {
            throw new \InvalidArgumentException('Vínculo não encontrado neste contrato.');
        }
        $link->delete(['id' => $linkId], true);
        return 'Item desvinculado do contrato.';
    }

    // ------------------------------------------------------------------
    // Chamados
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function tickets(Contract $contract): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['glpi_tickets_contracts.id AS link_id', 'glpi_tickets.id', 'glpi_tickets.name', 'glpi_tickets.date', 'glpi_tickets.status'],
            'FROM'       => 'glpi_tickets_contracts',
            'INNER JOIN' => ['glpi_tickets' => ['ON' => ['glpi_tickets_contracts' => 'tickets_id', 'glpi_tickets' => 'id']]],
            'WHERE'      => ['glpi_tickets_contracts.contracts_id' => (int) $contract->getID(), 'glpi_tickets.is_deleted' => 0],
            'ORDER'      => 'glpi_tickets.date DESC',
        ]) as $r) {
            $tid = (int) $r['id'];
            $tech = '';
            $assigned = $DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $tid, 'type' => 2], 'LIMIT' => 1])->current();
            if ($assigned) {
                $tech = UserNames::clean((string) getUserName((int) $assigned['users_id']));
            }
            $status = (int) $r['status'];
            $rows[] = [
                'link_id' => (int) $r['link_id'],
                'imp'     => Improvements::isImprovement($tid),
                'id'      => $tid,
                'number'  => TicketNumbers::of($tid),
                'name'    => (string) $r['name'],
                'date'    => self::date($r['date'] ?? null),
                'tech'    => $tech,
                'status'  => Statuses::STATUS[Statuses::status($status, '', Statuses::isCancelled($tid))][0] ?? '',
                'tone'    => $status >= Ticket::SOLVED ? 'green' : ($status === Ticket::WAITING ? 'orange' : 'blue'),
                'url'     => TicketView::url($tid),
            ];
        }
        return [
            'tickets'         => $rows,
            'new_ticket_url'  => Ticket::canCreate() ? TicketForm::newUrl() . '?contracts_id=' . (int) $contract->getID() : '',
        ];
    }

    private static function ticketLink(Contract $contract, int $number): string
    {
        // O usuario digita o numero do chamado (#1, #2...), nao o ID do GLPI
        $ticketId = TicketNumbers::idOf($number);
        $ticket = new Ticket();
        if ($ticketId <= 0 || !$ticket->getFromDB($ticketId) || !empty($ticket->fields['is_deleted'])) {
            throw new \InvalidArgumentException('Chamado #' . $number . ' não encontrado.');
        }
        if (!$ticket->can($ticketId, READ)) {
            throw new \InvalidArgumentException('Sem acesso ao chamado #' . $number . '.');
        }
        $input = ['tickets_id' => $ticketId, 'contracts_id' => (int) $contract->getID()];
        if (countElementsInTable('glpi_tickets_contracts', $input) > 0) {
            return 'Chamado já ligado a este contrato.';
        }
        if (!(new Ticket_Contract())->add($input)) {
            throw new \InvalidArgumentException('Não foi possível ligar o chamado.');
        }
        return 'Chamado #' . $number . ' ligado ao contrato.';
    }

    private static function ticketUnlink(Contract $contract, int $linkId): string
    {
        $link = new Ticket_Contract();
        if ($linkId <= 0 || !$link->getFromDB($linkId) || (int) $link->fields['contracts_id'] !== (int) $contract->getID()) {
            throw new \InvalidArgumentException('Ligação não encontrada neste contrato.');
        }
        $link->delete(['id' => $linkId], true);
        return 'Ligação com o contrato removida.';
    }

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function links(Contract $contract): array
    {
        $rows = [];
        foreach (ManualLink::getForItem($contract) as $r) {
            $icon = (string) ($r['icon'] ?? '');
            $url = (string) $r['url'];
            $rows[] = [
                'id'          => (int) $r['id'],
                'name'        => (string) $r['name'] !== '' ? (string) $r['name'] : $url,
                'url'         => $url,
                'host'        => (string) (parse_url($url, PHP_URL_HOST) ?: $url),
                'icon'        => str_starts_with($icon, 'ti-') ? $icon : 'ti-link',
                'icon_value'  => $icon,
                'open_window' => (int) ($r['open_window'] ?? 0),
                'comment'     => (string) ($r['comment'] ?? ''),
            ];
        }
        return [
            'links'      => $rows,
            'link_icons' => self::LINK_ICONS,
        ];
    }

    private static function linkSave(Contract $contract, array $post): string
    {
        $url = trim((string) ($post['url'] ?? ''));
        if ($url !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://' . $url;
        }
        if ($url === '' || !Toolbox::isValidWebUrl($url)) {
            throw new \InvalidArgumentException('Informe um endereço (URL) válido.');
        }
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Dê um nome ao link.');
        }
        $icon = (string) ($post['icon'] ?? '');
        $input = [
            'name'        => $name,
            'url'         => $url,
            'open_window' => empty($post['open_window']) ? 0 : 1,
            'icon'        => $icon,
            'comment'     => trim((string) ($post['comment'] ?? '')),
        ];
        $link = new ManualLink();
        $linkId = (int) ($post['link_id'] ?? 0);
        if ($linkId > 0) {
            self::ownLink($link, $contract, $linkId);
            if (!$link->update(['id' => $linkId] + $input)) {
                throw new \InvalidArgumentException('Não foi possível salvar o link.');
            }
            return 'Link salvo.';
        }
        if (!$link->add($input + ['itemtype' => Contract::class, 'items_id' => (int) $contract->getID()])) {
            throw new \InvalidArgumentException('Não foi possível adicionar o link.');
        }
        return 'Link adicionado.';
    }

    private static function linkDelete(Contract $contract, int $linkId): string
    {
        $link = new ManualLink();
        self::ownLink($link, $contract, $linkId);
        $link->delete(['id' => $linkId], true);
        return 'Link excluído.';
    }

    private static function ownLink(ManualLink $link, Contract $contract, int $linkId): void
    {
        if (
            $linkId <= 0 || !$link->getFromDB($linkId)
            || (string) $link->fields['itemtype'] !== Contract::class
            || (int) $link->fields['items_id'] !== (int) $contract->getID()
        ) {
            throw new \InvalidArgumentException('Link não encontrado neste contrato.');
        }
    }
}
