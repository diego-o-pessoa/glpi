<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use GlpiPlugin\Ativacentral\DeskTasks;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\KnowledgeBase;
use GlpiPlugin\Ativacentral\ProjectClosure;
use GlpiPlugin\Ativacentral\ProjectForm;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Statuses;
use GlpiPlugin\Ativacentral\TaskForm;
use GlpiPlugin\Ativacentral\TicketCategories;
use GlpiPlugin\Ativacentral\TicketForm;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\TicketView;

/**
 * Mais acoes da Janet, do mesmo jeito das de Actions: a ferramenta so propoe
 * (cartao com Confirmar/Cancelar) e o clique da pessoa executa pelas regras das
 * telas. Chamado (abrir, dados, visualizador, aprovacao, cancelar, reabrir),
 * aprovar melhoria, tarefa (andamento, atualizacao, prazo/equipe), projeto novo
 * e artigo da base de conhecimento (criar e completar).
 */
final class MoreActions
{
    private const PRIORITIES = ['baixa' => 2, 'normal' => 3, 'alta' => 4, 'urgente' => 5];

    private const KINDS = ['incidente' => 'incident', 'servico' => 'service'];

    private const TASK_DO = [
        'iniciar'  => ['start', 'Iniciar a tarefa', 'fica Em andamento'],
        'voltar'   => ['todo', 'Voltar a tarefa para Não iniciada', 'fica Não iniciada'],
        'concluir' => ['finish', 'Concluir a tarefa', 'vai para a aprovação do gestor, quando a tarefa pede'],
    ];

