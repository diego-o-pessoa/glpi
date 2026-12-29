<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Computer;
use Session;

/**
 * Ativos > tela do computador numa tela so: cabecalho, coluna fixa (Quem usa,
 * Rede, Saude do Ativa Guardian) e abas (Visao geral, Softwares com
 * desinstalar pelo Ativa Workspace, Hardware, Rede, Garantia, Chamados,
 * Certificados, Documentos). Sem as abas Todos, Historico e Linhas.
 */
final class ComputerPage
{
    /** Abas: chave => [titulo, icone, abas nativas carregadas por dentro]. */
    public const TABS = [
        'main'      => ['Visão geral', 'ti-info-circle', []],
        'users'     => ['Usuários', 'ti-users', []],
        'software'  => ['Softwares', 'ti-apps', []],
        'hardware'  => ['Hardware', 'ti-cpu', []],
        'network'   => ['Rede', 'ti-network', []],
        'warranty'  => ['Garantia', 'ti-receipt', ['Infocom$1', 'Contract_Item$1']],
        'tickets'   => ['Chamados', 'ti-ticket', []],
        'certs'     => ['Certificados', 'ti-certificate', ['Certificate_Item$1']],
        'documents' => ['Documentos', 'ti-paperclip', ['Document_Item$1']],
    ];

    /** Campos que a Visao geral pode gravar. */
    public const FIELDS = [
        'name', 'computertypes_id', 'manufacturers_id', 'computermodels_id', 'serial', 'otherserial',
        'states_id', 'locations_id', 'users_id', 'users_id_tech', 'comment',
    ];

    /** Sem contato do Guardian ha mais que isso: desligado. */
    private const ONLINE_SECONDS = 900;

    public static function url(int $id, string $tab = 'main'): string
    {
        return Shell::url('/front/computer.view.php?id=' . $id . ($tab !== 'main' ? '&tab=' . rawurlencode($tab) : ''));
    }

    /**
     * Grava a Visao geral (so os campos de FIELDS e o setor).
     *
     * @param array<string, mixed> $post
     */
    public static function save(Computer $pc, array $post): string
    {
        $input = ['id' => (int) $pc->getID()];
        foreach (self::FIELDS as $f) {
            if (!array_key_exists($f, $post)) {
                continue;
            }
            $input[$f] = str_ends_with($f, '_id') || in_array($f, ['users_id', 'users_id_tech', 'states_id', 'locations_id'], true)
                ? max(0, (int) $post[$f])
                : trim((string) $post[$f]);
        }
        if (($input['name'] ?? 'x') === '') {
            throw new \InvalidArgumentException('Informe o nome do computador.');
        }
        if (array_key_exists('groups_id', $post)) {
            $g = (int) $post['groups_id'];
            $input['groups_id'] = $g > 0 ? [$g] : [];
        }
        if (!$pc->update($input)) {
            throw new \InvalidArgumentException('Não foi possível salvar o computador.');
        }
        return 'Computador salvo.';
    }

