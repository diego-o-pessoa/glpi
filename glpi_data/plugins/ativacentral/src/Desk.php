<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Dados da lista do programa Ativa Atendimento (Windows), servidos pela
 * API front/desk.api.php. Os dados vem de TicketsList.
 */
final class Desk
{
    /** Central e programa sao so do T.I.; quem administra o GLPI tambem entra. */
    public static function allowed(): bool
    {
        return Vault::isTI() || (bool) Session::haveRight('config', UPDATE);
    }

    /** Grupos do sino que nao sao de chamado, melhoria ou projeto: fora do programa. */
    private const NOTIF_SKIP_GROUPS = ['machines', 'shifts', 'certificates'];

    /** Quem usou o programa nos ultimos dias nao recebe aviso pelo agente (Guardian). */
    private const APP_DAYS = 30;

    /**
     * Avisos do programa: os mesmos do sino, so de chamados, melhorias e
     * projetos (sem alertas das maquinas, plantao e certificados).
     */
    public static function notices(): array
    {
        $data = NotificationsMenu::data('');
        $groups = [];
        foreach ($data['groups'] ?? [] as $g) {
            if (in_array((string) ($g['key'] ?? ''), self::NOTIF_SKIP_GROUPS, true)) {
                continue;
            }
            if (str_starts_with((string) ($g['key'] ?? ''), 'feed')) {
                $g['items'] = array_values(array_filter($g['items'], static fn ($it) => self::isWorkNotice((string) ($it['url'] ?? ''))));
                if ($g['items'] === []) {
                    continue;
                }
                $g['count'] = count($g['items']);
            }
            $groups[] = $g;
        }
        $data['groups'] = $groups;
        return $data;
    }

    /**
     * Carimbo leve das listas do programa: muda quando um chamado, melhoria,
     * projeto ou tarefa e criado, alterado, respondido ou excluido. O
     * programa consulta a cada poucos segundos e so recarrega a lista
     * quando o carimbo muda.
     */
    public static function stamp(): string
    {
        global $DB;
        $parts = [];
        foreach (['glpi_tickets', 'glpi_projects', 'glpi_projecttasks'] as $table) {
            $r = $DB->request(['SELECT' => ['COUNT' => 'id AS n', 'MAX' => 'date_mod AS m'], 'FROM' => $table])->current();
            $parts[] = (int) ($r['n'] ?? 0) . '@' . (string) ($r['m'] ?? '');
        }
        // Respostas e mudancas de status do plugin (nem sempre mexem no date_mod)
        foreach (['glpi_itilfollowups', 'glpi_plugin_ativacentral_ticketevents'] as $table) {
            if ($DB->tableExists($table)) {
                $parts[] = (string) ($DB->request(['SELECT' => ['MAX' => 'id AS m'], 'FROM' => $table])->current()['m'] ?? 0);
            }
        }
        $parts[] = DeskJanet::triageStamp();
        $parts[] = TicketNumbers::stamp();
        return md5(implode('|', $parts));
    }

    /** Aviso do feed que leva a chamado, melhoria ou projeto/tarefa. */
    private static function isWorkNotice(string $url): bool
    {
        // Resumos da Janet IA (manha e fim do dia) tambem chegam pelo programa
        if (str_contains($url, '/janetia/front/chat.php')) {
            return true;
        }
        return (bool) preg_match('~(ticket|improvement|project|task)[a-z_.]*\.php~i', $url)
            && !preg_match('~(shift|certificate)~i', $url);
    }

