<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Entity_KnowbaseItem;
use Group_KnowbaseItem;
use Html;
use KnowbaseItem;
use KnowbaseItem_Profile;
use KnowbaseItem_User;
use Session;
use Toolbox;

/**
 * Base de conhecimento no estilo novo: lista (busca, categorias, FAQ) e tela
 * do artigo (ler, criar e editar numa tela so). Tudo gravado pelo proprio
 * KnowbaseItem do GLPI (categorias em _categories, alvos nas tabelas nativas).
 */
class KnowledgeBase
{
    /** Tipos de alvo (quem pode ver): tipo => [classe, campo, nome, icone] */
    private const TARGETS = [
        'Entity'  => [Entity_KnowbaseItem::class, 'entities_id', 'Entidade', 'ti-building'],
        'Group'   => [Group_KnowbaseItem::class, 'groups_id', 'Grupo', 'ti-users-group'],
        'Profile' => [KnowbaseItem_Profile::class, 'profiles_id', 'Perfil', 'ti-id-badge-2'],
        'User'    => [KnowbaseItem_User::class, 'users_id', 'Usuário', 'ti-user'],
    ];

    public static function url(): string
    {
        return Shell::url('/front/knowledge.php');
    }

    public static function viewUrl(int $id = 0, bool $edit = false): string
    {
        $q = $id > 0 ? '?id=' . $id . ($edit ? '&edit=1' : '') : '';
        return Shell::url('/front/knowledge.view.php' . $q);
    }

    /** Texto puro da resposta (sem HTML), para resumo e busca. */
    private static function plain(string $html): string
    {
        $html = str_replace(['<br', '</p>', '</li>', '</h'], ["\n<br", "</p>\n", "</li>\n", "\n</h"], $html);
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    }

    private static function userName(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $u = new \User();
        return $u->getFromDB($id) ? UserNames::clean((string) $u->getFriendlyName()) : '';
    }

    private static function fmt(?string $date, bool $time = false): string
    {
        if ($date === null || $date === '' || str_starts_with($date, '0000')) {
            return '';
        }
        $ts = strtotime($date);
        return $ts ? date($time ? 'd/m/Y H:i' : 'd/m/Y', $ts) : '';
    }

