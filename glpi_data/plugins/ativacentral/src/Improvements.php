<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use TicketValidation;
use Toolbox;
use User;
use UserEmail;

/**
 * Melhorias: chamados do tipo "Melhoria" (Ativa Central).
 *
 * - Continua sendo um chamado do GLPI (o usuario ve igual), mas fica fora da
 *   lista de Chamados e tem numeracao propria (#1, #2...).
 * - Ao abrir (ou mudar para) Melhoria, pede a aprovacao do gestor do setor de
 *   melhorias (Gestores, normalmente o T.I.) por e-mail e no sino; os membros
 *   desse setor recebem outro aviso ("melhoria nova").
 * - O gestor aprova na tela da melhoria (front/improvement.approve.php),
 *   definindo horas estimadas, prioridade, ferramenta e modulo; ou muda o tipo
 *   para Servico, e ela vira um chamado normal (volta para Chamados). Rejeitada
 *   continua Melhoria, com status refused, e o chamado fica fechado.
 * - Aprovadas aparecem na lista "Melhorias" (front/improvements.php).
 */
final class Improvements
{
    public const TABLE = 'glpi_plugin_ativacentral_improvements';

    /** Permite aceitar a aprovacao do GLPI (so pela tela de aprovacao daqui). */
    private static bool $approving = false;

    public static function url(): string
    {
        return Shell::url('/front/improvements.php');
    }

    public static function approveUrl(int $ticketId): string
    {
        return Shell::url('/front/improvement.approve.php?id=' . $ticketId);
    }