    /** @return array<string, array{0:string, 1:array<string, mixed>, 2:callable}> */
    public static function tools(string $note): array
    {
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];
        $int = static fn (string $d) => ['type' => 'integer', 'description' => $d];
        $bool = static fn (string $d) => ['type' => 'boolean', 'description' => $d];
        $enum = static fn (array $v, string $d) => ['type' => 'string', 'enum' => $v, 'description' => $d];
        $obj = static fn (array $props, array $req = []) => ['type' => 'object', 'properties' => $props] + ($req ? ['required' => $req] : []);
        $ticket = ['numero' => $int('Número do chamado (#N) ou da melhoria.'), 'melhoria' => $bool('true se o número for de uma melhoria.')];
        $prio = $enum(array_keys(self::PRIORITIES), 'Prioridade.');
        $module = $str('Módulo do Protheus, só para categoria Protheus (ex.: 05-Faturamento).');
        $me = [self::class];
        return [
            'chamado_abrir' => [
                'Propõe abrir um chamado novo. Categoria e subcategoria precisam existir (se errar, a ferramenta devolve a lista). Subcategoria de melhoria abre uma melhoria, que passa pela aprovação do gestor.' . $note,
                $obj([
                    'assunto' => $str('Assunto curto e claro.'), 'descricao' => $str('Descrição completa do pedido ou problema.'),
                    'categoria' => $str('Categoria, ex.: Protheus, Infraestrutura.'), 'subcategoria' => $str('Subcategoria.'), 'modulo' => $module,
                    'prioridade' => $prio, 'tipo' => $enum(array_keys(self::KINDS), 'Usado quando a subcategoria não tem tipo fixo.'),
                    'solicitante' => $str('Nome de quem está pedindo ("eu" = quem pergunta; padrão).'), 'assumir' => $bool('true = quem pergunta já fica como responsável.'),
                ], ['assunto', 'descricao', 'subcategoria']),
                [...$me, 'open'],
            ],
            'chamado_dados' => [
                'Propõe mudar a prioridade, a categoria/subcategoria, o módulo ou o tipo de um chamado (não serve para melhoria).' . $note,
                $obj(['numero' => $ticket['numero'], 'prioridade' => $prio, 'categoria' => $str('Categoria.'), 'subcategoria' => $str('Subcategoria.'), 'modulo' => $module, 'tipo' => $enum(array_keys(self::KINDS), 'Tipo.')], ['numero']),
                [...$me, 'details'],
            ],
            'chamado_visualizador' => [
                'Propõe incluir uma pessoa como visualizadora (só acompanha) de um chamado ou melhoria.' . $note,
                $obj($ticket + ['pessoa' => $str('Nome da pessoa.')], ['numero', 'pessoa']),
                [...$me, 'viewer'],
            ],
            'chamado_pedir_aprovacao' => [
                'Propõe pedir a aprovação de uma pessoa num chamado (ele fica Aguardando aprovação).' . $note,
                $obj(['numero' => $ticket['numero'], 'pessoa' => $str('Quem vai aprovar.'), 'comentario' => $str('O que precisa ser aprovado.')], ['numero', 'pessoa', 'comentario']),
                [...$me, 'approval'],
            ],
            'chamado_cancelar' => [
                'Propõe cancelar um chamado ou melhoria ainda em aberto, com o motivo (o solicitante vê o motivo).' . $note,
                $obj($ticket + ['motivo' => $str('Motivo do cancelamento.')], ['numero', 'motivo']),
                [...$me, 'cancelTicket'],
            ],
            'chamado_reabrir' => [
                'Propõe reabrir um chamado finalizado ou cancelado.' . $note,
                $obj(['numero' => $ticket['numero']], ['numero']),
                [...$me, 'reopen'],
            ],
            'melhoria_aprovar' => [
                'Propõe aprovar uma melhoria que espera a aprovação de quem pergunta. Horas, prioridade e módulo (só no Protheus) são decisão da pessoa: pergunte o que ela não disse, nunca invente.' . $note,
                $obj([
                    'numero' => $int('Número da melhoria.'), 'horas' => ['type' => 'number', 'description' => 'Horas estimadas.'], 'prioridade' => $prio,
                    'modulo' => $module, 'previsao' => $str('Previsão T.I. AAAA-MM-DD (opcional).'), 'responsavel' => $str('Responsável do T.I. (opcional).'), 'comentario' => $str('Comentário (opcional).'),
                ], ['numero', 'horas', 'prioridade']),
                [...$me, 'improvement'],
            ],
            'tarefa_andamento' => [
                'Propõe iniciar, concluir ou voltar para Não iniciada uma tarefa de projeto.' . $note,
                $obj(['tarefa_id' => $int('ID da tarefa (o id da url dela).'), 'acao' => $enum(array_keys(self::TASK_DO), 'O que fazer.')], ['tarefa_id', 'acao']),
                [...$me, 'taskDo'],
            ],
            'tarefa_comentar' => [
                'Propõe registrar uma atualização (comentário) numa tarefa de projeto.' . $note,
                $obj(['tarefa_id' => $int('ID da tarefa.'), 'texto' => $str('Texto da atualização.')], ['tarefa_id', 'texto']),
                [...$me, 'taskNote'],
            ],
            'tarefa_alterar' => [
                'Propõe mudar o início, o prazo ou incluir pessoas na equipe de uma tarefa de projeto.' . $note,
                $obj(['tarefa_id' => $int('ID da tarefa.'), 'inicio' => $str('Novo início AAAA-MM-DD.'), 'fim' => $str('Novo prazo AAAA-MM-DD.'),
                    'incluir_equipe' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Nomes para incluir na equipe.']], ['tarefa_id']),
                [...$me, 'taskEdit'],
            ],
            'projeto_criar' => [
                'Propõe criar um projeto.' . $note,
                $obj([
                    'nome' => $str('Nome do projeto.'), 'descricao' => $str('Objetivo e escopo.'), 'solicitante' => $str('Quem pediu e vai avaliar a entrega.'),
                    'prioridade' => $prio, 'inicio' => $str('Início AAAA-MM-DD.'), 'fim' => $str('Prazo AAAA-MM-DD.'),
                    'equipe' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Nomes da equipe.'],
                    'fases_padrao' => $bool('true (padrão) = já cria as fases e tarefas do modelo da Ativa.'),
                ], ['nome', 'solicitante']),
                [...$me, 'project'],
            ],
            'artigo_criar' => [
                'Propõe publicar um artigo novo na base de conhecimento. Antes, procure em base_conhecimento se já existe um sobre o assunto. O texto vai em Markdown e nunca leva nome de pessoa, senha, IP, e-mail, telefone ou dado particular de um chamado.' . $note,
                $obj([
                    'titulo' => $str('Título como a pessoa procuraria (ex.: "Impressora não imprime: fila travada").'),
                    'texto' => $str('Artigo completo em Markdown: ## Quando acontece, ## Causa (se conhecida), ## Como resolver (passos numerados do que o T.I. faz e em qual tela; sem passos de atendimento), ## Se não resolver (só se houver algo útil).'),
                    'faq' => $bool('true = aparece também para os usuários no portal (só quando o próprio usuário consegue fazer). Padrão: false, só T.I.'),
                    'chamado' => $int('Número do chamado de onde saiu a solução (opcional; fica ligado ao artigo).'),
                ], ['titulo', 'texto']),
                [...$me, 'article'],
            ],
            'artigo_completar' => [
                'Propõe acrescentar uma parte no fim de um artigo que já existe (o texto atual não é alterado).' . $note,
                $obj(['artigo_id' => $int('ID do artigo (de base_conhecimento).'), 'texto' => $str('O que acrescentar, em Markdown.')], ['artigo_id', 'texto']),
                [...$me, 'articleAppend'],
            ],
        ];
    }

    // ------------------------------------------------------------ propostas

    private static function ticketUrl(\Ticket $t): string
    {
        return TicketView::url((int) $t->getID());
    }

    /** Texto obrigatorio. */
    private static function need(array $a, string $key, string $error, int $min = 1): string
    {
        $v = trim((string) ($a[$key] ?? ''));
        if (mb_strlen($v) < $min) {
            throw new \InvalidArgumentException($error);
        }
        return $v;
    }

    private static function priority(array $a): int
    {
        $v = Memory::norm((string) ($a['prioridade'] ?? ''));
        if ($v === '') {
            return 0;
        }
        return self::PRIORITIES[$v] ?? throw new \InvalidArgumentException('Prioridade inválida. Use: ' . implode(', ', array_keys(self::PRIORITIES)) . '.');
    }

    private static function day(array $a, string $key): string
    {
        $v = trim((string) ($a[$key] ?? ''));
        if ($v === '') {
            return '';
        }
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new \InvalidArgumentException('Data inválida em ' . $key . ': use AAAA-MM-DD.');
        }
        return $v;
    }