    /** @return array<string, mixed> */
    public static function viewData(Computer $pc, string $tab): array
    {
        global $CFG_GLPI, $DB;

        $id = (int) $pc->getID();
        $f = $pc->fields;
        $name = static fn (string $table, int $fid): string => $fid > 0 ? (string) \Dropdown::getDropdownName($table, $fid) : '';

        // GLPI
        $location = str_replace(' > ', ' › ', $name('glpi_locations', (int) $f['locations_id']));
        $os = '';
        $osRow = $DB->request([
            'SELECT'    => ['o.name AS os', 'v.name AS version', 'io.license_number'],
            'FROM'      => 'glpi_items_operatingsystems AS io',
            'LEFT JOIN' => [
                'glpi_operatingsystems AS o'        => ['ON' => ['io' => 'operatingsystems_id', 'o' => 'id']],
                'glpi_operatingsystemversions AS v' => ['ON' => ['io' => 'operatingsystemversions_id', 'v' => 'id']],
            ],
            'WHERE'     => ['io.itemtype' => 'Computer', 'io.items_id' => $id],
            'LIMIT'     => 1,
        ])->current();
        if (is_array($osRow)) {
            $os = trim((string) preg_replace('/^Microsoft\s+/i', '', (string) $osRow['os']) . ' ' . (string) $osRow['version']);
        }
        $groupIds = [];
        if ($DB->tableExists('glpi_groups_items')) {
            foreach ($DB->request(['SELECT' => ['groups_id'], 'FROM' => 'glpi_groups_items', 'WHERE' => ['itemtype' => 'Computer', 'items_id' => $id, 'type' => 1]]) as $r) {
                $groupIds[] = (int) $r['groups_id'];
            }
        }
        $groups = implode(', ', array_filter(array_map(static fn ($g) => $name('glpi_groups', $g), $groupIds)));

        // Ativa Workspace (inventario) e Ativa Guardian (heartbeat)
        $inv = class_exists(\GlpiPlugin\Ativaworkspace\Inventory::class) ? \GlpiPlugin\Ativaworkspace\Inventory::forComputer($id) : null;
        $guardian = self::guardian($id, (string) $f['name']);
        $lastSeen = (string) ($guardian['last_contact'] ?? '');
        if ($inv !== null && ($lastSeen === '' || strtotime($inv['reported_at']) > strtotime($lastSeen))) {
            $lastSeen = (string) $inv['reported_at'];
        }
        $online = $lastSeen !== '' && strtotime($lastSeen) >= time() - self::ONLINE_SECONDS;

        // Pessoa pela VPN e conta do Windows
        $person = ComputersList::personFor($id, (string) $f['name']);
        $windows = (string) ($inv['windows_user'] ?? '');
        if ($windows === '') {
            $windows = self::shortUser((string) ($guardian['username'] ?? '') ?: (string) $f['contact']);
        }
        // Usuario no GLPI: o do computador; sem ele, a pessoa achada pela VPN
        $glpiUserId = (int) $f['users_id'] > 0 ? (int) $f['users_id'] : $person['user_id'];
        $glpiUser = $glpiUserId > 0 ? UserNames::clean((string) getUserName($glpiUserId)) : '';

        $net = $inv['network'] ?? [];
        $sys = $inv['system'] ?? [];
        $vpn = is_array($net['vpn'] ?? null) ? $net['vpn'] : [];
        $wifi = is_array($net['wifi'] ?? null) ? $net['wifi'] : [];
        $network = [
            'has'        => $inv !== null || $guardian !== null,
            'vpn_ip'     => (string) ($vpn['ip'] ?? ''),
            'vpn_on'     => (bool) ($vpn['connected'] ?? false),
            'vpn_known'  => isset($vpn['connected']),
            'ip'         => (string) ($net['ip'] ?? '') ?: (string) ($guardian['last_ip'] ?? ''),
            'public_ip'  => (string) ($net['public_ip'] ?? ''),
            'connection' => self::connection($net, $wifi),
            'latency'    => isset($net['latency_ms']) && $net['latency_ms'] !== null ? (int) $net['latency_ms'] . ' ms' : '',
            'mac'        => strtoupper((string) ($net['mac'] ?? '')),
            'gateway'    => (string) ($net['gateway'] ?? ''),
            'dns'        => implode(', ', array_map('strval', is_array($net['dns'] ?? null) ? $net['dns'] : [])),
            'adapters'   => is_array($net['adapters'] ?? null) ? $net['adapters'] : [],
        ];

        $disks = [];
        foreach ($inv['disks'] ?? [] as $d) {
            if (is_array($d)) {
                $p = (int) round((float) ($d['percent'] ?? 0));
                $disks[] = ['drive' => (string) ($d['drive'] ?? ''), 'percent' => $p, 'tone' => self::tone($p),
                    'free' => round((float) ($d['free_gb'] ?? 0)), 'total' => round((float) ($d['total_gb'] ?? 0))];
            }
        }
        $cpu = isset($sys['cpu_percent']) ? (int) round((float) $sys['cpu_percent']) : null;
        $ram = isset($sys['ram_percent']) ? (int) round((float) $sys['ram_percent']) : null;
        $health = [
            'has'        => $inv !== null || $guardian !== null,
            'cpu'        => $cpu,
            'cpu_tone'   => $cpu !== null ? self::tone($cpu) : '',
            'ram'        => $ram,
            'ram_tone'   => $ram !== null ? self::tone($ram) : '',
            'ram_total'  => isset($sys['ram_total_mb']) ? round((float) $sys['ram_total_mb'] / 1024) . ' GB' : '',
            'disks'      => $disks,
            'uptime'     => isset($sys['uptime_hours']) ? self::uptime((float) $sys['uptime_hours']) : '',
            'antivirus'  => (string) ($guardian['antivirus'] ?? ''),
            'status'     => (string) ($guardian['status'] ?? ''),
            'status_txt' => (string) ($guardian['status_txt'] ?? ''),
            'components' => $guardian['components'] ?? [],
            'guardian_v' => (string) ($guardian['guardian_version'] ?? ''),
            'workspace_v'=> (string) ($inv['agent_version'] ?? ''),
            'reported'   => $inv !== null ? self::when((string) $inv['reported_at']) : '',
        ];

        // Softwares: inventario do Workspace (com desinstalar); sem ele, o do GLPI
        $canUninstall = $inv !== null && self::canUninstall();
        $actions = $canUninstall ? \GlpiPlugin\Ativaworkspace\MachineAction::forComputer($id, 300) : [];
        $programs = [];
        if ($inv !== null && $inv['programs'] !== []) {
            foreach ($inv['programs'] as $p) {
                if (!is_array($p) || trim((string) ($p['name'] ?? '')) === '') {
                    continue;
                }
                $pname = trim((string) $p['name']);
                $publisher = trim((string) ($p['publisher'] ?? ''));
                $key = (string) ($p['key'] ?? '');
                $act = $actions[$key] ?? null;
                $programs[] = [
                    'name'      => $pname,
                    'version'   => (string) ($p['version'] ?? ''),
                    'publisher' => $publisher,
                    'user'      => (string) ($p['scope'] ?? '') === 'hkcu',
                    'scope'     => (string) ($p['scope'] ?? ''),
                    'key'       => $key,
                    'protected' => self::isProtected($pname, $publisher),
                    'can'       => $canUninstall && (bool) ($p['can_uninstall'] ?? false) && $key !== '',
                    'status'    => $act['status'] ?? '',
                    'message'   => $act['message'] ?? '',
                ];
            }
            $source = 'workspace';
        } else {
            $programs = self::glpiSoftware($id);
            $source = 'glpi';
        }
        usort($programs, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $hardware = self::hardware($id);
        $tickets = self::tickets($id);
        $warranty = self::warranty($id);

        $uses = UseTerms::view($pc, [], (int) $f['users_id'] > 0 ? 0 : (int) $person['user_id']);
        $counts = [
            'users'     => count(array_filter($uses['history'], static fn ($h) => $h['users_id'] > 0)),
            'software'  => count($programs),
            'tickets'   => count(array_filter($tickets, static fn ($t) => $t['open'] && !$t['imp'])),
            'certs'     => countElementsInTable('glpi_certificates_items', ['itemtype' => 'Computer', 'items_id' => $id]),
            'documents' => countElementsInTable('glpi_documents_items', ['itemtype' => 'Computer', 'items_id' => $id]),
        ];
        $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
        $tabs = [];
        foreach (self::TABS as $key => [$label, $icon, $native]) {
            $urls = [];
            foreach ($native as $glpiTab) {
                $urls[] = $root . '/ajax/common.tabs.php?' . http_build_query([
                    '_target'   => $root . '/front/computer.form.php',
                    '_itemtype' => 'Computer',
                    '_glpi_tab' => $glpiTab,
                    'id'        => $id,
                ]);
            }
            $tabs[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'count' => $counts[$key] ?? 0, 'native' => $urls];
        }

        $canUpdate = $pc->can($id, UPDATE);
        $remoteUrl = '';
        if (Session::haveRight('plugin_ativaremote', READ)) {
            $remoteUrl = $root . '/plugins/ativaremote/front/dashboard.php?q=' . rawurlencode((string) $f['name']);
        }
        $wsAccess = class_exists(\GlpiPlugin\Ativaworkspace\Page::class) && \GlpiPlugin\Ativaworkspace\Page::canAccess('computers');

        return [
            'id'          => $id,
            'tab'         => isset(self::TABS[$tab]) ? $tab : 'main',
            'tabs'        => $tabs,
            'uses'        => $uses,
            'pc'          => [
                'name'      => (string) $f['name'],
                'type'      => $name('glpi_computertypes', (int) $f['computertypes_id']),
                'maker'     => $name('glpi_manufacturers', (int) $f['manufacturers_id']),
                'model'     => $name('glpi_computermodels', (int) $f['computermodels_id']),
                'serial'    => (string) $f['serial'],
                'inventory' => (string) $f['otherserial'],
                'state'     => $name('glpi_states', (int) $f['states_id']),
                'location'  => $location,
                'location_short' => trim((string) preg_replace('/^.*›\s*/u', '', $location)),
                'os'        => $os,
                'group'     => $groups,
                'tech'      => (int) $f['users_id_tech'] > 0 ? UserNames::clean((string) getUserName((int) $f['users_id_tech'])) : '',
                'comment'   => (string) $f['comment'],
                'is_note'   => preg_match('/note|lap|port/i', $name('glpi_computertypes', (int) $f['computertypes_id'])) === 1,
                'deleted'   => (int) $f['is_deleted'] === 1,
                'updated'   => self::when((string) $f['date_mod']),
                'cpu'       => $hardware['cpu_text'],
                'memory'    => $hardware['memory_text'] ?: $health['ram_total'],
            ],
            'fields'      => $f + ['groups_id' => $groupIds[0] ?? 0],
            'online'      => $online,
            'seen'        => $lastSeen !== '' ? self::when($lastSeen) : '',
            'person'      => $person + ['windows' => $windows, 'glpi_user' => $glpiUser, 'glpi_user_id' => $glpiUserId,
                'glpi_user_url' => $glpiUserId > 0 ? Shell::glpiUrl('/front/user.form.php?id=' . $glpiUserId) : '',
                'glpi_user_vpn' => (int) $f['users_id'] <= 0 && $glpiUserId > 0,
                'user_url' => $person['user_id'] > 0 ? Shell::glpiUrl('/front/user.form.php?id=' . $person['user_id']) : '',
                'initials' => self::initials($person['name'] ?: $glpiUser ?: $windows)],
            'network'     => $network,
            'health'      => $health,
            'programs'    => $programs,
            'soft_source' => $source,
            'soft_user'   => count(array_filter($programs, static fn ($p) => $p['user'])),
            'can_uninstall' => $canUninstall,
            'hardware'    => $hardware,
            'tickets'     => $tickets,
            'warranty'    => $warranty,
            'options'     => $canUpdate ? self::options() : [],
            'can_update'  => $canUpdate,
            'can_delete'  => $pc->can($id, DELETE) && (int) $f['is_deleted'] === 0,
            'remote_url'  => $remoteUrl,
            'anydesk'     => self::anydesk($inv),
            // Acesso SSH: so pelo IP da VPN (a porta do OpenSSH so abre para a VPN)
            'ssh'         => SshLink::canUse() ? ['link' => SshLink::forHost($network['vpn_ip'], (array) ($inv['accounts'] ?? [])), 'accounts' => SshLink::accounts($network['vpn_ip'], (array) ($inv['accounts'] ?? []), $windows), 'setup' => SshLink::setupUrl()] : null,
            'remote_actions' => $wsAccess && $canUninstall && $inv !== null ? \GlpiPlugin\Ativaworkspace\MachineAction::REMOTE_ACTIONS : [],
            'ws_action'   => $wsAccess ? \GlpiPlugin\Ativaworkspace\Page::href('computer_action') : '',
            'ws_data'     => $wsAccess ? \GlpiPlugin\Ativaworkspace\Page::href('computer_data') : '',
            'new_ticket'  => Session::haveRight('ticket', CREATE) ? TicketForm::newUrl() : '',
            'back'        => ComputersList::url(),
            'action'      => self::url($id),
            'csrf'        => Session::getNewCSRFToken(),
            'css_url'     => Shell::assetUrl('css/app.css'),
        ];
    }

    /**
     * AnyDesk do computador pelo inventario do Workspace. pending = esta instalado,
     * mas o agente ainda nao manda o numero (antes da 1.8.57).
     *
     * @param array<string, mixed>|null $inv
     * @return array{items: list<array<string, string|bool>>, pending: bool}
     */
    private static function anydesk(?array $inv): array
    {
        $out = ['items' => [], 'pending' => false];
        if (!is_array($inv['anydesk'] ?? null)) {
            foreach ((array) ($inv['programs'] ?? []) as $p) {
                if (is_array($p) && stripos((string) ($p['name'] ?? ''), 'anydesk') !== false) {
                    $out['pending'] = true;
                    break;
                }
            }
            return $out;
        }
        foreach ($inv['anydesk'] as $a) {
            $number = is_array($a) ? (string) ($a['id'] ?? '') : '';
            // Vem da maquina: so numero entra no link anydesk:
            if (preg_match('/^[1-9][0-9]{5,14}$/D', $number) !== 1) {
                continue;
            }
            $out['items'][] = [
                'id'        => $number,
                // Como o AnyDesk mostra: 1 234 567 890
                'label'     => number_format((int) $number, 0, '', ' '),
                'alias'     => mb_substr((string) ($a['alias'] ?? ''), 0, 120),
                'installed' => !empty($a['installed']),
                'user'      => mb_substr((string) ($a['user'] ?? ''), 0, 80),
            ];
        }
        return $out;
    }

    private static function canUninstall(): bool
    {
        return class_exists(\GlpiPlugin\Ativaworkspace\MachineAction::class)
            && class_exists(\GlpiPlugin\Ativaworkspace\Page::class)
            && \GlpiPlugin\Ativaworkspace\Page::canAccess('computers')
            && Session::haveRight(\PluginAtivaworkspaceProfile::RIGHT_PROVISION, UPDATE);
    }

    /** Programas da Ativa nao se desinstalam por aqui. */
    private static function isProtected(string $name, string $publisher): bool
    {
        return preg_match('/^ativa\b/i', $name) === 1 || stripos($publisher, 'ativa loca') !== false;
    }

    /**
     * Ultimo heartbeat do Ativa Guardian (pelo computador; sem ele, pelo nome).
     *
     * @return array<string, mixed>|null
     */
    private static function guardian(int $id, string $name): ?array
    {
        global $DB;
        $table = 'glpi_plugin_ativaguardian_machines';
        if (!$DB->tableExists($table)) {
            return null;
        }
        $row = null;
        if ($DB->fieldExists($table, 'computers_id')) {
            $row = $DB->request(['FROM' => $table, 'WHERE' => ['computers_id' => $id], 'ORDER' => 'last_contact DESC', 'LIMIT' => 1])->current();
        }
        if (!is_array($row) && $name !== '') {
            $row = $DB->request(['FROM' => $table, 'WHERE' => ['hostname' => $name], 'ORDER' => 'last_contact DESC', 'LIMIT' => 1])->current();
        }
        if (!is_array($row)) {
            return null;
        }
        $labels = ['wallpaper' => 'Wallpaper', 'updater' => 'Updater', 'remote' => 'Remote', 'glpi_agent' => 'GLPI Agent', 'workspace' => 'Workspace'];
        $components = [['label' => 'Guardian', 'version' => (string) $row['guardian_version'], 'ok' => true, 'status' => 'Funcionando']];
        $ctable = 'glpi_plugin_ativaguardian_components';
        if ($DB->tableExists($ctable)) {
            foreach ($DB->request(['FROM' => $ctable, 'WHERE' => ['machines_id' => (int) $row['id']], 'ORDER' => 'component']) as $c) {
                $st = (string) $c['status'];
                $badge = class_exists(\GlpiPlugin\Ativaguardian\HealthStatus::class) ? \GlpiPlugin\Ativaguardian\HealthStatus::badge($st)[0] : $st;
                $components[] = ['label' => $labels[(string) $c['component']] ?? ucfirst(str_replace('_', ' ', (string) $c['component'])),
                    'version' => (string) $c['version'], 'ok' => $st === 'healthy', 'warn' => in_array($st, ['warning', 'version_outdated', 'unknown'], true), 'status' => $badge];
            }
        }
        $status = (string) $row['overall_status'];
        return [
            'last_contact'     => (string) $row['last_contact'],
            'username'         => (string) $row['username'],
            'guardian_version' => (string) $row['guardian_version'],
            'antivirus'        => (string) $row['antivirus'],
            'last_ip'          => (string) $row['last_ip'],
            'status'           => $status,
            'status_txt'       => class_exists(\GlpiPlugin\Ativaguardian\HealthStatus::class) ? \GlpiPlugin\Ativaguardian\HealthStatus::badge($status)[0] : '',
            'components'       => $components,
        ];
    }

    /**
     * Diagnostico do computador para o chamado (nota do Jarbas): pontos de
     * atencao e o retrato do momento pelo Workspace/Guardian. Sem checar
     * permissao (roda no fim da abertura do chamado, para a nota privada).
     *
     * @return array{name: string, url: string, alerts: list<string>, rows: array<string, string>, top: list<string>, source: string}|null
     */
    public static function diagnosis(int $id, int $ticketId = 0): ?array
    {
        global $DB;
        $pc = new Computer();
        if ($id <= 0 || !$pc->getFromDB($id)) {
            return null;
        }
        $f = $pc->fields;
        $inv = class_exists(\GlpiPlugin\Ativaworkspace\Inventory::class) ? \GlpiPlugin\Ativaworkspace\Inventory::forComputer($id) : null;
        $guardian = self::guardian($id, (string) $f['name']);
        $hw = self::hardware($id);
        $sys = $inv['system'] ?? [];
        $net = $inv['network'] ?? [];
        $vpn = is_array($net['vpn'] ?? null) ? $net['vpn'] : [];
        $wifi = is_array($net['wifi'] ?? null) ? $net['wifi'] : [];
        $alerts = [];
        $rows = [];

        // Situacao: ultimo contato de qualquer agente
        $lastSeen = (string) ($guardian['last_contact'] ?? '');
        if ($inv !== null && ($lastSeen === '' || strtotime((string) $inv['reported_at']) > strtotime($lastSeen))) {
            $lastSeen = (string) $inv['reported_at'];
        }
        if ($lastSeen === '') {
            $rows['Situação'] = 'Sem agente da Ativa (Workspace/Guardian) neste computador';
            $alerts[] = 'Sem dados dos agentes: só o cadastro do GLPI está disponível.';
        } elseif (strtotime($lastSeen) >= time() - self::ONLINE_SECONDS) {
            $rows['Situação'] = 'Ligado agora';
        } else {
            $rows['Situação'] = 'Desligado ou sem rede · último contato ' . self::when($lastSeen);
            if (strtotime($lastSeen) < time() - 86400) {
                $alerts[] = 'Sem contato dos agentes desde ' . self::when($lastSeen) . ' (desligado, sem rede ou agente parado).';
            }
        }

        // Quem usa
        $person = ComputersList::personFor($id, (string) $f['name']);
        $windows = (string) ($inv['windows_user'] ?? '') ?: self::shortUser((string) ($guardian['username'] ?? '') ?: (string) $f['contact']);
        $who = array_filter([$person['name'] !== '' ? $person['name'] . ' (VPN)' : '', $windows !== '' ? 'Windows: ' . $windows : '']);
        if ($who !== []) {
            $rows['Quem usa'] = implode(' · ', $who);
        }

        // Sistema e tempo ligado
        $os = '';
        $osRow = $DB->request([
            'SELECT'    => ['o.name AS os', 'v.name AS version'],
            'FROM'      => 'glpi_items_operatingsystems AS io',
            'LEFT JOIN' => [
                'glpi_operatingsystems AS o'        => ['ON' => ['io' => 'operatingsystems_id', 'o' => 'id']],
                'glpi_operatingsystemversions AS v' => ['ON' => ['io' => 'operatingsystemversions_id', 'v' => 'id']],
            ],
            'WHERE'     => ['io.itemtype' => 'Computer', 'io.items_id' => $id],
            'LIMIT'     => 1,
        ])->current();
        if (is_array($osRow)) {
            $os = trim((string) preg_replace('/^Microsoft\s+/i', '', (string) $osRow['os']) . ' ' . (string) $osRow['version']);
        }
        if ($os !== '') {
            $rows['Sistema'] = $os;
            if (preg_match('/windows\s*10/i', $os) === 1) {
                $alerts[] = 'Windows 10 (sem suporte da Microsoft).';
            }
        }
        if (isset($sys['uptime_hours'])) {
            $up = (float) $sys['uptime_hours'];
            $rows['Ligado há'] = self::uptime($up);
            if ($up >= 24 * 7) {
                $alerts[] = 'Ligado há ' . self::uptime($up) . ' sem reiniciar: reiniciar pode resolver lentidão.';
            }
        }

        // Hardware
        $hwTxt = array_filter([$hw['cpu_text'], $hw['memory_text'] !== '' ? $hw['memory_text'] . ' de memória' : '']);
        $model = trim((string) \Dropdown::getDropdownName('glpi_computermodels', (int) $f['computermodels_id']));
        if ($model !== '' && $model !== '&nbsp;') {
            array_unshift($hwTxt, $model);
        }
        if ($hwTxt !== []) {
            $rows['Equipamento'] = implode(' · ', $hwTxt);
        }

        // Uso no ultimo envio
        $use = [];
        if (isset($sys['cpu_percent'])) {
            $cpu = (int) round((float) $sys['cpu_percent']);
            $use[] = 'CPU ' . $cpu . '%';
            if ($cpu >= 90) {
                $alerts[] = 'Processador em ' . $cpu . '% no último envio.';
            }
        }
        if (isset($sys['ram_percent'])) {
            $ram = (int) round((float) $sys['ram_percent']);
            $total = isset($sys['ram_total_mb']) ? ' de ' . round((float) $sys['ram_total_mb'] / 1024) . ' GB' : '';
            $use[] = 'memória ' . $ram . '%' . $total;
            if ($ram >= 90) {
                $alerts[] = 'Memória em ' . $ram . '%' . $total . ' no último envio.';
            }
        }
        if ($use !== []) {
            $rows['Uso agora'] = implode(' · ', $use) . ($inv !== null ? ' (' . self::when((string) $inv['reported_at']) . ')' : '');
        }

        // Discos
        $disks = [];
        foreach ($inv['disks'] ?? [] as $d) {
            if (!is_array($d)) {
                continue;
            }
            $p = (int) round((float) ($d['percent'] ?? 0));
            $free = round((float) ($d['free_gb'] ?? 0));
            $drive = (string) ($d['drive'] ?? '');
            $disks[] = $drive . ' ' . $p . '% usado (' . $free . ' GB livres)';
            if ($p >= 90) {
                $alerts[] = 'Disco ' . $drive . ' quase cheio: ' . $p . '% usado, ' . $free . ' GB livres.';
            }
        }
        if ($disks === []) {
            foreach ($hw['volumes'] as $v) {
                $disks[] = $v['name'] . ' ' . $v['percent'] . '% usado (' . $v['free'] . ' livres)';
            }
        }
        if ($disks !== []) {
            $rows['Discos'] = implode(' · ', $disks);
        }

        // Rede
        $netTxt = [];
        $conn = self::connection($net, $wifi);
        if ($conn !== '') {
            $netTxt[] = $conn;
            if (isset($wifi['signal']) && $wifi['signal'] !== null && (int) $wifi['signal'] < 40) {
                $alerts[] = 'Sinal do Wi-Fi fraco (' . (int) $wifi['signal'] . '%).';
            }
        }
        if (isset($vpn['connected'])) {
            $netTxt[] = $vpn['connected'] ? 'VPN conectada' . (($vpn['ip'] ?? '') !== '' ? ' (' . $vpn['ip'] . ')' : '') : 'VPN desconectada';
        }
        if (isset($net['latency_ms']) && $net['latency_ms'] !== null) {
            $lat = (int) $net['latency_ms'];
            $netTxt[] = 'latência ' . $lat . ' ms';
            if ($lat >= 200) {
                $alerts[] = 'Latência alta até o servidor (' . $lat . ' ms).';
            }
        }
        if ($netTxt !== []) {
            $rows['Rede'] = implode(' · ', $netTxt);
        }

        // Antivirus e agentes
        if ($guardian !== null) {
            $av = trim((string) $guardian['antivirus']);
            $rows['Antivírus'] = $av !== '' ? $av : 'não informado';
            if ($av === '' || preg_match('/desativ|desliga|disabled|off|nenhum|none|expir/i', $av) === 1) {
                $alerts[] = 'Antivírus: ' . ($av !== '' ? $av : 'não encontrado') . '.';
            }
            $bad = [];
            foreach ($guardian['components'] as $c) {
                if (empty($c['ok'])) {
                    $bad[] = $c['label'] . ' (' . $c['status'] . ')';
                }
            }
            $rows['Agentes'] = $bad === [] ? 'Todos funcionando' : implode(', ', $bad);
            if ($bad !== []) {
                $alerts[] = 'Agentes com problema: ' . implode(', ', $bad) . '.';
            }
        }

        // Chamados anteriores do mesmo computador (30 dias)
        $prev = [];
        foreach (self::tickets($id) as $t) {
            // So chamados: melhoria ligada ao computador nao e defeito
            if (!$t['imp'] && $t['id'] !== $ticketId && $t['date'] !== '' && strtotime(str_replace('/', '-', $t['date'])) >= strtotime('-30 days')) {
                $prev[] = '#' . $t['number'];
            }
        }
        if ($prev !== []) {
            $rows['Chamados em 30 dias'] = implode(', ', $prev);
            if (count($prev) >= 2) {
                $alerts[] = (count($prev) + 1) . 'º chamado deste computador em 30 dias (' . implode(', ', $prev) . ').';
            }
        }

        // Programas que mais usam memoria
        $top = [];
        foreach (array_slice((array) ($inv['processes'] ?? []), 0, 5) as $p) {
            if (is_array($p) && ($p['name'] ?? '') !== '') {
                $top[] = (string) $p['name'] . ' (' . self::mb((int) ($p['ram_mb'] ?? 0)) . ')';
            }
        }

        $label = (string) $f['name'] . (trim((string) $f['otherserial']) !== '' && $f['otherserial'] !== $f['name'] ? ' (patrimônio ' . $f['otherserial'] . ')' : '');
        return ['name' => $label, 'url' => self::url($id), 'alerts' => $alerts, 'rows' => $rows, 'top' => $top,
            'source' => $inv !== null ? 'Ativa Workspace' . ($guardian !== null ? ' e Ativa Guardian' : '') : ($guardian !== null ? 'Ativa Guardian' : 'cadastro do GLPI')];
    }

    /** @return list<array<string, mixed>> */
    private static function glpiSoftware(int $id): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['s.name', 'v.name AS version', 'm.name AS publisher', 'isv.date_install'],
            'FROM'      => 'glpi_items_softwareversions AS isv',
            'INNER JOIN' => [
                'glpi_softwareversions AS v' => ['ON' => ['isv' => 'softwareversions_id', 'v' => 'id']],
                'glpi_softwares AS s'        => ['ON' => ['v' => 'softwares_id', 's' => 'id']],
            ],
            'LEFT JOIN' => ['glpi_manufacturers AS m' => ['ON' => ['s' => 'manufacturers_id', 'm' => 'id']]],
            'WHERE'     => ['isv.itemtype' => 'Computer', 'isv.items_id' => $id, 'isv.is_deleted' => 0],
        ]) as $r) {
            $out[] = ['name' => (string) $r['name'], 'version' => (string) $r['version'], 'publisher' => (string) $r['publisher'],
                'user' => false, 'scope' => '', 'key' => '', 'protected' => false, 'can' => false, 'status' => '', 'message' => ''];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function hardware(int $id): array
    {
        global $DB;
        $kinds = [
            ['glpi_items_deviceprocessors', 'glpi_deviceprocessors', 'deviceprocessors_id', 'Processador', 'ti-cpu', 'nbcores'],
            ['glpi_items_devicememories', 'glpi_devicememories', 'devicememories_id', 'Memória', 'ti-device-sd-card', 'size'],
            ['glpi_items_deviceharddrives', 'glpi_deviceharddrives', 'deviceharddrives_id', 'Disco', 'ti-database', 'capacity'],
            ['glpi_items_devicegraphiccards', 'glpi_devicegraphiccards', 'devicegraphiccards_id', 'Placa de vídeo', 'ti-device-desktop', 'memory'],
            ['glpi_items_devicenetworkcards', 'glpi_devicenetworkcards', 'devicenetworkcards_id', 'Placa de rede', 'ti-network', 'mac'],
            ['glpi_items_devicefirmwares', 'glpi_devicefirmwares', 'devicefirmwares_id', 'BIOS / firmware', 'ti-chip', ''],
        ];
        $parts = [];
        $cpu = '';
        $memMb = 0;
        foreach ($kinds as [$items, $devices, $fk, $label, $icon, $extra]) {
            if (!$DB->tableExists($items)) {
                continue;
            }
            $select = ['d.designation', 'm.name AS maker'];
            if ($extra !== '') {
                $select[] = 'i.' . $extra . ' AS extra';
            }
            foreach ($DB->request([
                'SELECT'    => $select,
                'FROM'      => $items . ' AS i',
                'INNER JOIN' => [$devices . ' AS d' => ['ON' => ['i' => $fk, 'd' => 'id']]],
                'LEFT JOIN' => ['glpi_manufacturers AS m' => ['ON' => ['d' => 'manufacturers_id', 'm' => 'id']]],
                'WHERE'     => ['i.itemtype' => 'Computer', 'i.items_id' => $id, 'i.is_deleted' => 0],
            ]) as $r) {
                $x = (string) ($r['extra'] ?? '');
                $detail = match ($extra) {
                    'nbcores'  => (int) $x > 0 ? $x . ' núcleos' : '',
                    'size', 'capacity', 'memory' => (int) $x > 0 ? self::mb((int) $x) : '',
                    'mac'      => strtoupper($x),
                    default    => '',
                };
                if ($extra === 'size') {
                    $memMb += (int) $x;
                }
                if ($extra === 'nbcores' && $cpu === '') {
                    $cpu = trim((string) $r['designation']) . ($detail !== '' ? ' · ' . $detail : '');
                }
                $parts[] = ['kind' => $label, 'icon' => $icon, 'name' => trim((string) $r['designation']), 'maker' => (string) $r['maker'], 'detail' => $detail];
            }
        }
        $volumes = [];
        foreach ($DB->request([
            'SELECT' => ['name', 'mountpoint', 'totalsize', 'freesize'],
            'FROM'   => 'glpi_items_disks',
            'WHERE'  => ['itemtype' => 'Computer', 'items_id' => $id, 'is_deleted' => 0],
            'ORDER'  => 'mountpoint',
        ]) as $r) {
            $total = (int) $r['totalsize'];
            $used = $total > 0 ? (int) round(100 * ($total - (int) $r['freesize']) / $total) : 0;
            $volumes[] = ['name' => (string) ($r['mountpoint'] ?: $r['name']), 'total' => self::mb($total), 'free' => self::mb((int) $r['freesize']),
                'percent' => $used, 'tone' => self::tone($used)];
        }
        return ['parts' => $parts, 'volumes' => $volumes, 'cpu_text' => $cpu, 'memory_text' => $memMb > 0 ? self::mb($memMb) : ''];
    }

    /** Chamados e melhorias ligados ao computador (imp separa). @return list<array<string, mixed>> */
    private static function tickets(int $id): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 't.status', 't.date'],
            'FROM'       => 'glpi_items_tickets AS it',
            'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['it' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => ['it.itemtype' => 'Computer', 'it.items_id' => $id, 't.is_deleted' => 0],
            'ORDER'      => 't.date DESC',
            'LIMIT'      => 100,
        ]) as $r) {
            $st = (int) $r['status'];
            $out[] = ['imp' => Improvements::isImprovement((int) $r['id']), 'id' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => Statuses::STATUS[Statuses::status($st, '', Statuses::isCancelled((int) $r['id']))][0] ?? '',
                'open' => !in_array($st, [5, 6], true), 'date' => $r['date'] ? date('d/m/Y', strtotime((string) $r['date'])) : '',
                'number' => TicketNumbers::of((int) $r['id']), 'url' => TicketView::url((int) $r['id'])];
        }
        return $out;
    }

    /** Resumo de compra e garantia (Infocom) e contratos. @return array<string, mixed> */
    private static function warranty(int $id): array
    {
        global $DB;
        $info = new \Infocom();
        $f = $info->getFromDBforDevice('Computer', $id) ? $info->fields : [];
        $d = static fn (string $k): string => !empty($f[$k]) ? date('d/m/Y', strtotime((string) $f[$k])) : '';
        $start = (string) (($f['warranty_date'] ?? '') ?: ($f['buy_date'] ?? ''));
        $months = (int) ($f['warranty_duration'] ?? 0);
        $end = $start !== '' && $months > 0 ? date('Y-m-d', strtotime($start . ' +' . $months . ' months')) : '';
        $label = 'Sem garantia informada';
        $tone = 'muted';
        if ($end !== '') {
            $days = (int) floor((strtotime($end) - strtotime(date('Y-m-d'))) / 86400);
            if ($days < 0) {
                [$label, $tone] = ['Vencida em ' . date('d/m/Y', strtotime($end)), 'red'];
            } else {
                $m = intdiv($days, 30);
                $left = $m >= 12 ? intdiv($m, 12) . ($m >= 24 ? ' anos' : ' ano') . ($m % 12 ? ' e ' . ($m % 12) . ($m % 12 > 1 ? ' meses' : ' mês') : '') : ($m > 0 ? $m . ($m > 1 ? ' meses' : ' mês') : $days . ' dias');
                [$label, $tone] = ['Até ' . date('d/m/Y', strtotime($end)) . ' · ' . $left, $days <= 30 ? 'orange' : 'green'];
            }
        }
        $contracts = [];
        foreach ($DB->request([
            'SELECT'     => ['c.id', 'c.name', 'c.num'],
            'FROM'       => 'glpi_contracts_items AS ci',
            'INNER JOIN' => ['glpi_contracts AS c' => ['ON' => ['ci' => 'contracts_id', 'c' => 'id']]],
            'WHERE'      => ['ci.itemtype' => 'Computer', 'ci.items_id' => $id, 'c.is_deleted' => 0],
        ]) as $r) {
            $contracts[] = ['name' => (string) $r['name'] . ((string) $r['num'] !== '' ? ' · ' . $r['num'] : ''), 'url' => ContractPage::url((int) $r['id'])];
        }
        $supplier = (int) ($f['suppliers_id'] ?? 0) > 0 ? (string) \Dropdown::getDropdownName('glpi_suppliers', (int) $f['suppliers_id']) : '';
        return [
            'label'     => $label,
            'tone'      => $tone,
            'buy'       => $d('buy_date'),
            'supplier'  => $supplier,
            'value'     => (float) ($f['value'] ?? 0) > 0 ? 'R$ ' . number_format((float) $f['value'], 2, ',', '.') : '',
            'bill'      => (string) ($f['bill'] ?? ''),
            'months'    => $months,
            'contracts' => $contracts,
        ];
    }

    /** Listas da edicao. @return array<string, array<int, string>> */
    private static function options(): array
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
        foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1, 'is_deleted' => 0], 'ORDER' => ['firstname', 'realname']]) as $r) {
            $n = UserNames::clean(trim((string) $r['firstname'] . ' ' . (string) $r['realname'])) ?: (string) $r['name'];
            $people[(int) $r['id']] = $n;
        }
        asort($people, SORT_NATURAL | SORT_FLAG_CASE);
        $states = $DB->fieldExists('glpi_states', 'is_visible_computer') ? $map('glpi_states', ['is_visible_computer' => 1], 'completename') : $map('glpi_states', [], 'completename');
        return [
            'types'     => $map('glpi_computertypes'),
            'makers'    => $map('glpi_manufacturers'),
            'models'    => $map('glpi_computermodels'),
            'states'    => $states,
            'locations' => $map('glpi_locations', [], 'completename'),
            'groups'    => $map('glpi_groups', $DB->fieldExists('glpi_groups', 'is_itemgroup') ? ['is_itemgroup' => 1] : [], 'completename'),
            'people'    => $people,
        ];
    }

    private static function connection(array $net, array $wifi): string
    {
        $kind = (string) ($net['connection'] ?? '');
        if ($kind === 'wifi') {
            $txt = 'Wi-Fi';
            if (($wifi['ssid'] ?? '') !== '') {
                $txt .= ' “' . self::fixText((string) $wifi['ssid']) . '”';
            }
            if (isset($wifi['signal']) && $wifi['signal'] !== null) {
                $txt .= ' · ' . (int) $wifi['signal'] . '%';
            }
            return $txt;
        }
        if ($kind === 'ethernet') {
            return 'Cabo' . (($net['speed'] ?? '') !== '' ? ' · ' . $net['speed'] : '');
        }
        return '';
    }

    /**
     * Texto que veio do Windows com acento quebrado ("LocaÃ§Ã£o" -> "Locação"):
     * UTF-8 lido como Windows-1252, as vezes duas vezes.
     */
    private static function fixText(string $t): string
    {
        for ($i = 0; $i < 3 && preg_match('/[ÃÂ]/u', $t) === 1; $i++) {
            $fixed = mb_convert_encoding($t, 'Windows-1252', 'UTF-8');
            if ($fixed === $t || !mb_check_encoding($fixed, 'UTF-8') || str_contains($fixed, '?')) {
                break;
            }
            $t = $fixed;
        }
        return $t;
    }

    private static function tone(int $p): string
    {
        return $p >= 90 ? 'bad' : ($p >= 75 ? 'warn' : 'ok');
    }

    private static function uptime(float $hours): string
    {
        $h = (int) round($hours);
        if ($h < 1) {
            return 'menos de 1 h';
        }
        $days = intdiv($h, 24);
        $rest = $h % 24;
        return $days > 0 ? $days . ($days > 1 ? ' dias' : ' dia') . ($rest ? ', ' . $rest . ' h' : '') : $h . ' h';
    }

    private static function mb(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1, ',', '.'), '0'), ',') . ' GB' : $mb . ' MB';
    }

    /** "hoje, 09:41", "ontem, 18:02" ou "05/12/2026 14:10". */
    private static function when(string $date): string
    {
        $t = strtotime($date);
        if ($t === false || $date === '') {
            return '';
        }
        if (time() - $t < 3600 && time() >= $t) {
            $m = (int) floor((time() - $t) / 60);
            return $m < 1 ? 'agora' : 'há ' . $m . ' min';
        }
        $day = date('Y-m-d', $t);
        if ($day === date('Y-m-d')) {
            return 'hoje, ' . date('H:i', $t);
        }
        if ($day === date('Y-m-d', strtotime('-1 day'))) {
            return 'ontem, ' . date('H:i', $t);
        }
        return date('d/m/Y H:i', $t);
    }

    private static function shortUser(string $user): string
    {
        $user = trim($user);
        if (str_contains($user, '\\')) {
            $user = substr($user, strrpos($user, '\\') + 1);
        }
        if (str_contains($user, '@')) {
            $user = substr($user, 0, strpos($user, '@'));
        }
        return $user;
    }

    private static function initials(string $name): string
    {
        $w = preg_split('/[\s.]+/', trim($name)) ?: [];
        $w = array_values(array_filter($w, static fn ($x) => $x !== ''));
        if ($w === []) {
            return '?';
        }
        $first = mb_substr($w[0], 0, 1);
        $last = count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : '';
        return mb_strtoupper($first . $last);
    }

    /**
     * Entregar o computador para outra pessoa (ou devolver ao estoque): muda o
     * usuario e o status Em uso / Em estoque, como no celular.
     */
    public static function give(Computer $pc, array $post): string
    {
        $user = max(0, (int) ($post['users_id'] ?? 0));
        $input = ['id' => (int) $pc->getID(), 'users_id' => $user];
        $state = $user > 0 ? UseTerms::stateByName(['Em uso', 'Ativo']) : UseTerms::stateByName(['Em estoque', 'Estoque']);
        if ($state > 0) {
            $input['states_id'] = $state;
        }
        $pc->update($input);
        return $user > 0 ? 'Computador entregue para ' . UserNames::clean((string) getUserName($user)) . '.' : 'Computador devolvido ao estoque.';
    }
}