    /** Criterio para tirar as melhorias das listas de chamados (alias da tabela de chamados). */
    public static function excludeCriteria(string $alias = 't'): array
    {
        global $DB;
        if (!$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            return [];
        }
        return ['NOT' => [$alias . '.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']])]];
    }

    public static function isImprovement(int $ticketId): bool
    {
        global $DB;
        if ($ticketId <= 0 || !$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            return false;
        }
        return countElementsInTable('glpi_plugin_ativacentral_ticketkinds', ['tickets_id' => $ticketId, 'kind' => 'improvement']) > 0;
    }

    /** @return array<string, mixed> linha da melhoria (vazia se nao existe) */
    public static function row(int $ticketId): array
    {
        global $DB;
        $empty = ['id' => 0, 'tickets_id' => $ticketId, 'number' => 0, 'status' => '', 'approver_id' => 0, 'hours' => null, 'priority' => 0,
            'tool' => '', 'module' => '', 'it_due_date' => null, 'comment' => '', 'requested_at' => null, 'decided_at' => null];
        if ($ticketId <= 0 || !self::ensureTable()) {
            return $empty;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current();
        return $row ? $row + $empty : $empty;
    }

    private static function save(int $ticketId, array $fields): void
    {
        global $DB;
        if (!self::ensureTable()) {
            return;
        }
        $old = self::row($ticketId);
        try {
            ImprovementLog::diff($ticketId, $old, $fields);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Log da melhoria: ' . $e->getMessage() . "\n");
        }
        if ((int) $old['id'] > 0) {
            $DB->update(self::TABLE, $fields, ['tickets_id' => $ticketId]);
        } else {
            $DB->insert(self::TABLE, $fields + ['tickets_id' => $ticketId, 'number' => self::nextNumber()]);
        }
    }

    // ------------------------------------------------------------------
    // Pedido de aprovacao
    // ------------------------------------------------------------------

    /** Tipo do chamado foi gravado: Melhoria ainda sem pedido -> pede aprovacao. */
    public static function onKind(int $ticketId, string $kind): void
    {
        if ($kind !== 'improvement') {
            // Era melhoria e mudou de tipo pela tela do chamado: sai de Melhorias.
            if (in_array(self::row($ticketId)['status'], ['pending', 'approved', 'refused'], true)) {
                self::leaveImprovements($ticketId);
            }
            return;
        }
        // Virou melhoria logo ao abrir: devolve o numero de chamado
        $was = TicketNumbers::release($ticketId);
        try {
            $row = self::row($ticketId);
            // Nova, ou voltou a ser melhoria depois de virar servico.
            if (in_array($row['status'], ['', 'converted'], true)) {
                self::requestApproval($ticketId);
            }
            // O e-mail da abertura ja estava na fila falando em chamado, com o numero de chamado
            Mail::queuedAsImprovement($ticketId, $was);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao pedir a aprovacao da melhoria #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /** @return list<int> gestores que aprovam melhorias (Gestores > setor das melhorias) */
    public static function approvers(int $ticketId = 0): array
    {
        return Managers::improvementApprovers();
    }

    public static function requestApproval(int $ticketId): void
    {
        global $DB;
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId)) {
            return;
        }
        $approvers = self::approvers($ticketId);
        self::save($ticketId, ['status' => 'pending', 'requested_at' => date('Y-m-d H:i:s'), 'approver_id' => $approvers[0] ?? 0, 'decided_at' => null]);
        // Pedido antigo ainda aberto (ex.: voltou a ser melhoria) nao duplica.
        $waiting = [];
        foreach ($DB->request(['SELECT' => 'items_id_target', 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $ticketId, 'itemtype_target' => 'User', 'status' => TicketValidation::WAITING]]) as $v) {
            $waiting[(int) $v['items_id_target']] = true;
        }
        foreach ($approvers as $uid) {
            if (isset($waiting[$uid])) {
                continue;
            }
            // Sem o e-mail nativo: o nosso (abaixo) ja leva o link da aprovacao.
            (new TicketValidation())->add([
                'tickets_id'         => $ticketId,
                'itemtype_target'    => 'User',
                'items_id_target'    => $uid,
                'comment_submission' => 'Melhoria: aprove definindo horas estimadas, prioridade, ferramenta e módulo.',
                '_disablenotif'      => true,
            ]);
        }
        if ($approvers !== []) {
            try {
                $ticket->getFromDB($ticketId);
                TicketView::setStatus($ticket, 'waiting_approval');
            } catch (\Throwable $e) {
                // O pedido ja foi feito; o status e so informativo.
            }
        }
        self::notify($ticketId, 'request');
    }

    /** T.I. lembra o gestor que ha uma melhoria esperando. @throws \InvalidArgumentException */
    public static function remind(int $ticketId): void
    {
        if (self::row($ticketId)['status'] !== 'pending') {
            throw new \InvalidArgumentException('Esta melhoria não está aguardando aprovação.');
        }
        if (self::approvers($ticketId) === []) {
            throw new \InvalidArgumentException('Nenhum gestor cadastrado para aprovar melhorias (Usuários e equipes › Gestores).');
        }
        self::notify($ticketId, 'remind');
    }

    /**
     * E-mails: 'request' (gestor: aprovar; T.I.: melhoria nova), 'remind'
     * (gestor), 'approved'/'refused' (T.I.).
     */
    private static function notify(int $ticketId, string $kind): void
    {
        global $CFG_GLPI, $DB;
        try {
            if (empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing'])) {
                return;
            }
            $ticket = new Ticket();
            if (!$ticket->getFromDB($ticketId)) {
                return;
            }
            $row = self::row($ticketId);
            $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            $num = '#' . (int) $row['number'];
            $subject = (string) $ticket->fields['name'];
            $requesters = implode(', ', self::actorNames($ticketId, 1));
            $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/ativacentral/front/improvement.approve.php?id=' . $ticketId;
            $rows = ['Melhoria' => $e($num . ' ' . $subject), 'Solicitante' => $e($requesters ?: '—'), 'Aberta em' => $e(date('d/m/Y H:i', strtotime((string) $ticket->fields['date'])))];
            // Descricao fora da tabela, uma pergunta por linha (como no e-mail de chamado novo)
            $descBox = NewTicketMail::descBox(NewTicketMail::descText((string) $ticket->fields['content']));
            $approvers = self::approvers($ticketId);
            $send = static function (array $users, string $subj, string $title, string $intro, string $button, array $extra = []) use ($rows, $base, $e, $descBox): void {
                foreach (array_unique($users) as $uid) {
                    $email = UserEmail::getDefaultForUser($uid);
                    if ($email === '') {
                        continue;
                    }
                    $name = TaskApproval::userName($uid);
                    $html = Mail::layoutPublic($e($title), $e($subj), '<p>Olá, ' . $e($name) . '.</p><p>' . $intro . '</p>' . Mail::tablePublic($rows + $extra) . $descBox, $e($button), $e($base), 'Equipe de T.I. — Ativa Locação.');
                    $text = "Olá, $name.\n\n" . html_entity_decode(strip_tags(str_replace('<br>', "\n", $intro)), ENT_QUOTES, 'UTF-8') . "\n\n$button: $base";
                    Mail::queueSystemMail($email, $subj, $html, $text, 'ativa_improvement');
                }
            };
            $gestor = implode(', ', array_map([TaskApproval::class, 'userName'], $approvers));
            switch ($kind) {
                case 'request':
                case 'remind':
                    $send($approvers, ($kind === 'remind' ? 'Lembrete: ' : '') . 'Melhoria ' . $num . ' aguardando sua aprovação',
                        $kind === 'remind' ? 'Lembrete: melhoria aguardando sua aprovação' : 'Melhoria aguardando sua aprovação',
                        'Foi aberta uma solicitação de <b>melhoria</b> e ela precisa da sua aprovação. Ao aprovar, defina as <b>horas estimadas</b>, a <b>prioridade</b>, a <b>ferramenta</b> e o <b>módulo</b>. Se não for uma melhoria, mude o tipo para <b>Serviço</b> e ela vira um chamado normal.',
                        'Ver e aprovar');
                    if ($kind === 'request') {
                        // Aviso diferente para o T.I.: so informa (quem aprova e o gestor).
                        $team = array_diff(Managers::improvementTeam(), $approvers);
                        $send($team, 'Nova melhoria ' . $num . ': ' . $subject, 'Nova melhoria aberta',
                            'Foi aberta uma nova melhoria. Ela aguarda a aprovação de <b>' . $e($gestor ?: 'um gestor (nenhum cadastrado em Gestores)') . '</b>. Se ele não vir, use o botão <b>Lembrar o gestor</b> na tela da melhoria.',
                            'Abrir melhoria', ['Gestor' => $e($gestor ?: '—')]);
                    }
                    break;
                case 'refused_requester':
                    $req = [];
                    foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 1]]) as $r) {
                        $req[] = (int) $r['users_id'];
                    }
                    $req = array_values(array_diff($req, [(int) $row['approver_id']]));
                    $send($req, 'Sua solicitação de melhoria não foi aprovada: ' . $subject, 'Melhoria não aprovada',
                        '<b>' . $e(TaskApproval::userName((int) $row['approver_id'])) . '</b> analisou a sua solicitação de melhoria e ela não foi aprovada. A melhoria foi encerrada como recusada.',
                        'Ver a melhoria', ['Motivo' => nl2br($e($row['comment']))]);
                    break;
                case 'approved':
                case 'refused':
                    // So o responsavel definido pelo gestor recebe (sem responsavel, ninguem do T.I.)
                    $team = array_values(array_diff(self::actorIds($ticketId, 2), [(int) $row['approver_id']]));
                    $ok = $kind === 'approved';
                    $extra = $ok
                        ? ['Horas estimadas' => $e(self::hours((float) $row['hours'])), 'Prioridade' => $e(TicketForm::PRIORITIES[(int) $row['priority']] ?? ''), 'Ferramenta' => $e($row['tool']), 'Módulo' => $e($row['module'])]
                        : ['Motivo' => $e($row['comment'])];
                    $send($team, 'Melhoria ' . $num . ($ok ? ' aprovada' : ' reprovada') . ': ' . $subject, $ok ? 'Melhoria aprovada' : 'Melhoria reprovada',
                        '<b>' . $e(TaskApproval::userName((int) $row['approver_id'])) . '</b> ' . ($ok ? 'aprovou a melhoria. Ela já está na lista de Melhorias.' : 'reprovou a melhoria.'),
                        'Abrir melhoria', $extra);
                    break;
            }
        } catch (\Throwable $ex) {
            Toolbox::logInFile('ativacentral', 'Falha no e-mail da melhoria #' . $ticketId . ': ' . $ex->getMessage() . "\n");
        }
    }

    /** @return list<int> ids dos atores do chamado (1 solicitante, 2 atendente) */
    private static function actorIds(int $ticketId, int $type): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => $type]]) as $r) {
            $out[] = (int) $r['users_id'];
        }
        return $out;
    }

    /** @return list<string> nomes dos atores do chamado (1 solicitante, 2 atendente) */
    private static function actorNames(int $ticketId, int $type): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => $type]]) as $r) {
            $out[] = TaskApproval::userName((int) $r['users_id']);
        }
        return array_values(array_filter($out));
    }

    /**
     * Gestor (ou T.I.) muda o tipo (Servico, Incidente, Projeto): vira chamado
     * normal (sai de Melhorias, volta para Chamados com o numero do chamado).
     *
     * @throws \InvalidArgumentException
     */
    public static function convertTo(int $ticketId, int $userId, string $kind): void
    {
        global $DB;
        if (!self::canChangeType($ticketId, $userId)) {
            throw new \InvalidArgumentException('Só o gestor ou o T.I. pode mudar o tipo.');
        }
        if ($kind === 'improvement') {
            return;
        }
        if (!isset(Statuses::KINDS[$kind])) {
            throw new \InvalidArgumentException('Tipo inválido.');
        }
        $DB->updateOrInsert('glpi_plugin_ativacentral_ticketkinds', ['kind' => $kind], ['tickets_id' => $ticketId]);
        $ticket = new Ticket();
        $glpiType = (int) Statuses::KINDS[$kind][1];
        if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['type'] !== $glpiType) {
            $ticket->update(['id' => $ticketId, 'type' => $glpiType]);
        }
        self::leaveImprovements($ticketId);
        Statuses::logEvent($ticketId, 'Tipo alterado de Melhoria para ' . Statuses::KINDS[$kind][0] . ' por ' . TaskApproval::userName($userId));
        // Virou chamado: o SLA conta a partir de agora.
        Sla::sync($ticketId, true);        // Assunto sem o "[Protheus] Melhoria – modulo –" da abertura
        self::cleanName($ticketId);
    }

    /** Tira do assunto o que repete categoria, modulo e "Melhoria" (direto no banco, sem e-mail). */
    public static function cleanName(int $ticketId): void
    {
        global $DB;
        $row = $DB->request(['SELECT' => ['name', 'itilcategories_id'], 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $ticketId], 'LIMIT' => 1])->current();
        if (!$row) {
            return;
        }
        $name = (string) $row['name'];
        $clean = self::cleanSubject($name, (int) $row['itilcategories_id'], TicketCategories::module($ticketId));
        if ($clean !== '' && $clean !== $name) {
            $DB->update('glpi_tickets', ['name' => $clean], ['id' => $ticketId]);
        }
    }

    /** Uma vez: limpa o assunto das melhorias que ja viraram chamado. */
    public static function cleanConvertedNamesOnce(): void
    {
        global $DB;
        $mark = 'converted_names_v1';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark]) || !$DB->tableExists(self::TABLE)) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            foreach ($DB->request(['SELECT' => ['tickets_id'], 'FROM' => self::TABLE, 'WHERE' => ['status' => 'converted']]) as $r) {
                self::cleanName((int) $r['tickets_id']);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'cleanConvertedNamesOnce: ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Melhoria marcada por engano (ainda aguardando o gestor) volta a ser chamado
     * na subcategoria escolhida, sem e-mail para ninguem.
     *
     * @throws \InvalidArgumentException
     */
    public static function backToTicket(int $ticketId, int $userId, int $categoryId): void
    {
        global $CFG_GLPI;
        if (!in_array(self::row($ticketId)['status'], ['pending', ''], true)) {
            throw new \InvalidArgumentException('Só melhoria ainda aguardando aprovação volta a ser chamado por aqui.');
        }
        if ($categoryId <= 0) {
            throw new \InvalidArgumentException('Escolha a subcategoria do chamado.');
        }
        $kind = TicketCategories::kindFor($categoryId) ?: 'service';
        if ($kind === 'improvement') {
            throw new \InvalidArgumentException('Escolha uma subcategoria que não seja de melhoria.');
        }
        $notif = $CFG_GLPI['use_notifications'] ?? 0;
        $CFG_GLPI['use_notifications'] = 0;
        try {
            self::convertTo($ticketId, $userId, $kind);
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId)) {
                $ticket->update(['id' => $ticketId, 'itilcategories_id' => $categoryId, '_disablenotif' => true]);
            }
            // Fora do Protheus o modulo sai; no Protheus fica o que ja tinha
            if (!TicketCategories::isProtheus($categoryId)) {
                TicketCategories::saveModule($ticketId, $categoryId, '', false);
            }
        } finally {
            $CFG_GLPI['use_notifications'] = $notif;
        }
    }

    /**
     * Melhoria recusada vira chamado normal (Servico) e volta a ficar aberto
     * para o T.I. atender.
     *
     * @throws \InvalidArgumentException
     */
    public static function refusedToTicket(int $ticketId, int $userId, string $kind = 'service'): void
    {
        if (self::row($ticketId)['status'] !== 'refused') {
            throw new \InvalidArgumentException('Só melhoria recusada pode virar chamado por aqui.');
        }
        self::convertTo($ticketId, $userId, $kind !== '' && $kind !== 'improvement' ? $kind : 'service');
        Statuses::clearCancelled($ticketId);
        $ticket = new Ticket();
        if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['status'] >= Ticket::SOLVED) {
            $hasTech = countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticketId, 'type' => 2]) > 0;
            $ticket->update(['id' => $ticketId, 'status' => $hasTech ? Ticket::ASSIGNED : Ticket::INCOMING, 'solvedate' => null, 'closedate' => null]);
        }
    }

    /**
     * Assunto sem o que repete categoria, subcategoria, modulo e a palavra
     * "Melhoria" ("[Protheus] Melhoria – 05-Faturamento – Nota" -> "Nota").
     */
    public static function cleanSubject(string $name, int $categoryId, string $module): string
    {
        [$cat, $sub] = TicketCategories::split($categoryId);
        return TicketsList::shortTitle($name, implode(' > ', array_filter([$cat, $sub, 'Melhoria', 'Melhorias'])), $module);
    }

    /**
     * Dados da parte "virar chamado" da janela Reprovar: assunto limpo,
     * categorias sem as subcategorias de melhoria, modulo e tipo por subcategoria.
     */
    public static function reclassifyData(int $ticketId): array
    {
        $ticket = new Ticket();
        $ticket->getFromDB($ticketId);
        $catId = (int) ($ticket->fields['itilcategories_id'] ?? 0);
        $module = TicketCategories::module($ticketId);
        [$cat] = TicketCategories::split($catId);
        $tree = [];
        foreach (TicketCategories::tree() as $name => $items) {
            $items = array_values(array_filter($items, static fn (array $it): bool => TicketCategories::kindFor($it['id']) !== 'improvement'));
            if ($items !== []) {
                $tree[] = ['name' => $name, 'protheus' => $name === TicketCategories::PROTHEUS, 'items' => $items];
            }
        }
        $kindOf = TicketCategories::kindMap();
        $cur = isset($kindOf[$catId]) && $kindOf[$catId] !== 'improvement' ? $catId : 0;
        return [
            'subject'  => self::cleanSubject((string) ($ticket->fields['name'] ?? ''), $catId, $module),
            'original' => (string) ($ticket->fields['name'] ?? ''),
            'category' => $cat,
            'sub'      => $cur,
            'module'   => $module,
            'tree'     => $tree,
            'kind_of'  => array_filter($kindOf, static fn (string $k): bool => $k !== 'improvement'),
            'kinds'    => array_filter(TicketCategories::kindOptions(), static fn (string $k): bool => $k !== 'improvement', ARRAY_FILTER_USE_KEY),
            'modules'  => TicketCategories::MODULES,
        ];
    }

    /**
     * Le e confere o que veio da janela (assunto, subcategoria, modulo, tipo).
     *
     * @return array{kind: string, category: int, module: string, subject: string}
     * @throws \InvalidArgumentException
     */
    public static function reclassifyInput(array $post): array
    {
        $category = (int) ($post['rc_category'] ?? 0);
        if ($category <= 0 || TicketCategories::split($category)[1] === '') {
            throw new \InvalidArgumentException('Escolha a categoria e a subcategoria do chamado.');
        }
        if (TicketCategories::kindFor($category) === 'improvement') {
            throw new \InvalidArgumentException('Escolha uma subcategoria que não seja de melhoria.');
        }
        $kind = (string) ($post['kind'] ?? '');
        if ($kind === '' || $kind === 'improvement' || !isset(Statuses::KINDS[$kind])) {
            $kind = TicketCategories::kindFor($category) ?: 'service';
        }
        $subject = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['rc_subject'] ?? '')));
        if ($subject === '') {
            throw new \InvalidArgumentException('Escreva o assunto do chamado.');
        }
        return ['kind' => $kind, 'category' => $category, 'module' => (string) ($post['rc_module'] ?? ''), 'subject' => mb_substr($subject, 0, 250)];
    }

    /** Depois de virar chamado: grava assunto, subcategoria e modulo, sem e-mail. */
    public static function reclassify(int $ticketId, array $in): void
    {
        global $CFG_GLPI;
        $notif = $CFG_GLPI['use_notifications'] ?? 0;
        $CFG_GLPI['use_notifications'] = 0;
        try {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId)) {
                $ticket->update(['id' => $ticketId, 'name' => $in['subject'], 'itilcategories_id' => $in['category'], '_disablenotif' => true]);
            }
            TicketCategories::saveModule($ticketId, $in['category'], $in['module'], false);
        } finally {
            $CFG_GLPI['use_notifications'] = $notif;
        }
    }

    /** Deixa de ser melhoria: pedidos de aprovacao abertos saem e o chamado volta ao normal. */
    private static function leaveImprovements(int $ticketId): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $ticketId, 'status' => TicketValidation::WAITING]]) as $v) {
            (new TicketValidation())->delete(['id' => (int) $v['id']], true);
        }
        self::save($ticketId, ['status' => 'converted', 'decided_at' => date('Y-m-d H:i:s')]);
        try {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['status'] === Ticket::WAITING) {
                TicketView::setStatus($ticket, '');
            }
        } catch (\Throwable $e) {
            // segue
        }
    }

    public static function canChangeType(int $ticketId, int $userId): bool
    {
        if (!in_array(self::row($ticketId)['status'], ['pending', 'approved', 'refused'], true)) {
            return false;
        }
        return in_array($userId, self::approvers($ticketId), true) || Session::haveRight('ticket', UPDATE);
    }

    // ------------------------------------------------------------------
    // Decisao do gestor
    // ------------------------------------------------------------------

    /** O usuario e um dos aprovadores pedidos e ainda nao respondeu? */
    public static function pendingValidation(int $ticketId, int $userId): ?int
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_ticketvalidations',
            'WHERE'  => ['tickets_id' => $ticketId, 'status' => TicketValidation::WAITING, 'OR' => [
                ['itemtype_target' => 'User', 'items_id_target' => $userId],
                ['users_id_validate' => $userId],
            ]],
            'LIMIT'  => 1,
        ])->current();
        return $row ? (int) $row['id'] : null;
    }

    public static function canDecide(int $ticketId, int $userId): bool
    {
        if (!in_array(self::row($ticketId)['status'], ['pending', ''], true)) {
            return false;
        }
        // Pedido feito a ele, ou ele e gestor das melhorias (ex.: cadastrado depois do pedido).
        return self::pendingValidation($ticketId, $userId) !== null || in_array($userId, self::approvers($ticketId), true);
    }

    /** Pedido de aprovacao do gestor (cria se ele foi cadastrado depois do pedido). */
    private static function validationFor(int $ticketId, int $userId): ?int
    {
        $id = self::pendingValidation($ticketId, $userId);
        if ($id !== null || !self::canDecide($ticketId, $userId)) {
            return $id;
        }
        $new = (int) (new TicketValidation())->add([
            'tickets_id' => $ticketId, 'itemtype_target' => 'User', 'items_id_target' => $userId,
            'comment_submission' => 'Melhoria', '_disablenotif' => true,
        ]);
        return $new > 0 ? $new : null;
    }

    /** @throws \InvalidArgumentException */
    public static function approve(int $ticketId, int $userId, array $input): void
    {
        $validationId = self::validationFor($ticketId, $userId);
        if ($validationId === null) {
            throw new \InvalidArgumentException('Esta melhoria não está aguardando a sua aprovação.');
        }
        $fields = self::validFields($input);
        $tech = (int) ($input['tech_id'] ?? 0);
        // Responsavel e opcional: se escolhido, precisa ser do T.I.
        if ($tech > 0 && !in_array($tech, array_column(self::techOptions($ticketId), 'id'), true)) {
            throw new \InvalidArgumentException('Escolha um responsável do T.I.');
        }
        $ticket = new Ticket();
        $ticket->getFromDB($ticketId);
        $now = date('Y-m-d H:i:s');
        self::save($ticketId, $fields + ['status' => 'approved', 'approver_id' => $userId, 'decided_at' => $now, 'comment' => mb_substr(trim(strip_tags((string) ($input['comment'] ?? ''))), 0, 2000)]);
        self::$approving = true;
        try {
            (new TicketValidation())->update(['id' => $validationId, 'status' => TicketValidation::ACCEPTED, 'comment_validation' => trim((string) ($input['comment'] ?? '')) ?: 'Melhoria aprovada.']);
        } finally {
            self::$approving = false;
        }
        // Prioridade do chamado acompanha a definida pelo gestor.
        $ticket->update(['id' => $ticketId, 'priority' => (int) $fields['priority']]);
        try {
            $ticket->getFromDB($ticketId);
            if ((int) $ticket->fields['status'] === Ticket::WAITING) {
                TicketView::setStatus($ticket, '');
            }
        } catch (\Throwable $e) {
            // segue
        }
        if ($tech > 0) {
            self::setTech($ticketId, $tech);
        }
        self::dropOtherValidations($ticketId);
        Statuses::logEvent($ticketId, 'Melhoria aprovada por ' . TaskApproval::userName($userId) . ($tech > 0 ? '; responsável: ' . TaskApproval::userName($tech) : ''));
        self::notify($ticketId, 'approved');
        DesktopAlerts::improvementDecided($ticketId, true, $userId);
    }

    /** @throws \InvalidArgumentException */
    /** Motivos rapidos da rejeicao. */
    /** Ferramentas que o gestor pode escolher (combo). */
    public const TOOLS = ['Protheus'];

    /** Modulos que o gestor pode escolher (combo). */
    public const MODULES = TicketCategories::MODULES;

    public const REFUSE_REASONS = [
        'priority' => 'Não é prioridade agora',
        'exists'   => 'Já existe no sistema',
        'scope'    => 'Fora do escopo do T.I.',
        'cost'     => 'Custo alto',
        'other'    => 'Outro',
    ];

    /**
     * Gestor rejeita: fica no historico de "Reprovadas" com o motivo e vira chamado normal (Servico)
     * (com a explicacao visivel ao solicitante) e o T.I. e avisado.
     *
     * @throws \InvalidArgumentException
     */
    public static function refuse(int $ticketId, int $userId, string $reason, string $code = 'other', bool $notifyRequester = true): void
    {
        global $DB;
        $validationId = self::validationFor($ticketId, $userId);
        if ($validationId === null) {
            throw new \InvalidArgumentException('Esta melhoria não está aguardando a sua aprovação.');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Explique ao solicitante por que a melhoria foi rejeitada.');
        }
        $label = self::REFUSE_REASONS[$code] ?? self::REFUSE_REASONS['other'];
        $full = ($code !== 'other' ? $label . ': ' : '') . $reason;
        (new TicketValidation())->update(['id' => $validationId, 'status' => TicketValidation::REFUSED, 'comment_validation' => $full]);
        self::save($ticketId, ['status' => 'refused', 'approver_id' => $userId, 'decided_at' => date('Y-m-d H:i:s'), 'comment' => mb_substr($full, 0, 2000)]);
        self::dropOtherValidations($ticketId);
        Statuses::logEvent($ticketId, 'Melhoria rejeitada por ' . TaskApproval::userName($userId));
        // Explicacao na conversa (o solicitante ve) e chamado encerrado.
        try {
            (new \ITILFollowup())->add([
                'itemtype' => 'Ticket', 'items_id' => $ticketId, 'is_private' => 0,
                'content'  => '<p><b>Melhoria não aprovada</b> (' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ').</p><p>' . nl2br(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')) . '</p>',
                '_disablenotif' => true,
            ]);
            // Rejeitada continua Melhoria (aparece como Recusada para quem pediu) e o chamado e fechado.
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['status'] < Ticket::CLOSED) {
                \PendingReason_Item::deleteForItem($ticket);
                $ticket->update(['id' => $ticketId, 'status' => Ticket::CLOSED, '_disablenotif' => true]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao encerrar a melhoria rejeitada #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
        self::notify($ticketId, 'refused');
        if ($notifyRequester) {
            self::notify($ticketId, 'refused_requester');
            DesktopAlerts::improvementDecided($ticketId, false, $userId);
        }
    }

    /**
     * Pode cancelar: melhoria ainda nao concluida (nem recusada/cancelada) e a pessoa e
     * quem pediu, quem aprova ou o T.I. (direito de alterar chamados no Super-Admin).
     */
    public static function canCancel(int $ticketId, int $userId): bool
    {
        if ($userId <= 0 || !self::isImprovement($ticketId) || self::row($ticketId)['status'] === 'refused' || Statuses::isCancelled($ticketId)) {
            return false;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticketId) || (int) $ticket->fields['status'] >= Ticket::SOLVED || (int) $ticket->fields['is_deleted'] === 1) {
            return false;
        }
        if (in_array($userId, self::actorIds($ticketId, 1), true) || self::canDecide($ticketId, $userId)) {
            return true;
        }
        return Session::getCurrentInterface() === 'central' && (bool) Session::haveRight('ticket', UPDATE);
    }

    /**
     * Cancela a melhoria: fica "Cancelada" (com quem, quando e o motivo), sai das
     * aprovacoes pendentes e o chamado e fechado.
     *
     * @throws \InvalidArgumentException
     */
    public static function cancel(int $ticketId, int $userId, string $reason, bool $finished = false): void
    {
        // $finished: status em lote do T.I. numa ja finalizada (quem chama confere a permissao)
        if (!$finished && !self::canCancel($ticketId, $userId)) {
            throw new \InvalidArgumentException('Esta melhoria não pode ser cancelada.');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Informe o motivo do cancelamento.');
        }
        $who = TaskApproval::userName($userId);
        self::dropOtherValidations($ticketId);
        Statuses::markCancelled($ticketId, $reason);
        Statuses::logEvent($ticketId, 'Melhoria cancelada por ' . $who);
        try {
            (new \ITILFollowup())->add([
                'itemtype' => 'Ticket', 'items_id' => $ticketId, 'is_private' => 0,
                'content'  => '<p><b>Melhoria cancelada</b> por ' . htmlspecialchars($who, ENT_QUOTES, 'UTF-8') . '.</p><p>' . nl2br(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')) . '</p>',
                '_disablenotif' => true,
            ]);
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['status'] < Ticket::CLOSED) {
                \PendingReason_Item::deleteForItem($ticket);
                $ticket->update(['id' => $ticketId, 'status' => Ticket::CLOSED, '_disablenotif' => true]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao encerrar a melhoria cancelada #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /** Status que dao para escolher em lote na lista de Melhorias (Concluido e Cancelado pedem um texto so). */
    public const BULK_STATUSES = ['backlog', 'running', 'waiting_user', 'waiting_third', 'waiting_approval', 'done', 'cancelled'];

    /**
     * Situacao para o status em lote: approved, pending (espera o gestor), done
     * (finalizada: reabre ao mudar), cancelled (reabre), locked (cancelada sem ter
     * sido aprovada) ou vazio (recusada).
     */
    private static function bulkState(string $status, bool $cancelled, int $ticketStatus): string
    {
        return match (true) {
            $status === 'refused'                                      => '',
            $cancelled                                                 => $status === 'approved' ? 'cancelled' : 'locked',
            $status !== 'approved'                                     => 'pending',
            $ticketStatus >= Ticket::SOLVED                            => 'done',
            default                                                    => 'approved',
        };
    }

    /** Finalizada ou cancelada volta a ficar aberta, sem aviso (o novo status vem em seguida). */
    private static function reopenForBulk(Ticket $ticket): void
    {
        global $DB;
        $id = (int) $ticket->getID();
        $ticket->update(['id' => $id, 'status' => Ticket::ASSIGNED, '_disablenotif' => true]);
        $ticket->getFromDB($id);
        if ((int) $ticket->fields['status'] >= Ticket::SOLVED || !empty($ticket->fields['solvedate']) || !empty($ticket->fields['closedate'])) {
            // Perfil sem a passagem Fechado > Em atendimento: grava direto
            $DB->update('glpi_tickets', ['status' => Ticket::ASSIGNED, 'solvedate' => null, 'closedate' => null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
            $ticket->getFromDB($id);
        }
        Statuses::clearCancelled($id);
    }

    /**
     * Muda o status de varias melhorias de uma vez, pelas mesmas regras da tela da
     * melhoria. O texto (motivo do cancelamento ou solucao) vale para todas.
     *
     * @param list<int> $ids
     * @return array{done: int, skipped: list<string>} quantas mudaram e, das outras, "#numero motivo"
     * @throws \InvalidArgumentException
     */
    public static function bulkStatus(array $ids, string $status, string $text): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $text = trim(strip_tags($text));
        if ($ids === []) {
            throw new \InvalidArgumentException('Nenhuma melhoria selecionada.');
        }
        if (!in_array($status, self::BULK_STATUSES, true)) {
            throw new \InvalidArgumentException('Escolha o novo status.');
        }
        if ($status === 'cancelled' && mb_strlen($text) < 3) {
            throw new \InvalidArgumentException('Informe o motivo do cancelamento.');
        }
        if ($status === 'done' && $text === '') {
            throw new \InvalidArgumentException('Descreva o que foi feito para finalizar.');
        }
        $post = match ($status) {
            'cancelled' => ['ticket_action' => 'improvement_cancel', 'cancel_reason' => $text],
            'done'      => ['ticket_action' => 'solve', 'solution' => '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</p>'],
            default     => ['ticket_action' => 'status', 'status' => $status],
        };
        // Cada mudanca grava historico, SLA e avisos: muitas de uma vez passam do tempo padrao
        @set_time_limit(0);
        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $number = '#' . TicketNumbers::of($id);
            try {
                $ticket = new Ticket();
                if (!self::isImprovement($id) || !$ticket->getFromDB($id) || (int) $ticket->fields['is_deleted'] === 1 || !$ticket->canUpdateItem()) {
                    throw new \InvalidArgumentException('sem permissão para alterar');
                }
                $st = self::bulkState((string) self::row($id)['status'], Statuses::isCancelled($id), (int) $ticket->fields['status']);
                $why = match (true) {
                    $st === ''                                                         => 'já foi reprovada',
                    $status === 'cancelled' && in_array($st, ['cancelled', 'locked'], true) => 'já está cancelada',
                    $status === 'done' && $st === 'done'                               => 'já foi finalizada',
                    $status !== 'cancelled' && $st === 'locked'                        => 'foi cancelada antes de o gestor aprovar',
                    $status !== 'cancelled' && $st === 'pending'                       => 'ainda espera a aprovação do gestor',
                    default                                                            => '',
                };
                if ($why !== '') {
                    throw new \InvalidArgumentException($why);
                }
                if ($status === 'cancelled' && (int) $ticket->fields['status'] >= Ticket::SOLVED) {
                    // Ja finalizada: so passa a contar como cancelada, com o motivo
                    self::cancel($id, (int) Session::getLoginUserID(), $text, true);
                } else {
                    if ($status !== 'cancelled' && in_array($st, ['done', 'cancelled'], true)) {
                        self::reopenForBulk($ticket);
                    }
                    TicketView::handle($ticket, $post);
                }
                $done++;
            } catch (\InvalidArgumentException $e) {
                $skipped[] = $number . ' ' . rtrim($e->getMessage(), '.');
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Falha no status em lote da melhoria ' . $id . ': ' . $e->getMessage() . "\n");
                $skipped[] = $number . ' não foi possível alterar';
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /** Observacao interna (so o T.I. ve) ao mudar o tipo. */
    public static function privateNote(int $ticketId, string $note): void
    {
        $note = trim(strip_tags($note));
        if ($note === '') {
            return;
        }
        try {
            (new \ITILFollowup())->add([
                'itemtype' => 'Ticket', 'items_id' => $ticketId, 'is_private' => 1,
                'content'  => '<p>' . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')) . '</p>', '_disablenotif' => true,
            ]);
        } catch (\Throwable $e) {
            // a mudanca de tipo ja foi feita
        }
    }

    /** @return list<array{id: int, name: string}> quem pode ser o responsavel: o setor de T.I. (e quem ja atende) */
    public static function techOptions(int $ticketId): array
    {
        global $DB;
        $ids = Managers::improvementTeam();
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 2]]) as $r) {
            $ids[] = (int) $r['users_id'];
        }
        $out = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $name = TaskApproval::userName($id);
            if ($name !== '') {
                $out[] = ['id' => $id, 'name' => $name];
            }
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** Responsavel escolhido pelo gestor passa a ser o unico atendente do chamado. */
    private static function setTech(int $ticketId, int $userId): void
    {
        global $DB;
        try {
            $has = false;
            foreach ($DB->request(['SELECT' => ['id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ticketId, 'type' => 2]]) as $r) {
                if ((int) $r['users_id'] === $userId) {
                    $has = true;
                    continue;
                }
                (new \Ticket_User())->delete(['id' => (int) $r['id']], true);
            }
            if (!$has) {
                (new \Ticket_User())->add(['tickets_id' => $ticketId, 'users_id' => $userId, 'type' => \CommonITILActor::ASSIGN]);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao definir o responsavel da melhoria #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /** Decidida por um gestor: os pedidos dos outros gestores saem. */
    private static function dropOtherValidations(int $ticketId): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $ticketId, 'status' => TicketValidation::WAITING]]) as $v) {
            (new TicketValidation())->delete(['id' => (int) $v['id']], true);
        }
    }

    /** Edicao pelo T.I. na lista (mesmos campos + previsao). @throws \InvalidArgumentException */
    public static function update(int $ticketId, array $input): void
    {
        $row = self::row($ticketId);
        if ($row['status'] !== 'approved') {
            throw new \InvalidArgumentException('Só melhorias aprovadas podem ser editadas aqui.');
        }
        $fields = self::validFields($input);
        self::save($ticketId, $fields);
        $ticket = new Ticket();
        if ($ticket->getFromDB($ticketId) && (int) $ticket->fields['priority'] !== (int) $fields['priority']) {
            $ticket->update(['id' => $ticketId, 'priority' => (int) $fields['priority']]);
        }
    }

    /** Gestor aprovador (ou quem aprovou) pode ajustar a melhoria aprovada. */
    public static function canEditApproved(int $ticketId, int $userId): bool
    {
        $row = self::row($ticketId);
        if ($row['status'] !== 'approved' || $userId <= 0) {
            return false;
        }
        return (int) $row['approver_id'] === $userId || in_array($userId, self::approvers($ticketId), true);
    }

    /** Ajuste pela tela do chamado: so ferramenta, modulo, horas e previsao (prioridade fica a do chamado). */
    public static function updateDetails(int $ticketId, int $userId, array $input): void
    {
        if (!self::canEditApproved($ticketId, $userId)) {
            throw new \InvalidArgumentException('Só o gestor aprovador pode alterar os dados da melhoria.');
        }
        $row = self::row($ticketId);
        if (!isset($input['priority'])) {
            $input['priority'] = max(2, min(5, (int) $row['priority'] ?: 3));
        }
        $fields = self::validFields($input);
        self::save($ticketId, $fields);
        // Prioridade e categoria valem no chamado
        $ticket = new Ticket();
        if ($ticket->getFromDB($ticketId)) {
            $upd = ['id' => $ticketId];
            if ((int) $ticket->fields['priority'] !== (int) $fields['priority']) {
                $upd['priority'] = (int) $fields['priority'];
            }
            if (isset($input['itilcategories_id']) && (int) $input['itilcategories_id'] !== (int) $ticket->fields['itilcategories_id']) {
                $upd['itilcategories_id'] = max(0, (int) $input['itilcategories_id']);
            }
            if (count($upd) > 1) {
                $ticket->update($upd);
            }
        }
        // Responsavel: unico atendente do chamado
        $tech = (int) ($input['tech_id'] ?? 0);
        if ($tech > 0 && !in_array($tech, self::actorIds($ticketId, 2), true)) {
            if (!in_array($tech, array_column(self::techOptions($ticketId), 'id'), true)) {
                throw new \InvalidArgumentException('Escolha um responsável do T.I.');
            }
            self::setTech($ticketId, $tech);
        }
        Statuses::logEvent($ticketId, 'Dados da melhoria alterados por ' . TaskApproval::userName($userId));
        // Outro tipo: sai de Melhorias e vira chamado normal
        $kind = (string) ($input['kind'] ?? 'improvement');
        if ($kind !== 'improvement' && $kind !== '') {
            self::convertTo($ticketId, $userId, $kind);
        }
    }

    /** Troca so o responsavel da melhoria (card Pessoas), sem mexer nos outros dados. */
    public static function assignTech(int $ticketId, int $userId, int $tech): void
    {
        if (!self::canEditApproved($ticketId, $userId)) {
            throw new \InvalidArgumentException('Só o gestor aprovador pode trocar o responsável da melhoria.');
        }
        if (!in_array($tech, array_column(self::techOptions($ticketId), 'id'), true)) {
            throw new \InvalidArgumentException('Escolha um responsável do T.I.');
        }
        if (!in_array($tech, self::actorIds($ticketId, 2), true)) {
            self::setTech($ticketId, $tech);
        }
    }

    /** Tira o responsavel da melhoria (fica sem nenhum); so o gestor aprovador. */
    public static function unassignTech(int $ticketId, int $userId): void
    {
        if (!self::canEditApproved($ticketId, $userId)) {
            throw new \InvalidArgumentException('Só o gestor aprovador pode tirar o responsável da melhoria.');
        }
        $link = new \Ticket_User();
        foreach ($link->find(['tickets_id' => $ticketId, 'type' => 2]) as $row) {
            $link->delete(['id' => (int) $row['id']]);
        }
        Statuses::logEvent($ticketId, 'Responsável removido por ' . TaskApproval::userName($userId));
    }

    /** Importacao por planilha: grava a melhoria ja aprovada (antes de gravar o tipo, para nao pedir aprovacao). */
    public static function importRow(int $ticketId, array $fields): void
    {
        global $DB;
        // Numero da melhoria = ID da planilha, quando livre; senao segue a sequencia
        $n = (int) ($fields['number'] ?? 0);
        unset($fields['number']);
        if ($n > 0 && self::ensureTable()) {
            // O ID da planilha tem preferencia: melhoria que ja usava o numero vai para o fim
            foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => self::TABLE, 'WHERE' => ['number' => $n, 'NOT' => ['tickets_id' => $ticketId]]]) as $r) {
                $DB->update(self::TABLE, ['number' => max(self::nextNumber(), $n + 1)], ['tickets_id' => (int) $r['tickets_id']]);
            }
            $fields['number'] = $n;
        }
        self::save($ticketId, $fields);
    }

    /**
     * Uma vez: as ja importadas passam a ter o numero = ID da planilha (gravado no
     * texto "Importado da planilha (ID n)"), quando o numero nao e de outra melhoria.
     */
    public static function renumberImported(): void
    {
        global $DB;
        $mark = 'improvement_import_number_v2';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark]) || !self::ensureTable()) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            $want = [];
            foreach ($DB->request([
                'SELECT'     => ['i.tickets_id', 't.content'],
                'FROM'       => self::TABLE . ' AS i',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']]],
                'WHERE'      => ['t.content' => ['LIKE', '%Importado da planilha (ID %']],
            ]) as $r) {
                if (preg_match('~Importado da planilha \(ID (\d+)\)~', (string) $r['content'], $m) && (int) $m[1] > 0) {
                    $want[(int) $r['tickets_id']] = (int) $m[1];
                }
            }
            if (!$want) {
                return;
            }
            // ID repetido na planilha: so o primeiro fica com ele
            $used = [];
            foreach ($want as $tid => $n) {
                if (isset($used[$n])) {
                    unset($want[$tid]);
                    continue;
                }
                $used[$n] = true;
            }
            // O ID da planilha tem preferencia: as outras melhorias que usavam esses
            // numeros (ex.: testes criados antes) vao para depois do maior numero
            $max = max(array_merge([0], array_values($want)));
            $row = $DB->request(['SELECT' => ['MAX' => 'number AS n'], 'FROM' => self::TABLE])->current();
            $next = max($max, (int) ($row['n'] ?? 0)) + 1;
            foreach ($DB->request(['SELECT' => ['tickets_id', 'number'], 'FROM' => self::TABLE, 'ORDER' => 'number']) as $r) {
                $tid = (int) $r['tickets_id'];
                if (!isset($want[$tid]) && isset($used[(int) $r['number']])) {
                    $want[$tid] = $next++;
                }
            }
            // Em duas passadas para nao trombar enquanto troca
            foreach ($want as $tid => $n) {
                $DB->update(self::TABLE, ['number' => 1000000 + $n], ['tickets_id' => $tid]);
            }
            foreach ($want as $tid => $n) {
                $DB->update(self::TABLE, ['number' => $n], ['tickets_id' => $tid]);
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Renumerar melhorias importadas: ' . $e->getMessage() . "\n");
        }
    }

    /** @return array<string, int> assunto (normalizado) => numero das melhorias ja cadastradas */
    public static function existingSubjects(): array
    {
        global $DB;
        $out = [];
        if (!self::ensureTable()) {
            return $out;
        }
        // So melhorias que aparecem em Melhorias (aprovadas ou aguardando), fora da lixeira
        foreach ($DB->request([
            'SELECT' => ['t.name', 'i.number'],
            'FROM'   => self::TABLE . ' AS i',
            'INNER JOIN' => [
                'glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']],
                'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
            ],
            'WHERE'  => ['t.is_deleted' => 0, 'k.kind' => 'improvement', 'i.status' => ['pending', 'approved']],
        ]) as $r) {
            $out[ImprovementImport::norm((string) $r['name'])] = (int) $r['number'];
        }
        return $out;
    }

    /** Gancho ITEM_UPDATE de Ticket: prioridade alterada no chamado vai para a melhoria. */
    public static function onTicketUpdate(Ticket $ticket): void
    {
        global $DB;
        if (!in_array('priority', (array) ($ticket->updates ?? []), true)) {
            return;
        }
        $ticketId = (int) $ticket->getID();
        if (!self::ensureTable() || (int) self::row($ticketId)['id'] <= 0) {
            return;
        }
        // Escala do GLPI (1 a 6) cabe nas prioridades da melhoria (2 a 5)
        $prio = max(2, min(5, (int) $ticket->fields['priority']));
        $DB->update(self::TABLE, ['priority' => $prio], ['tickets_id' => $ticketId]);
    }

    /** @throws \InvalidArgumentException */
    private static function validFields(array $input): array
    {
        $hours = str_replace(',', '.', trim((string) ($input['hours'] ?? '')));
        $priority = (int) ($input['priority'] ?? 0);
        $tool = trim(strip_tags((string) ($input['tool'] ?? '')));
        $module = trim(strip_tags((string) ($input['module'] ?? '')));
        if (!is_numeric($hours) || (float) $hours <= 0) {
            throw new \InvalidArgumentException('Informe as horas estimadas (maior que zero).');
        }
        if (!isset(TicketForm::PRIORITIES[$priority])) {
            throw new \InvalidArgumentException('Escolha a prioridade.');
        }
        if (!in_array($tool, self::TOOLS, true)) {
            throw new \InvalidArgumentException('Escolha a ferramenta.');
        }
        if ($tool === '') {
            throw new \InvalidArgumentException('Informe a ferramenta.');
        }
        if (!in_array($module, self::MODULES, true)) {
            throw new \InvalidArgumentException('Escolha o módulo.');
        }
        $due = trim((string) ($input['it_due_date'] ?? ''));
        return [
            'hours'       => round((float) $hours, 2),
            'priority'    => $priority,
            'tool'        => mb_substr($tool, 0, 100),
            'module'      => mb_substr($module, 0, 100),
            'it_due_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $due) === 1 ? $due : null,
        ];
    }

    /** Aprovacao de Melhoria pela tela nativa do GLPI: obriga a usar a nossa (com os campos). */
    public static function beforeValidationUpdate(TicketValidation $validation): void
    {
        if (self::$approving || !is_array($validation->input)) {
            return;
        }
        if ((int) ($validation->input['status'] ?? 0) !== TicketValidation::ACCEPTED) {
            return;
        }
        $ticketId = (int) ($validation->fields['tickets_id'] ?? 0);
        if (!self::isImprovement($ticketId) || self::row($ticketId)['status'] === 'approved') {
            return;
        }
        $validation->input = false;
        Session::addMessageAfterRedirect('Melhoria: aprove pela tela de aprovação da melhoria, definindo horas estimadas, prioridade, ferramenta e módulo.', false, ERROR);
    }

    // ------------------------------------------------------------------
    // Telas
    // ------------------------------------------------------------------

    /** Dados da melhoria para a tela do chamado. */
    public static function summary(int $ticketId, int $me): ?array
    {
        if (!self::isImprovement($ticketId)) {
            return null;
        }
        $row = self::row($ticketId);
        // A prioridade vale a do chamado (pode ter sido mudada na tela do chamado)
        if ((int) $row['priority'] > 0) {
            $t = new Ticket();
            if ($t->getFromDB($ticketId)) {
                $row['priority'] = max(2, min(5, (int) $t->fields['priority']));
            }
        }
        $approvers = self::approvers($ticketId);
        return [
            'number'      => (int) $row['number'],
            'status'      => (string) $row['status'],
            'approver'    => (int) $row['approver_id'] > 0 ? TaskApproval::userName((int) $row['approver_id']) : implode(', ', array_map([TaskApproval::class, 'userName'], $approvers)),
            'approvers_missing' => $approvers === [],
            'can_change_type' => self::canChangeType($ticketId, $me),
            'can_remind'  => $row['status'] === 'pending' && Session::getCurrentInterface() === 'central' && Session::haveRight('ticket', UPDATE) && $approvers !== [],
            'requested_at' => !empty($row['requested_at']) ? date('d/m/Y H:i', strtotime((string) $row['requested_at'])) : '',
            'requester'   => implode(', ', self::actorNames($ticketId, 1)),
            'techs'       => implode(', ', self::actorNames($ticketId, 2)),
            'hours'       => $row['hours'] !== null ? self::hours((float) $row['hours']) : '',
            'priority'    => TicketForm::PRIORITIES[(int) $row['priority']] ?? '',
            'priority_value' => (int) $row['priority'],
            'decided_at'  => !empty($row['decided_at']) ? date('d/m/Y H:i', strtotime((string) $row['decided_at'])) : '',
            'tool'        => (string) $row['tool'],
            'module'      => (string) $row['module'],
            'it_due'      => self::date((string) ($row['it_due_date'] ?? '')),
            'comment'     => (string) $row['comment'],
            'can_decide'  => self::canDecide($ticketId, $me),
            // Gestor aprovador ajusta os dados da melhoria aprovada na propria tela do chamado
            'can_edit'    => self::canEditApproved($ticketId, $me),
            'hours_raw'   => $row['hours'] !== null ? (float) $row['hours'] : '',
            'it_due_raw'  => (string) ($row['it_due_date'] ?? ''),
            'tools'       => self::TOOLS,
            'modules'     => self::MODULES,
            'tech_id'     => (int) (self::actorIds($ticketId, 2)[0] ?? 0),
            'tech_options' => $row['status'] === 'approved' ? self::techOptions($ticketId) : [],
            'approve_url' => self::approveUrl($ticketId),
            'list_url'    => self::url(),
            'can_cancel'  => self::canCancel($ticketId, $me),
            'cancelled'   => self::cancelledInfo($ticketId),
        ];
    }

    /** @return array{by: string, date: string, reason: string}|null quem cancelou, quando e o motivo */
    public static function cancelledInfo(int $ticketId): ?array
    {
        $info = Statuses::cancelInfo([$ticketId])[$ticketId] ?? null;
        if ($info === null) {
            return null;
        }
        return [
            'by'     => $info['users_id'] > 0 ? TaskApproval::userName($info['users_id']) : '',
            'date'   => $info['date'] !== '' ? date('d/m/Y H:i', strtotime($info['date'])) : '',
            'reason' => $info['reason'],
        ];
    }

    /** @return array<string, mixed> dados da tela Melhorias */
    public static function listData(string $tab): array
    {
        global $DB;
        $tabs = ['approved' => 'Aprovadas', 'pending' => 'Aguardando aprovação', 'refused' => 'Reprovadas', 'cancelled' => 'Canceladas'];
        $tab = isset($tabs[$tab]) ? $tab : 'approved';
        ImprovementImport::fixImportedStarts();
        ImprovementImport::fixImportedEvents();
        TicketCategories::numberModules();
        self::renumberImported();
        $counts = array_fill_keys(array_keys($tabs), 0);
        $rows = [];
        if (self::ensureTable() && $DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            foreach ($DB->request([
                'SELECT'     => [
                    'i.*', 't.name', 't.status AS ticket_status', 't.date AS ticket_date',
                    't.takeintoaccountdate', 't.solvedate', 't.closedate', 't.priority AS ticket_priority',
                ],
                'FROM'       => self::TABLE . ' AS i',
                'INNER JOIN' => [
                    'glpi_tickets AS t' => ['ON' => ['i' => 'tickets_id', 't' => 'id']],
                    'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
                ],
                'WHERE'      => ['t.is_deleted' => 0, 'OR' => ['k.kind' => 'improvement', 'i.status' => 'refused']],
                'ORDER'      => ['t.date DESC', 't.id DESC'],
            ]) as $r) {
                $status = (string) $r['status'];
                if (isset($counts[$status])) {
                    $counts[$status]++;
                }
                if (isset($counts[$status])) {
                    $rows[(int) $r['tickets_id']] = $r;
                }
            }
        }
        // Melhorias antigas sem numero ganham o proximo.
        foreach ($rows as $tid => $r) {
            if ((int) ($r['number'] ?? 0) <= 0) {
                $rows[$tid]['number'] = self::nextNumber();
                $DB->update(self::TABLE, ['number' => $rows[$tid]['number']], ['tickets_id' => $tid]);
            }
        }
        // Canceladas saem de Aprovadas/Aguardando e vao para a caixa propria
        $cancelInfo = Statuses::cancelInfo(array_keys($rows));
        foreach ($cancelInfo as $tid => $_) {
            if (isset($rows[$tid]) && isset($counts[(string) $rows[$tid]['status']]) && $rows[$tid]['status'] !== 'refused') {
                $counts[(string) $rows[$tid]['status']]--;
                $counts['cancelled']++;
                $cancelInfo[$tid]['was'] = (string) $rows[$tid]['status'];
                $rows[$tid]['status'] = 'cancelled';
            }
        }
        $ids = array_keys($rows);
        $actors = [];
        $reasons = [];
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids]]) as $a) {
                $actors[(int) $a['tickets_id']][(int) $a['type']][] = (int) $a['users_id'];
            }
            foreach ($DB->request([
                'SELECT'     => ['pi.items_id', 'r.name'],
                'FROM'       => 'glpi_pendingreasons_items AS pi',
                'INNER JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
                'WHERE'      => ['pi.itemtype' => 'Ticket', 'pi.items_id' => $ids],
            ]) as $r) {
                $reasons[(int) $r['items_id']] = (string) $r['name'];
            }
        }
        $names = [];
        $name = static function (int $id) use (&$names): string {
            return $names[$id] ??= TaskApproval::userName($id);
        };
        $me = (int) Session::getLoginUserID();
        $items = [];
        $cancelled = Statuses::cancelled(array_keys($rows));
        foreach ($rows as $id => $r) {
            $sit = Statuses::status((int) $r['ticket_status'], $reasons[$id] ?? '', isset($cancelled[$id]));
            $prio = (int) $r['priority'] > 0 ? max(2, min(5, (int) $r['ticket_priority'])) : 0;
            $items[] = [
                'status'      => (string) $r['status'],
                'id'          => $id,
                'number'      => (int) $r['number'],
                'url'         => self::approveUrl($id),
                'approve_url' => self::canDecide($id, $me) ? self::approveUrl($id) : '',
                'tool'        => (string) $r['tool'],
                'module'      => (string) $r['module'],
                'priority'    => $prio,
                'priority_label' => TicketForm::PRIORITIES[$prio] ?? '—',
                'subject'     => (string) $r['name'],
                'requester'   => implode(', ', array_map($name, $actors[$id][1] ?? [])),
                'techs'       => implode(', ', array_map($name, $actors[$id][2] ?? [])),
                'approver'    => (int) $r['approver_id'] > 0 ? $name((int) $r['approver_id']) : '',
                'situation'   => $sit,
                'sit_label'   => Statuses::STATUS[$sit][0],
                'sit_tone'    => Statuses::STATUS[$sit][1],
                // Status em lote: o que da para fazer com cada uma (vazio = recusada, fica fora)
                'bulk'        => self::bulkState((string) ($cancelInfo[$id]['was'] ?? $r['status']), isset($cancelInfo[$id]), (int) $r['ticket_status']),
                'hours'       => $r['hours'] !== null ? self::hours((float) $r['hours']) : '',
                'hours_raw'   => $r['hours'] !== null ? (string) (float) $r['hours'] : '',
                'created'     => self::date((string) $r['ticket_date']),
                'created_raw' => substr((string) $r['ticket_date'], 0, 10),
                'it_due'      => self::date((string) ($r['it_due_date'] ?? '')),
                'it_due_raw'  => substr((string) ($r['it_due_date'] ?? ''), 0, 10),
                'late'        => !empty($r['it_due_date']) && (int) $r['ticket_status'] < 5 && substr((string) $r['it_due_date'], 0, 10) < date('Y-m-d'),
                'start'       => self::date((string) ($r['takeintoaccountdate'] ?? '')),
                'end'         => self::date((string) ($r['solvedate'] ?: $r['closedate'] ?? '')),
                'start_raw'   => substr((string) ($r['takeintoaccountdate'] ?? ''), 0, 10),
                'end_raw'     => substr((string) ($r['solvedate'] ?: $r['closedate'] ?? ''), 0, 10),
                'comment'     => (string) $r['comment'],
                'refuse_url'  => self::canDecide($id, $me) ? self::approveUrl($id) . '&refuse=1' : '',
                'cancelled_by'   => isset($cancelInfo[$id]) && $cancelInfo[$id]['users_id'] > 0 ? $name($cancelInfo[$id]['users_id']) : '',
                'cancelled_at'   => isset($cancelInfo[$id]) ? self::date($cancelInfo[$id]['date']) : '',
                'cancel_reason'  => (string) ($cancelInfo[$id]['reason'] ?? ''),
                // Recusada: quem decide pode transformar em chamado normal
                'can_convert'    => $r['status'] === 'refused' && self::canChangeType($id, $me),
            ];
        }
        $by = static fn (string $status): array => array_values(array_filter($items, static fn (array $it): bool => $it['status'] === $status));
        $pending = $by('pending');
        $refused = $by('refused');
        // Virar chamado: a janela vem com assunto limpo, subcategoria e modulo de cada uma
        $rcAll = null;
        foreach ($refused as &$it) {
            if ($it['can_convert']) {
                $d = self::reclassifyData((int) $it['id']);
                $rcAll ??= $d;
                $it['rc'] = ['subject' => $d['subject'], 'original' => $d['original'], 'category' => $d['category'], 'sub' => $d['sub'], 'module' => $d['module']];
            }
        }
        unset($it);
        $cancelledItems = $by('cancelled');
        $items = $by('approved');
        $options = static function (string $key) use ($items): array {
            $values = [];
            foreach ($items as $it) {
                foreach (array_map('trim', explode(',', (string) $it[$key])) as $v) {
                    if ($v !== '') {
                        $values[$v] = true;
                    }
                }
            }
            $values = array_keys($values);
            natcasesort($values);
            return array_values($values);
        };
        $known = self::known();
        return [
            'tab'         => $tab,
            'tabs'        => array_map(static fn (string $k, string $label): array => ['key' => $k, 'label' => $label, 'count' => $counts[$k], 'url' => self::url() . ($k !== 'approved' ? '?tab=' . $k : '')], array_keys($tabs), $tabs),
            'items'       => $items,
            'pending'     => $pending,
            'refused'     => $refused,
            'rc'          => $rcAll,
            'cancelled'   => $cancelledItems,
            'filters'     => [
                'tool'      => $options('tool'),
                'module'    => $options('module'),
                'requester' => $options('requester'),
                'techs'     => $options('techs'),
                'sit_label' => $options('sit_label'),
            ],
            'priorities'  => TicketForm::PRIORITIES,
            'known_tools'   => self::TOOLS,
            'known_modules' => self::MODULES,
            'can_edit'    => Session::haveRight('ticket', UPDATE),
            'approvers_missing' => Managers::improvementApprovers() === [],
            'managers_url' => Managers::url(),
            'bulk_statuses' => array_intersect_key(Statuses::STATUS, array_flip(self::BULK_STATUSES)),
            'csrf'        => Session::getNewCSRFToken(),
            'action'      => self::url(),
            'can_delete'  => Session::haveRight('ticket', PURGE),
            'delete_url'  => Shell::url('/front/tickets.delete.php'),
            'del_csrf'    => Session::getNewCSRFToken(),
            'css_url'     => Shell::assetUrl('css/app.css'),
            'import_url'  => Session::haveRight('ticket', CREATE) && Session::haveRight('ticket', UPDATE) ? Shell::url('/front/improvements.import.php') : '',
        ];
    }

    /** Sugestoes de ferramenta e modulo ja usados. @return array{tools: list<string>, modules: list<string>} */
    public static function known(): array
    {
        global $DB;
        $tools = [];
        $modules = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['SELECT' => ['tool', 'module'], 'FROM' => self::TABLE, 'WHERE' => ['status' => 'approved']]) as $k) {
                if ((string) $k['tool'] !== '') {
                    $tools[(string) $k['tool']] = true;
                }
                if ((string) $k['module'] !== '') {
                    $modules[(string) $k['module']] = true;
                }
            }
        }
        return ['tools' => array_keys($tools), 'modules' => array_keys($modules)];
    }

    private static function nextNumber(): int
    {
        global $DB;
        // Numero nunca se repete: sempre acima do maior ja usado, mesmo de
        // melhoria excluida (o maior fica guardado em Config)
        $row = $DB->request([
            'SELECT' => ['MAX' => 'number AS n'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['number' => ['<', 1000000]],
        ])->current();
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['improvement_last_number']);
        $next = max((int) ($row['n'] ?? 0), (int) ($cfg['improvement_last_number'] ?? 0)) + 1;
        \Config::setConfigurationValues('plugin:ativacentral', ['improvement_last_number' => (string) $next]);
        return $next;
    }

    /** Etapas da melhoria (barra do Self-Service e coluna Etapa da lista). */
    public const STAGES = ['Solicitada', 'Em análise', 'Aprovada', 'Em desenvolvimento', 'Homologação', 'Concluída'];

    /** Indice da etapa atual pelo status da melhoria e o status do chamado. */
    public static function stageIndex(string $impStatus, int $ticketStatus): int
    {
        if ($impStatus === 'refused') {
            return -1;
        }
        if ($ticketStatus >= 6) {
            return 5;
        }
        if ($impStatus === 'pending') {
            return 1;
        }
        if ($impStatus !== 'approved') {
            return 0;
        }
        return match (true) {
            $ticketStatus === 5 => 4,
            $ticketStatus >= 2  => 3,
            default             => 2,
        };
    }

    /**
     * Barra de etapas: cada passo com estado (done|cur|todo) e o texto de baixo
     * (data, desde quando e com quem).
     *
     * @return list<array{label: string, state: string, sub: string}>|null
     */
    public static function stages(int $ticketId): ?array
    {
        $ticket = new Ticket();
        if (!self::isImprovement($ticketId) || !$ticket->getFromDB($ticketId)) {
            return null;
        }
        $row = self::row($ticketId);
        $t = $ticket->fields;
        $st = (int) $t['status'];
        $cur = self::stageIndex((string) $row['status'], $st);
        $decided = (string) ($row['decided_at'] ?? '');
        $take = (string) ($t['takeintoaccountdate'] ?? '');
        $dates = [
            (string) $t['date'],
            (string) ($row['requested_at'] ?? ''),
            $decided,
            $take !== '' && ($decided === '' || $take >= $decided) ? $take : $decided,
            (string) ($t['solvedate'] ?? ''),
            (string) ($t['closedate'] ?? ''),
        ];
        $dm = static fn (string $d): string => $d !== '' ? date('d/m', strtotime($d)) : '';
        if (Statuses::isCancelled($ticketId)) {
            // Cancelada (por quem pediu, pelo gestor ou pelo T.I.) antes de concluir
            $steps = [['label' => 'Solicitada', 'state' => 'done', 'sub' => $dm($dates[0]) ?: '✓']];
            if ($dates[1] !== '') {
                $steps[] = ['label' => 'Em análise', 'state' => 'done', 'sub' => $dm($dates[1])];
            }
            $ci = self::cancelledInfo($ticketId);
            $steps[] = ['label' => 'Cancelada', 'state' => 'no', 'sub' => ($dm((string) ($t['closedate'] ?? '')) ?: '—') . ($ci !== null && $ci['by'] !== '' ? ' · por ' . $ci['by'] : ''), 'reason' => (string) ($ci['reason'] ?? '')];
            return $steps;
        }
        if ($cur === -1) {
            // Recusada: pedido, analise e a recusa (com quem e o motivo)
            $by = (int) $row['approver_id'] > 0 ? TaskApproval::userName((int) $row['approver_id']) : '';
            return [
                ['label' => 'Solicitada', 'state' => 'done', 'sub' => $dm($dates[0]) ?: '✓'],
                ['label' => 'Em análise', 'state' => 'done', 'sub' => $dm($dates[1]) ?: '✓'],
                ['label' => 'Recusada', 'state' => 'no', 'sub' => ($dm($decided) ?: '') . ($by !== '' ? ' · por ' . $by : ''), 'reason' => (string) $row['comment']],
            ];
        }
        $out = [];
        foreach (self::STAGES as $i => $label) {
            $state = $i < $cur || ($i === $cur && $cur === 5) ? 'done' : ($i === $cur ? 'cur' : 'todo');
            $sub = '—';
            if ($state === 'done') {
                $sub = $dm($dates[$i]) ?: '✓';
            } elseif ($state === 'cur') {
                $sub = $dates[$i] !== '' ? 'desde ' . $dm($dates[$i]) : 'agora';
                if ($i === 1) {
                    $who = (int) $row['approver_id'] > 0 ? TaskApproval::userName((int) $row['approver_id']) : implode(', ', array_map([TaskApproval::class, 'userName'], self::approvers($ticketId)));
                    $sub .= $who !== '' ? ' · com ' . $who : '';
                } elseif ($i === 2) {
                    $sub .= ' · na fila do T.I.';
                } elseif ($i === 3 && $st === 4) {
                    $sub .= ' · aguardando retorno';
                } elseif ($i === 4) {
                    $sub .= ' · aguardando aprovação da entrega';
                }
            }
            $out[] = ['label' => $label, 'state' => $state, 'sub' => $sub];
        }
        return $out;
    }

    /** Numero da melhoria (#N), ou 0 se o chamado nao e melhoria. */
    public static function number(int $ticketId): int
    {
        return self::isImprovement($ticketId) ? (int) self::row($ticketId)['number'] : 0;
    }

    private static function hours(float $h): string
    {
        return rtrim(rtrim(number_format($h, 2, ',', ''), '0'), ',') . ' h';
    }

    private static function date(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? date('d/m/Y', strtotime(substr($value, 0, 10))) : '';
    }

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `tickets_id` int unsigned NOT NULL,
                    `number` int unsigned NOT NULL DEFAULT 0,
                    `status` varchar(20) NOT NULL DEFAULT '',
                    `approver_id` int unsigned NOT NULL DEFAULT 0,
                    `hours` decimal(8,2) DEFAULT NULL,
                    `priority` tinyint unsigned NOT NULL DEFAULT 0,
                    `tool` varchar(100) NOT NULL DEFAULT '',
                    `module` varchar(100) NOT NULL DEFAULT '',
                    `it_due_date` date DEFAULT NULL,
                    `comment` text,
                    `requested_at` timestamp NULL DEFAULT NULL,
                    `decided_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `tickets_id` (`tickets_id`),
                    KEY `status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            // Numeracao propria (#1, #2...): coluna nova em tabelas ja criadas.
            if (!$DB->fieldExists(self::TABLE, 'number')) {
                $DB->doQuery("ALTER TABLE `" . self::TABLE . "` ADD `number` int unsigned NOT NULL DEFAULT 0 AFTER `tickets_id`, ADD KEY `number` (`number`)");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de melhorias: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }

    /**
     * Correcao unica: melhorias fechadas direto pelo gestor (sem o aceite) voltam para
     * a aprovacao da entrega do solicitante. Numeros das melhorias, nao ids do GLPI.
     */
    public static function reaskAcceptOnce(): void
    {
        global $DB;
        $mark = 'improvement_reaccept_219_220_v1';
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark]) || !$DB->tableExists(self::TABLE)) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            foreach ($DB->request(['SELECT' => ['tickets_id'], 'FROM' => self::TABLE, 'WHERE' => ['number' => [219, 220]]]) as $r) {
                $id = (int) $r['tickets_id'];
                $ticket = new \Ticket();
                if ($id <= 0 || !$ticket->getFromDB($id) || (int) $ticket->fields['status'] !== \Ticket::CLOSED) {
                    continue;
                }
                // Solucionado = aguardando aceite; solvedate de agora para os 7 dias do fechamento automatico recomecarem
                $now = date('Y-m-d H:i:s');
                $DB->update('glpi_tickets', ['status' => \Ticket::SOLVED, 'closedate' => null, 'solvedate' => $now, 'date_mod' => $now], ['id' => $id]);
                // Solucao recusada/aceita antes volta a aguardar
                $DB->update('glpi_itilsolutions', ['status' => \CommonITILValidation::WAITING], [
                    'itemtype' => 'Ticket', 'items_id' => $id, 'status' => \CommonITILValidation::ACCEPTED,
                ]);
                Statuses::logEvent($id, 'Voltou para a aprovação da entrega do solicitante');
                if ($ticket->getFromDB($id)) {
                    // E-mail de solucionado (botao Aprovar ou recusar) ao solicitante
                    \NotificationEvent::raiseEvent('solved', $ticket);
                }
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Reabrir melhorias para aceite: ' . $e->getMessage() . "\n");
        }
    }
}