    private static function br(string $day): string
    {
        return date('d/m/Y', (int) strtotime($day));
    }

    /** Subcategoria pelo nome. @return array{0:int, 1:string, 2:string} id, categoria, subcategoria */
    private static function category(array $a): array
    {
        $cat = Memory::norm((string) ($a['categoria'] ?? ''));
        $sub = Memory::norm((string) ($a['subcategoria'] ?? ''));
        $exact = $partial = $all = [];
        foreach (TicketCategories::tree() as $name => $items) {
            foreach ($items as $it) {
                $all[] = $name . ' › ' . $it['name'];
                if ($cat !== '' && !str_contains(Memory::norm((string) $name), $cat)) {
                    continue;
                }
                $n = Memory::norm($it['name']);
                if ($n === $sub) {
                    $exact[] = [$it['id'], (string) $name, $it['name']];
                } elseif ($sub !== '' && str_contains($n, $sub)) {
                    $partial[] = [$it['id'], (string) $name, $it['name']];
                }
            }
        }
        $found = $exact ?: $partial;
        if (count($found) !== 1) {
            throw new \InvalidArgumentException(($found === [] ? 'Subcategoria não encontrada.' : 'Mais de uma subcategoria com esse nome: informe a categoria.') . ' Opções: ' . implode('; ', $all));
        }
        return $found[0];
    }

    private static function module(array $a, bool $protheus): string
    {
        $m = trim((string) ($a['modulo'] ?? ''));
        if ($m === '' || !$protheus) {
            return '';
        }
        $name = TicketCategories::moduleName($m);
        if (!in_array($name, TicketCategories::MODULES, true)) {
            throw new \InvalidArgumentException('Módulo inválido. Opções: ' . implode(', ', TicketCategories::MODULES) . '.');
        }
        return $name;
    }

    /** @return list<int> */
    private static function people(mixed $names): array
    {
        return array_values(array_unique(array_map(static fn ($n) => Actions::person((string) $n), (array) $names)));
    }

    /** @param list<int> $ids */
    private static function names(array $ids): string
    {
        return implode(', ', array_map([Tools::class, 'personName'], $ids));
    }

    private static function canUpdate(\Ticket $t): void
    {
        if (!$t->canUpdateItem()) {
            throw new \InvalidArgumentException('A pessoa não pode alterar este chamado.');
        }
    }

