<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Glpi\RichText\RichText;
use Html;
use ITILFollowup;
use ITILSolution;
use PendingReason_Item;
use Session;
use Ticket;
use Ticket_User;
use TicketValidation;
use User;

/**
 * Tela do chamado para os atendentes: conversa grande (com resposta e nota
 * interna), situacao do chamado (status + motivo de pendencia), atendentes,
 * aprovacao simples e finalizacao. Abas do GLPI que ficaram: itens, custos,
 * projetos, problemas, contratos e estatisticas.
 */
final class TicketView
{
    /** Abas: chave => [titulo, icone, aba do GLPI ou null]. */
    public const TABS = [
        'chat'      => ['Conversa', 'ti-messages', null],
        'log'       => ['Log de alterações', 'ti-history', null],
        'items'     => ['Itens', 'ti-package', 'Item_Ticket$1'],
        'costs'     => ['Custos', 'ti-currency-dollar', 'TicketCost$1'],
        'projects'  => ['Projetos', 'ti-briefcase', 'Itil_Project$1'],
        'problems'  => ['Problemas', 'ti-alert-triangle', 'Problem_Ticket$1'],
        'contracts' => ['Contratos', 'ti-file-certificate', 'Ticket_Contract$1'],
        'documents' => ['Documentos', 'ti-files', 'Document_Item$1'],
        'stats'     => ['Estatísticas', 'ti-chart-bar', 'Ticket$4'],
    ];

    /**
     * Fechar sem o aceite do solicitante: desligado a pedido (toda melhoria, mesmo finalizada
     * pelo gestor do T.I., volta a esperar a aprovacao da entrega). Mantido para religar se precisar.
     */
    public static function closesDirect(int $ticketId, int $userId): bool
    {
        return false;
    }

    /** Situacoes que o atendente escolhe (Finalizado e pelo botao Finalizar). */
    /** Status que o atendente escolhe (a situacao vem dos atendentes vinculados). */
    /** Status que o atendente escolhe (Concluido = Finalizar; Cancelado = usuario encerrou). */
    private const STATUSES = ['backlog', 'running', 'waiting_user', 'waiting_third', 'waiting_approval'];

