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
        'finance'   => ['Compra e garantia', 'ti-receipt', 'Infocom$1'],
        'documents' => ['Documentos', 'ti-files', 'Document_Item$1'],
        'contracts' => ['Contratos', 'ti-file-certificate', 'Contract_Item$1'],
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
        foreach ($p['chips'] as $cid) {
            $c = $chips[$cid];
            $mine[] = $c + ['line' => $c['lines_id'] ? $lines[$c['lines_id']] : null];
        }
        $first = $mine[0] ?? null;
        $manufacturer = '';
        if ((int) ($phone->fields['manufacturers_id'] ?? 0) > 0) {
            $manufacturer = (string) \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']);
        }

        $history = self::history($phone, $list['people']);
        $counts = [
            'chip'      => count($mine),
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
        $freeLines = array_filter($lines, static fn ($l) => $l['chip'] === null);

        $canUpdate = $phone->can($id, UPDATE);
        $data = [
            'id'           => $id,
            'tab'          => $tab,
            'tabs'         => $tabs,
            'p'            => $p,
            'manufacturer' => $manufacturer,
            'first_line'   => $first !== null ? $first['line'] : null,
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