    public static function open(array $a): array
    {
        $name = self::need($a, 'assunto', 'Falta o assunto.');
        $text = self::need($a, 'descricao', 'Falta a descrição.');
        if (!\Ticket::canCreate()) {
            throw new \InvalidArgumentException('A pessoa não pode abrir chamados.');
        }
        [$catId, $cat, $sub] = self::category($a);
        $module = self::module($a, $cat === TicketCategories::PROTHEUS);
        $fixed = TicketCategories::kindFor($catId);
        $kind = $fixed ?: (self::KINDS[Memory::norm((string) ($a['tipo'] ?? ''))] ?? 'incident');
        $prio = self::priority($a) ?: 3;
        $who = trim((string) ($a['solicitante'] ?? '')) ?: 'eu';
        $uid = Actions::person($who);
        $take = !empty($a['assumir']);
        return Actions::propose('open', 'Abrir ' . ($kind === 'improvement' ? 'melhoria: ' : 'chamado: ') . $name,
            ['name' => $name, 'text' => $text, 'category' => $catId, 'module' => $module, 'kind' => $kind, 'priority' => $prio, 'requester' => $uid, 'take' => $take],
            array_filter([
                'Assunto' => $name, 'Descrição' => $text, 'Categoria' => $cat . ' › ' . $sub, 'Módulo' => $module,
                'Tipo' => Statuses::KINDS[$kind][0], 'Prioridade' => TicketForm::PRIORITIES[$prio], 'Solicitante' => Tools::personName($uid),
                'Responsável' => $take ? 'você' : '',
            ]));
    }

    public static function details(array $a): array
    {
        $t = Actions::ticket($a);
        $id = (int) $t->getID();
        if (Improvements::isImprovement($id)) {
            throw new \InvalidArgumentException('Isto é uma melhoria: os dados dela são alterados na tela, ' . self::ticketUrl($t));
        }
        self::canUpdate($t);
        $p = ['tickets_id' => $id];
        $show = [];
        $prio = self::priority($a);
        if ($prio > 0) {
            $p['priority'] = $prio;
            $show['Prioridade'] = TicketForm::PRIORITIES[$prio];
        }
        $catId = (int) $t->fields['itilcategories_id'];
        if (trim((string) ($a['subcategoria'] ?? '')) !== '') {
            [$catId, $cat, $sub] = self::category($a);
            if (TicketCategories::kindFor($catId) === 'improvement') {
                throw new \InvalidArgumentException('Essa subcategoria transforma o chamado em melhoria; isso só na tela do chamado, ' . self::ticketUrl($t));
            }
            $p['category'] = $catId;
            $show['Categoria'] = $cat . ' › ' . $sub;
        }
        $module = self::module($a, TicketCategories::isProtheus($catId));
        if ($module !== '') {
            $p['category'] = $catId;
            $p['module'] = $module;
            $show['Módulo'] = $module;
        }
        $kind = self::KINDS[Memory::norm((string) ($a['tipo'] ?? ''))] ?? '';
        if ($kind !== '') {
            $p['kind'] = $kind;
            $show['Tipo'] = Statuses::KINDS[$kind][0];
        }
        if ($show === []) {
            throw new \InvalidArgumentException('Diga o que mudar: prioridade, subcategoria, módulo ou tipo.');
        }
        return Actions::propose('details', 'Alterar o ' . Actions::ticketLabel($t), $p, $show, self::ticketUrl($t));
    }

    public static function viewer(array $a): array
    {
        $t = Actions::ticket($a);
        self::canUpdate($t);
        $uid = Actions::person((string) ($a['pessoa'] ?? ''));
        return Actions::propose('viewer', 'Incluir visualizador no ' . Actions::ticketLabel($t), ['tickets_id' => (int) $t->getID(), 'users_id' => $uid],
            ['Visualizador' => Tools::personName($uid)], self::ticketUrl($t));
    }

    public static function approval(array $a): array
    {
        $t = Actions::ticket($a);
        self::canUpdate($t);
        if ((int) $t->fields['status'] >= \CommonITILObject::SOLVED) {
            throw new \InvalidArgumentException('Este chamado já está finalizado.');
        }
        $text = self::need($a, 'comentario', 'Diga o que precisa ser aprovado.', 3);
        $uid = Actions::person((string) ($a['pessoa'] ?? ''));
        return Actions::propose('approval', 'Pedir aprovação no ' . Actions::ticketLabel($t), ['tickets_id' => (int) $t->getID(), 'users_id' => $uid, 'text' => $text],
            ['Quem aprova' => Tools::personName($uid), 'Pedido' => $text], self::ticketUrl($t));
    }

