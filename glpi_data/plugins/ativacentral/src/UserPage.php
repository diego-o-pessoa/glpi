<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Group_User;
use Profile_User;
use Session;
use User;

/**
 * Usuarios e equipes > tela do usuario numa tela so: cabecalho, coluna fixa
 * (contato e acesso) e abas (Visao geral com edicao no lugar, Autorizacoes e
 * Grupos com adicionar/remover direto, Itens, Chamados, Preferencias,
 * Documentos e Mais: seguranca, certificados, contratos, licencas...). Sem as abas Todos e Historico.
 */
final class UserPage
{
    /** Abas: chave => [titulo, icone, abas nativas carregadas por dentro]. */
    public const TABS = [
        'main'     => ['Visão geral', 'ti-user', []],
        'profiles' => ['Autorizações', 'ti-key', []],
        'groups'   => ['Grupos', 'ti-users-group', []],
        'items'    => ['Itens', 'ti-package', []],
        'tickets'  => ['Chamados', 'ti-ticket', []],
        'prefs'    => ['Preferências', 'ti-adjustments', ['Config$1']],
        'docs'     => ['Documentos', 'ti-paperclip', ['Document_Item$1']],
        'more'     => ['Mais', 'ti-dots', ['User$4', 'Certificate_Item$1', 'Contract_User$1', 'SoftwareLicense_User$1', 'Consumable$1', 'Reservation$1', 'ManualLink$1', 'Auth$1']],
    ];

    /** Campos que a Visao geral pode gravar. */
    private const TEXT = ['name', 'firstname', 'realname', 'phone', 'phone2', 'mobile', 'registration_number', 'comment'];
    private const IDS = ['usertitles_id', 'usercategories_id', 'locations_id', 'users_id_supervisor', 'profiles_id', 'entities_id', 'groups_id'];

    public static function url(int $id, string $tab = 'main'): string
    {
        return Shell::url('/front/user.view.php?id=' . $id . ($tab !== 'main' ? '&tab=' . rawurlencode($tab) : ''));
    }

    public static function listUrl(): string
    {
        return UsersList::url();
    }

    /**
     * Acoes da tela (POST user_action). Devolve a mensagem para o usuario.
     *
     * @param array<string, mixed> $post
     */
    public static function action(User $user, array $post): string
    {
        $id = (int) $user->getID();
        switch ((string) ($post['user_action'] ?? '')) {
            case 'save':
                return self::save($user, $post);

            case 'profile_add':
                $input = [
                    'users_id'     => $id,
                    'profiles_id'  => (int) ($post['profiles_id'] ?? 0),
                    'entities_id'  => (int) ($post['entities_id'] ?? -1),
                    'is_recursive' => !empty($post['is_recursive']) ? 1 : 0,
                ];
                $pu = new Profile_User();
                if ($input['profiles_id'] <= 0 || $input['entities_id'] < 0) {
                    throw new \InvalidArgumentException('Escolha o perfil e a entidade.');
                }
                if (!$pu->can(-1, CREATE, $input)) {
                    throw new \InvalidArgumentException('Você não pode dar esse perfil nessa entidade.');
                }
                if (countElementsInTable(Profile_User::getTable(), ['users_id' => $id, 'profiles_id' => $input['profiles_id'], 'entities_id' => $input['entities_id']]) > 0) {
                    throw new \InvalidArgumentException('Essa autorização já existe.');
                }
                if (!$pu->add($input)) {
                    throw new \InvalidArgumentException('Não foi possível adicionar a autorização.');
                }
                return 'Autorização adicionada.';

            case 'profile_remove':
                $pu = new Profile_User();
                $pid = (int) ($post['link_id'] ?? 0);
                if (!$pu->getFromDB($pid) || (int) $pu->fields['users_id'] !== $id || !$pu->can($pid, PURGE)) {
                    throw new \InvalidArgumentException('Não é possível remover essa autorização.');
                }
                $pu->delete(['id' => $pid], true);
                return 'Autorização removida.';

            case 'group_add':
                $input = [
                    'users_id'        => $id,
                    'groups_id'       => (int) ($post['groups_id'] ?? 0),
                    'is_manager'      => !empty($post['is_manager']) ? 1 : 0,
                    'is_userdelegate' => !empty($post['is_userdelegate']) ? 1 : 0,
                ];
                $gu = new Group_User();
                if ($input['groups_id'] <= 0) {
                    throw new \InvalidArgumentException('Escolha o grupo.');
                }
                if (!$gu->can(-1, CREATE, $input)) {
                    throw new \InvalidArgumentException('Você não pode adicionar a esse grupo.');
                }
                if (countElementsInTable(Group_User::getTable(), ['users_id' => $id, 'groups_id' => $input['groups_id']]) > 0) {
                    throw new \InvalidArgumentException('A pessoa já está nesse grupo.');
                }
                if (!$gu->add($input)) {
                    throw new \InvalidArgumentException('Não foi possível adicionar ao grupo.');
                }
                return 'Adicionado ao grupo.';

            case 'group_flag':
                $gu = new Group_User();
                $gid = (int) ($post['link_id'] ?? 0);
                $flag = (string) ($post['flag'] ?? '');
                if (!in_array($flag, ['is_manager', 'is_userdelegate'], true) || !$gu->getFromDB($gid)
                    || (int) $gu->fields['users_id'] !== $id || !$gu->can($gid, UPDATE)) {
                    throw new \InvalidArgumentException('Não é possível alterar.');
                }
                $gu->update(['id' => $gid, $flag => (int) $gu->fields[$flag] === 1 ? 0 : 1]);
                return 'Grupo atualizado.';

            case 'group_remove':
                $gu = new Group_User();
                $gid = (int) ($post['link_id'] ?? 0);
                if (!$gu->getFromDB($gid) || (int) $gu->fields['users_id'] !== $id || !$gu->can($gid, PURGE)) {
                    throw new \InvalidArgumentException('Não é possível tirar desse grupo.');
                }
                $gu->delete(['id' => $gid], true);
                return 'Retirado do grupo.';
        }
        throw new \InvalidArgumentException('Ação desconhecida.');
    }

