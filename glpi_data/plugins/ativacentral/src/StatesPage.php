<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use DropdownVisibility;
use Session;
use State;

/**
 * Cadastros > Status de itens: lista (filtro por tipo de item, ex.:
 * Computadores) e tela do status (criar/editar) no estilo novo. Visibilidade
 * por tipo fica em glpi_dropdownvisibilities (gravada pelo proprio State).
 */
class StatesPage
{
    public static function listUrl(string $type = ''): string
    {
        return Shell::url('/front/states.php' . ($type !== '' ? '?type=' . rawurlencode($type) : ''));
    }

    public static function url(int $id = 0): string
    {
        return Shell::url('/front/state.view.php' . ($id > 0 ? '?id=' . $id : ''));
    }

    public static function registersUrl(): string
    {
        return Shell::url('/front/hub.php?s=registers');
    }

    /**
     * Tipos de item que usam status (Computadores, Monitores...): classe => [campo, nome].
     *
     * @return array<string, array{field: string, label: string}>
     */
    public static function types(): array
    {
        global $CFG_GLPI;
        $out = [];
        foreach ((array) ($CFG_GLPI['state_types'] ?? []) as $type) {
            if (!is_string($type) || !class_exists($type)) {
                continue;
            }
            $out[$type] = ['field' => 'is_visible_' . strtolower($type), 'label' => (string) $type::getTypeName(Session::getPluralNumber())];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function listData(string $type): array
    {
        global $DB;
        $types = self::types();
        if ($type !== '' && !isset($types[$type])) {
            $type = '';
        }
        // Visibilidade de todos os status de uma vez
        $visible = [];
        foreach ($DB->request(['SELECT' => ['items_id', 'visible_itemtype', 'is_visible'], 'FROM' => DropdownVisibility::getTable(), 'WHERE' => ['itemtype' => State::class]]) as $v) {
            $visible[(int) $v['items_id']][(string) $v['visible_itemtype']] = (int) $v['is_visible'] === 1;
        }
        // Quantos itens do tipo filtrado estao em cada status
        $counts = [];
        if ($type !== '' && $DB->fieldExists($type::getTable(), 'states_id')) {
            $where = ['NOT' => ['states_id' => 0]];
            if ($DB->fieldExists($type::getTable(), 'is_deleted')) {
                $where['is_deleted'] = 0;
            }
            if ($DB->fieldExists($type::getTable(), 'is_template')) {
                $where['is_template'] = 0;
            }
            foreach ($DB->request(['SELECT' => ['states_id', 'COUNT' => '* AS n'], 'FROM' => $type::getTable(), 'WHERE' => $where, 'GROUPBY' => 'states_id']) as $c) {
                $counts[(int) $c['states_id']] = (int) $c['n'];
            }
        }
        $items = [];
        foreach ($DB->request([
            'SELECT'    => ['s.id', 's.name', 's.completename', 's.comment', 's.is_helpdesk_visible', 'e.completename AS entity'],
            'FROM'      => State::getTable() . ' AS s',
            'LEFT JOIN' => ['glpi_entities AS e' => ['ON' => ['e' => 'id', 's' => 'entities_id']]],
            'WHERE'     => getEntitiesRestrictCriteria('s', '', '', true),
            'ORDER'     => ['s.completename'],
        ]) as $r) {
            $id = (int) $r['id'];
            $vis = $visible[$id] ?? [];
            if ($type !== '' && empty($vis[$type])) {
                continue;
            }
            $labels = [];
            foreach ($types as $t => $def) {
                if (!empty($vis[$t])) {
                    $labels[] = $def['label'];
                }
            }
            $items[] = [
                'id'        => $id,
                'name'      => (string) ($r['completename'] ?: $r['name']),
                'comment'   => (string) ($r['comment'] ?? ''),
                'entity'    => (string) ($r['entity'] ?? ''),
                'helpdesk'  => (int) $r['is_helpdesk_visible'] === 1,
                'types'     => $labels,
                'types_n'   => count($labels),
                'count'     => $counts[$id] ?? 0,
                'url'       => self::url($id),
            ];
        }
        // Tipos principais viram botoes; o resto (componentes etc.) fica em "Outros tipos".
        $main = ['Computer', 'Monitor', 'NetworkEquipment', 'Peripheral', 'Phone', 'Printer', 'SoftwareLicense', 'Certificate', 'Contract', 'Line'];
        $filters = [['key' => '', 'label' => 'Todos', 'url' => self::listUrl(), 'active' => $type === '']];
        $more = [];
        foreach ($types as $t => $def) {
            $entry = ['key' => $t, 'label' => $def['label'], 'url' => self::listUrl($t), 'active' => $type === $t];
            if (in_array($t, $main, true)) {
                $filters[] = $entry;
            } else {
                $more[] = $entry;
            }
        }
        return [
            'items'      => $items,
            'type'       => $type,
            'type_label' => $type !== '' ? $types[$type]['label'] : '',
            'total_types' => count($types),
            'filters'    => $filters,
            'more'       => $more,
            'can_create' => State::canCreate(),
            'can_delete' => Session::haveRight(State::$rightname, PURGE),
            'delete_url' => self::listUrl($type),
            'del_csrf'   => Session::getNewCSRFToken(),
            'new_url'    => self::url(),
            'back'       => self::registersUrl(),
            'css_url'    => Shell::assetUrl('css/app.css'),
        ];
    }

    /** @return array<string, mixed> */
    public static function viewData(State $state, bool $isNew): array
    {
        $f = $state->fields;
        $checks = [];
        foreach (self::types() as $t => $def) {
            // Novo: tudo desmarcado (quem cria escolhe).
            $checks[] = ['field' => $def['field'], 'label' => $def['label'], 'on' => !$isNew && (int) ($f[$def['field']] ?? 0) === 1];
        }
        $id = $isNew ? 0 : (int) $state->getID();
        return [
            'id'         => $id,
            'is_new'     => $isNew,
            'title'      => $isNew ? 'Novo status' : (string) ($f['completename'] ?: $f['name']),
            'f_name'     => $isNew ? '' : (string) $f['name'],
            'f_comment'  => $isNew ? '' : (string) ($f['comment'] ?? ''),
            'f_helpdesk' => !$isNew && (int) ($f['is_helpdesk_visible'] ?? 0) === 1,
            'parent_html' => \Dropdown::show(State::class, [
                'name' => 'states_id', 'value' => $isNew ? 0 : (int) ($f['states_id'] ?? 0), 'display' => false, 'width' => '100%',
                'used' => $id > 0 ? [$id] : [], 'entity' => (int) ($f['entities_id'] ?? $_SESSION['glpiactive_entity'] ?? 0),
            ]),
            'checks'     => $checks,
            'checked_n'  => count(array_filter($checks, static fn (array $c): bool => $c['on'])),
            'can_update' => $isNew ? State::canCreate() : $state->can($id, UPDATE),
            'can_delete' => !$isNew && $state->can($id, PURGE),
            'action'     => self::url($id),
            'back'       => self::listUrl(),
            'csrf'       => Session::getNewCSRFToken(),
            'css_url'    => Shell::assetUrl('css/app.css'),
        ];
    }

    /**
     * Salva (novo ou existente). Devolve o id.
     *
     * @throws \InvalidArgumentException
     */
    public static function save(State $state, bool $isNew, array $post): int
    {
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Informe o nome do status.');
        }
        $input = [
            'name'                => mb_substr($name, 0, 255),
            'comment'             => (string) ($post['comment'] ?? ''),
            'states_id'           => (int) ($post['states_id'] ?? 0),
            'is_helpdesk_visible' => !empty($post['is_helpdesk_visible']) ? 1 : 0,
        ];
        // Caixa desmarcada nao vem no POST: grava 0 em todas as que nao vieram.
        foreach (self::types() as $def) {
            $input[$def['field']] = !empty($post[$def['field']]) ? 1 : 0;
        }
        if ($isNew) {
            if (!State::canCreate()) {
                throw new \InvalidArgumentException('Sem permissão para criar status.');
            }
            $id = (int) $state->add($input + ['entities_id' => (int) ($_SESSION['glpiactive_entity'] ?? 0), 'is_recursive' => 1]);
            if ($id <= 0) {
                throw new \InvalidArgumentException('Não foi possível criar o status (o nome já existe?).');
            }
            return $id;
        }
        $id = (int) $state->getID();
        if (!$state->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Sem permissão para alterar este status.');
        }
        $state->update(['id' => $id] + $input);
        return $id;
    }
}