    /** Categorias de cada artigo: id do artigo => [id categoria => nome completo] */
    private static function categoriesOf(array $ids): array
    {
        global $DB;
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT'    => ['r.knowbaseitems_id', 'c.id', 'c.completename'],
            'FROM'      => 'glpi_knowbaseitems_knowbaseitemcategories AS r',
            'LEFT JOIN' => ['glpi_knowbaseitemcategories AS c' => ['ON' => ['r' => 'knowbaseitemcategories_id', 'c' => 'id']]],
            'WHERE'     => ['r.knowbaseitems_id' => $ids],
        ]) as $r) {
            if ((int) $r['id'] > 0) {
                $out[(int) $r['knowbaseitems_id']][(int) $r['id']] = str_replace(' > ', ' › ', (string) $r['completename']);
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function listData(): array
    {
        global $DB;
        $items = [];
        $criteria = KnowbaseItem::getVisibilityCriteria();
        $criteria['SELECT'] = ['glpi_knowbaseitems.id', 'glpi_knowbaseitems.name', 'glpi_knowbaseitems.answer', 'glpi_knowbaseitems.is_faq',
            'glpi_knowbaseitems.users_id', 'glpi_knowbaseitems.view', 'glpi_knowbaseitems.date_creation', 'glpi_knowbaseitems.date_mod',
            'glpi_knowbaseitems.begin_date', 'glpi_knowbaseitems.end_date'];
        $criteria['DISTINCT'] = true;
        $criteria['FROM'] = 'glpi_knowbaseitems';
        $criteria['ORDER'] = ['glpi_knowbaseitems.date_mod DESC'];
        $criteria['LIMIT'] = 2000;
        $rows = [];
        try {
            foreach ($DB->request($criteria) as $r) {
                $rows[(int) $r['id']] = $r;
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Base de conhecimento (lista): ' . $e->getMessage() . "\n");
        }
        $cats = self::categoriesOf(array_keys($rows));
        $names = [];
        $catCount = [];
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $id => $r) {
            $uid = (int) $r['users_id'];
            $names[$uid] ??= self::userName($uid);
            $plain = self::plain((string) $r['answer']);
            $c = $cats[$id] ?? [];
            foreach ($c as $cid => $cname) {
                $catCount[$cid] ??= ['id' => $cid, 'name' => $cname, 'n' => 0];
                $catCount[$cid]['n']++;
            }
            $hidden = ($r['begin_date'] && $r['begin_date'] > $now) || ($r['end_date'] && $r['end_date'] < $now);
            $items[] = [
                'id'      => $id,
                'title'   => (string) $r['name'],
                'snippet' => mb_strimwidth($plain, 0, 220, '…'),
                'search'  => mb_strtolower((string) $r['name'] . ' ' . mb_substr($plain, 0, 3000) . ' ' . implode(' ', $c), 'UTF-8'),
                'faq'     => (int) $r['is_faq'] === 1,
                'cats'    => array_values($c),
                'cat_ids' => implode(',', array_keys($c)),
                'author'  => $names[$uid],
                'views'   => (int) $r['view'],
                'updated' => self::fmt((string) ($r['date_mod'] ?: $r['date_creation'])),
                'hidden'  => $hidden,
                'url'     => self::viewUrl($id),
            ];
        }
        $catList = array_values($catCount);
        usort($catList, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        $month = date('Y-m-01');
        return [
            'items'      => $items,
            'categories' => $catList,
            'kpis'       => [
                'total' => count($items),
                'faq'   => count(array_filter($items, static fn ($i) => $i['faq'])),
                'views' => array_sum(array_column($items, 'views')),
                'month' => count(array_filter($rows, static fn ($r) => (string) $r['date_creation'] >= $month)),
            ],
            'uncategorized' => count(array_filter($items, static fn ($i) => $i['cats'] === [])),
            'can_create' => KnowbaseItem::canCreate(),
            'new_url'    => self::viewUrl(),
            'css_url'    => Shell::assetUrl('css/app.css'),
        ];
    }

    /** Alvos (quem pode ver) do artigo. */
    public static function targets(int $id): array
    {
        global $DB;
        $out = [];
        foreach (self::TARGETS as $type => [$class, $field, $label, $icon]) {
            foreach ($DB->request(['FROM' => $class::getTable(), 'WHERE' => ['knowbaseitems_id' => $id]]) as $r) {
                $ref = (int) ($r[$field] ?? 0);
                $name = '';
                if ($type === 'User') {
                    $name = self::userName($ref);
                } else {
                    $name = \Dropdown::getDropdownName(getTableForItemType($type), $ref);
                }
                $extra = [];
                if ($type !== 'Entity' && $type !== 'User') {
                    if ((int) ($r['no_entity_restriction'] ?? 0) === 1 || $r['entities_id'] === null) {
                        $extra[] = 'todas as entidades';
                    } else {
                        $extra[] = \Dropdown::getDropdownName('glpi_entities', (int) $r['entities_id']);
                    }
                }
                if ((int) ($r['is_recursive'] ?? 0) === 1) {
                    $extra[] = 'com subentidades';
                }
                $out[] = ['type' => $type, 'id' => (int) $r['id'], 'label' => $label, 'icon' => $icon,
                    'name' => $name !== '' ? $name : '#' . $ref, 'extra' => implode(' · ', $extra)];
            }
        }
        return $out;
    }

    /** Anexos do artigo (documentos ligados). */
    private static function documents(int $id): array
    {
        global $DB, $CFG_GLPI;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['d.id', 'd.name', 'd.filename'],
            'FROM'       => 'glpi_documents_items AS di',
            'INNER JOIN' => ['glpi_documents AS d' => ['ON' => ['di' => 'documents_id', 'd' => 'id']]],
            'WHERE'      => ['di.itemtype' => KnowbaseItem::class, 'di.items_id' => $id, 'd.is_deleted' => 0],
            'ORDER'      => 'd.id',
        ]) as $d) {
            $file = (string) ($d['filename'] ?: $d['name']);
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $icon = match (true) {
                in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'], true) => 'ti-photo',
                $ext === 'pdf' => 'ti-file-type-pdf',
                in_array($ext, ['xls', 'xlsx', 'csv'], true) => 'ti-file-spreadsheet',
                in_array($ext, ['doc', 'docx'], true) => 'ti-file-text',
                default => 'ti-file',
            };
            $out[] = ['name' => $file, 'icon' => $icon,
                'url' => $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . (int) $d['id'] . '&itemtype=KnowbaseItem&items_id=' . $id];
        }
        return $out;
    }

    /** Dados da tela do artigo (ler / editar / novo). */
    public static function viewData(KnowbaseItem $kb, bool $isNew, bool $edit): array
    {
        $id = $isNew ? 0 : (int) $kb->getID();
        $canUpdate = $isNew ? KnowbaseItem::canCreate() : $kb->can($id, UPDATE);
        $edit = $isNew || ($edit && $canUpdate);
        $cats = $id > 0 ? (self::categoriesOf([$id])[$id] ?? []) : [];
        $toInput = static fn ($d) => ($d && !str_starts_with((string) $d, '0000')) ? date('Y-m-d', (int) strtotime((string) $d)) : '';
        $data = [
            'id'          => $id,
            'is_new'      => $isNew,
            'edit'        => $edit,
            'can_update'  => $canUpdate,
            'can_delete'  => !$isNew && $kb->can($id, PURGE),
            'can_faq'     => Session::haveRight('knowbase', KnowbaseItem::PUBLISHFAQ),
            'only_faq'    => Session::haveRight('knowbase', KnowbaseItem::PUBLISHFAQ) && !Session::haveRight('knowbase', UPDATE),
            'title'       => (string) ($kb->fields['name'] ?? ''),
            'faq'         => (int) ($kb->fields['is_faq'] ?? 0) === 1,
            'cats'        => array_values($cats),
            'begin'       => $toInput($kb->fields['begin_date'] ?? null),
            'end'         => $toInput($kb->fields['end_date'] ?? null),
            'begin_txt'   => self::fmt($kb->fields['begin_date'] ?? null),
            'end_txt'     => self::fmt($kb->fields['end_date'] ?? null),
            'author'      => self::userName((int) ($kb->fields['users_id'] ?? 0)),
            'created'     => self::fmt($kb->fields['date_creation'] ?? null, true),
            'updated'     => self::fmt($kb->fields['date_mod'] ?? null, true),
            'views'       => (int) ($kb->fields['view'] ?? 0),
            'targets'     => $id > 0 ? self::targets($id) : [],
            'docs'        => $id > 0 ? self::documents($id) : [],
            'back'        => self::url(),
            'action'      => self::viewUrl($id),
            'view_url'    => self::viewUrl($id),
            'edit_url'    => self::viewUrl($id, true),
            'csrf'        => Session::getNewCSRFToken(),
            'css_url'     => Shell::assetUrl('css/app.css'),
            'entity_name' => \Dropdown::getDropdownName('glpi_entities', (int) Session::getActiveEntity()),
        ];
        if (!$edit) {
            $data['answer_html'] = $kb->getAnswer();
            return $data;
        }
        $data['categories_html'] = \Dropdown::show(\KnowbaseItemCategory::class, [
            'name'     => '_categories',
            'values'   => array_keys($cats),
            'multiple' => true,
            'display'  => false,
            'width'    => '100%',
        ]);
        $data['answer_editor'] = Html::textarea([
            'name'              => 'answer',
            'value'             => (string) ($kb->fields['answer'] ?? ''),
            'enable_richtext'   => true,
            'enable_fileupload' => true,
            'enable_images'     => true,
            'rows'              => 14,
            'display'           => false,
        ]);
        $data['vis_html'] = [
            'Group'   => \Group::dropdown(['name' => 'vis_groups_id', 'display' => false, 'width' => '100%', 'entity' => Session::getActiveEntities(), 'condition' => ['is_usergroup' => 1]]),
            'Profile' => \Profile::dropdown(['name' => 'vis_profiles_id', 'display' => false, 'width' => '100%']),
            'User'    => \User::dropdown(['name' => 'vis_users_id', 'right' => 'all', 'display' => false, 'width' => '100%']),
        ];
        return $data;
    }

    /** Converte o dia escolhido para o banco ('NULL' = vazio); ate = fim do dia. */
    private static function dateIn(string $v, bool $endOfDay = false): string
    {
        $v = trim($v);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            return 'NULL';
        }
        return $v . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
    }

    /**
     * Cria ou salva o artigo. Devolve o id.
     *
     * @throws \InvalidArgumentException
     */
    public static function save(KnowbaseItem $kb, bool $isNew, array $post): int
    {
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Informe o assunto do artigo.');
        }
        $input = [
            'name'                 => $name,
            'answer'               => (string) ($post['answer'] ?? ''),
            '__categories_defined' => 1,
            '_categories'          => array_values(array_filter(array_map('intval', (array) ($post['_categories'] ?? [])))),
            'begin_date'           => self::dateIn((string) ($post['begin_date'] ?? '')),
            'end_date'             => self::dateIn((string) ($post['end_date'] ?? ''), true),
        ];
        if (Session::haveRight('knowbase', KnowbaseItem::PUBLISHFAQ)) {
            $input['is_faq'] = !empty($post['is_faq']) ? 1 : 0;
        }
        // Anexos e imagens coladas no editor
        foreach ($post as $key => $value) {
            if (preg_match('/^_(filename|prefix_filename|tag_filename|content|prefix_content|tag_content)$/', (string) $key) === 1) {
                $input[$key] = $value;
            }
        }
        if ($isNew) {
            $input['users_id'] = Session::getLoginUserID();
            $input['entities_id'] = Session::getActiveEntity();
            $vis = self::visibilityInput($post);
            if ($vis !== null) {
                $input['_visibility'] = $vis;
            }
            if (!$kb->can(-1, CREATE, $input)) {
                throw new \InvalidArgumentException('Você não pode criar artigos.');
            }
            $id = (int) $kb->add($input);
            if ($id <= 0) {
                throw new \InvalidArgumentException('Não foi possível criar o artigo.');
            }
            return $id;
        }
        $id = (int) $kb->getID();
        if (!$kb->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Você não pode editar este artigo.');
        }
        $input['id'] = $id;
        if (!$kb->update($input)) {
            throw new \InvalidArgumentException('Não foi possível salvar o artigo.');
        }
        return $id;
    }

    /** Alvo escolhido no formulario, no formato do _visibility nativo (ou null). */
    private static function visibilityInput(array $post): ?array
    {
        $type = (string) ($post['vis_type'] ?? '');
        $recursive = !empty($post['vis_recursive']) ? 1 : 0;
        switch ($type) {
            case 'Entity':
                return ['_type' => 'Entity', 'entities_id' => Session::getActiveEntity(), 'is_recursive' => $recursive];
            case 'Group':
            case 'Profile':
            case 'User':
                $field = self::TARGETS[$type][1];
                $ref = (int) ($post['vis_' . $field] ?? 0);
                if ($ref <= 0) {
                    return null;
                }
                $row = ['_type' => $type, $field => $ref];
                if ($type !== 'User') {
                    // Vale em todas as entidades (como "sem restricao" do GLPI)
                    $row['entities_id'] = -1;
                    $row['is_recursive'] = $recursive;
                }
                return $row;
        }
        return null;
    }

    /** Adiciona um alvo num artigo existente. @throws \InvalidArgumentException */
    public static function addTarget(KnowbaseItem $kb, array $post): void
    {
        $id = (int) $kb->getID();
        if (!$kb->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Você não pode editar este artigo.');
        }
        $vis = self::visibilityInput($post);
        if ($vis === null) {
            throw new \InvalidArgumentException('Escolha quem pode ver.');
        }
        $class = self::TARGETS[$vis['_type']][0];
        unset($vis['_type']);
        $vis['knowbaseitems_id'] = $id;
        if (($vis['entities_id'] ?? null) === -1) {
            $vis['entities_id'] = 'NULL';
            $vis['no_entity_restriction'] = 1;
        }
        $item = new $class();
        if (!$item->add($vis)) {
            throw new \InvalidArgumentException('Não foi possível adicionar.');
        }
    }

    /** Tira um alvo do artigo. @throws \InvalidArgumentException */
    public static function removeTarget(KnowbaseItem $kb, string $type, int $rowId): void
    {
        $id = (int) $kb->getID();
        if (!isset(self::TARGETS[$type]) || !$kb->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Você não pode editar este artigo.');
        }
        $class = self::TARGETS[$type][0];
        $item = new $class();
        if (!$item->getFromDB($rowId) || (int) $item->fields['knowbaseitems_id'] !== $id) {
            throw new \InvalidArgumentException('Alvo não encontrado.');
        }
        $item->delete(['id' => $rowId], true);
    }
}