    /** @param array<string, mixed> $post */
    private static function save(User $user, array $post): string
    {
        $id = (int) $user->getID();
        if (!$user->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Sem permissão para editar este usuário.');
        }
        $input = ['id' => $id];
        foreach (self::TEXT as $f) {
            if (array_key_exists($f, $post)) {
                $input[$f] = trim((string) $post[$f]);
            }
        }
        foreach (self::IDS as $f) {
            if (array_key_exists($f, $post)) {
                $input[$f] = max(0, (int) $post[$f]);
            }
        }
        if (($input['name'] ?? 'x') === '') {
            throw new \InvalidArgumentException('Informe o login do usuário.');
        }
        if (array_key_exists('is_active', $post)) {
            $input['is_active'] = (int) $post['is_active'] === 1 ? 1 : 0;
        }
        foreach (['begin_date', 'end_date'] as $f) {
            if (array_key_exists($f, $post)) {
                $v = trim((string) $post[$f]);
                $input[$f] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v . ($f === 'end_date' ? ' 23:59:59' : ' 00:00:00') : 'NULL';
            }
        }
        // Senha so para quem entra pelo banco do GLPI; vazio = mantem
        $pass = (string) ($post['password'] ?? '');
        if ($pass !== '' && (int) $user->fields['authtype'] === \Auth::DB_GLPI) {
            $input['password'] = $pass;
            $input['password2'] = (string) ($post['password2'] ?? '');
            if ($input['password'] !== $input['password2']) {
                throw new \InvalidArgumentException('As senhas não conferem.');
            }
        }
        if (!$user->update($input)) {
            throw new \InvalidArgumentException('Não foi possível salvar o usuário.');
        }
        // E-mail principal
        if (array_key_exists('email', $post)) {
            self::saveEmail($id, trim((string) $post['email']));
        }
        return 'Usuário salvo.';
    }

    private static function saveEmail(int $id, string $email): void
    {
        global $DB;
        $current = $DB->request(['FROM' => 'glpi_useremails', 'WHERE' => ['users_id' => $id], 'ORDER' => ['is_default DESC', 'id ASC'], 'LIMIT' => 1])->current();
        $ue = new \UserEmail();
        if ($email === '') {
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('E-mail inválido; o resto foi salvo.');
        }
        if (is_array($current)) {
            if ((string) $current['email'] !== $email) {
                $ue->update(['id' => (int) $current['id'], 'email' => $email, 'is_default' => 1]);
            }
        } else {
            $ue->add(['users_id' => $id, 'email' => $email, 'is_default' => 1]);
        }
    }

