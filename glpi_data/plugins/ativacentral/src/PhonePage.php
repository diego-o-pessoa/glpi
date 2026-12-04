<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Phone;
use Session;

/**
 * Telefonia > tela do celular com abas (como a tela do contrato):
 * Celular, Chip e linha, Usuarios e abas nativas do GLPI.
 */
final class PhonePage
{
    /** Abas: chave => [titulo, icone, aba do GLPI ou null]. */
    public const TABS = [
        'main'      => ['Celular', 'ti-device-mobile', null],
        'chip'      => ['Chip e linha', 'ti-device-sim', null],
        'users'     => ['Usuários', 'ti-users', null],
        'finance'   => ['Compra e garantia', 'ti-receipt', null],
        'documents' => ['Documentos', 'ti-files', 'Document_Item$1'],
        'contracts' => ['Contratos', 'ti-file-certificate', null],
        'tickets'   => ['Chamados', 'ti-ticket', 'Item_Ticket$1'],
    ];

    public static function url(int $id, string $tab = 'main'): string
    {
        return Shell::url('/front/phone.view.php?id=' . $id . ($tab !== 'main' ? '&tab=' . rawurlencode($tab) : ''));
    }

    /** @return array<string, mixed> */
    public static function viewData(Phone $phone, string $tab): array
    {
        global $CFG_GLPI, $DB;

        $id = (int) $phone->getID();
        $list = Telephony::listData('phones');
        $p = null;
        foreach ($list['phones'] as $row) {
            if ($row['id'] === $id) {
                $p = $row;
                break;
            }
        }
        if ($p === null) {
            // Na lixeira ou modelo: mostra o basico
            $p = ['id' => $id, 'title' => (string) $phone->fields['otherserial'] ?: 'Telefone #' . $id, 'chips' => [], 'users_id' => (int) $phone->fields['users_id'],
                'user' => '', 'state' => '', 'location' => '', 'model' => '', 'product' => '', 'imei1' => '', 'alert' => ''] + $phone->fields;
        }
        $chips = $list['chips'];
        $lines = $list['lines'];

        $mine = [];
        $myLines = [];
        foreach ($p['chips'] as $cid) {
            $c = $chips[$cid];
            $mine[] = $c + ['line' => $c['lines_id'] ? $lines[$c['lines_id']] : null];
            if ($c['lines_id']) {
                $myLines[$c['lines_id']] = $lines[$c['lines_id']] + ['chip_id' => $cid, 'chip_short' => $c['short']];
            }
        }
        foreach ($p['lines'] ?? [] as $lid) {
            $myLines[$lid] ??= $lines[$lid] + ['chip_id' => 0, 'chip_short' => ''];
        }
        $firstLine = $myLines !== [] ? reset($myLines) : null;
        $manufacturer = '';
        if ((int) ($phone->fields['manufacturers_id'] ?? 0) > 0) {
            $manufacturer = (string) \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']);
        }

        $history = self::history($phone, $list['people']);
        $counts = [
            'chip'      => count($mine) + count($myLines),
            'users'     => count(array_filter($history, static fn ($h) => $h['users_id'] > 0)),
            'documents' => countElementsInTable('glpi_documents_items', ['itemtype' => 'Phone', 'items_id' => $id]),
            'contracts' => countElementsInTable('glpi_contracts_items', ['itemtype' => 'Phone', 'items_id' => $id]),
            'tickets'   => countElementsInTable('glpi_items_tickets', ['itemtype' => 'Phone', 'items_id' => $id]),
        ];
        $tabs = [];
        foreach (self::TABS as $key => [$label, $icon]) {
            $tabs[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => self::url($id, $key), 'count' => $counts[$key] ?? 0, 'active' => $key === $tab];
        }

        // Chips livres e linhas sem chip (para trocar/adicionar)
        $freeChips = array_filter($chips, static fn ($c) => $c['phones_id'] === 0 && $c['other_item'] === '');
        $freeLines = array_filter($lines, static fn ($l) => $l['chip'] === null && $l['phones_id'] === 0);

        $canUpdate = $phone->can($id, UPDATE);
        $data = [
            'id'           => $id,
            'tab'          => $tab,
            'tabs'         => $tabs,
            'p'            => $p,
            'manufacturer' => $manufacturer,
            'first_line'   => $firstLine,
            'lines_on'     => array_values($myLines),
            'title'        => trim(($p['model'] ?? '') !== '' ? $p['model'] . ' · ' . $p['title'] : (string) $p['title']),
            'chips_on'     => $mine,
            'free_chips'   => $freeChips,
            'free_lines'   => $freeLines,
            'history'      => $history,
            'people'       => $list['people'],
            'phone_states' => $list['phone_states'],
            'locations'    => $list['locations'],
            'operators'    => $list['operators'],
            'condition'    => Telephony::CONDITION,
            'can_update'   => $canUpdate,
            'can_delete'   => $phone->can($id, DELETE),
            'back'         => Telephony::url('phones'),
            'action'       => self::url($id, $tab),
            'docs_url'     => self::url($id, 'documents'),
            'csrf'         => Session::getNewCSRFToken(),
            'css_url'      => Shell::assetUrl('css/app.css'),
        ];

        if ($tab === 'finance') {
            return $data + self::financeData($phone);
        }
        if ($tab === 'contracts') {
            return $data + self::contractsData($id);
        }

        $glpiTab = self::TABS[$tab][2] ?? null;
        if ($glpiTab !== null) {
            $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
            $data['tab_url'] = $root . '/ajax/common.tabs.php?' . http_build_query([
                '_target'   => $root . '/front/phone.form.php',
                '_itemtype' => 'Phone',
                '_glpi_tab' => $glpiTab,
                'id'        => $id,
            ]);
        }
        return $data;
    }

