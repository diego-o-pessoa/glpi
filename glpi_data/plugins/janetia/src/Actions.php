<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\MyApprovals;
use GlpiPlugin\Ativacentral\TaskForm;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\TicketView;
use Session;

/**
 * Acoes da Janet no GLPI, sempre com confirmacao. A Janet so PROPOE (pelas
 * ferramentas MCP, que gravam a proposta em glpi_plugin_janetia_actions);
 * a tela mostra um cartao com Confirmar/Cancelar e so o clique da pessoa
 * executa, na sessao dela, pelas mesmas regras das telas (TicketView::handle,
 * TaskForm::save, MyApprovals::decide). Nada e gravado pela IA sozinha.
 */
final class Actions
{
    /** Proposta vale por 24 h. */
    private const TTL = 86400;

    /** Propostas por pergunta. */
    private const MAX_PER_JOB = 8;

    private const STATUS_IN = [
        'backlog' => 'backlog', 'em_execucao' => 'running', 'aguardando_usuario' => 'waiting_user',
        'aguardando_terceiro' => 'waiting_third', 'aguardando_aprovacao' => 'waiting_approval',
    ];

    private const STATUS_NAMES = [
        'backlog' => 'Backlog', 'running' => 'Em execução', 'waiting_user' => 'Aguardando usuário',
        'waiting_third' => 'Aguardando terceiro', 'waiting_approval' => 'Aguardando aprovação',
    ];

    private static int $me = 0;

    private static int $job = 0;

    // ------------------------------------------------------------ ferramentas (propostas)