    public static function url(int $id, string $tab = 'chat'): string
    {
        return Shell::url('/front/ticket.view.php?id=' . $id . ($tab !== 'chat' ? '&tab=' . rawurlencode($tab) : ''));
    }

    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*o\b/iu', '', $name));
    }

    /** Foto do usuario (miniatura do GLPI) ou vazio, para os avatares da tela. */
    public static function avatar(int $userId): string
    {
        static $cache = [];
        if ($userId <= 0) {
            return '';
        }
        if (!array_key_exists($userId, $cache)) {
            $u = new User();
            $pic = $u->getFromDB($userId) ? (string) ($u->fields['picture'] ?? '') : '';
            // Foto inteira: a enviada pelo perfil do Self-Service nao tem miniatura (_min).
            global $CFG_GLPI;
            $cache[$userId] = $pic !== '' ? $CFG_GLPI['root_doc'] . '/front/document.send.php?file=_pictures/' . $pic : '';
        }
        return $cache[$userId];
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: ['?'];
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));
    }

    /** Usuarios que podem atender: "Nome - Ativa Locacao" com direito de receber chamado. */
    public static function technicians(): array
    {
        global $DB;
        $out = [];
        $req = [
            'SELECT'          => ['u.id', 'u.realname', 'u.firstname', 'u.name'],
            'DISTINCT'        => true,
            'FROM'            => 'glpi_users AS u',
            'INNER JOIN'      => [
                'glpi_profiles_users AS pu' => ['ON' => ['pu' => 'users_id', 'u' => 'id']],
                'glpi_profilerights AS pr'  => ['ON' => ['pr' => 'profiles_id', 'pu' => 'profiles_id']],
            ],
            'WHERE'           => [
                'u.is_active'  => 1,
                'u.is_deleted' => 0,
                'pr.name'      => 'ticket',
                new \Glpi\DBAL\QueryExpression('(' . $DB->quoteName('pr.rights') . ' & ' . Ticket::OWN . ') > 0'),
            ],
            'ORDER'           => ['u.realname', 'u.firstname'],
        ];
        foreach ($DB->request($req) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            if (stripos((string) $u['realname'] . ' ' . (string) $u['firstname'], 'Ativa Loca') === false) {
                continue;
            }
            $out[(int) $u['id']] = self::cleanName((string) getUserName((int) $u['id'])) ?: $full;
        }
        asort($out);
        return $out;
    }

    /** @return array<string, mixed> */
    public static function viewData(Ticket $ticket, string $tab): array
    {
        TicketCategories::numberModules();
        global $DB, $CFG_GLPI;
        $id = (int) $ticket->getID();
        $f = $ticket->fields;
        $me = (int) Session::getLoginUserID();
        $canUpdate = $ticket->canUpdateItem();

        // Atores
        $actors = [1 => [], 2 => [], 3 => []];
        foreach ($DB->request(['FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id]]) as $a) {
            $actors[(int) $a['type']][] = ['link_id' => (int) $a['id'], 'id' => (int) $a['users_id'], 'name' => self::cleanName((string) getUserName((int) $a['users_id'])), 'avatar' => self::avatar((int) $a['users_id'])];
        }
        $groupsAssigned = [];
        foreach ($DB->request(['SELECT' => ['g.name'], 'FROM' => 'glpi_groups_tickets AS gt', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gt' => 'groups_id', 'g' => 'id']]], 'WHERE' => ['gt.tickets_id' => $id, 'gt.type' => 2]]) as $g) {
            $groupsAssigned[] = (string) $g['name'];
        }
        $requesterIds = array_column($actors[1], 'id');

        // Situacao
        $reasonRow = $DB->request(['SELECT' => ['r.name'], 'FROM' => 'glpi_pendingreasons_items AS pi', 'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]], 'WHERE' => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $id]])->current();
        // Situacao = quem esta com o chamado; Status = em que pe esta o trabalho.
        $statusKey = Statuses::status((int) $f['status'], (string) ($reasonRow['name'] ?? ''), (int) $f['status'] >= 5 && Statuses::isCancelled($id));
        $situation = Statuses::situation((int) $f['status'], $actors[2] !== [] || $groupsAssigned !== []);
        $statuses = [];
        foreach (self::STATUSES as $key) {
            $statuses[] = ['key' => $key, 'label' => Statuses::STATUS[$key][0], 'tone' => Statuses::STATUS[$key][1]];
        }

        // Requerente (primeiro)
        $requester = null;
        if ($requesterIds !== []) {
            $u = new User();
            if ($u->getFromDB($requesterIds[0])) {
                $name = self::cleanName((string) getUserName($requesterIds[0]));
                $dept = $DB->request(['SELECT' => ['g.name'], 'FROM' => 'glpi_groups_users AS gu', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]], 'WHERE' => ['gu.users_id' => $requesterIds[0]], 'LIMIT' => 1])->current();
                $requester = [
                    'name'     => $name,
                    'initials' => self::initials($name),
                    'avatar'   => self::avatar((int) $requesterIds[0]),
                    'email'    => \UserEmail::getDefaultForUser($requesterIds[0]),
                    'phone'    => (string) ($u->fields['phone'] ?: $u->fields['mobile']),
                    'dept'     => (string) ($dept['name'] ?? ''),
                    'location' => $u->fields['locations_id'] ? \Dropdown::getDropdownName('glpi_locations', (int) $u->fields['locations_id']) : '',
                ];
            }
        }

        $kindRow = $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')
            ? $DB->request(['SELECT' => 'kind', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['tickets_id' => $id]])->current()
            : null;
        $kind = (string) ($kindRow['kind'] ?? ((int) $f['type'] === 1 ? 'incident' : 'service'));

        $improvement = Improvements::summary($id, (int) Session::getLoginUserID());
        $tabs = [];
        foreach (self::TABS as $key => [$label, $icon]) {
            // Melhoria: so Conversa, Documentos e Log de alteracoes (tela mais limpa).
            if ($improvement !== null && !in_array($key, ['chat', 'documents', 'log'], true)) {
                continue;
            }
            $tabs[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => self::url($id, $key), 'active' => $key === $tab];
        }

        $techs = self::technicians();
        $assignedIds = array_column($actors[2], 'id');
        $validations = self::validations($id);

        $data = [
            'id'            => $id,
            'title'         => (string) $f['name'],
            'tab'           => $tab,
            'tabs'          => $tabs,
            // Melhoria volta para a lista de Melhorias.
            'back'          => $improvement !== null ? Improvements::url() : TicketsList::url(),
            'action'        => self::url($id, $tab),
            'csrf'          => Session::getNewCSRFToken(),
            'css_url'       => Shell::assetUrl('css/app.css'),
            'situation'     => $situation,
            'sit_label'     => Statuses::SITUATIONS[$situation][0],
            'sit_tone'      => Statuses::SITUATIONS[$situation][1],
            'statuses'      => $statuses,
            'status_key'    => $statusKey,
            'status_label'  => Statuses::STATUS[$statusKey][0],
            'status_tone'   => Statuses::STATUS[$statusKey][1],
            'is_open'       => (int) $f['status'] < 5,
            'is_solved'     => (int) $f['status'] === 5,
            // Nota que o solicitante deu ao aprovar a entrega (1 a 5)
            'rating'        => People::rating($id),
            'can_update'    => $canUpdate,
            // Onboarding: botao para criar o acesso Microsoft (Ativa Usuarios)
            'account'       => \Plugin::isPluginActive('ativausuarios') && class_exists(\GlpiPlugin\Ativausuarios\Requests::class) ? \GlpiPlugin\Ativausuarios\Requests::ticketButton($ticket) : null,
            'can_delete'    => $ticket->canPurgeItem(),
            'delete_url'    => Shell::url('/front/tickets.delete.php'),
            'can_reply'     => (int) $f['status'] < 6 && ITILFollowup::canCreate(),
            'category'      => str_replace(' > ', ' › ', (string) \Dropdown::getDropdownName('glpi_itilcategories', (int) $f['itilcategories_id'])),
            'categories_id' => (int) $f['itilcategories_id'],
            'cat_split'     => TicketCategories::split((int) $f['itilcategories_id']),
            'module'        => TicketCategories::module($id),
            'modules'       => TicketCategories::MODULES,
            'protheus'      => TicketCategories::PROTHEUS,
            'priority'      => (int) $f['priority'],
            'priorities'    => TicketForm::PRIORITIES,
            'priority_label' => Ticket::getPriorityName((int) $f['priority']),
            // Inicio e fim reais (mostrados no cabecalho da melhoria)
            'real_start'    => !empty($f['takeintoaccountdate']) ? date('d/m/Y', strtotime((string) $f['takeintoaccountdate'])) : '',
            'real_end'      => ($f['solvedate'] ?: $f['closedate']) ? date('d/m/Y', strtotime((string) ($f['solvedate'] ?: $f['closedate']))) : '',
            'kind'          => $kind,
            'kinds'         => TicketCategories::kindOptions() + ((string) $kind === 'project' ? ['project' => 'Projeto'] : []),
            // dd/mm/aaaa hh:mm; importada da planilha nao tem hora real, so a data
            'date'          => $f['date'] ? date(str_contains((string) $f['content'], 'Importado da planilha') ? 'd/m/Y' : 'd/m/Y H:i', strtotime((string) $f['date'])) : '',
            'requester'     => $requester,
            'requesters'    => $actors[1],
            'assigned'      => $actors[2],
            'observers'     => $actors[3],
            'responsible'   => $actors[2][0] ?? null,
            'awaiting_delivery' => (int) $f['status'] === Ticket::SOLVED,
            'requester_picker' => $canUpdate ? PeoplePicker::select('requester_id', [(int) ($requesterIds[0] ?? 0)]) : '',
            'tech_all'      => $techs + (isset($actors[2][0]) ? [$actors[2][0]['id'] => $actors[2][0]['name']] : []),
            'viewer_picker' => $canUpdate ? PeoplePicker::select('users_id', [], false,
                array_merge(array_column($actors[1], 'id'), array_column($actors[2], 'id'), array_column($actors[3], 'id')),
                'Adicionar visualizador') : '',
            'groups'        => $groupsAssigned,
            'i_am_assigned' => in_array($me, $assignedIds, true),
            // Com outro responsavel: sem assumir, trocar responsavel nem responder (so o gestor do T.I.)
            'locked_by'     => $lockedBy = self::lockedBy($id, $me),
            'reply_locked'  => $lockedBy !== '' && !self::isRequester($id, $me),
            'techs'         => array_diff_key($techs, array_flip($assignedIds)),
            'validators'    => $techs + self::managers(),
            'validations'   => $validations,
            'improvement'   => $improvement,
            // Sugestao da Janet enquanto ninguem assumiu (so T.I.)
            'triage'        => $tab === 'chat' && $improvement === null ? DeskJanet::triage($ticket) : null,
            // Validacao da 1a resposta: aviso na caixa de resposta e card com a avaliacao
            'first_reply'   => $tab === 'chat' && $improvement === null ? FirstReply::composer($ticket) : '',
            'first_reply_card' => $tab === 'chat' && $improvement === null ? FirstReply::card($ticket) : null,
            'remote_url'    => RemoteAccess::available() ? Shell::url('/front/remote.php') : '',
            'remote_js'     => Shell::assetUrl('js/remote.js'),
            'first_reply_url' => Shell::url('/front/first_reply.php'),
            // Numero proprio do chamado (#1, #2...), o ID do GLPI fica so nos links
            'number'        => TicketNumbers::of($id),
            'was'           => $improvement === null ? TicketNumbers::was($id) : '',
            'tomticket'     => TomTicket::linkOf($id),
            'sla'           => $improvement === null && !Statuses::isCancelled($id) ? Sla::info($f, Sla::states([$id])[$id] ?? null) : null,
            // Barra de fases so no Self-Service (no Super-Admin o SLA e o status bastam)
            'phases'        => null,
            'can_validate'  => TicketValidation::canCreate(),
            'category_tree' => TicketForm::tree(),
            'kind_map'      => TicketCategories::kindMap(),
        ];

        if ($tab === 'log') {
            $data['changelog'] = ImprovementLog::entries($ticket);
            return $data;
        }

        $glpiTab = self::TABS[$tab][2] ?? null;
        if ($glpiTab !== null) {
            $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
            $data['tab_url'] = $root . '/ajax/common.tabs.php?' . http_build_query([
                '_target'   => $root . '/front/ticket.form.php',
                '_itemtype' => 'Ticket',
                '_glpi_tab' => $glpiTab,
                'id'        => $id,
            ]);
            return $data;
        }

        $data['timeline'] = self::timeline($ticket, $requesterIds);
        $data['editor_html'] = Html::textarea([
            'name'              => 'content',
            'value'             => '',
            'enable_richtext'   => true,
            'enable_fileupload' => true,
            'enable_images'     => true,
            'rows'              => 2,
            'display'           => false,
        ]);
        $data['direct_close'] = self::closesDirect($id, (int) Session::getLoginUserID());
        try {
            $data['quick'] = $data['can_reply'] ? QuickReplies::forTicket($ticket, (int) Session::getLoginUserID()) : null;
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Respostas prontas (chamado #' . $id . '): ' . $e->getMessage() . "\n");
            $data['quick'] = null;
        }
        $data['solution_html'] = Html::textarea([
            'name'            => 'solution',
            // Texto padrao da solucao (pode ser editado)
            'value'           => '<p>' . (Improvements::isImprovement($id) ? 'Melhoria finalizada.' : 'Chamado finalizado.') . '</p>',
            'enable_richtext' => true,
            'enable_fileupload' => true,
            'enable_images'   => false,
            'rows'            => 4,
            'display'         => false,
        ]);
        return $data;
    }

    /** Gestores (quem tem perfil de aprovacao) que nao sao atendentes: entram na lista de aprovadores. */
    private static function managers(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['u.id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_users AS u',
            'INNER JOIN' => [
                'glpi_profiles_users AS pu' => ['ON' => ['pu' => 'users_id', 'u' => 'id']],
                'glpi_profilerights AS pr'  => ['ON' => ['pr' => 'profiles_id', 'pu' => 'profiles_id']],
            ],
            'WHERE'      => [
                'u.is_active'  => 1,
                'u.is_deleted' => 0,
                'pr.name'      => 'ticketvalidation',
                new \Glpi\DBAL\QueryExpression('(' . $DB->quoteName('pr.rights') . ' & ' . (TicketValidation::VALIDATEINCIDENT | TicketValidation::VALIDATEREQUEST) . ') > 0'),
            ],
        ]) as $u) {
            $name = (string) getUserName((int) $u['id']);
            if (stripos($name, 'Ativa Loca') !== false) {
                $out[(int) $u['id']] = self::cleanName($name);
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function validations(int $id): array
    {
        global $DB;
        $out = [];
        $labels = [2 => ['Aguardando', 'orange'], 3 => ['Aprovado', 'green'], 4 => ['Recusado', 'red']];
        foreach ($DB->request(['FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'submission_date ASC']) as $v) {
            $target = (int) ($v['items_id_target'] ?: $v['users_id_validate']);
            $status = (int) $v['status'];
            $out[] = [
                'id'      => (int) $v['id'],
                'who'     => $v['itemtype_target'] === 'Group' ? (string) \Dropdown::getDropdownName('glpi_groups', $target) : self::cleanName((string) getUserName($target)),
                'label'   => $labels[$status][0] ?? 'Aguardando',
                'tone'    => $labels[$status][1] ?? 'orange',
                'date'    => Html::convDateTime((string) $v['submission_date']),
                'comment' => trim(strip_tags((string) $v['comment_validation'])),
            ];
        }
        return $out;
    }

    /** Conversa: descricao, respostas, tarefas, solucoes e aprovacoes em ordem. */
    private static function timeline(Ticket $ticket, array $requesterIds): array
    {
        global $DB;
        $id = (int) $ticket->getID();
        $items = [];
        $add = static function (string $type, int $itemId, string $date, int $userId, string $content, array $extra = []) use (&$items): void {
            $items[] = ['type' => $type, 'item_id' => $itemId, 'date_raw' => $date, 'users_id' => $userId, 'content' => $content] + $extra;
        };

        $opener = (int) ($ticket->fields['users_id_recipient'] ?: ($requesterIds[0] ?? 0));
        // Melhoria (inclusive importada da planilha): a mensagem de abertura e do
        // solicitante; sem solicitante, do responsavel.
        if (Improvements::isImprovement($id)) {
            $tech = (int) ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id, 'type' => 2], 'LIMIT' => 1])->current()['users_id'] ?? 0);
            $opener = (int) ($requesterIds[0] ?? 0) ?: ($tech ?: $opener);
        }
        $add('Ticket', $id, (string) $ticket->fields['date'], $opener, (string) $ticket->fields['content']);
        foreach ($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id]]) as $r) {
            $add('ITILFollowup', (int) $r['id'], (string) $r['date'], (int) $r['users_id'], (string) $r['content'], ['private' => (bool) $r['is_private']]);
        }
        foreach ($DB->request(['FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => $id]]) as $r) {
            $add('TicketTask', (int) $r['id'], (string) $r['date'], (int) $r['users_id'], (string) $r['content'], ['private' => (bool) $r['is_private']]);
        }
        foreach ($DB->request(['FROM' => 'glpi_itilsolutions', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id]]) as $r) {
            $add('ITILSolution', (int) $r['id'], (string) $r['date_creation'], (int) $r['users_id'], (string) $r['content'], ['sol_status' => (int) $r['status']]);
        }
        // Eventos (status, assumiu, tipo) e aprovacoes ficam na aba Log de alteracoes,
        // nao na conversa.
        usort($items, static fn (array $a, array $b): int => [strtotime($a['date_raw']), $a['type'] === 'Ticket' ? 0 : 1] <=> [strtotime($b['date_raw']), $b['type'] === 'Ticket' ? 0 : 1]);

        // Anexos de cada item
        $docs = [];
        foreach ($DB->request([
            'SELECT'     => ['di.itemtype', 'di.items_id', 'd.id', 'd.filename', 'd.mime'],
            'FROM'       => 'glpi_documents_items AS di',
            'INNER JOIN' => ['glpi_documents AS d' => ['ON' => ['di' => 'documents_id', 'd' => 'id']]],
            'WHERE'      => ['OR' => [
                ['di.itemtype' => 'Ticket', 'di.items_id' => $id],
                ['di.itemtype' => 'ITILFollowup', 'di.items_id' => array_merge([0], array_column(array_filter($items, static fn ($i) => $i['type'] === 'ITILFollowup'), 'item_id'))],
                ['di.itemtype' => 'TicketTask', 'di.items_id' => array_merge([0], array_column(array_filter($items, static fn ($i) => $i['type'] === 'TicketTask'), 'item_id'))],
                ['di.itemtype' => 'ITILSolution', 'di.items_id' => array_merge([0], array_column(array_filter($items, static fn ($i) => $i['type'] === 'ITILSolution'), 'item_id'))],
            ]],
        ]) as $d) {
            $docs[$d['itemtype'] . '#' . $d['items_id']][] = [
                'name' => (string) $d['filename'],
                'url'  => Shell::glpiUrl('/front/document.send.php?docid=' . (int) $d['id'] . '&itemtype=Ticket&items_id=' . $id),
                'image' => str_starts_with((string) $d['mime'], 'image/'),
            ];
        }

        $names = [];
        $out = [];
        $isImprovement = Improvements::isImprovement($id);
        foreach ($items as $it) {
            $uid = (int) $it['users_id'];
            $names[$uid] ??= $uid > 0 ? self::cleanName((string) getUserName($uid)) : 'Sistema';
            // Solucao e tarefa so o T.I. registra: sempre do lado do atendimento
            $isRequester = !in_array($it['type'], ['ITILSolution', 'TicketTask'], true) && in_array($uid, $requesterIds, true);
            $content = trim((string) $it['content']);
            // Textos antigos gravados com o HTML escapado (&lt;p&gt;).
            if (str_contains($content, '&lt;') && !str_contains($content, '<')) {
                $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            // Marcas de onde a mensagem foi escrita: Self-Service = solicitante;
            // Super-Admin ou Ativa Atendimento (perfil central) = atendente.
            // Vale mesmo quando a pessoa e o proprio solicitante do chamado.
            if (preg_match('/(?:<|&(?:amp;)*lt;)!--\s*(USER|ATENDENTE)_REPLY\s*--/i', $content, $mk)) {
                $isRequester = strtoupper($mk[1]) === 'USER';
            }
            // Marcas internas do Self-Service (quem respondeu), cruas ou escapadas
            $content = trim((string) preg_replace('/(?:<|&(?:amp;)*lt;)!--\s*(?:USER|ATENDENTE)_REPLY\s*--(?:>|&(?:amp;)*gt;)/i', '', $content));
            $out[] = $it + [
                'author'    => $names[$uid],
                'initials'  => self::initials($names[$uid]),
                'avatar'    => self::avatar($uid),
                'side'      => $isRequester ? 'user' : 'staff',
                'html'      => $it['type'] === 'Event' ? htmlspecialchars($content) : ($content !== '' ? RichText::getEnhancedHtml($content) : ''),
                'date'      => Html::convDateTime($it['date_raw']),
                'docs'      => $it['type'] === 'Ticket' ? ($docs['Ticket#' . $id] ?? []) : ($docs[$it['type'] . '#' . $it['item_id']] ?? []),
            ];
            // Atualizacoes (status, aprovacao, atendente) viram linha do tempo compacta
            $last = array_key_last($out);
            if ($it['type'] === 'Event') {
                $out[$last]['update'] = TimelineUpdates::fromEvent($content, $names[$uid], (string) $it['date_raw']);
            } elseif ($it['type'] === 'ValidationAsk') {
                $out[$last]['update'] = [TimelineUpdates::fromAsk($names[$uid], (string) $it['who'], (string) $it['date_raw'], trim(strip_tags($content)))];
            } elseif ($it['type'] === 'ValidationAnswer') {
                $out[$last]['update'] = [TimelineUpdates::fromAnswer($names[$uid], (bool) $it['approved'], (string) $it['date_raw'], trim(strip_tags($content)), $isImprovement)];
            }
        }
        return TimelineUpdates::group($out);
    }

    /**
     * Chamado ja com responsavel: so ele ou o gestor do T.I. assume, troca o
     * responsavel ou responde. Devolve o nome do responsavel quando a pessoa
     * esta travada; vazio = liberado.
     */
    public static function lockedBy(int $ticketId, int $userId = 0): string
    {
        $userId = $userId > 0 ? $userId : (int) Session::getLoginUserID();
        if ($ticketId <= 0 || $userId <= 0) {
            return '';
        }
        $techs = [];
        foreach ((new Ticket_User())->find(['tickets_id' => $ticketId, 'type' => 2]) as $row) {
            $techs[] = (int) $row['users_id'];
        }
        if ($techs === [] || in_array($userId, $techs, true) || in_array($userId, Managers::improvementApprovers(), true)) {
            return '';
        }
        return self::cleanName((string) getUserName($techs[0]));
    }

    /** Quem abriu o chamado (solicitante) sempre pode responder. */
    private static function isRequester(int $ticketId, int $userId): bool
    {
        return countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => 1]) > 0;
    }

    /** Acoes que so valem com o chamado em aberto. */
    private const OPEN_ONLY = ['status', 'assign_me', 'assign', 'unassign', 'set_requester', 'details', 'triage_category', 'triage_priority',
        'approval', 'improvement_assign', 'improvement_unassign', 'improvement_back'];

    /**
     * Acoes da tela (POST).
     *
     * @throws \InvalidArgumentException
     */
    public static function handle(Ticket $ticket, array $post): string
    {
        $id = (int) $ticket->getID();
        $action = (string) ($post['ticket_action'] ?? '');
        $me = (int) Session::getLoginUserID();

        // Chamado com outro responsavel: assumir, trocar o responsavel e responder so o gestor do T.I.
        $owner = self::lockedBy($id, $me);
        if ($owner !== '') {
            $changesResponsible = $action === 'details' && isset($post['responsible_id'])
                && !in_array((int) $post['responsible_id'], array_map(static fn ($r) => (int) $r['users_id'], iterator_to_array((new Ticket_User())->find(['tickets_id' => $id, 'type' => 2]), false)), true);
            if (in_array($action, ['assign_me', 'assign', 'unassign'], true) || $changesResponsible
                || ($action === 'reply' && !self::isRequester($id, $me))) {
                throw new \InvalidArgumentException('Este chamado está com ' . $owner . '. Só o gestor do T.I. pode assumir, trocar o responsável ou responder.');
            }
        }

        // Finalizado, encerrado ou cancelado: os dados nao mudam mais (trocar o tipo reabria o chamado)
        if ((int) $ticket->fields['status'] >= Ticket::SOLVED && in_array($action, self::OPEN_ONLY, true)) {
            throw new \InvalidArgumentException((Improvements::isImprovement($id) ? 'Esta melhoria já foi finalizada' : 'Este chamado já foi finalizado') . '. Para mudar os dados, reabra primeiro.');
        }

        // Respostas prontas usadas nesta mensagem: conta o uso (ordem da lista)
        if (in_array($action, ['reply', 'solve'], true) && !empty($post['quick_reply_ids'])) {
            QuickReplies::countUses((string) $post['quick_reply_ids']);
        }

        switch ($action) {
            case 'reply':
                $content = trim((string) ($post['content'] ?? ''));
                if (trim(strip_tags($content)) === '' && empty($post['_filename'])) {
                    throw new \InvalidArgumentException('Escreva a mensagem antes de enviar.');
                }
                $input = ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => $content, 'is_private' => !empty($post['is_private']) ? 1 : 0];
                foreach ($post as $key => $value) {
                    if (preg_match('/^_(filename|prefix_filename|tag_filename|content|prefix_content|tag_content)$/', (string) $key) === 1) {
                        $input[$key] = $value;
                    }
                }
                $fup = new ITILFollowup();
                Perf::mark('reply.add');
                if (!$fup->can(-1, CREATE, $input) || !$fup->add($input)) {
                    throw new \InvalidArgumentException('Não foi possível enviar a resposta.');
                }
                Perf::mark('reply.added');
                // Responder ao usuario: quem respondeu passa a ser atendente (se ninguem era).
                self::assignIfNobody($ticket, $me);
                Perf::mark('reply.assigned');
                return !empty($post['is_private']) ? 'Nota interna adicionada.' : 'Resposta enviada ao usuário.';

            case 'status':
                self::requireUpdate($ticket);
                self::assignIfNobody($ticket, $me);
                $ticket->getFromDB($id);
                return self::setStatus($ticket, (string) ($post['status'] ?? ''));

            case 'assign_me':
            case 'assign':
                self::requireUpdate($ticket);
                $uid = $action === 'assign_me' ? $me : (int) ($post['users_id'] ?? 0);
                if ($uid <= 0) {
                    throw new \InvalidArgumentException('Escolha o atendente.');
                }
                self::changeResponsible($id, $uid);
                return $action === 'assign_me' ? 'Você é o responsável pelo chamado.' : 'Responsável definido.';

            case 'set_requester':
                self::requireUpdate($ticket);
                self::changeRequester($id, (int) ($post['requester_id'] ?? $post['users_id'] ?? 0));
                return 'Solicitante trocado.';

            case 'add_viewer':
                self::requireUpdate($ticket);
                People::addTicketViewer($id, (int) ($post['users_id'] ?? 0));
                return 'Visualizador incluído.';

            case 'remove_viewer':
                self::requireUpdate($ticket);
                People::removeTicketViewer($id, (int) ($post['link_id'] ?? 0));
                return 'Visualizador removido.';

            case 'unassign':
                self::requireUpdate($ticket);
                $link = new Ticket_User();
                if ($link->getFromDB((int) ($post['link_id'] ?? 0)) && (int) $link->fields['tickets_id'] === $id) {
                    $link->delete(['id' => $link->getID()]);
                }
                return 'Atendente removido.';

            case 'details':
                self::requireUpdate($ticket);
                // Pessoas no mesmo card: responsavel (0 = nenhum) e solicitante
                if (isset($post['responsible_id'])) {
                    $rid = (int) $post['responsible_id'];
                    $cur = array_map(static fn ($r) => (int) $r['users_id'], iterator_to_array((new Ticket_User())->find(['tickets_id' => $id, 'type' => 2]), false));
                    if ($rid > 0 && $cur !== [$rid]) {
                        self::changeResponsible($id, $rid);
                    } elseif ($rid === 0 && $cur !== []) {
                        foreach ((new Ticket_User())->find(['tickets_id' => $id, 'type' => 2]) as $row) {
                            (new Ticket_User())->delete(['id' => (int) $row['id']]);
                        }
                    }
                }
                if (isset($post['requester_id'])) {
                    self::changeRequester($id, (int) $post['requester_id']);
                }
                $input = ['id' => $id];
                $prio = (int) ($post['priority'] ?? 0);
                if ($prio >= 2 && $prio <= 5) {
                    $input['priority'] = $prio;
                }
                if (isset($post['itilcategories_id'])) {
                    $input['itilcategories_id'] = max(0, (int) $post['itilcategories_id']);
                }
                $kind = (string) ($post['kind'] ?? '');
                // Subcategoria com tipo fixo manda no tipo
                if (isset($input['itilcategories_id']) && (int) $input['itilcategories_id'] !== (int) $ticket->fields['itilcategories_id']) {
                    $kind = TicketCategories::kindFor((int) $input['itilcategories_id']) ?: $kind;
                }
                if (isset(Statuses::KINDS[$kind])) {
                    $input['type'] = Statuses::KINDS[$kind][1];
                    Statuses::saveKind($id, $kind);
                }
                $ticket->update($input);
                if (isset($post['itilcategories_id'])) {
                    TicketCategories::saveModule($id, (int) $input['itilcategories_id'], (string) ($post['module'] ?? ''), false);
                }
                return 'Dados do chamado salvos.';

            case 'first_reply_valid':
            case 'first_reply_invalid':
                return FirstReply::decide($id, $action === 'first_reply_valid' ? 'valid' : 'invalid', (string) ($post['decision_reason'] ?? ''));

            case 'triage_category':
            case 'triage_priority':
            case 'triage_refuse':
                self::requireUpdate($ticket);
                if (DeskJanet::triage($ticket) === null) {
                    throw new \InvalidArgumentException('Esta sugestão não vale mais.');
                }
                if ($action === 'triage_refuse') {
                    \GlpiPlugin\Janetia\Triage::refuse($id);
                    return 'Certo, vou levar isso em conta nos próximos.';
                }
                $what = $action === 'triage_category' ? 'category' : 'priority';
                $value = \GlpiPlugin\Janetia\Triage::suggested($id, $what);
                if ($value <= 0) {
                    throw new \InvalidArgumentException('Esta sugestão não vale mais.');
                }
                self::handle($ticket, ['ticket_action' => 'details'] + ($what === 'category'
                    ? ['itilcategories_id' => $value, 'module' => TicketCategories::module($id)] : ['priority' => $value]));
                return $what === 'category' ? 'Categoria trocada.' : 'Prioridade trocada.';

            case 'approval':
                $uid = (int) ($post['validator'] ?? 0);
                if ($uid <= 0) {
                    throw new \InvalidArgumentException('Escolha quem vai aprovar.');
                }
                $val = new TicketValidation();
                $input = ['tickets_id' => $id, 'itemtype_target' => 'User', 'items_id_target' => $uid, 'comment_submission' => trim((string) ($post['comment'] ?? ''))];
                if (!$val->can(-1, CREATE, $input) || !$val->add($input)) {
                    throw new \InvalidArgumentException('Não foi possível pedir a aprovação.');
                }
                // Enquanto espera, o chamado fica "Aguardando aprovacao".
                $ticket->getFromDB($id);
                self::setStatus($ticket, 'waiting_approval');
                return 'Aprovação pedida para ' . self::cleanName((string) getUserName($uid)) . '.';

            case 'solve':
                $content = trim((string) ($post['solution'] ?? ''));
                if (trim(strip_tags($content)) === '') {
                    throw new \InvalidArgumentException('Descreva a solução para finalizar o chamado.');
                }
                // Melhoria finalizada pelo gestor do T.I.: fecha direto, sem o aceite e sem e-mail ao solicitante.
                $direct = self::closesDirect($id, $me);
                global $CFG_GLPI, $DB;
                $notif = $CFG_GLPI['use_notifications'] ?? 0;
                if ($direct) {
                    $CFG_GLPI['use_notifications'] = 0;
                }
                try {
                    $sol = new ITILSolution();
                    $input = ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => $content];
                    // Anexos vao junto da solucao (antes iam numa resposta vazia separada)
                    foreach ($post as $key => $value) {
                        if (preg_match('/^_(filename|prefix_filename|tag_filename|content|prefix_content|tag_content)$/', (string) $key) === 1) {
                            $input[$key] = $value;
                        }
                    }
                    if (!$sol->can(-1, CREATE, $input) || !$sol->add($input)) {
                        throw new \InvalidArgumentException('Não foi possível finalizar o chamado.');
                    }
                    self::assignIfNobody($ticket, $me);
                    Statuses::clearCancelled($id);
                    if ($direct) {
                        $ticket->getFromDB($id);
                        if ((int) $ticket->fields['status'] !== Ticket::CLOSED) {
                            $ticket->update(['id' => $id, 'status' => Ticket::CLOSED, '_disablenotif' => true]);
                            $ticket->getFromDB($id);
                            if ((int) $ticket->fields['status'] !== Ticket::CLOSED) {
                                // Perfil sem a passagem Solucionado > Fechado: grava direto
                                $now = date('Y-m-d H:i:s');
                                $DB->update('glpi_tickets', ['status' => Ticket::CLOSED, 'closedate' => $now, 'date_mod' => $now], ['id' => $id]);
                            }
                        }
                    }
                } finally {
                    $CFG_GLPI['use_notifications'] = $notif;
                }
                if ($direct) {
                    Statuses::logEvent($id, 'Finalizada pelo gestor do T.I., sem aprovação do solicitante');
                    return 'Melhoria finalizada e concluída.';
                }
                // Atendente finalizou: espera o solicitante aprovar a entrega.
                return (Improvements::isImprovement($id) ? 'Melhoria finalizada.' : 'Chamado finalizado.') . ' Aguardando o solicitante aprovar a entrega.';

            case 'improvement_assign':
                $uid = (int) ($post['users_id'] ?? 0);
                Improvements::assignTech($id, $me, $uid);
                self::changeResponsible($id, $uid);
                return 'Responsável definido.';

            case 'improvement_unassign':
                Improvements::unassignTech($id, $me);
                return 'Melhoria sem responsável.';

            case 'improvement_details':
                Improvements::updateDetails($id, $me, $post);
                if (isset($post['requester_id'])) {
                    self::changeRequester($id, (int) $post['requester_id']);
                }
                return 'Dados da melhoria salvos.';

            case 'cancel':
                self::requireUpdate($ticket);
                self::cancelTicket($ticket, (string) ($post['cancel_reason'] ?? ''));
                return 'Chamado cancelado.';

            case 'improvement_back':
                Improvements::backToTicket($id, $me, (int) ($post['itilcategories_id'] ?? 0));
                return 'Voltou a ser chamado.';

            case 'improvement_cancel':
                Improvements::cancel($id, $me, (string) ($post['cancel_reason'] ?? ''));
                return 'Melhoria cancelada.';

            case 'reopen':
                self::requireUpdate($ticket);
                $ticket->update(['id' => $id, 'status' => Ticket::ASSIGNED]);
                Statuses::clearCancelled($id);
                return 'Chamado reaberto.';
        }
        throw new \InvalidArgumentException('Ação inválida.');
    }

    /**
     * Cancela o chamado com o motivo. $finished: status em lote num ja finalizado,
     * que so passa a contar como cancelado, sem e-mail (quem chama confere a permissao).
     *
     * @throws \InvalidArgumentException
     */
    public static function cancelTicket(Ticket $ticket, string $reason, bool $finished = false): void
    {
        $id = (int) $ticket->getID();
        if (!$finished && (int) $ticket->fields['status'] >= Ticket::SOLVED) {
            throw new \InvalidArgumentException('Este chamado já foi finalizado.');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Informe o motivo do cancelamento.');
        }
        $quiet = $finished ? ['_disablenotif' => true] : [];
        $who = self::cleanName((string) getUserName((int) Session::getLoginUserID()));
        Statuses::markCancelled($id, $reason);
        Statuses::logEvent($id, 'Chamado cancelado por ' . $who);
        (new \ITILFollowup())->add([
            'itemtype' => 'Ticket', 'items_id' => $id, 'is_private' => 0,
            'content'  => '<p><b>Chamado cancelado</b> por ' . htmlspecialchars($who, ENT_QUOTES, 'UTF-8') . '.</p><p>' . nl2br(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')) . '</p>',
        ] + $quiet);
        PendingReason_Item::deleteForItem($ticket);
        $ticket->update(['id' => $id, 'status' => Ticket::CLOSED] + $quiet);
    }

    private static function requireUpdate(Ticket $ticket): void
    {
        if (!$ticket->canUpdateItem()) {
            throw new \InvalidArgumentException('Você não tem permissão para alterar este chamado.');
        }
    }

    private static function assignIfNobody(Ticket $ticket, int $me): void
    {
        global $DB;
        $count = countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket->getID(), 'type' => 2])
            + countElementsInTable('glpi_groups_tickets', ['tickets_id' => $ticket->getID(), 'type' => 2]);
        if ($count === 0 && $ticket->canUpdateItem()) {
            if ((new Ticket_User())->add(['tickets_id' => $ticket->getID(), 'users_id' => $me, 'type' => 2])) {
                Statuses::logEvent((int) $ticket->getID(), self::cleanName((string) getUserName($me)) . ' está atendendo o chamado');
            }
        }
    }

    /** Define o status (status do GLPI + motivo de pendencia); vazio volta para so "Em atendimento". */
    public static function setStatus(Ticket $ticket, string $status): string
    {
        global $DB;
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Status inválido.');
        }
        $id = (int) $ticket->getID();
        $reasonNames = ['waiting_user' => 'Aguardando usuário', 'waiting_approval' => 'Aguardando aprovação', 'waiting_third' => 'Aguardando terceiro'];
        if (isset($reasonNames[$status])) {
            $reason = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_pendingreasons', 'WHERE' => ['name' => $reasonNames[$status]]])->current();
            PendingReason_Item::deleteForItem($ticket);
            $ticket->update(['id' => $id, 'status' => Ticket::WAITING]);
            if ($reason) {
                PendingReason_Item::createForItem($ticket, ['pendingreasons_id' => (int) $reason['id'], 'followup_frequency' => 0, 'followups_before_resolution' => 0]);
            }
        } else {
            PendingReason_Item::deleteForItem($ticket);
            $ticket->update(['id' => $id, 'status' => $status === 'running' ? Ticket::PLANNED : Ticket::ASSIGNED]);
        }
        if ($status === '') {
            $status = 'backlog';
        }
        // SLA: o motivo de pendencia decide se a execucao pausa (aprovacao nao pausa)
        Sla::refreshPause($id);
        $label = Statuses::STATUS[$status][0];
        Statuses::logEvent($id, 'Status definido como "' . $label . '"');
        return 'Status: ' . $label . '.';
    }

    /** Troca o responsavel e registra o aviso so quando muda de pessoa. */
    private static function changeResponsible(int $id, int $uid): void
    {
        // Um responsavel pela execucao: o novo substitui o anterior.
        People::setResponsible($id, $uid);
        // Nao repete o aviso se a mesma pessoa ja foi a ultima registrada como responsavel.
        $text = self::cleanName((string) getUserName($uid)) . ' é o responsável pelo chamado';
        $lastResp = '';
        foreach (Statuses::events($id) as $ev) {
            if (preg_match('/ (?:está atendendo o chamado|é o responsável pelo chamado)$/u', $ev['text'])) {
                $lastResp = $ev['text'];
            }
        }
        if ($lastResp !== $text) {
            Statuses::logEvent($id, $text);
        }
    }

    /** Troca o solicitante (so se mudou). */
    private static function changeRequester(int $id, int $uid): void
    {
        if ($uid <= 0) {
            return;
        }
        $cur = array_map(static fn ($r) => (int) $r['users_id'], iterator_to_array((new Ticket_User())->find(['tickets_id' => $id, 'type' => 1]), false));
        if ($cur === [$uid]) {
            return;
        }
        People::setRequester($id, $uid);
        Statuses::logEvent($id, self::cleanName((string) getUserName($uid)) . ' é o solicitante do chamado');
    }
}