    public static function cancelTicket(array $a): array
    {
        $t = Actions::ticket($a);
        $id = (int) $t->getID();
        $reason = self::need($a, 'motivo', 'Para cancelar, pergunte o motivo à pessoa.', 3);
        $imp = Improvements::isImprovement($id);
        if ($imp && !Improvements::canCancel($id, Actions::me())) {
            throw new \InvalidArgumentException('Esta melhoria não pode ser cancelada por esta pessoa.');
        }
        if (!$imp) {
            self::canUpdate($t);
            if ((int) $t->fields['status'] >= \CommonITILObject::SOLVED) {
                throw new \InvalidArgumentException('Este chamado já foi finalizado.');
            }
        }
        return Actions::propose('cancel', 'Cancelar o ' . Actions::ticketLabel($t), ['tickets_id' => $id, 'text' => $reason], ['Motivo' => $reason], self::ticketUrl($t));
    }

    public static function reopen(array $a): array
    {
        $t = Actions::ticket($a);
        self::canUpdate($t);
        if ((int) $t->fields['status'] < \CommonITILObject::SOLVED) {
            throw new \InvalidArgumentException('Este chamado já está aberto.');
        }
        return Actions::propose('reopen', 'Reabrir o ' . Actions::ticketLabel($t), ['tickets_id' => (int) $t->getID()], ['Depois' => 'volta para Em atendimento'], self::ticketUrl($t));
    }

    public static function improvement(array $a): array
    {
        $t = Actions::ticket(['melhoria' => true] + $a);
        $id = (int) $t->getID();
        if (!Improvements::canDecide($id, Actions::me())) {
            throw new \InvalidArgumentException('Esta melhoria não está esperando a aprovação desta pessoa.');
        }
        $hours = (float) ($a['horas'] ?? 0);
        $prio = self::priority($a);
        // Ferramenta = categoria da melhoria; modulo so no Protheus
        $tool = Improvements::toolFor((int) $t->fields['itilcategories_id']) ?: Improvements::TOOLS[0];
        $module = $tool === Improvements::TOOLS[0] ? self::module($a, true) : '';
        if ($hours <= 0 || $prio === 0 || ($module === '' && $tool === Improvements::TOOLS[0])) {
            throw new \InvalidArgumentException('Faltam dados: pergunte à pessoa as horas estimadas, a prioridade e, no Protheus, o módulo.');
        }
        $due = self::day($a, 'previsao');
        $tech = trim((string) ($a['responsavel'] ?? '')) !== '' ? Actions::person((string) $a['responsavel']) : 0;
        if ($tech > 0 && !in_array($tech, array_column(Improvements::techOptions($id), 'id'), true)) {
            throw new \InvalidArgumentException('O responsável precisa ser do T.I.');
        }
        $comment = trim((string) ($a['comentario'] ?? ''));
        return Actions::propose('improvement', 'Aprovar a ' . Actions::ticketLabel($t),
            ['tickets_id' => $id, 'hours' => $hours, 'priority' => $prio, 'tool' => $tool, 'module' => $module, 'due' => $due, 'tech' => $tech, 'text' => $comment],
            array_filter(['Horas' => str_replace('.', ',', (string) $hours) . ' h', 'Prioridade' => TicketForm::PRIORITIES[$prio], 'Ferramenta' => $tool, 'Módulo' => $module,
                'Previsão T.I.' => $due !== '' ? self::br($due) : '', 'Responsável' => $tech > 0 ? Tools::personName($tech) : '', 'Comentário' => $comment]),
            Improvements::approveUrl($id));
    }

    /** @return array{0:\ProjectTask, 1:\Project} */
    private static function task(int $id): array
    {
        $task = new \ProjectTask();
        $project = new \Project();
        if ($id <= 0 || !$task->getFromDB($id) || (int) ($task->fields['is_deleted'] ?? 0) === 1 || !$project->getFromDB((int) $task->fields['projects_id'])
            || (int) $project->fields['is_deleted'] === 1) {
            throw new \InvalidArgumentException('Tarefa não encontrada.');
        }
        if (!$task->can($id, UPDATE)) {
            throw new \InvalidArgumentException('A pessoa não pode alterar esta tarefa.');
        }
        return [$task, $project];
    }