    /** @return array<string, mixed> */
    private static function financeData(Phone $phone): array
    {
        global $DB;
        $info = new \Infocom();
        $f = $info->getFromDBforDevice('Phone', (int) $phone->getID()) ? $info->fields : [];
        $date = static fn (string $k): string => substr((string) ($f[$k] ?? ''), 0, 10);
        $money = static fn ($v): string => (float) $v > 0 ? number_format((float) $v, 2, ',', '.') : '';
        $suppliers = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_suppliers', 'WHERE' => ['is_deleted' => 0], 'ORDER' => 'name']) as $r) {
            $suppliers[(int) $r['id']] = (string) $r['name'];
        }
        $fin = [
            'suppliers_id' => (int) ($f['suppliers_id'] ?? 0),
            'value' => $money($f['value'] ?? 0), 'warranty_value' => $money($f['warranty_value'] ?? 0),
            'warranty_duration' => (int) ($f['warranty_duration'] ?? 0),
        ];
        foreach (['order_number', 'bill', 'delivery_number', 'immo_number', 'warranty_info', 'comment'] as $k) {
            $fin[$k] = (string) ($f[$k] ?? '');
        }
        foreach (PhoneTabs::DATES as $k) {
            $fin[$k] = $date($k);
        }
        // Fim da garantia: inicio (ou compra) + meses
        $start = $fin['warranty_date'] ?: $fin['buy_date'];
        $end = $start !== '' && $fin['warranty_duration'] > 0 ? date('Y-m-d', strtotime($start . ' +' . $fin['warranty_duration'] . ' months')) : '';
        $warranty = ['label' => 'Sem garantia informada', 'tone' => 'muted'];
        if ($end !== '') {
            $days = (int) floor((strtotime($end) - strtotime(date('Y-m-d'))) / 86400);
            $warranty = $days < 0
                ? ['label' => 'Garantia vencida em ' . date('d/m/Y', strtotime($end)), 'tone' => 'red']
                : ['label' => 'Na garantia até ' . date('d/m/Y', strtotime($end)), 'tone' => $days <= 30 ? 'orange' : 'green'];
        }
        return ['fin' => $fin, 'suppliers' => $suppliers, 'warranty' => $warranty, 'warranty_end' => $end !== '' ? date('d/m/Y', strtotime($end)) : ''];
    }

    /** @return array<string, mixed> */
    private static function contractsData(int $id): array
    {
        global $DB;
        $opt = SupplierPage::contractOptions();
        $linked = [];
        $taken = [];
        foreach ($DB->request([
            'SELECT'     => ['glpi_contracts.*', 'glpi_contracts_items.id AS link_id'],
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => ['glpi_contracts' => ['ON' => ['glpi_contracts_items' => 'contracts_id', 'glpi_contracts' => 'id']]],
            'WHERE'      => ['glpi_contracts_items.itemtype' => 'Phone', 'glpi_contracts_items.items_id' => $id],
        ]) as $r) {
            $row = SupplierPage::contractRow($r, $opt['types'], $opt['states'], $opt['locations'], $opt['renewals']);
            $row['link_id'] = (int) $r['link_id'];
            $row['url'] = ContractPage::url((int) $r['id']);
            $linked[] = $row;
            $taken[(int) $r['id']] = true;
        }
        $available = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'num'], 'FROM' => 'glpi_contracts', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'name']) as $r) {
            if (!isset($taken[(int) $r['id']])) {
                $available[(int) $r['id']] = (string) $r['name'] . ((string) $r['num'] !== '' ? ' · ' . $r['num'] : '');
            }
        }
        return ['contracts' => $linked, 'contract_options' => $available, 'new_contract_url' => ContractPage::newUrl()];
    }

    /**
     * Quem usou o celular (do atual para o mais antigo), pelo historico do
     * GLPI (campo Usuario, opcao 70).
     *
     * @param array<int, string> $people
     * @return list<array{users_id: int, name: string, from: string, to: string, current: bool}>
     */
    private static function history(Phone $phone, array $people): array
    {
        global $DB;
        $id = (int) $phone->getID();
        $name = static function (int $uid) use ($people): string {
            return $uid > 0 ? ($people[$uid] ?? UserNames::clean((string) getUserName($uid))) : 'Em estoque';
        };
        $start = (string) ($phone->fields['date_creation'] ?? '');
        $out = [];
        try {
            $logs = $DB->request([
                'SELECT' => ['old_value', 'new_value', 'date_mod'],
                'FROM'   => 'glpi_logs',
                'WHERE'  => ['itemtype' => 'Phone', 'items_id' => $id, 'id_search_option' => 70],
                'ORDER'  => ['date_mod ASC', 'id ASC'],
            ]);
            foreach ($logs as $log) {
                $old = preg_match('/\((\d+)\)\s*$/', (string) $log['old_value'], $m) ? (int) $m[1] : 0;
                $out[] = ['users_id' => $old, 'name' => $name($old), 'from' => $start, 'to' => (string) $log['date_mod'], 'current' => false];
                $start = (string) $log['date_mod'];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        $cur = (int) ($phone->fields['users_id'] ?? 0);
        $out[] = ['users_id' => $cur, 'name' => $name($cur), 'from' => $start, 'to' => '', 'current' => true];
        // Periodos vazios (mesma data) nao ajudam
        $out = array_values(array_filter($out, static fn ($h) => $h['current'] || $h['from'] === '' || substr($h['from'], 0, 16) !== substr($h['to'], 0, 16)));
        return array_reverse($out);
    }
}