    /** @return array<string, mixed> */
    public static function viewData(User $user, string $tab): array
    {
        global $CFG_GLPI, $DB;

        $id = (int) $user->getID();
        $f = $user->fields;
        $dd = static fn (string $table, int $fid): string => $fid > 0 ? str_replace(' > ', ' › ', (string) \Dropdown::getDropdownName($table, $fid)) : '';
        $name = UserNames::clean(trim((string) $f['firstname'] . ' ' . (string) $f['realname']));
        if ($name === '') {
            $name = (string) $f['name'];
        }

        $emails = [];
        foreach ($DB->request(['SELECT' => ['email', 'is_default'], 'FROM' => 'glpi_useremails', 'WHERE' => ['users_id' => $id], 'ORDER' => ['is_default DESC', 'id ASC']]) as $r) {
            $emails[] = (string) $r['email'];
        }

        // Autorizacoes
        $profiles = [];
        foreach ($DB->request([
            'SELECT'    => ['pu.id', 'pu.profiles_id', 'pu.entities_id', 'pu.is_recursive', 'pu.is_dynamic', 'p.name AS profile', 'e.completename AS entity'],
            'FROM'      => 'glpi_profiles_users AS pu',
            'LEFT JOIN' => [
                'glpi_profiles AS p' => ['ON' => ['pu' => 'profiles_id', 'p' => 'id']],
                'glpi_entities AS e' => ['ON' => ['pu' => 'entities_id', 'e' => 'id']],
            ],
            'WHERE'     => ['pu.users_id' => $id],
            'ORDER'     => ['p.name', 'e.completename'],
        ]) as $r) {
            $pu = new Profile_User();
            $pu->getFromDB((int) $r['id']);
            $profiles[] = [
                'id'        => (int) $r['id'],
                'profile'   => (string) $r['profile'],
                'entity'    => str_replace(' > ', ' › ', (string) $r['entity']),
                'recursive' => (int) $r['is_recursive'] === 1,
                'dynamic'   => (int) $r['is_dynamic'] === 1,
                'default'   => (int) $r['profiles_id'] === (int) $f['profiles_id'],
                'can_remove'=> $pu->can((int) $r['id'], PURGE),
            ];
        }

        // Grupos
        $groups = [];
        foreach ($DB->request([
            'SELECT'    => ['gu.id', 'gu.groups_id', 'gu.is_manager', 'gu.is_userdelegate', 'gu.is_dynamic', 'g.completename AS name'],
            'FROM'      => 'glpi_groups_users AS gu',
            'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]],
            'WHERE'     => ['gu.users_id' => $id],
            'ORDER'     => 'g.completename',
        ]) as $r) {
            $gu = new Group_User();
            $gu->getFromDB((int) $r['id']);
            $groups[] = [
                'id'        => (int) $r['id'],
                'groups_id' => (int) $r['groups_id'],
                'name'      => str_replace(' > ', ' › ', (string) $r['name']),
                'short'     => trim((string) preg_replace('/^.*>\s*/', '', (string) $r['name'])),
                'manager'   => (int) $r['is_manager'] === 1,
                'delegate'  => (int) $r['is_userdelegate'] === 1,
                'dynamic'   => (int) $r['is_dynamic'] === 1,
                'default'   => (int) $r['groups_id'] === (int) $f['groups_id'],
                'can_edit'  => $gu->can((int) $r['id'], UPDATE),
                'can_remove'=> $gu->can((int) $r['id'], PURGE),
            ];
        }

        // Uma parte com problema nao derruba a tela toda: fica vazia e vai para o log
        $items = self::safe('itens', static fn () => self::items($id), ['used' => [], 'managed' => []]);
        $tickets = self::safe('chamados', static fn () => self::tickets($id), ['requester' => [], 'assigned' => []]);
        $counts = [
            'profiles' => count($profiles),
            'groups'   => count($groups),
            'items'    => count($items['used']) + count($items['managed']),
            'tickets'  => count(array_filter($tickets['requester'], static fn ($t) => $t['open'])) + count(array_filter($tickets['assigned'], static fn ($t) => $t['open'])),
            'docs'     => countElementsInTable('glpi_documents_items', ['itemtype' => 'User', 'items_id' => $id]),
        ];
        $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
        $tabs = [];
        foreach (self::TABS as $key => [$label, $icon, $native]) {
            $urls = [];
            foreach ($native as $glpiTab) {
                $urls[] = $root . '/ajax/common.tabs.php?' . http_build_query([
                    '_target'   => $root . '/front/user.form.php',
                    '_itemtype' => 'User',
                    '_glpi_tab' => $glpiTab,
                    'id'        => $id,
                ]);
            }
            $tabs[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'count' => $counts[$key] ?? 0, 'native' => $urls];
        }

        $canUpdate = $user->can($id, UPDATE);
        $isDb = (int) $f['authtype'] === \Auth::DB_GLPI;
        $date = static fn ($v): string => !empty($v) ? date('d/m/Y', strtotime((string) $v)) : '';
        $last = (string) ($f['last_login'] ?? '');

        return [
            'id'      => $id,
            'tab'     => isset(self::TABS[$tab]) ? $tab : 'main',
            'tabs'    => $tabs,
            'u'       => [
                'name'       => $name,
                'login'      => (string) $f['name'],
                'initials'   => self::initials($name),
                'active'     => (int) $f['is_active'] === 1,
                'deleted'    => (int) $f['is_deleted'] === 1,
                'title'      => $dd('glpi_usertitles', (int) $f['usertitles_id']),
                'category'   => $dd('glpi_usercategories', (int) $f['usercategories_id']),
                'location'   => $dd('glpi_locations', (int) $f['locations_id']),
                'supervisor' => (int) $f['users_id_supervisor'] > 0 ? UserNames::clean((string) getUserName((int) $f['users_id_supervisor'])) : '',
                'supervisor_url' => (int) $f['users_id_supervisor'] > 0 ? self::url((int) $f['users_id_supervisor']) : '',
                'registration' => (string) $f['registration_number'],
                'phone'      => (string) $f['phone'],
                'phone2'     => (string) $f['phone2'],
                'mobile'     => (string) $f['mobile'],
                'emails'     => $emails,
                'comment'    => (string) $f['comment'],
                'auth'       => strip_tags((string) \Auth::getMethodName((int) $f['authtype'], (int) $f['auths_id'])),
                'is_db'      => $isDb,
                'profile'    => $dd('glpi_profiles', (int) $f['profiles_id']),
                'entity'     => $dd('glpi_entities', (int) $f['entities_id']),
                'group'      => $dd('glpi_groups', (int) $f['groups_id']),
                'last_login' => $last !== '' ? date('d/m/Y H:i', strtotime($last)) : '',
                'created'    => $date($f['date_creation'] ?? ''),
                'begin'      => $date($f['begin_date'] ?? ''),
                'end'        => $date($f['end_date'] ?? ''),
                'expired'    => !empty($f['end_date']) && strtotime((string) $f['end_date']) < time(),
            ],
            'fields'  => $f + [
                'email'   => $emails[0] ?? '',
                'begin_d' => !empty($f['begin_date']) ? substr((string) $f['begin_date'], 0, 10) : '',
                'end_d'   => !empty($f['end_date']) ? substr((string) $f['end_date'], 0, 10) : '',
            ],
            'profiles'  => $profiles,
            'groups'    => $groups,
            'items'     => $items,
            'tickets'   => $tickets,
            'options'   => $canUpdate ? self::safe('listas', static fn () => self::options($id, $profiles, $groups), []) : [],
            'can_update'  => $canUpdate,
            'can_delete'  => $user->can($id, DELETE) && (int) $f['is_deleted'] === 0,
            'can_profiles'=> Profile_User::canCreate(),
            'can_groups'  => Group_User::canCreate(),
            'back'      => self::listUrl(),
            'action'    => self::url($id),
            'csrf'      => Session::getNewCSRFToken(),
            'css_url'   => Shell::assetUrl('css/app.css'),
        ];
    }