    public static function taskDo(array $a): array
    {
        [$task, $project] = self::task((int) ($a['tarefa_id'] ?? 0));
        $do = self::TASK_DO[Memory::norm((string) ($a['acao'] ?? ''))] ?? throw new \InvalidArgumentException('Ação inválida. Use: ' . implode(', ', array_keys(self::TASK_DO)) . '.');
        return Actions::propose('taskdo', $do[1] . ': ' . $task->fields['name'], ['task' => (int) $task->getID(), 'do' => $do[0]],
            ['Projeto' => (string) $project->fields['name'], 'Tarefa' => (string) $task->fields['name'], 'Depois' => $do[2]], TaskForm::editUrl((int) $task->getID()));
    }

    public static function taskNote(array $a): array
    {
        [$task, $project] = self::task((int) ($a['tarefa_id'] ?? 0));
        $text = self::need($a, 'texto', 'Falta o texto da atualização.');
        return Actions::propose('tasknote', 'Registrar atualização na tarefa ' . $task->fields['name'], ['task' => (int) $task->getID(), 'text' => $text],
            ['Projeto' => (string) $project->fields['name'], 'Atualização' => $text], TaskForm::editUrl((int) $task->getID()));
    }

    public static function taskEdit(array $a): array
    {
        [$task, $project] = self::task((int) ($a['tarefa_id'] ?? 0));
        $id = (int) $task->getID();
        $start = self::day($a, 'inicio');
        $end = self::day($a, 'fim');
        $team = self::people($a['incluir_equipe'] ?? []);
        if ($start === '' && $end === '' && $team === []) {
            throw new \InvalidArgumentException('Diga o que mudar: início, prazo ou equipe.');
        }
        if (($start !== '' || $end !== '') && countElementsInTable('glpi_projecttasks', ['projecttasks_id' => $id, 'is_deleted' => 0]) > 0) {
            throw new \InvalidArgumentException('Isto é uma fase: mude o prazo das tarefas dela.');
        }
        self::checkDates($task, $start, $end);
        return Actions::propose('taskedit', 'Alterar a tarefa ' . $task->fields['name'], ['task' => $id, 'start' => $start, 'end' => $end, 'team' => $team],
            array_filter(['Projeto' => (string) $project->fields['name'], 'Novo início' => $start !== '' ? self::br($start) : '', 'Novo prazo' => $end !== '' ? self::br($end) : '', 'Entra na equipe' => self::names($team)]),
            TaskForm::editUrl($id));
    }

    private static function checkDates(\ProjectTask $task, string $start, string $end): void
    {
        $s = $start ?: substr((string) ($task->fields['plan_start_date'] ?? ''), 0, 10);
        $e = $end ?: substr((string) ($task->fields['plan_end_date'] ?? ''), 0, 10);
        if ($s !== '' && $e !== '' && $e < $s) {
            throw new \InvalidArgumentException('O prazo (' . self::br($e) . ') não pode ser antes do início (' . self::br($s) . ').');
        }
    }

    public static function project(array $a): array
    {
        if (!\Project::canCreate()) {
            throw new \InvalidArgumentException('A pessoa não pode criar projetos.');
        }
        $name = self::need($a, 'nome', 'Falta o nome do projeto.');
        $requester = Actions::person(self::need($a, 'solicitante', 'Pergunte quem é o solicitante do projeto.'));
        $start = self::day($a, 'inicio');
        $end = self::day($a, 'fim');
        if ($start !== '' && $end !== '' && $end < $start) {
            throw new \InvalidArgumentException('O prazo não pode ser antes do início.');
        }
        $team = self::people($a['equipe'] ?? []);
        $prio = self::priority($a) ?: 3;
        $phases = !array_key_exists('fases_padrao', $a) || !empty($a['fases_padrao']);
        $text = trim((string) ($a['descricao'] ?? ''));
        return Actions::propose('project', 'Criar o projeto ' . $name,
            ['name' => $name, 'text' => $text, 'requester' => $requester, 'priority' => $prio, 'start' => $start, 'end' => $end, 'team' => $team, 'phases' => $phases],
            array_filter(['Projeto' => $name, 'Descrição' => $text, 'Gerente' => 'você', 'Solicitante' => Tools::personName($requester), 'Prioridade' => TicketForm::PRIORITIES[$prio],
                'Início' => $start !== '' ? self::br($start) : '', 'Prazo' => $end !== '' ? self::br($end) : '', 'Equipe' => self::names($team), 'Fases' => $phases ? 'modelo da Ativa' : 'só o encerramento']));
    }