    /** Marca que a pessoa usa o programa (no maximo 1x por hora por sessao). */
    public static function touchApp(): void
    {
        $uid = (int) Session::getLoginUserID();
        if ($uid <= 0 || (($_SESSION['ac_desk_touch'] ?? 0) > time() - 3600)) {
            return;
        }
        $_SESSION['ac_desk_touch'] = time();
        try {
            \Config::setConfigurationValues('plugin:ativacentral', ['desk_app_' . $uid => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            // segue sem marcar
        }
    }

    /** A pessoa tem o programa (usou nos ultimos APP_DAYS dias)? */
    public static function usesApp(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $key = 'desk_app_' . $uid;
        $last = (string) (\Config::getConfigurationValues('plugin:ativacentral', [$key])[$key] ?? '');
        return $last !== '' && strtotime($last) >= strtotime('-' . self::APP_DAYS . ' days');
    }

    /**
     * O login pela Microsoft abre no perfil padrao da pessoa, que pode ser o
     * Self-Service. O programa precisa da interface central: troca para o
     * primeiro perfil central que a pessoa tiver (so nesta sessao do programa).
     */
    public static function useCentralProfile(): void
    {
        global $DB;
        if (Session::getCurrentInterface() !== 'central') {
            $ids = array_map('intval', array_keys($_SESSION['glpiprofiles'] ?? []));
            if ($ids === []) {
                return;
            }
            // Perfil central que mais ve chamados: o padrao da pessoa, se for central,
            // senao o primeiro com "ver todos os chamados", senao o primeiro central.
            $best = $bestScore = 0;
            $default = (int) ($_SESSION['glpidefault_profile'] ?? 0);
            foreach ($DB->request([
                'SELECT'    => ['p.id', 'r.rights'],
                'FROM'      => 'glpi_profiles AS p',
                'LEFT JOIN' => ['glpi_profilerights AS r' => ['ON' => ['p' => 'id', 'r' => 'profiles_id', ['AND' => ['r.name' => 'ticket']]]]],
                'WHERE'     => ['p.id' => $ids, 'p.interface' => 'central'],
                'ORDER'     => 'p.id ASC',
            ]) as $r) {
                $id = (int) $r['id'];
                $all = ((int) ($r['rights'] ?? 0) & \Ticket::READALL) !== 0;
                $score = ($id === $default ? 4 : 0) + ($all ? 2 : 0) + 1;
                if ($best === 0 || $score > $bestScore) {
                    [$best, $bestScore] = [$id, $score];
                }
            }
            if ($best === 0) {
                return;
            }
            Session::changeProfile($best);
        }
        // O programa ve todas as unidades do perfil, nao so a entidade padrao
        // (quem tem a Matriz como padrao entrava sem os chamados das outras).
        $profile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if (Session::getCurrentInterface() === 'central' && (int) ($_SESSION['ac_desk_all_entities'] ?? 0) !== $profile) {
            $_SESSION['ac_desk_all_entities'] = $profile;
            Session::changeActiveEntities('all');
        }
    }

    /**
     * Exclui de vez (sem lixeira) chamados/melhorias e os dados do Ativa Central
     * ligados a eles. Usado pela lista do GLPI e pelo programa.
     *
     * @param list<int> $ids
     * @return array{done: int, denied: int}
     */
    public static function purge(array $ids): array
    {
        global $DB;
        $done = 0;
        $denied = 0;
        $undo = false;
        foreach (array_values(array_unique(array_filter(array_map('intval', $ids)))) as $id) {
            $ticket = new Ticket();
            $imported = TomTicket::linkOf($id) !== null;
            if (!$ticket->getFromDB($id) || !$ticket->canPurgeItem()) {
                $denied++;
                continue;
            }
            if ($ticket->delete(['id' => $id], true)) {
                $done++;
                $undo = $undo || $imported;
                self::forget($id);
            }
        }
        if ($undo) {
            // Desfez a importacao do TomTicket: quem abriu depois dela nao fica com o numero la na frente
            try {
                TicketNumbers::closeGaps();
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Fechar os numeros pulados: ' . $e->getMessage() . "\n");
            }
        }
        return ['done' => $done, 'denied' => $denied];
    }

    /** Tabelas do plugin presas ao id do chamado. */
    private const TICKET_TABLES = ['glpi_plugin_ativacentral_improvements', 'glpi_plugin_ativacentral_ticketkinds', 'glpi_plugin_ativacentral_ticketevents',
        'glpi_plugin_ativacentral_slastate', 'glpi_plugin_ativacentral_ticketmodules', 'glpi_plugin_ativacentral_ticketclosed', 'glpi_plugin_ativacentral_openapprovals',
        'glpi_plugin_ativacentral_firstreplies', 'glpi_plugin_ativacentral_firstreplychecks', 'glpi_plugin_ativacentral_firstreplylogs',
        'glpi_plugin_ativacentral_ticketnumbers', 'glpi_plugin_ativacentral_ticketratings', 'glpi_plugin_ativacentral_escalations', 'glpi_plugin_ativacentral_improvementlog',
        'glpi_plugin_ativacentral_tomticket'];

    /**
     * Apaga os dados do plugin ligados ao id do chamado. Usado ao excluir de vez
     * e ao criar um chamado: o banco pode reaproveitar o id de um chamado
     * excluido, e o novo herdava a melhoria, o cancelamento e o numero dele.
     */
    public static function forget(int $id, bool $keepNumber = false): void
    {
        global $DB;
        if ($id <= 0) {
            return;
        }
        foreach (self::TICKET_TABLES as $table) {
            // Ao criar: o e-mail de abertura ja gravou o numero do chamado
            if ($keepNumber && $table === TicketNumbers::TABLE) {
                continue;
            }
            try {
                if ($DB->tableExists($table) && $DB->fieldExists($table, 'tickets_id')) {
                    $DB->delete($table, ['tickets_id' => $id]);
                }
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Limpeza do chamado #' . $id . ' em ' . $table . ': ' . $e->getMessage() . "\n");
            }
        }
    }

    /**
     * Correcao unica (2): melhoria que herdou de um chamado excluido o pedido
     * recusado da aprovacao antes do atendimento e foi fechada ao ser aprovada.
     * Melhoria nunca usa essa aprovacao; reabre a aprovada fechada sem solucao.
     */
    public static function fixInheritedClosedOnce(): void
    {
        global $DB;
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['ticket_inherited_fix_v2']);
        if (!empty($cfg['ticket_inherited_fix_v2'])) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', ['ticket_inherited_fix_v2' => '1']);
        try {
            $imp = 'glpi_plugin_ativacentral_improvements';
            if (!$DB->tableExists($imp)) {
                return;
            }
            if ($DB->tableExists('glpi_plugin_ativacentral_openapprovals')) {
                $DB->doQuery('DELETE o FROM `glpi_plugin_ativacentral_openapprovals` o INNER JOIN `' . $imp . '` i ON i.tickets_id = o.tickets_id');
            }
            $closed = $DB->tableExists('glpi_plugin_ativacentral_ticketclosed');
            $sql = 'SELECT t.id FROM `glpi_tickets` t INNER JOIN `' . $imp . "` i ON i.tickets_id = t.id
                WHERE i.status = 'approved' AND t.status >= 5 AND t.is_deleted = 0
                AND NOT EXISTS (SELECT 1 FROM `glpi_itilsolutions` s WHERE s.itemtype = 'Ticket' AND s.items_id = t.id)
                AND EXISTS (SELECT 1 FROM `glpi_ticketvalidations` v WHERE v.tickets_id = t.id AND v.status = " . (int) \TicketValidation::ACCEPTED . ')'
                . ($closed ? " AND NOT EXISTS (SELECT 1 FROM `glpi_plugin_ativacentral_ticketclosed` c WHERE c.tickets_id = t.id AND c.kind = 'cancelled')" : '');
            foreach ($DB->doQuery($sql) as $r) {
                $id = (int) $r['id'];
                $hasTech = countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'type' => 2]) > 0;
                $DB->update('glpi_tickets', ['status' => $hasTech ? Ticket::ASSIGNED : Ticket::INCOMING, 'solvedate' => null, 'closedate' => null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
                \Toolbox::logInFile('ativacentral', 'Melhoria do chamado #' . $id . " reaberta (tinha sido fechada por dado herdado)\n");
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Correcao de melhorias fechadas: ' . $e->getMessage() . "\n");
        }
    }

    public static function onTicketPurge(Ticket $ticket): void
    {
        self::forget((int) $ticket->getID());
    }

    /**
     * Correcao unica: chamados que herdaram de um excluido o cancelamento ou
     * os eventos (datas anteriores a abertura do chamado).
     */
    public static function fixInheritedOnce(): void
    {
        global $DB;
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['ticket_inherited_fix_v1']);
        if (!empty($cfg['ticket_inherited_fix_v1'])) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', ['ticket_inherited_fix_v1' => '1']);
        foreach (['glpi_plugin_ativacentral_ticketclosed', 'glpi_plugin_ativacentral_ticketevents'] as $table) {
            try {
                if (!$DB->tableExists($table)) {
                    continue;
                }
                $DB->doQuery('DELETE x FROM `' . $table . '` x INNER JOIN `glpi_tickets` t ON t.id = x.tickets_id'
                    . ' WHERE x.`date` IS NOT NULL AND t.date_creation IS NOT NULL AND x.`date` < t.date_creation - INTERVAL 1 MINUTE');
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Correcao de chamados herdados: ' . $e->getMessage() . "\n");
            }
        }
    }

    /** Linhas da lista (tambem usadas na atualizacao automatica). */
    public static function rows(): array
    {
        $data = TicketsList::data();
        $rows = [];
        foreach ($data['tickets'] as $t) {
            $rows[] = [
                'id'        => $t['id'],
                'number'    => $t['number'],
                'name'      => $t['name'],
                // Assunto sem o que repete categoria/subcategoria/modulo, como no navegador
                'short'     => (string) ($t['short'] ?? ''),
                'category'  => $t['category'],
                'cat'       => $t['cat_root'],
                'module'    => $t['module'],
                'prio'      => min(5, max(2, (int) $t['priority'])),
                'prio_label' => TicketForm::PRIORITIES[min(5, max(2, (int) $t['priority']))] ?? $t['priority_label'],
                'requester' => $t['requester'],
                'techs'     => $t['techs'],
                'suggest'   => (string) ($t['suggest'] ?? ''),
                'mine'      => $t['mine'],
                'watching'  => $t['watching'],
                'open'      => $t['open'],
                'sit'       => $t['situation'],
                'sit_label' => $t['sit_label'],
                'sit_tone'  => $t['sit_tone'],
                'st'        => $t['st'],
                'st_label'  => $t['st_label'],
                'st_tone'   => $t['st_tone'],
                'sla'       => $t['sla'] === null ? null : ['label' => $t['sla']['label'], 'tone' => $t['sla']['tone']],
                'sla_key'   => $t['sla_key'],
                'date'      => $t['date'],
                'ts'        => $t['ts'],
                'age'       => $t['age'],
                'kind'      => 'ticket',
            ];
        }
        foreach ([static fn () => self::improvementRows(), static fn () => self::projectRows()] as $more) {
            try {
                $rows = array_merge($rows, $more());
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Ativa Atendimento (lista): ' . $e->getMessage() . "\n");
            }
        }
        return $rows;
    }

    /** Linha vazia no formato da lista do programa. */
    private static function blank(): array
    {
        return [
            'id' => 0, 'name' => '', 'category' => '', 'cat' => '', 'module' => '', 'prio' => 3, 'prio_label' => '—',
            'requester' => '', 'techs' => '', 'mine' => false, 'watching' => false, 'open' => true,
            'sit' => '', 'sit_label' => '', 'sit_tone' => '', 'st' => '', 'st_label' => '', 'st_tone' => '',
            'sla' => null, 'sla_key' => '', 'date' => '', 'ts' => 0, 'age' => '',
            'kind' => '', 'number' => 0, 'state' => '', 'percent' => 0,
            'tool' => '', 'imodule' => '', 'hours' => '', 'due' => '', 'start' => '', 'end' => '',
        ];
    }

    /** dd/mm/aaaa -> timestamp (0 sem data). */
    private static function dmy(string $d): int
    {
        $dt = \DateTime::createFromFormat('d/m/Y H:i:s', $d . ' 00:00:00');
        return $dt ? $dt->getTimestamp() : 0;
    }

    /** Melhorias (as mesmas da tela Melhorias), para as abas do programa. */
    private static function improvementRows(): array
    {
        if (!Session::haveRight('ticket', \Ticket::READALL) && !Session::haveRight('ticket', \Ticket::READMY)) {
            return [];
        }
        $data = Improvements::listData('approved');
        $me = TaskApproval::userName((int) Session::getLoginUserID());
        $labels = ['approved' => 'Aprovada', 'pending' => 'Aguardando aprovação', 'refused' => 'Reprovada', 'cancelled' => 'Cancelada'];
        $tones = ['approved' => 'green', 'pending' => 'orange', 'refused' => 'red', 'cancelled' => 'gray'];
        $rows = [];
        foreach (['items', 'pending', 'refused', 'cancelled'] as $box) {
            foreach ($data[$box] ?? [] as $it) {
                $status = (string) $it['status'];
                $open = in_array($status, ['approved', 'pending'], true) && $it['end'] === '';
                $ts = self::dmy((string) $it['created']);
                $due = (string) $it['it_due'];
                $r = self::blank();
                $r = [
                    'id'        => (int) $it['id'],
                    'number'    => (int) $it['number'],
                    'name'      => (string) $it['subject'],
                    'module'    => '',
                    // Coluna Ferramenta/Modulo e filtros por coluna do programa
                    'category'  => (string) $it['tool'],
                    'tool'      => (string) $it['tool'],
                    'imodule'   => (string) $it['module'],
                    'hours'     => (string) $it['hours'],
                    'due'       => $due,
                    'start'     => (string) ($it['start'] ?? ''),
                    'end'       => (string) ($it['end'] ?? ''),
                    'cat'       => $status,
                    'prio'      => (int) $it['priority'] > 0 ? (int) $it['priority'] : 3,
                    'prio_label' => (string) $it['priority_label'],
                    'requester' => (string) $it['requester'],
                    'techs'     => (string) $it['techs'],
                    'mine'      => $me !== '' && in_array($me, array_map('trim', explode(',', (string) $it['techs'])), true),
                    'open'      => $open,
                    'sit'       => $status,
                    'sit_label' => $labels[$status] ?? $status,
                    'sit_tone'  => $tones[$status] ?? '',
                    'st'        => (string) $it['situation'],
                    'st_label'  => (string) $it['sit_label'],
                    'st_tone'   => (string) $it['sit_tone'],
                    // Coluna do prazo: Previsao T.I.
                    'sla'       => $due === '' ? null : ['label' => ($it['late'] ? 'Atrasada · ' : 'Previsão ') . substr($due, 0, 5), 'tone' => $it['late'] ? 'bad' : 'ok'],
                    'sla_key'   => $it['late'] ? 'late' : ($due !== '' && $open ? 'ok' : ''),
                    'date'      => (string) $it['created'],
                    'ts'        => $ts,
                    'age'       => $it['end'] !== '' ? 'Concluída em ' . $it['end'] : '',
                    'kind'      => 'imp',
                ] + $r;
                $rows[] = $r;
            }
        }
        return $rows;
    }

    /** Numero sequencial dos projetos (1, 2, 3...) pela ordem de criacao, sem buracos dos excluidos. */
    public static function projectNumbers(): array
    {
        global $DB;
        static $map = null;
        if ($map === null) {
            $map = [];
            $n = 0;
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_projects', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'id']) as $r) {
                $map[(int) $r['id']] = ++$n;
            }
        }
        return $map;
    }

    public static function projectNumber(int $id): int
    {
        return self::projectNumbers()[$id] ?? $id;
    }

    /** Projetos (os mesmos da tela Projetos). */
    private static function projectRows(): array
    {
        if (!\Project::canView() && !\ProjectTask::canView()) {
            return [];
        }
        $tones = ['planning' => 'purple', 'running' => 'blue', 'approved' => 'orange', 'done' => 'green'];
        $rows = [];
        foreach (Projects::dashboard()['projects'] ?? [] as $p) {
            $done = $p['bucket'] === 'done';
            $end = self::dmy((string) $p['end_date']);
            $approved = $p['bucket'] === 'approved';
            $cancelled = $p['state'] === 'Cancelado';
            $late = !$done && !$approved && $end > 0 && $end < strtotime('today');
            $r = self::blank();
            $r = [
                'id'        => (int) $p['id'],
                'name'      => (string) $p['name'],
                'module'    => ($p['tasks_total'] > 0 ? $p['tasks_done'] . ' de ' . $p['tasks_total'] . ' tarefas concluídas' : 'Sem tarefas') . ($p['note'] !== '' ? ' · ' . $p['note'] : ''),
                'category'  => (string) ($p['entity'] ?? ''),
                'cat'       => (string) $p['bucket'],
                'prio'      => max(2, min(5, (int) $p['priority'])),
                'prio_label' => (string) $p['priority_label'],
                'requester' => '',
                'techs'     => implode(', ', array_map(static fn ($m) => (string) $m['name'], $p['team'] ?? [])),
                'mine'      => (bool) $p['mine'],
                'open'      => !$done,
                'sit'       => (string) $p['bucket'],
                'sit_label' => $p['percent'] . '%',
                'st'        => $cancelled ? 'cancelled' : (string) $p['bucket'],
                'st_label'  => (string) $p['state'],
                'st_tone'   => $cancelled ? 'gray' : ($tones[$p['bucket']] ?? ''),
                'sla'       => $end > 0 ? ['label' => ($late ? 'Atrasado · ' : 'Prazo ') . substr((string) $p['end_date'], 0, 5), 'tone' => $late ? 'bad' : ($done || $approved ? 'mute' : 'ok')] : null,
                'sla_key'   => $late ? 'late' : '',
                'date'      => (string) $p['start_date'],
                'ts'        => self::dmy((string) $p['start_date']) ?: (int) $p['id'],
                'kind'      => 'proj',
                'number'    => self::projectNumber((int) $p['id']),
                'state'     => (string) $p['state'],
                'percent'   => (int) $p['percent'],
            ] + $r;
            $rows[] = $r;
        }
        return $rows;
    }

    /** Tela do projeto no programa: dados, equipe e tarefas (arvore achatada). */
    public static function project(int $id): ?array
    {
        global $CFG_GLPI;
        $project = new \Project();
        if ($id <= 0 || !$project->getFromDB($id) || !$project->canViewItem()) {
            return null;
        }
        $f = $project->fields;
        $state = '';
        $finished = false;
        if ((int) $f['projectstates_id'] > 0) {
            $st = new \ProjectState();
            if ($st->getFromDB((int) $f['projectstates_id'])) {
                $state = (string) $st->fields['name'];
                $finished = (int) $st->fields['is_finished'] === 1;
            }
        }
        $tv = ProjectTasksView::data($project);
        $tasks = [];
        $walk = static function (array $nodes, int $depth) use (&$walk, &$tasks): void {
            foreach ($nodes as $n) {
                $tasks[] = [
                    'id' => (int) $n['id'], 'name' => (string) $n['name'], 'depth' => $depth,
                    'phase' => $n['children'] !== [], 'state' => (string) $n['state'], 'kind' => (string) $n['kind'],
                    'end' => (string) $n['end'], 'due' => (string) $n['due'], 'finished' => (string) $n['finished'],
                    'team' => implode(', ', array_map(static fn ($m) => (string) $m['name'], $n['members'])),
                    'progress' => $n['children'] !== [] ? $n['leaf_done'] . ' de ' . $n['leaf_total'] : '',
                    // Fase concluida (100%) ou sem datas abre recolhida
                    'folded' => $n['children'] !== [] && (($n['leaf_total'] > 0 && $n['leaf_done'] === $n['leaf_total']) || $n['percent'] >= 100 || !empty($n['no_dates'])),
                    'url' => self::abs((string) $n['url']),
                ];
                $walk($n['children'], $depth + 1);
            }
        };
        $walk($tv['tasks'], 0);
        $date = static fn ($v) => !empty($v) && !str_starts_with((string) $v, '0000') ? date('d/m/Y', strtotime((string) $v)) : '';
        $closure = ProjectClosure::view($project, (int) Session::getLoginUserID());
        $requester = $closure['requester_id'];
        [$bucket, $label] = Projects::situation($state, $finished, (int) $f['percent_done'], $closure['status']);
        return [
            'id'        => $id,
            'number'    => self::projectNumber($id),
            'name'      => (string) $f['name'],
            'state'     => $label,
            'percent'   => (int) $f['percent_done'],
            'manager'   => (int) $f['users_id'] > 0 ? TaskApproval::userName((int) $f['users_id']) : '',
            'requester' => $requester > 0 ? TaskApproval::userName($requester) : '',
            'priority'  => ProjectForm::priorityLabel((int) $f['priority']),
            'start'     => $date($f['plan_start_date']),
            'end'       => $date($f['plan_end_date']),
            'real_end'  => $date($f['real_end_date']),
            'content'   => trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", html_entity_decode((string) $f['content']))))),
            'tasks_total' => (int) $tv['tasks_total'],
            'tasks_done'  => (int) $tv['tasks_done'],
            'tasks'     => $tasks,
            // Encerramento: situacao, nota do solicitante e o que foi feito
            'closure'   => [
                'status'      => $closure['status'],
                'hint'        => $bucket !== 'done' ? ProjectClosure::hint($closure['status']) : '',
                'managers'    => $closure['managers'],
                'rating'      => $closure['rating'] > 0 ? $closure['rating'] . ' · ' . $closure['rating_label'] : '',
                'rated_at'    => $closure['rated_at'],
                'comment'     => $closure['comment'],
                'summary'     => $closure['summary'],
                'closed_at'   => $closure['closed_at'],
                'closed_by'   => $closure['closed_by'],
                'can_summary' => $closure['can_summary'],
                'is_writer'   => $closure['is_writer'],
                'writers'     => $closure['writers'],
                'summary_by'  => $closure['summary_by'],
                'summary_at'  => $closure['summary_at'],
                'can_close'   => $closure['is_manager'] && in_array($closure['status'], ['rated', 'expired'], true),
            ],
            'url'       => self::abs(ProjectPage::url($id)),
        ];
    }

    /** Acoes da tela do projeto no programa: gravar o que foi feito e encerrar. @throws \InvalidArgumentException */
    public static function projectAct(int $id, array $input): string
    {
        $project = new \Project();
        if ($id <= 0 || !$project->getFromDB($id) || !$project->canViewItem()) {
            throw new \InvalidArgumentException('Projeto não encontrado.');
        }
        $me = (int) Session::getLoginUserID();
        $text = (string) ($input['summary'] ?? '');
        switch ((string) ($input['project_action'] ?? '')) {
            case 'summary':
                ProjectClosure::saveSummary($project, $me, $text);
                return 'O que foi feito foi salvo.';
            case 'close':
                // Sem mudar o texto, vale o que o responsavel gravou (mesmo depois de aberta a tela)
                ProjectClosure::close($project, $me, isset($input['summary']) && $text !== (string) ($input['summary_was'] ?? '') ? $text : null);
                return 'Projeto encerrado.';
        }
        throw new \InvalidArgumentException('Ação desconhecida.');
    }

    private static function abs(string $url): string
    {
        global $CFG_GLPI;
        if ($url === '' || preg_match('~^https?://~', $url)) {
            return $url;
        }
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $root = (string) ($CFG_GLPI['root_doc'] ?? '');
        if ($root !== '' && str_starts_with($url, $root)) {
            $url = substr($url, strlen($root));
        }
        return $base . $url;
    }
}