    /** Itens usados (users_id) e gerenciados (users_id_tech). @return array{used: list<array>, managed: list<array>} */
    private static function items(int $id): array
    {
        global $CFG_GLPI, $DB;
        $out = ['used' => [], 'managed' => []];
        $icons = ['Computer' => 'ti-device-desktop', 'Monitor' => 'ti-device-desktop-analytics', 'Phone' => 'ti-device-mobile', 'Printer' => 'ti-printer',
            'NetworkEquipment' => 'ti-network', 'Peripheral' => 'ti-keyboard', 'Software' => 'ti-apps'];
        foreach (['used' => ['linkuser_types', 'users_id'], 'managed' => ['linkuser_tech_types', 'users_id_tech']] as $kind => [$cfg, $field]) {
            foreach ((array) ($CFG_GLPI[$cfg] ?? []) as $type) {
                if (!is_string($type) || !class_exists($type) || !is_a($type, \CommonDBTM::class, true) || !$type::canView()) {
                    continue;
                }
                $table = $type::getTable();
                if (!$DB->tableExists($table) || !$DB->fieldExists($table, $field)) {
                    continue;
                }
                $where = [$field => $id];
                foreach (['is_deleted', 'is_template'] as $flag) {
                    if ($DB->fieldExists($table, $flag)) {
                        $where[$flag] = 0;
                    }
                }
                // Nem todo tipo tem nome/serie (ex.: chip de celular): so as colunas que existem
                $select = ['id'];
                foreach (['name', 'serial', 'otherserial'] as $col) {
                    if ($DB->fieldExists($table, $col)) {
                        $select[] = $col;
                    }
                }
                try {
                    $rows = iterator_to_array($DB->request(['SELECT' => $select, 'FROM' => $table, 'WHERE' => $where,
                        'ORDER' => in_array('name', $select, true) ? 'name' : 'id', 'LIMIT' => 200]), false);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($rows as $r) {
                    $iid = (int) $r['id'];
                    $url = match ($type) {
                        'Computer' => ComputerPage::url($iid),
                        'Phone'    => PhonePage::url($iid),
                        default    => $type::getFormURLWithID($iid),
                    };
                    $out[$kind][] = [
                        'type'  => $type::getTypeName(1),
                        'icon'  => $icons[$type] ?? 'ti-package',
                        'name'  => (string) ($r['name'] ?? '') !== '' ? (string) $r['name'] : $type::getTypeName(1) . ' #' . $iid,
                        'tag'   => (string) ($r['otherserial'] ?? ''),
                        'serial'=> (string) ($r['serial'] ?? ''),
                        'url'   => $url,
                    ];
                }
            }
        }
        return $out;
    }

    /** Roda uma parte da tela; se falhar, guarda no log e devolve o padrao. */
    private static function safe(string $part, callable $fn, mixed $default): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Tela do usuario (' . $part . '): ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
            return $default;
        }
    }

    /** Chamados que a pessoa abriu e os que estao com ela. @return array{requester: list<array>, assigned: list<array>} */
    private static function tickets(int $id): array
    {
        global $DB;
        $out = ['requester' => [], 'assigned' => []];
        foreach (['requester' => 1, 'assigned' => 2] as $kind => $type) {
            foreach ($DB->request([
                'SELECT'     => ['t.id', 't.name', 't.status', 't.date'],
                'FROM'       => 'glpi_tickets_users AS tu',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['tu' => 'tickets_id', 't' => 'id']]],
                'WHERE'      => ['tu.users_id' => $id, 'tu.type' => $type, 't.is_deleted' => 0],
                'ORDER'      => 't.date DESC',
                'LIMIT'      => 100,
            ]) as $r) {
                $st = (int) $r['status'];
                $tid = (int) $r['id'];
                $imp = Improvements::isImprovement($tid);
                // Melhoria sem cadastro (excluida da lista de Melhorias) nao aparece
                if ($imp && Improvements::number($tid) <= 0) {
                    continue;
                }
                $out[$kind][] = ['imp' => $imp, 'id' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => Statuses::STATUS[Statuses::status($st, '', Statuses::isCancelled((int) $r['id']))][0] ?? '',
                    'open' => !in_array($st, [5, 6], true), 'date' => $r['date'] ? date('d/m/Y', strtotime((string) $r['date'])) : '',
                    'number' => TicketNumbers::of((int) $r['id']), 'url' => TicketView::url((int) $r['id'])];
            }
        }
        return $out;
    }

    /**
     * Listas da edicao e dos "adicionar".
     *
     * @param list<array<string, mixed>> $profiles
     * @param list<array<string, mixed>> $groups
     * @return array<string, array<int, string>>
     */
    private static function options(int $id, array $profiles, array $groups): array
    {
        global $DB;
        $map = static function (string $table, array $where = [], string $field = 'name') use ($DB): array {
            $out = [];
            if (!$DB->tableExists($table)) {
                return $out;
            }
            foreach ($DB->request(['SELECT' => ['id', $field . ' AS label'], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => $field]) as $r) {
                $out[(int) $r['id']] = str_replace(' > ', ' › ', (string) $r['label']);
            }
            // Locais e unidades na ordem das filiais
            return in_array($table, ['glpi_locations', 'glpi_entities'], true) ? Branch::sorted($out) : $out;
        };
        $people = [];
        foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1, 'is_deleted' => 0, 'NOT' => ['id' => $id]]]) as $r) {
            $people[(int) $r['id']] = UserNames::clean(trim((string) $r['firstname'] . ' ' . (string) $r['realname'])) ?: (string) $r['name'];
        }
        asort($people, SORT_NATURAL | SORT_FLAG_CASE);

        // Perfis que quem esta logado pode dar; entidades que ele enxerga
        $assignable = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'WHERE' => \Profile::getUnderActiveProfileRestrictCriteria(), 'ORDER' => 'name']) as $r) {
            $assignable[(int) $r['id']] = (string) $r['name'];
        }
        $entities = $map('glpi_entities', ['id' => $_SESSION['glpiactiveentities'] ?? [0]], 'completename');

        // Perfil padrao: so os que a pessoa tem
        $ownProfiles = [];
        foreach ($DB->request(['SELECT' => ['p.id', 'p.name'], 'FROM' => 'glpi_profiles_users AS pu', 'INNER JOIN' => ['glpi_profiles AS p' => ['ON' => ['pu' => 'profiles_id', 'p' => 'id']]], 'WHERE' => ['pu.users_id' => $id], 'ORDER' => 'p.name']) as $r) {
            $ownProfiles[(int) $r['id']] = (string) $r['name'];
        }
        $ownEntities = [];
        foreach ($DB->request(['SELECT' => ['e.id', 'e.completename'], 'FROM' => 'glpi_profiles_users AS pu', 'INNER JOIN' => ['glpi_entities AS e' => ['ON' => ['pu' => 'entities_id', 'e' => 'id']]], 'WHERE' => ['pu.users_id' => $id], 'ORDER' => 'e.completename']) as $r) {
            $ownEntities[(int) $r['id']] = str_replace(' > ', ' › ', (string) $r['completename']);
        }
        $ownGroups = [];
        foreach ($groups as $g) {
            $ownGroups[$g['groups_id']] = $g['name'];
        }
        $inGroups = array_column($groups, 'groups_id');
        $allGroups = $map('glpi_groups', $DB->fieldExists('glpi_groups', 'is_usergroup') ? ['is_usergroup' => 1] : [], 'completename');

        return [
            'titles'      => $map('glpi_usertitles'),
            'categories'  => $map('glpi_usercategories'),
            'locations'   => $map('glpi_locations', [], 'completename'),
            'people'      => $people,
            'own_profiles'=> $ownProfiles,
            'own_entities'=> $ownEntities,
            'own_groups'  => $ownGroups,
            'profiles'    => $assignable,
            'entities'    => $entities,
            'groups'      => array_diff_key($allGroups, array_flip($inGroups)),
        ];
    }

    private static function initials(string $name): string
    {
        $w = array_values(array_filter(preg_split('/[\s.@_-]+/', trim($name)) ?: [], static fn ($x) => $x !== ''));
        if ($w === []) {
            return '?';
        }
        return mb_strtoupper(mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : ''));
    }
}