    public static function article(array $a): array
    {
        if (!\KnowbaseItem::canCreate()) {
            throw new \InvalidArgumentException('A pessoa não pode criar artigos na base de conhecimento.');
        }
        $title = self::need($a, 'titulo', 'Falta o título do artigo.', 5);
        $text = self::need($a, 'texto', 'Escreva o artigo completo.', 60);
        if (strlen($text) > 20000) {
            throw new \InvalidArgumentException('O artigo está grande demais: resuma.');
        }
        $faq = !empty($a['faq']) && \Session::haveRight('knowbase', \KnowbaseItem::PUBLISHFAQ);
        $tid = 0;
        $from = '';
        $url = '';
        if ((int) ($a['chamado'] ?? 0) > 0) {
            $t = Actions::ticket(['numero' => (int) $a['chamado']]);
            $tid = (int) $t->getID();
            $from = Actions::ticketLabel($t);
            $url = self::ticketUrl($t);
        }
        // Versao nova do artigo na mesma conversa: a anterior sai da espera
        Actions::dropPending('article');
        return Actions::propose('article', 'Publicar artigo: ' . $title, ['name' => $title, 'text' => $text, 'faq' => $faq, 'tickets_id' => $tid],
            array_filter(['Título' => $title, 'Artigo' => $text, 'Quem vê' => $faq ? 'T.I. e usuários (FAQ do portal)' : 'só o T.I.', 'Veio do' => $from]), $url);
    }

    public static function articleAppend(array $a): array
    {
        $kb = self::kb((int) ($a['artigo_id'] ?? 0));
        $text = self::need($a, 'texto', 'Falta o texto.', 20);
        Actions::dropPending('articleadd');
        return Actions::propose('articleadd', 'Completar o artigo ' . $kb->fields['name'], ['kb' => (int) $kb->getID(), 'text' => $text],
            ['Artigo' => (string) $kb->fields['name'], 'Acrescentar no fim' => $text], KnowledgeBase::viewUrl((int) $kb->getID()));
    }

    private static function kb(int $id): \KnowbaseItem
    {
        $kb = new \KnowbaseItem();
        if ($id <= 0 || !$kb->getFromDB($id) || !$kb->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Artigo não encontrado ou sem permissão para editar.');
        }
        return $kb;
    }

    // ------------------------------------------------------------ execucao (clique em Confirmar)