    /** @return array<string, array{0:string, 1:array<string, mixed>, 2:callable}> */
    public static function tools(int $me, int $jobId): array
    {
        self::$me = $me;
        self::$job = $jobId;
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];
        $int = static fn (string $d) => ['type' => 'integer', 'description' => $d];
        $bool = static fn (string $d) => ['type' => 'boolean', 'description' => $d];
        $obj = static fn (array $props, array $req = []) => ['type' => 'object', 'properties' => $props] + ($req ? ['required' => $req] : []);
        $ticket = ['numero' => $int('Número do chamado (#N) ou da melhoria.'), 'melhoria' => $bool('true se o número for de uma melhoria.')];
        $note = ' Não executa: cria uma proposta que a pessoa confirma num botão na tela. Depois de propor, diga à pessoa o que será feito e peça para clicar em Confirmar (nunca diga que já foi feito).';
        return [
            'chamado_responder' => [
                'Propõe responder um chamado/melhoria (resposta ao solicitante ou nota interna privada).' . $note,
                $obj($ticket + ['texto' => $str('Texto da resposta, pronto para enviar, em português, no tom da pessoa.'), 'privado' => $bool('true = nota interna (o solicitante não vê).')], ['numero', 'texto']),
                [self::class, 'proposeReply'],
            ],
            'chamado_status' => [
                'Propõe mudar o status de um chamado.' . $note,
                $obj($ticket + ['status' => ['type' => 'string', 'enum' => array_keys(self::STATUS_IN)]], ['numero', 'status']),
                [self::class, 'proposeStatus'],
            ],
            'chamado_assumir' => [
                'Propõe que quem está conversando assuma o chamado (vire o responsável).' . $note,
                $obj($ticket, ['numero']),
                [self::class, 'proposeTake'],
            ],
            'chamado_atribuir' => [
                'Propõe trocar o responsável (atendente) de um chamado.' . $note,
                $obj($ticket + ['pessoa' => $str('Nome do novo responsável.')], ['numero', 'pessoa']),
                [self::class, 'proposeAssign'],
            ],
            'chamado_finalizar' => [
                'Propõe finalizar um chamado com a solução (vai para o aceite do solicitante).' . $note,
                $obj($ticket + ['solucao' => $str('Texto da solução, pronto para enviar.')], ['numero', 'solucao']),
                [self::class, 'proposeSolve'],
            ],
            'tarefa_criar' => [
                'Propõe criar uma tarefa num projeto.' . $note,
                $obj([
                    'projeto_id' => $int('ID do projeto (de buscar_projetos).'),
                    'projeto'    => $str('Nome (ou parte) do projeto, se não souber o ID.'),
                    'nome'       => $str('Nome da tarefa.'),
                    'descricao'  => $str('Descrição (opcional).'),
                    'fase'       => $str('Nome da fase (tarefa principal) onde ela entra, ex.: Execução (opcional).'),
                    'tipo'       => ['type' => 'string', 'enum' => ['tarefa', 'validacao', 'marco'], 'description' => 'Padrão: tarefa.'],
                    'inicio'     => $str('Data de início AAAA-MM-DD (opcional).'),
                    'fim'        => $str('Prazo AAAA-MM-DD (opcional).'),
                    'equipe'     => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Nomes das pessoas da equipe da tarefa ("eu" = quem pergunta).'],
                ], ['nome']),
                [self::class, 'proposeTask'],
            ],
            'aprovacoes_pendentes' => [
                'Lista o que está esperando a aprovação de quem pergunta (certificados, melhorias, tarefas de projeto, aprovações de chamado e entregas para aceitar). Só leitura.',
                $obj([]),
                [self::class, 'pending'],
            ],
            'aprovacao_decidir' => [
                'Propõe aprovar ou recusar um item de aprovacoes_pendentes (use o tipo e o id que ela devolveu). Recusar pede o motivo. Melhoria só pode ser aprovada na tela dela (precisa de horas e prioridade) e entrega só pela tela do chamado (precisa da nota).' . $note,
                $obj(['tipo' => $str('Tipo devolvido por aprovacoes_pendentes.'), 'id' => $int('Id devolvido por aprovacoes_pendentes.'), 'aprovar' => $bool('true = aprovar, false = recusar.'), 'motivo' => $str('Motivo (obrigatório para recusar).')], ['tipo', 'id', 'aprovar']),
                [self::class, 'proposeDecision'],
            ],
        ] + MoreActions::tools($note);
    }

    /** Quem esta perguntando. */
    public static function me(): int
    {
        return self::$me;
    }

    /** Proposta nova do mesmo tipo na conversa substitui a que ainda esperava. */
    public static function dropPending(string $type): void
    {
        global $DB;
        Schema::ensure();
        $conv = (int) ($DB->request(['SELECT' => ['conversations_id'], 'FROM' => Schema::JOBS, 'WHERE' => ['id' => self::$job], 'LIMIT' => 1])->current()['conversations_id'] ?? 0);
        if ($conv > 0) {
            $DB->update(Schema::ACTIONS, ['status' => 'cancelled', 'result' => 'Trocada por uma versão mais nova.', 'date_done' => date('Y-m-d H:i:s')],
                ['conversations_id' => $conv, 'users_id' => self::$me, 'type' => $type, 'status' => 'pending']);
        }
    }

    /** Chamado pelo numero (o mesmo que aparece no GLPI). */
    public static function ticket(array $a): \Ticket
    {
        global $DB;
        $num = (int) ($a['numero'] ?? 0);
        $id = 0;
        if ($num > 0 && !empty($a['melhoria']) && $DB->tableExists(Improvements::TABLE)) {
            $id = (int) ($DB->request(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => ['number' => $num], 'LIMIT' => 1])->current()['tickets_id'] ?? 0);
        } elseif ($num > 0) {
            $id = TicketNumbers::idOf($num);
        }
        $t = new \Ticket();
        if ($id <= 0 || !$t->getFromDB($id) || (int) $t->fields['is_deleted'] === 1) {
            throw new \InvalidArgumentException('Chamado não encontrado.');
        }
        if (!$t->canViewItem()) {
            throw new \InvalidArgumentException('A pessoa não tem permissão para ver este chamado.');
        }
        return $t;
    }

    public static function ticketLabel(\Ticket $t): string
    {
        global $DB;
        $id = (int) $t->getID();
        $imp = $DB->tableExists(Improvements::TABLE)
            ? $DB->request(['SELECT' => 'number', 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => $id], 'LIMIT' => 1])->current() : null;
        return ($imp && (int) $imp['number'] > 0 ? 'Melhoria #' . (int) $imp['number'] : TicketNumbers::label($id)) . ' ' . (string) $t->fields['name'];
    }

    /** Uma pessoa ativa pelo nome (mais de uma = erro com os nomes). */
    public static function person(string $name): int
    {
        global $DB;
        $ids = Tools::userIds($name);
        if ($ids === []) {
            throw new \InvalidArgumentException('Ninguém encontrado com o nome "' . $name . '".');
        }
        $active = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $ids, 'is_active' => 1, 'is_deleted' => 0]]) as $r) {
            $active[] = (int) $r['id'];
        }
        if (count($active) !== 1) {
            $names = array_map([Tools::class, 'personName'], array_slice($active ?: $ids, 0, 8));
            throw new \InvalidArgumentException($active === [] ? 'A pessoa "' . $name . '" não está ativa no GLPI.'
                : 'Mais de uma pessoa com esse nome: ' . implode(', ', $names) . '. Pergunte qual delas.');
        }
        return $active[0];
    }

    /**
     * Grava a proposta e devolve o que a Janet deve dizer.
     *
     * @param array<string, mixed> $params dados ja resolvidos (ids)
     * @param array<string, string> $show campos mostrados no cartao
     * @return array<string, mixed>
     */
    public static function propose(string $type, string $title, array $params, array $show, string $url = ''): array
    {
        global $DB;
        Schema::ensure();
        // "Cancelar o Melhoria #3" -> "Cancelar a Melhoria #3"
        $title = (string) preg_replace_callback('/ (o|do|no) Melhoria #/u', static fn ($m) => ' ' . ['o' => 'a', 'do' => 'da', 'no' => 'na'][$m[1]] . ' Melhoria #', $title, 1);
        $n = (int) $DB->request(['COUNT' => 'n', 'FROM' => Schema::ACTIONS, 'WHERE' => ['jobs_id' => self::$job]])->current()['n'];
        if (self::$job > 0 && $n >= self::MAX_PER_JOB) {
            throw new \InvalidArgumentException('Já há ' . self::MAX_PER_JOB . ' ações propostas nesta resposta; peça para a pessoa confirmar estas antes.');
        }
        $job = $DB->request(['SELECT' => ['conversations_id'], 'FROM' => Schema::JOBS, 'WHERE' => ['id' => self::$job], 'LIMIT' => 1])->current();
        $DB->insert(Schema::ACTIONS, [
            'users_id' => self::$me, 'jobs_id' => self::$job, 'conversations_id' => (int) ($job['conversations_id'] ?? 0),
            'type' => $type, 'title' => mb_substr($title, 0, 250),
            'params' => (string) json_encode($params, JSON_UNESCAPED_UNICODE),
            'preview' => (string) json_encode(['fields' => $show, 'url' => $url], JSON_UNESCAPED_UNICODE),
            'status' => 'pending', 'date_creation' => date('Y-m-d H:i:s'),
        ]);
        return [
            'acao_id' => (int) $DB->insertId(), 'proposta' => $title,
            'situacao' => 'Aguardando a confirmação da pessoa no botão Confirmar da tela. Ainda NÃO foi feito.',
        ];
    }

    public static function proposeReply(array $a): array
    {
        $t = self::ticket($a);
        $text = trim((string) ($a['texto'] ?? ''));
        if ($text === '') {
            throw new \InvalidArgumentException('Falta o texto da resposta.');
        }
        $private = !empty($a['privado']);
        self::checkLock($t, $private ? 'note' : 'reply');
        $label = self::ticketLabel($t);
        return self::propose('reply', ($private ? 'Nota interna no ' : 'Responder o ') . $label,
            ['tickets_id' => (int) $t->getID(), 'text' => $text, 'private' => $private],
            [$private ? 'Nota interna' : 'Resposta' => $text], TicketView::url((int) $t->getID()));
    }

    public static function proposeStatus(array $a): array
    {
        $t = self::ticket($a);
        $status = self::STATUS_IN[Memory::norm((string) ($a['status'] ?? ''))] ?? self::STATUS_IN[str_replace(' ', '_', Memory::norm((string) ($a['status'] ?? '')))] ?? '';
        if ($status === '') {
            throw new \InvalidArgumentException('Status inválido. Use: ' . implode(', ', array_keys(self::STATUS_IN)) . '.');
        }
        if (!$t->canUpdateItem()) {
            throw new \InvalidArgumentException('A pessoa não pode alterar este chamado.');
        }
        return self::propose('status', 'Mudar o status do ' . self::ticketLabel($t), ['tickets_id' => (int) $t->getID(), 'status' => $status],
            ['Novo status' => self::STATUS_NAMES[$status]], TicketView::url((int) $t->getID()));
    }

    public static function proposeTake(array $a): array
    {
        $t = self::ticket($a);
        self::checkLock($t, 'assign');
        return self::propose('take', 'Assumir o ' . self::ticketLabel($t), ['tickets_id' => (int) $t->getID()],
            ['Novo responsável' => Tools::personName(self::$me) . ' (você)'], TicketView::url((int) $t->getID()));
    }

    public static function proposeAssign(array $a): array
    {
        $t = self::ticket($a);
        self::checkLock($t, 'assign');
        $uid = self::person((string) ($a['pessoa'] ?? ''));
        return self::propose('assign', 'Trocar o responsável do ' . self::ticketLabel($t), ['tickets_id' => (int) $t->getID(), 'users_id' => $uid],
            ['Novo responsável' => Tools::personName($uid)], TicketView::url((int) $t->getID()));
    }

    public static function proposeSolve(array $a): array
    {
        $t = self::ticket($a);
        $text = trim((string) ($a['solucao'] ?? ''));
        if ($text === '') {
            throw new \InvalidArgumentException('Falta o texto da solução.');
        }
        if ((int) $t->fields['status'] >= \CommonITILObject::SOLVED) {
            throw new \InvalidArgumentException('Este chamado já está finalizado.');
        }
        self::checkLock($t, 'reply');
        return self::propose('solve', 'Finalizar o ' . self::ticketLabel($t), ['tickets_id' => (int) $t->getID(), 'text' => $text],
            ['Solução' => $text, 'Depois' => 'vai para o aceite do solicitante'], TicketView::url((int) $t->getID()));
    }

    /** Aviso cedo da trava "chamado com outro responsavel". */
    private static function checkLock(\Ticket $t, string $what): void
    {
        $owner = TicketView::lockedBy((int) $t->getID(), self::$me);
        if ($owner !== '') {
            throw new \InvalidArgumentException('Este chamado está com ' . $owner . '. Só o gestor do T.I. pode assumir, trocar o responsável ou responder.');
        }
    }

    public static function proposeTask(array $a): array
    {
        global $DB;
        $project = new \Project();
        $pid = (int) ($a['projeto_id'] ?? 0);
        if ($pid <= 0 && trim((string) ($a['projeto'] ?? '')) !== '') {
            $found = iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_projects',
                'WHERE' => ['is_deleted' => 0, 'is_template' => 0, 'name' => ['LIKE', '%' . trim((string) $a['projeto']) . '%']], 'LIMIT' => 5]), false);
            if (count($found) !== 1) {
                throw new \InvalidArgumentException($found === [] ? 'Projeto não encontrado.' : 'Mais de um projeto com esse nome; use buscar_projetos e passe o projeto_id.');
            }
            $pid = (int) $found[0]['id'];
        }
        if ($pid <= 0 || !$project->getFromDB($pid) || !$project->can($pid, READ)) {
            throw new \InvalidArgumentException('Projeto não encontrado ou sem permissão.');
        }
        if (!\ProjectTask::canCreate()) {
            throw new \InvalidArgumentException('A pessoa não pode criar tarefas de projeto.');
        }
        $name = trim((string) ($a['nome'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Falta o nome da tarefa.');
        }
        $phase = 0;
        $phaseName = trim((string) ($a['fase'] ?? ''));
        if ($phaseName !== '') {
            foreach (TaskForm::phases($pid) as $id => $label) {
                if (str_contains(Memory::norm((string) $label), Memory::norm($phaseName))) {
                    $phase = (int) $id;
                    $phaseName = (string) $label;
                    break;
                }
            }
            if ($phase === 0) {
                throw new \InvalidArgumentException('Fase "' . $phaseName . '" não encontrada no projeto. Fases: ' . implode(', ', TaskForm::phases($pid)) . '.');
            }
        }
        $dates = [];
        foreach (['inicio', 'fim'] as $k) {
            $v = trim((string) ($a[$k] ?? ''));
            if ($v !== '') {
                $ts = strtotime($v);
                if ($ts === false) {
                    throw new \InvalidArgumentException('Data inválida em ' . $k . ': use AAAA-MM-DD.');
                }
                $dates[$k] = date('Y-m-d', $ts);
            }
        }
        $team = [];
        foreach ((array) ($a['equipe'] ?? []) as $p) {
            $team[] = self::person((string) $p);
        }
        $team = array_values(array_unique($team));
        $type = in_array((string) ($a['tipo'] ?? ''), ['validacao', 'marco'], true) ? ['validacao' => 'validation', 'marco' => 'milestone'][(string) $a['tipo']] : 'task';
        $show = ['Projeto' => (string) $project->fields['name'], 'Tarefa' => $name];
        if ($phase > 0) {
            $show['Fase'] = $phaseName;
        }
        if (!empty($a['descricao'])) {
            $show['Descrição'] = (string) $a['descricao'];
        }
        if ($dates !== []) {
            $show['Prazo'] = implode(' até ', array_map(static fn ($d) => date('d/m/Y', strtotime($d)), $dates));
        }
        if ($team !== []) {
            $show['Equipe'] = implode(', ', array_map([Tools::class, 'personName'], $team));
        }
        $show['Tipo'] = ['task' => 'Tarefa', 'validation' => 'Validação', 'milestone' => 'Marco'][$type];
        return self::propose('task', 'Criar tarefa no projeto ' . (string) $project->fields['name'], [
            'projects_id' => $pid, 'name' => $name, 'content' => (string) ($a['descricao'] ?? ''), 'phase' => $phase,
            'type' => $type, 'start' => $dates['inicio'] ?? '', 'end' => $dates['fim'] ?? '', 'team' => $team,
        ], $show, \GlpiPlugin\Ativacentral\Shell::url('/front/project.view.php?id=' . $pid));
    }

    public static function pending(array $a = []): array
    {
        $out = [];
        foreach (MyApprovals::pending(self::$me, self::groups()) as $p) {
            $out[] = ['tipo' => $p['type'], 'id' => $p['id'], 'o_que' => $p['kind'], 'titulo' => $p['title'], 'pedido_por' => $p['who'], 'quando' => $p['when'], 'url' => $p['url']];
        }
        return ['total' => count($out), 'itens' => $out];
    }

    public static function proposeDecision(array $a): array
    {
        $type = (string) ($a['tipo'] ?? '');
        $id = (int) ($a['id'] ?? 0);
        $approve = !empty($a['aprovar']);
        $reason = trim((string) ($a['motivo'] ?? ''));
        $item = null;
        foreach (MyApprovals::pending(self::$me, self::groups()) as $p) {
            if ($p['type'] === $type && (int) $p['id'] === $id) {
                $item = $p;
            }
        }
        if ($item === null) {
            throw new \InvalidArgumentException('Esse item não está esperando a aprovação desta pessoa (use aprovacoes_pendentes).');
        }
        if ($type === 'project') {
            throw new \InvalidArgumentException('O aceite do projeto pede a nota: passe o link ' . $item['url']);
        }
        if ($approve && in_array($type, ['improvement', 'delivery'], true)) {
            throw new \InvalidArgumentException($type === 'improvement' ? 'Melhoria só pode ser aprovada na tela dela (horas e prioridade): passe o link ' . $item['url'] : 'Aprovar a entrega pede a nota: passe o link ' . $item['url']);
        }
        if (!$approve && mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException('Para recusar, pergunte o motivo à pessoa.');
        }
        $show = ['Item' => $item['kind'] . ': ' . $item['title'], 'Pedido por' => (string) $item['who']];
        if ($reason !== '') {
            $show['Motivo'] = $reason;
        }
        return self::propose('decide', ($approve ? 'Aprovar ' : 'Recusar ') . mb_strtolower((string) $item['kind']) . ': ' . $item['title'],
            ['type' => $type, 'id' => $id, 'approve' => $approve, 'reason' => $reason], $show, (string) $item['url']);
    }

    /** @return list<int> */
    private static function groups(): array
    {
        return array_map('intval', (array) ($_SESSION['glpigroups'] ?? []));
    }

    // ------------------------------------------------------------ tela: confirmar / cancelar

    /** Liga as propostas da pergunta a resposta gravada. */
    public static function attach(int $jobId, int $messageId): void
    {
        global $DB;
        Schema::ensure();
        $DB->update(Schema::ACTIONS, ['messages_id' => $messageId], ['jobs_id' => $jobId]);
    }

    /** @return array<int, list<array<string, mixed>>> messages_id => cartoes */
    public static function forMessages(int $me, array $messageIds): array
    {
        global $DB;
        Schema::ensure();
        $out = [];
        if ($messageIds === []) {
            return $out;
        }
        foreach ($DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['users_id' => $me, 'messages_id' => $messageIds], 'ORDER' => 'id']) as $r) {
            $out[(int) $r['messages_id']][] = self::card($r);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function card(array $r): array
    {
        $p = json_decode((string) $r['preview'], true) ?: [];
        $status = (string) $r['status'];
        if ($status === 'pending' && strtotime((string) $r['date_creation']) < time() - self::TTL) {
            $status = 'expired';
        }
        return [
            'id' => (int) $r['id'], 'type' => (string) $r['type'], 'title' => (string) $r['title'],
            'fields' => (array) ($p['fields'] ?? []), 'url' => (string) ($p['url'] ?? ''),
            'status' => $status, 'result' => (string) ($r['result'] ?? ''),
            'by' => (int) $r['users_id'], 'at' => (string) ($r['date_done'] ?? ''),
        ];
    }

    /** Cartoes das propostas de uma pergunta ainda rodando. @return list<array<string, mixed>> */
    public static function forJob(int $jobId): array
    {
        global $DB;
        Schema::ensure();
        $out = [];
        foreach ($DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['jobs_id' => $jobId], 'ORDER' => 'id']) as $r) {
            $out[] = self::card($r);
        }
        return $out;
    }

    /**
     * Executa (clique em Confirmar), na sessao de quem clicou.
     *
     * @return array<string, mixed> cartao atualizado
     */
    public static function confirm(int $me, int $id): array
    {
        global $DB;
        Schema::ensure();
        $r = $DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['id' => $id, 'users_id' => $me], 'LIMIT' => 1])->current();
        if (!$r) {
            throw new \RuntimeException('Ação não encontrada.');
        }
        if ($r['status'] !== 'pending') {
            return self::card($r);
        }
        if (strtotime((string) $r['date_creation']) < time() - self::TTL) {
            throw new \RuntimeException('Essa proposta passou de 24 horas. Peça de novo à Janet.');
        }
        // Marca antes (clique duplo nao executa duas vezes)
        $DB->update(Schema::ACTIONS, ['status' => 'running'], ['id' => $id, 'status' => 'pending']);
        if ($DB->affectedRows() !== 1) {
            throw new \RuntimeException('Essa ação já está sendo feita.');
        }
        $p = json_decode((string) $r['params'], true) ?: [];
        try {
            $result = self::run((string) $r['type'], $p, $me);
            $done = ['status' => 'done', 'result' => $result, 'date_done' => date('Y-m-d H:i:s')];
            // "Chamado #9 aberto: /plugins/..." vira o texto + o link do cartao
            if (preg_match('~^(.*?):\s*(\S*/plugins/\S+)$~su', $result, $m) === 1) {
                $done['result'] = $m[1] . '.';
                $done['preview'] = (string) json_encode(['url' => $m[2]] + (json_decode((string) $r['preview'], true) ?: []), JSON_UNESCAPED_UNICODE);
            }
            $DB->update(Schema::ACTIONS, $done, ['id' => $id]);
        } catch (\Throwable $e) {
            $DB->update(Schema::ACTIONS, ['status' => 'error', 'result' => mb_substr($e->getMessage(), 0, 1000), 'date_done' => date('Y-m-d H:i:s')], ['id' => $id]);
        }
        return self::card($DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current());
    }

    public static function cancel(int $me, int $id): array
    {
        global $DB;
        Schema::ensure();
        $DB->update(Schema::ACTIONS, ['status' => 'cancelled', 'date_done' => date('Y-m-d H:i:s')], ['id' => $id, 'users_id' => $me, 'status' => 'pending']);
        $r = $DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['id' => $id, 'users_id' => $me], 'LIMIT' => 1])->current();
        if (!$r) {
            throw new \RuntimeException('Ação não encontrada.');
        }
        return self::card($r);
    }

    /** Executa pelas mesmas regras das telas. */
    private static function run(string $type, array $p, int $me): string
    {
        switch ($type) {
            case 'reply':
            case 'take':
            case 'assign':
            case 'status':
            case 'solve':
                $t = new \Ticket();
                if (!$t->getFromDB((int) ($p['tickets_id'] ?? 0)) || !$t->canViewItem()) {
                    throw new \RuntimeException('Chamado não encontrado ou sem permissão.');
                }
                $post = match ($type) {
                    'reply'  => ['ticket_action' => 'reply', 'content' => self::html((string) $p['text']), 'is_private' => !empty($p['private']) ? 1 : 0],
                    'take'   => ['ticket_action' => 'assign_me'],
                    'assign' => ['ticket_action' => 'assign', 'users_id' => (int) $p['users_id']],
                    'status' => ['ticket_action' => 'status', 'status' => (string) $p['status']],
                    'solve'  => ['ticket_action' => 'solve', 'solution' => self::html((string) $p['text'])],
                };
                return TicketView::handle($t, $post);
            case 'task':
                $project = new \Project();
                if (!$project->getFromDB((int) $p['projects_id']) || !$project->can((int) $p['projects_id'], READ) || !\ProjectTask::canCreate()) {
                    throw new \RuntimeException('Sem permissão para criar tarefa neste projeto.');
                }
                $input = [
                    'name' => (string) $p['name'], 'content' => self::html((string) ($p['content'] ?? '')), 'task_kind' => 'task',
                    'projecttasks_id' => (int) ($p['phase'] ?? 0), 'task_type' => (string) ($p['type'] ?? 'task'),
                    'plan_start_date' => (string) ($p['start'] ?? ''), 'plan_end_date' => (string) ($p['end'] ?? ''),
                    'team' => array_map(static fn ($u) => 'User:' . (int) $u, (array) ($p['team'] ?? [])),
                ];
                $taskId = TaskForm::save($project, null, $input);
                return 'Tarefa criada: ' . TaskForm::editUrl($taskId);
            case 'decide':
                return MyApprovals::decide((string) $p['type'], (int) $p['id'], !empty($p['approve']), (string) ($p['reason'] ?? ''), $me, self::groups());
        }
        return MoreActions::run($type, $p, $me) ?? throw new \RuntimeException('Ação desconhecida.');
    }

    /** Texto da Janet (markdown simples) em HTML para o GLPI. */
    public static function html(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $out = [];
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $par) {
            $par = htmlspecialchars(trim($par), ENT_QUOTES, 'UTF-8');
            $par = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $par);
            $out[] = '<p>' . nl2br($par) . '</p>';
        }
        return implode('', $out);
    }

    /** Resumo das acoes de uma resposta para o historico da conversa. */
    public static function historyNote(int $messageId): string
    {
        global $DB;
        if (!$DB->tableExists(Schema::ACTIONS)) {
            return '';
        }
        $names = ['pending' => 'aguardando confirmação', 'running' => 'sendo feita', 'done' => 'feita', 'cancelled' => 'cancelada pela pessoa', 'error' => 'deu erro', 'expired' => 'expirou'];
        $lines = [];
        foreach ($DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['messages_id' => $messageId], 'ORDER' => 'id']) as $r) {
            $c = self::card($r);
            $lines[] = '[ação proposta: ' . $c['title'] . ' — ' . ($names[$c['status']] ?? $c['status']) . ($c['result'] !== '' ? ': ' . mb_substr($c['result'], 0, 200) : '')
                . ($c['status'] === 'done' && $c['url'] !== '' ? ' (' . $c['url'] . ')' : '') . ']';
            // Artigo esperando: o texto vai junto para a pessoa poder pedir ajustes
            if ($c['type'] === 'article' && $c['status'] === 'pending') {
                $p = json_decode((string) $r['params'], true) ?: [];
                $lines[] = '[texto do artigo proposto' . (!empty($p['tickets_id']) ? ', chamado ' . TicketNumbers::label((int) $p['tickets_id']) : '') . (!empty($p['faq']) ? ', FAQ' : ', só T.I.') . "]\n" . (string) ($p['text'] ?? '');
            }
        }
        return implode("\n", $lines);
    }
}