    /** Resultado da acao, ou null se o tipo nao e daqui. */
    public static function run(string $type, array $p, int $me): ?string
    {
        switch ($type) {
            case 'open':
                if (!\Ticket::canCreate()) {
                    throw new \RuntimeException('Você não pode abrir chamados.');
                }
                $id = TicketForm::create([
                    'name' => (string) $p['name'], 'content' => Actions::html((string) $p['text']), 'itilcategories_id' => (int) $p['category'], 'module' => (string) $p['module'],
                    'kind' => (string) $p['kind'], 'priority' => (int) $p['priority'], 'requester' => (int) $p['requester'], 'assign_me' => !empty($p['take']) ? 1 : 0,
                ]);
                return (Improvements::isImprovement($id) ? 'Melhoria aberta: ' : 'Chamado ' . TicketNumbers::label($id) . ' aberto: ') . TicketView::url($id);

            case 'details':
            case 'viewer':
            case 'approval':
            case 'cancel':
            case 'reopen':
                $t = new \Ticket();
                if (!$t->getFromDB((int) $p['tickets_id']) || (int) $t->fields['is_deleted'] === 1 || !$t->canViewItem()) {
                    throw new \RuntimeException('Chamado não encontrado ou sem permissão.');
                }
                if ($type === 'cancel' && Improvements::isImprovement((int) $t->getID())) {
                    return TicketView::handle($t, ['ticket_action' => 'improvement_cancel', 'cancel_reason' => (string) $p['text']]);
                }
                if ($type === 'reopen' && (int) $t->fields['status'] < \CommonITILObject::SOLVED) {
                    throw new \RuntimeException('Este chamado já está aberto.');
                }
                return TicketView::handle($t, match ($type) {
                    'details'  => self::detailsPost($t, $p),
                    'viewer'   => ['ticket_action' => 'add_viewer', 'users_id' => (int) $p['users_id']],
                    'approval' => ['ticket_action' => 'approval', 'validator' => (int) $p['users_id'], 'comment' => (string) $p['text']],
                    'cancel'   => ['ticket_action' => 'cancel', 'cancel_reason' => (string) $p['text']],
                    'reopen'   => ['ticket_action' => 'reopen'],
                });

            case 'improvement':
                Improvements::approve((int) $p['tickets_id'], $me, [
                    'hours' => (string) $p['hours'], 'priority' => (int) $p['priority'], 'tool' => (string) ($p['tool'] ?? Improvements::TOOLS[0]), 'module' => (string) $p['module'],
                    'it_due_date' => (string) $p['due'], 'tech_id' => (int) $p['tech'], 'comment' => (string) $p['text'],
                ]);
                return 'Melhoria aprovada.';

            case 'taskdo':
            case 'tasknote':
                [$task, $project] = self::task((int) $p['task']);
                return DeskTasks::act($task, $project, $type === 'taskdo' ? ['task_action' => (string) $p['do']] : ['task_action' => 'note', 'content' => (string) $p['text']], []);

            case 'taskedit':
                [$task] = self::task((int) $p['task']);
                self::checkDates($task, (string) $p['start'], (string) $p['end']);
                $in = array_filter(['plan_start_date' => (string) $p['start'], 'plan_end_date' => (string) $p['end']]);
                if ($in !== [] && !$task->update(['id' => (int) $task->getID()] + array_map(static fn ($d) => $d . ' 00:00:00', $in))) {
                    throw new \RuntimeException('Não foi possível salvar as datas.');
                }
                foreach ((array) $p['team'] as $uid) {
                    $link = ['projecttasks_id' => (int) $task->getID(), 'itemtype' => 'User', 'items_id' => (int) $uid];
                    if (countElementsInTable('glpi_projecttaskteams', $link) === 0 && !(new \ProjectTaskTeam())->add($link)) {
                        throw new \RuntimeException('Não foi possível incluir ' . Tools::personName((int) $uid) . ' na equipe.');
                    }
                }
                return 'Tarefa alterada.';

            case 'project':
                if (!\Project::canCreate()) {
                    throw new \RuntimeException('Você não pode criar projetos.');
                }
                $id = ProjectForm::create([
                    'name' => (string) $p['name'], 'content' => Actions::html((string) $p['text']), 'requester_id' => (int) $p['requester'], 'priority' => (int) $p['priority'],
                    'plan_start_date' => (string) $p['start'], 'plan_end_date' => (string) $p['end'], 'team_users' => (array) $p['team'],
                ] + self::phasesInput(!empty($p['phases'])));
                return 'Projeto criado: ' . Shell::url('/front/project.view.php?id=' . $id);

            case 'article':
                $id = KnowledgeBase::save(new \KnowbaseItem(), true, [
                    'name' => (string) $p['name'], 'answer' => self::markdown((string) $p['text']), 'is_faq' => !empty($p['faq']) ? 1 : 0,
                    'vis_type' => 'Entity', 'vis_recursive' => 1,
                ]);
                if ((int) ($p['tickets_id'] ?? 0) > 0) {
                    (new \KnowbaseItem_Item())->add(['knowbaseitems_id' => $id, 'itemtype' => 'Ticket', 'items_id' => (int) $p['tickets_id']]);
                }
                return 'Artigo publicado: ' . KnowledgeBase::viewUrl($id);

            case 'articleadd':
                $kb = self::kb((int) $p['kb']);
                if (!$kb->update(['id' => (int) $kb->getID(), 'answer' => (string) $kb->fields['answer'] . self::markdown((string) $p['text'])])) {
                    throw new \RuntimeException('Não foi possível salvar o artigo.');
                }
                return 'Artigo completado.';
        }
        return null;
    }

    /** O modulo atual vai junto: mandar a categoria sem ele apagaria o modulo. */
    private static function detailsPost(\Ticket $t, array $p): array
    {
        $post = ['ticket_action' => 'details'];
        if (isset($p['priority'])) {
            $post['priority'] = (int) $p['priority'];
        }
        if (isset($p['kind'])) {
            $post['kind'] = (string) $p['kind'];
        }
        if (isset($p['category'])) {
            $post['itilcategories_id'] = (int) $p['category'];
            $post['module'] = (string) ($p['module'] ?? TicketCategories::module((int) $t->getID()));
        }
        return $post;
    }

    /** Markdown do artigo em HTML (HTML escrito no texto e links perigosos saem). */
    private static function markdown(string $text): string
    {
        return (string) (new \League\CommonMark\GithubFlavoredMarkdownConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]))->convert($text);
    }

    private static function phasesInput(bool $on): array
    {
        return $on ? ['blueprint' => 'full'] : [];
    }
}
