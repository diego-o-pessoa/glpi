<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\TaskForm;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\TicketView;
use Session;

/**
 * Ferramentas da Janet IA (servidor MCP). Rodam com a sessao e os direitos de
 * quem perguntou: entidades ativas e permissoes do perfil, como no GLPI.
 * So leitura (a memoria da Janet e a unica coisa que elas gravam).
 */
final class Tools
{
    private const OPEN = [1, 2, 3, 4];

    private static int $me = 0;

    private static int $job = 0;

    /** @var array<int, string> */
    private static array $names = [];

    /**
     * Lista no formato do McpServer: nome => [descricao, schema, funcao].
     *
     * @return array<string, array{0:string, 1:array<string, mixed>, 2:callable}>
     */
    public static function all(int $me, int $jobId = 0): array
    {
        self::$me = $me;
        self::$job = $jobId;
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];
        $int = static fn (string $d) => ['type' => 'integer', 'description' => $d];
        $obj = static fn (array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new \stdClass()] + ($req ? ['required' => $req] : []);
        $limit = $int('Máximo de itens (padrão 30, até 200).');

        $tools = [
            'buscar_chamados' => [
                'Busca chamados e melhorias do GLPI (só os que a pessoa pode ver). Lista os itens ou, com contar_por, devolve a contagem agrupada (para totais, rankings e comparações). Sem tipo, a resposta vem em duas partes, chamados e melhorias: nunca some as duas nem chame melhoria de chamado. Datas no formato AAAA-MM-DD.',
                $obj([
                    'tipo'        => ['type' => 'string', 'enum' => ['todos', 'chamado', 'melhoria'], 'description' => 'chamado = chamados comuns; melhoria = melhorias (pedidos de desenvolvimento). Padrão: todos (as duas partes separadas).'],
                    'situacao'    => ['type' => 'string', 'enum' => ['abertos', 'atrasados', 'sem_responsavel', 'aguardando_aceite', 'fechados', 'finalizados', 'todos'], 'description' => 'abertos = novo/em atendimento/planejado/pendente; aguardando_aceite = finalizado esperando o solicitante aprovar; fechados = encerrados; finalizados = aguardando aceite + fechados. Padrão: abertos.'],
                    'texto'       => $str('Palavras no assunto ou na descrição.'),
                    'solicitante' => $str('Nome (ou parte) de quem abriu; "eu" = quem pergunta.'),
                    'responsavel' => $str('Nome (ou parte) do atendente responsável; "eu" = quem pergunta.'),
                    'categoria'   => $str('Parte do nome da categoria/subcategoria (ex.: Protheus, Impressoras).'),
                    'prioridade'  => $int('1 muito baixa, 2 baixa, 3 média, 4 alta, 5 muito alta, 6 urgente.'),
                    'campo_data'  => ['type' => 'string', 'enum' => ['abertura', 'solucao', 'fechamento'], 'description' => 'Qual data os filtros desde/ate usam. Padrão: abertura.'],
                    'desde'       => $str('Data inicial (inclusive), AAAA-MM-DD.'),
                    'ate'         => $str('Data final (inclusive), AAAA-MM-DD.'),
                    'contar_por'  => ['type' => 'string', 'enum' => ['status', 'categoria', 'responsavel', 'solicitante', 'mes', 'prioridade', 'tipo'], 'description' => 'Em vez da lista, devolve a contagem agrupada.'],
                    'limite'      => $limit,
                ]),
                [self::class, 'tickets'],
            ],
            'ver_chamado' => [
                'Abre um chamado ou uma melhoria com todos os detalhes: pessoas, categoria, prazos/SLA, dados da melhoria e a conversa (respostas, tarefas e solução).',
                $obj([
                    'numero'   => $int('Número mostrado no GLPI (#N).'),
                    'melhoria' => ['type' => 'boolean', 'description' => 'true se o número é de uma melhoria (as melhorias têm numeração própria).'],
                    'id'       => $int('ID interno do GLPI (use só se já souber).'),
                ]),
                [self::class, 'ticket'],
            ],
            'buscar_projetos' => [
                'Busca projetos (só os que a pessoa pode ver), com andamento, prazos, gerente e contagem de tarefas.',
                $obj([
                    'situacao' => ['type' => 'string', 'enum' => ['abertos', 'atrasados', 'concluidos', 'todos'], 'description' => 'Padrão: abertos.'],
                    'texto'    => $str('Parte do nome ou do código do projeto.'),
                    'gerente'  => $str('Nome do gerente; "eu" = quem pergunta.'),
                    'limite'   => $limit,
                ]),
                [self::class, 'projects'],
            ],
            'ver_projeto' => [
                'Abre um projeto com a descrição, a equipe e todas as tarefas (fase, situação, andamento, prazo e equipe de cada uma).',
                $obj(['id' => $int('ID do projeto.'), 'nome' => $str('Nome (ou parte) do projeto, se não souber o ID.')]),
                [self::class, 'project'],
            ],
            'buscar_tarefas' => [
                'Busca tarefas de projeto de uma pessoa (equipe da tarefa) ou de todos.',
                $obj([
                    'pessoa'   => $str('Nome da pessoa; padrão "eu" (quem pergunta); "todos" = tarefas de todas as pessoas.'),
                    'situacao' => ['type' => 'string', 'enum' => ['abertas', 'atrasadas', 'concluidas', 'todas'], 'description' => 'Padrão: abertas.'],
                    'texto'    => $str('Parte do nome da tarefa ou do projeto.'),
                    'limite'   => $limit,
                ]),
                [self::class, 'tasks'],
            ],
            'buscar_pessoas' => [
                'Busca usuários do GLPI (colaboradores): cargo, e-mail, telefones, setor (grupos), local e último acesso.',
                $obj(['texto' => $str('Nome, login ou e-mail (ou parte).'), 'incluir_inativos' => ['type' => 'boolean'], 'limite' => $limit], ['texto']),
                [self::class, 'people'],
            ],
            'buscar_computadores' => [
                'Busca computadores do inventário: usuário, local, modelo, série, patrimônio, sistema, situação e último inventário.',
                $obj(['texto' => $str('Nome, série, patrimônio ou nome do usuário (ou parte).'), 'local' => $str('Parte do nome do local/filial.'), 'limite' => $limit]),
                [self::class, 'computers'],
            ],
            'base_conhecimento' => [
                'Procura artigos da base de conhecimento que a pessoa pode ver e devolve o texto deles.',
                $obj(['texto' => $str('Assunto procurado.')], ['texto']),
                [self::class, 'knowledge'],
            ],
            'meu_resumo' => [
                'Resumo de agora de quem pergunta: chamados dele atrasados e que vencem hoje, fila sem responsável, melhorias e tarefas de projeto atrasadas, aprovações esperando.',
                $obj([]),
                [self::class, 'summary'],
            ],
            'meu_dia' => [
                'O dia de hoje de quem pergunta (para o resumo do fim do dia ou "o que eu fiz hoje"): chamados e melhorias que resolveu hoje, chamados em que respondeu hoje, tarefas de projeto concluídas hoje, chamados dele parados (sem movimento hoje) e o que vence amanhã.',
                $obj([]),
                [self::class, 'myDay'],
            ],
            'memoria_buscar' => [
                'Procura no que você (Janet) já aprendeu: memórias pessoais de quem pergunta e o conhecimento geral.',
                $obj(['texto' => $str('Assunto.')]),
                [self::class, 'memorySearch'],
            ],
            'memoria_salvar' => [
                'Guarda algo para lembrar sempre: fato pessoal ou preferência de quem pergunta (escopo pessoal) ou conhecimento sobre o GLPI/a Ativa útil para todos (escopo geral, nunca com dado pessoal). Escreva em uma frase completa e independente.',
                $obj([
                    'texto'  => $str('O que lembrar, em uma frase (ex.: "Prefere respostas curtas, em tópicos").'),
                    'tipo'   => ['type' => 'string', 'enum' => array_keys(Memory::KINDS)],
                    'escopo' => ['type' => 'string', 'enum' => ['pessoal', 'geral']],
                ], ['texto']),
                [self::class, 'memorySave'],
            ],
            'memoria_esquecer' => [
                'Esquece uma memória pelo id (quando a pessoa pedir ou quando ela estiver errada/desatualizada).',
                $obj(['id' => $int('Id da memória.')], ['id']),
                [self::class, 'memoryForget'],
            ],
        ];
        // Acoes com confirmacao e ferramentas extras (etapa 3)
        $tools += Actions::tools($me, $jobId) + Kits::tools();
        // Resumo automatico (manha/fim do dia): so consulta, sem propor acoes nem instalar nada
        $kind = $jobId > 0 ? (string) ($GLOBALS['DB']->request(['SELECT' => ['kind'], 'FROM' => Schema::JOBS, 'WHERE' => ['id' => $jobId]])->current()['kind'] ?? '') : '';
        if ($kind === 'digest') {
            $keep = array_flip(['aprovacoes_pendentes']);
            foreach (array_keys(Actions::tools($me, $jobId) + Kits::tools()) as $name) {
                if (!isset($keep[$name])) {
                    unset($tools[$name]);
                }
            }
        }
        if (Session::haveRight('config', UPDATE)) {
            $tools['consultar_banco'] = [
                'Consulta SQL somente leitura no banco MySQL do GLPI (para o que as outras ferramentas não cobrem). Uma instrução SELECT/WITH por vez; até 200 linhas. Tabelas com senhas/segredos são bloqueadas. Itens com is_deleted = 1 estão na lixeira (foram excluídos): filtre sempre is_deleted = 0 (e is_template = 0 onde existir), a não ser que perguntem da lixeira. Use tabelas_banco para descobrir tabelas e colunas.',
                $obj(['sql' => $str('A consulta SELECT.')], ['sql']),
                [self::class, 'sql'],
            ];
            $tools['tabelas_banco'] = [
                'Lista as tabelas do banco do GLPI (filtro por parte do nome) ou as colunas de uma tabela.',
                $obj(['filtro' => $str('Parte do nome da tabela.'), 'tabela' => $str('Nome exato da tabela para ver as colunas.')]),
                [self::class, 'schema'],
            ];
        }
        // Artigo do chamado finalizado (Article): so le o chamado e a base e propoe o artigo
        if ($kind === 'article') {
            $tools = array_intersect_key($tools, array_flip(Article::TOOLS));
        }
        return $tools;
    }

    /** Registro de cada chamada de ferramenta (aparece no historico da pergunta). */
    public static function log(string $tool, array $args, bool $ok, float $secs): void
    {
        global $DB;
        $DB->insert(Schema::TOOLCALLS, [
            'jobs_id' => self::$job, 'users_id' => self::$me, 'tool' => $tool,
            'args' => mb_substr((string) json_encode($args, JSON_UNESCAPED_UNICODE), 0, 4000),
            'ok' => $ok ? 1 : 0, 'seconds' => $secs, 'date_creation' => date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------ apoio

    /** Valor de uma lista fechada, aceitando singular, acento e espaco ("atrasado" = atrasados). */
    private static function pick(string $value, array $allowed, string $default): string
    {
        $v = str_replace(' ', '_', Memory::norm($value));
        if ($v === '') {
            return $default;
        }
        foreach ($allowed as $ok) {
            if ($v === $ok || rtrim($v, 's') === rtrim($ok, 's') || str_starts_with($ok, rtrim($v, 's'))) {
                return $ok;
            }
        }
        return $default;
    }

    private static function limit(array $a, int $def = 30): int
    {
        return max(1, min(200, (int) ($a['limite'] ?? $def) ?: $def));
    }

    private static function date(?string $d, bool $time = true): ?string
    {
        if ($d === null || $d === '' || str_starts_with($d, '0000')) {
            return null;
        }
        return date($time ? 'd/m/Y H:i' : 'd/m/Y', (int) strtotime($d));
    }

    /** Texto limpo de HTML, com o tamanho maximo. */
    public static function text(?string $html, int $max = 800): string
    {
        $s = (string) $html;
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = (string) preg_replace('/<!--.*?-->/s', '', $s);
        $s = (string) preg_replace('/<\s*(br|\/p|\/div|\/li|\/tr)\b[^>]*>/i', "\n", $s);
        $s = strip_tags($s);
        $s = trim((string) preg_replace(["/[ \t]+/", "/\n{3,}/"], [' ', "\n\n"], $s));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }

    /** Nome da pessoa sem o " - Ativa Locação". */
    private static function uname(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        if (!isset(self::$names[$id])) {
            self::$names[$id] = self::personName($id);
        }
        return self::$names[$id];
    }

    /** "Nome Sobrenome" (sem o " - Ativa Locação"); sem nome cadastrado, o login. */
    public static function personName(int $id): string
    {
        global $DB;
        $u = $DB->request(['SELECT' => ['name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!$u) {
            return '';
        }
        $clean = static fn ($v) => trim((string) preg_replace('/\s*-\s*Ativa Loca\S*\s*$/iu', '', (string) $v));
        $first = $clean($u['firstname']);
        $last = $clean($u['realname']);
        $full = trim($first . ' ' . $last);
        return $full !== '' ? $full : (string) $u['name'];
    }

    /**
     * Ids dos usuarios pelo nome ("eu" = quem pergunta).
     *
     * @return list<int>
     */
    public static function userIds(string $name): array
    {
        global $DB;
        $name = trim($name);
        if (in_array(Memory::norm($name), ['eu', 'mim', 'me', 'meu', 'minha', 'comigo'], true)) {
            return [self::$me];
        }
        $words = array_values(array_filter(preg_split('/\s+/', $name) ?: [], static fn ($w) => mb_strlen($w) >= 2));
        if ($words === []) {
            return [];
        }
        $where = ['is_deleted' => 0];
        foreach ($words as $w) {
            $like = ['LIKE', '%' . $w . '%'];
            $where[] = ['OR' => [['realname' => $like], ['firstname' => $like], ['name' => $like]]];
        }
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users', 'WHERE' => $where, 'LIMIT' => 50]) as $r) {
            $ids[] = (int) $r['id'];
        }
        return $ids;
    }

    /** Filtro de datas AAAA-MM-DD num campo. */
    private static function dateRange(array &$where, string $field, array $a): void
    {
        foreach (['desde' => '>=', 'ate' => '<='] as $k => $op) {
            $v = trim((string) ($a[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            $ts = strtotime($v);
            if ($ts === false) {
                throw new \InvalidArgumentException('Data inválida em ' . $k . ': use AAAA-MM-DD.');
            }
            $where[] = [$field => [$op, date('Y-m-d', $ts) . ($k === 'desde' ? ' 00:00:00' : ' 23:59:59')]];
        }
    }

    // ------------------------------------------------------------ chamados

    /** Criterio de visibilidade dos chamados (entidades + direitos do perfil). */
    private static function ticketScope(): array
    {
        $where = ['t.is_deleted' => 0] + getEntitiesRestrictCriteria('t', '', '', true);
        if (!Session::haveRight('ticket', \Ticket::READALL)) {
            $or = [
                ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => self::$me]])],
                ['t.users_id_recipient' => self::$me],
            ];
            $groups = array_map('intval', (array) ($_SESSION['glpigroups'] ?? []));
            if ($groups !== [] && Session::haveRightsOr('ticket', [\Ticket::READGROUP, \Ticket::READASSIGN])) {
                $or[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_groups_tickets', 'WHERE' => ['groups_id' => $groups]])];
            }
            $where[] = ['OR' => $or];
        }
        return $where;
    }

    private static function kindsReady(): bool
    {
        global $DB;
        return $DB->tableExists('glpi_plugin_ativacentral_ticketkinds');
    }

    public static function tickets(array $a): array
    {
        global $DB;
        $where = self::ticketScope();
        $kind = self::pick((string) ($a['tipo'] ?? ''), ['todos', 'chamado', 'melhoria'], 'todos');
        if ($kind === 'todos' && self::kindsReady() && self::pick((string) ($a['contar_por'] ?? ''), ['tipo'], '') !== 'tipo') {
            // Chamados e melhorias nunca na mesma lista nem na mesma conta
            return ['chamados' => self::tickets(['tipo' => 'chamado'] + $a), 'melhorias' => self::tickets(['tipo' => 'melhoria'] + $a)];
        }
        $impSub = new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']]);
        if ($kind === 'melhoria') {
            if (!self::kindsReady()) {
                return ['total' => 0, 'itens' => []];
            }
            $where[] = ['t.id' => $impSub];
        } elseif ($kind === 'chamado' && self::kindsReady()) {
            $where[] = ['NOT' => ['t.id' => $impSub]];
        }
        $now = date('Y-m-d H:i:s');
        $hasImp = $DB->tableExists(Improvements::TABLE);
        $sit = self::pick((string) ($a['situacao'] ?? ''), ['abertos', 'atrasados', 'sem_responsavel', 'aguardando_aceite', 'fechados', 'finalizados', 'todos'], 'abertos');
        switch ($sit) {
            case 'todos':
                break;
            case 'fechados':
                $where['t.status'] = 6;
                break;
            case 'aguardando_aceite':
                $where['t.status'] = 5;
                break;
            case 'finalizados':
                $where['t.status'] = [5, 6];
                break;
            case 'sem_responsavel':
                $where['t.status'] = self::OPEN;
                $where[] = ['NOT' => ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => 2]])]];
                break;
            case 'atrasados':
                $where['t.status'] = self::OPEN;
                if ($hasImp) {
                    // Melhoria: prazo = Previsao T.I., senao o do SLA
                    $where[] = ['OR' => [
                        ['AND' => ['im.it_due_date' => ['<', date('Y-m-d')]]],
                        ['AND' => ['im.it_due_date' => null, 't.time_to_resolve' => ['<', $now]]],
                    ]];
                } else {
                    $where[] = ['t.time_to_resolve' => ['<', $now]];
                }
                break;
            default:
                $where['t.status'] = self::OPEN;
        }
        $text = trim((string) ($a['texto'] ?? ''));
        if ($text !== '') {
            foreach (preg_split('/\s+/', $text) ?: [] as $w) {
                $like = ['LIKE', '%' . $w . '%'];
                $where[] = ['OR' => [['t.name' => $like], ['t.content' => $like]]];
            }
        }
        foreach (['solicitante' => 1, 'responsavel' => 2] as $k => $type) {
            $v = trim((string) ($a[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            $ids = self::userIds($v);
            if ($ids === []) {
                return ['total' => 0, 'itens' => [], 'aviso' => 'Ninguém encontrado com o nome "' . $v . '".'];
            }
            $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => $type, 'users_id' => $ids]])];
        }
        $cat = trim((string) ($a['categoria'] ?? ''));
        if ($cat !== '') {
            $where[] = ['t.itilcategories_id' => new QuerySubQuery(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['completename' => ['LIKE', '%' . $cat . '%']]])];
        }
        if ((int) ($a['prioridade'] ?? 0) > 0) {
            $where['t.priority'] = (int) $a['prioridade'];
        }
        $field = ['solucao' => 't.solvedate', 'fechamento' => 't.closedate'][(string) ($a['campo_data'] ?? '')] ?? 't.date';
        self::dateRange($where, $field, $a);

        $join = $hasImp ? [Improvements::TABLE . ' AS im' => ['ON' => ['im' => 'tickets_id', 't' => 'id']]] : [];
        $select = ['t.id', 't.name', 't.status', 't.priority', 't.date', 't.solvedate', 't.closedate', 't.time_to_resolve', 't.itilcategories_id'];
        if ($hasImp) {
            $select = array_merge($select, ['im.number AS imp_number', 'im.status AS imp_status', 'im.it_due_date', 'im.hours']);
        }
        $base = ['FROM' => 'glpi_tickets AS t', 'WHERE' => $where] + ($join ? ['LEFT JOIN' => $join] : []);
        $total = (int) ($DB->request($base + ['COUNT' => 'n'])->current()['n'] ?? 0);

        $group = trim((string) ($a['contar_por'] ?? ''));
        $group = $group !== '' ? self::pick($group, ['status', 'categoria', 'responsavel', 'solicitante', 'mes', 'prioridade', 'tipo'], '') : '';
        if ($group !== '') {
            return self::ticketCounts($base, $select, $group, $total);
        }
        $rows = iterator_to_array($DB->request($base + ['SELECT' => $select, 'ORDER' => 't.date DESC', 'LIMIT' => self::limit($a)]), false);
        return ['total' => $total, 'mostrando' => count($rows), 'itens' => self::ticketRows($rows)];
    }

    /** Linhas de chamado para a resposta. */
    private static function ticketRows(array $rows): array
    {
        global $DB;
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $nums = TicketNumbers::map($ids);
        $imps = self::kindsReady() ? array_map('intval', array_column(iterator_to_array($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['tickets_id' => $ids, 'kind' => 'improvement']]), false), 'tickets_id')) : [];
        $actors = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids, 'type' => [1, 2]]]) as $r) {
            $actors[(int) $r['tickets_id']][(int) $r['type']][] = self::uname((int) $r['users_id']);
        }
        $cats = self::categoryNames(array_column($rows, 'itilcategories_id'));
        $modules = self::modules($ids);
        $now = date('Y-m-d H:i:s');
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $isImp = in_array($id, $imps, true);
            $due = $isImp && !empty($r['it_due_date']) ? $r['it_due_date'] . ' 23:59:59' : (string) ($r['time_to_resolve'] ?? '');
            $open = in_array((int) $r['status'], self::OPEN, true);
            $out[] = array_filter([
                'numero'       => $isImp ? 'Melhoria #' . (int) ($r['imp_number'] ?? 0) : '#' . ($nums[$id] ?? $id),
                'tipo'         => $isImp ? 'melhoria' : 'chamado',
                'titulo'       => self::short((string) $r['name'], $cats[(int) $r['itilcategories_id']] ?? '', $modules[$id] ?? ''),
                'modulo'       => ($modules[$id] ?? '') ?: null,
                'status'       => \Ticket::getStatus((int) $r['status']),
                'aprovacao_melhoria' => $isImp ? ($r['imp_status'] ?? null) : null,
                'prioridade'   => \CommonITILObject::getPriorityName((int) $r['priority']),
                'categoria'    => $cats[(int) $r['itilcategories_id']] ?? null,
                'solicitante'  => implode(', ', $actors[$id][1] ?? []) ?: null,
                'responsavel'  => implode(', ', $actors[$id][2] ?? []) ?: 'sem responsável',
                'aberto_em'    => self::date((string) $r['date']),
                'prazo'        => self::date($due),
                'atrasado'     => $open && $due !== '' && $due < $now ? true : null,
                'horas_estimadas' => $isImp && $r['hours'] !== null ? (float) $r['hours'] : null,
                'solucionado_em' => self::date($r['solvedate'] ?? null),
                'url'          => TicketView::url($id),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return $out;
    }

    /**
     * Modulo do Protheus de cada chamado.
     *
     * @return array<int, string>
     */
    private static function modules(array $ids): array
    {
        global $DB;
        $table = 'glpi_plugin_ativacentral_ticketmodules';
        if ($ids === [] || !$DB->tableExists($table)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'module'], 'FROM' => $table, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']] = (string) $r['module'];
        }
        return $out;
    }

    /** Assunto sem o comeco/fim que repete categoria, subcategoria e modulo (como na lista de chamados). */
    private static function short(string $name, string $category, string $module): string
    {
        if (!class_exists(\GlpiPlugin\Ativacentral\TicketsList::class)) {
            return $name;
        }
        try {
            $s = \GlpiPlugin\Ativacentral\TicketsList::shortTitle($name, str_replace(' › ', ' > ', $category), $module);
            return $s !== '' ? $s : $name;
        } catch (\Throwable) {
            return $name;
        }
    }

    /** @return array<int, string> */
    private static function categoryNames(array $ids): array
    {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['id' => $ids]]) as $r) {
            $out[(int) $r['id']] = str_replace(' > ', ' › ', (string) $r['completename']);
        }
        return $out;
    }

    private static function ticketCounts(array $base, array $select, string $group, int $total): array
    {
        global $DB;
        $rows = iterator_to_array($DB->request($base + ['SELECT' => $select, 'LIMIT' => 20000]), false);
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $groups = [];
        $add = static function (string $k) use (&$groups): void {
            $groups[$k] = ($groups[$k] ?? 0) + 1;
        };
        if ($group === 'responsavel' || $group === 'solicitante') {
            $type = $group === 'responsavel' ? 2 : 1;
            $by = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $chunk, 'type' => $type]]) as $r) {
                    $by[(int) $r['tickets_id']][] = self::uname((int) $r['users_id']);
                }
            }
            foreach ($ids as $id) {
                foreach ($by[$id] ?? [$type === 2 ? 'sem responsável' : 'sem solicitante'] as $n) {
                    $add($n);
                }
            }
        } else {
            $cats = $group === 'categoria' ? self::categoryNames(array_column($rows, 'itilcategories_id')) : [];
            $imps = [];
            if ($group === 'tipo' && self::kindsReady() && $ids !== []) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['tickets_id' => $chunk, 'kind' => 'improvement']]) as $r) {
                        $imps[(int) $r['tickets_id']] = true;
                    }
                }
            }
            foreach ($rows as $r) {
                $add(match ($group) {
                    'status'     => \Ticket::getStatus((int) $r['status']),
                    'categoria'  => $cats[(int) $r['itilcategories_id']] ?? 'sem categoria',
                    'mes'        => substr((string) $r['date'], 0, 7),
                    'prioridade' => \CommonITILObject::getPriorityName((int) $r['priority']),
                    'tipo'       => isset($imps[(int) $r['id']]) ? 'melhoria' : 'chamado',
                    default      => 'outros',
                });
            }
        }
        if ($group === 'mes') {
            ksort($groups);
        } else {
            arsort($groups);
        }
        $out = [];
        foreach ($groups as $k => $n) {
            $out[] = ['grupo' => (string) $k, 'quantidade' => $n];
        }
        return ['total' => $total, 'agrupado_por' => $group, 'grupos' => $out];
    }

    public static function ticket(array $a): array
    {
        global $DB;
        $id = (int) ($a['id'] ?? 0);
        $num = (int) ($a['numero'] ?? 0);
        $hasImp = $DB->tableExists(Improvements::TABLE);
        if ($id <= 0 && $num > 0) {
            if (!empty($a['melhoria']) && $hasImp) {
                $id = (int) ($DB->request(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => ['number' => $num], 'LIMIT' => 1])->current()['tickets_id'] ?? 0);
            } else {
                $id = TicketNumbers::idOf($num);
            }
        }
        $t = new \Ticket();
        if ($id <= 0 || !$t->getFromDB($id) || (int) $t->fields['is_deleted'] === 1) {
            return ['erro' => 'Chamado não encontrado.'];
        }
        if (!$t->canViewItem()) {
            return ['erro' => 'Você não tem permissão para ver este chamado.'];
        }
        $f = $t->fields;
        $people = [1 => [], 2 => [], 3 => []];
        foreach ($DB->request(['SELECT' => ['users_id', 'type'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id]]) as $r) {
            $people[(int) $r['type']][] = self::uname((int) $r['users_id']);
        }
        $groups = [];
        foreach ($DB->request(['SELECT' => ['g.completename', 'gt.type'], 'FROM' => 'glpi_groups_tickets AS gt', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['g' => 'id', 'gt' => 'groups_id']]], 'WHERE' => ['gt.tickets_id' => $id]]) as $r) {
            $groups[] = $r['completename'] . ' (' . ([1 => 'solicitante', 2 => 'atribuído', 3 => 'observador'][(int) $r['type']] ?? '') . ')';
        }
        $imp = null;
        $isImp = Improvements::isImprovement($id);
        if ($isImp && $hasImp) {
            $im = $DB->request(['FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => $id], 'LIMIT' => 1])->current();
            if ($im) {
                $imp = array_filter([
                    'numero' => (int) $im['number'], 'aprovacao' => (string) $im['status'],
                    'aprovador' => self::uname((int) $im['approver_id']) ?: null,
                    'horas_estimadas' => $im['hours'] !== null ? (float) $im['hours'] : null,
                    'ferramenta' => $im['tool'] ?: null, 'modulo' => $im['module'] ?: null,
                    'previsao_ti' => self::date($im['it_due_date'] ?? null, false),
                    'comentario' => self::text($im['comment'] ?? '', 500) ?: null,
                ], static fn ($v) => $v !== null && $v !== '');
            }
        }
        $module = '';
        if (class_exists(\GlpiPlugin\Ativacentral\TicketCategories::class)) {
            try {
                $module = \GlpiPlugin\Ativacentral\TicketCategories::module($id);
            } catch (\Throwable) {
            }
        }
        // Conversa: respostas, tarefas e solucoes em ordem
        $seeFup = Session::haveRight('followup', \ITILFollowup::SEEPRIVATE);
        $seeTask = Session::haveRight('task', \TicketTask::SEEPRIVATE);
        $items = [];
        foreach ($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id], 'ORDER' => 'date']) as $r) {
            if ((int) $r['is_private'] === 1 && !$seeFup && (int) $r['users_id'] !== self::$me) {
                continue;
            }
            $items[] = [(string) $r['date'], ((int) $r['is_private'] ? 'nota privada' : 'resposta'), (int) $r['users_id'], (string) $r['content']];
        }
        foreach ($DB->request(['FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'date']) as $r) {
            if ((int) $r['is_private'] === 1 && !$seeTask && (int) $r['users_id'] !== self::$me) {
                continue;
            }
            $items[] = [(string) $r['date'], 'tarefa', (int) $r['users_id'], (string) $r['content']];
        }
        foreach ($DB->request(['FROM' => 'glpi_itilsolutions', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id], 'ORDER' => 'date_creation']) as $r) {
            $items[] = [(string) $r['date_creation'], 'solução', (int) $r['users_id'], (string) $r['content']];
        }
        usort($items, static fn ($x, $y) => strcmp($x[0], $y[0]));
        $conv = [];
        foreach (array_slice($items, -25) as [$d, $type, $uid, $content]) {
            $conv[] = ['data' => self::date($d), 'tipo' => $type, 'autor' => self::uname($uid), 'texto' => self::text($content, 1200)];
        }
        $cats = self::categoryNames([(int) $f['itilcategories_id']]);
        return array_filter([
            'numero'       => $isImp && $imp ? 'Melhoria #' . $imp['numero'] : TicketNumbers::label($id),
            'tipo'         => $isImp ? 'melhoria' : ([1 => 'incidente', 2 => 'requisição'][(int) $f['type']] ?? 'chamado'),
            'titulo'       => self::short((string) $f['name'], $cats[(int) $f['itilcategories_id']] ?? '', $module),
            'titulo_completo' => (string) $f['name'],
            'status'       => \Ticket::getStatus((int) $f['status']),
            'prioridade'   => \CommonITILObject::getPriorityName((int) $f['priority']),
            'categoria'    => $cats[(int) $f['itilcategories_id']] ?? null,
            'modulo'       => $module ?: null,
            'solicitante'  => implode(', ', $people[1]) ?: null,
            'responsavel'  => implode(', ', $people[2]) ?: 'sem responsável',
            'visualizadores' => implode(', ', $people[3]) ?: null,
            'grupos'       => $groups ?: null,
            'aberto_em'    => self::date((string) $f['date']),
            'prazo_1a_resposta' => self::date($f['time_to_own'] ?? null),
            'prazo_solucao' => self::date($f['time_to_resolve'] ?? null),
            'solucionado_em' => self::date($f['solvedate'] ?? null),
            'fechado_em'   => self::date($f['closedate'] ?? null),
            'descricao'    => self::text((string) $f['content'], 3000),
            'melhoria'     => $imp,
            'conversa'     => $conv,
            'conversa_aviso' => count($items) > 25 ? 'mostrando as 25 últimas de ' . count($items) : null,
            'url'          => TicketView::url($id),
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    // ------------------------------------------------------------ projetos

    private static function projectScope(): array
    {
        $where = ['p.is_deleted' => 0, 'p.is_template' => 0] + getEntitiesRestrictCriteria('p', '', '', true);
        if (!Session::haveRight('project', \Project::READALL)) {
            $or = [
                ['p.users_id' => self::$me],
                ['p.id' => new QuerySubQuery(['SELECT' => 'projects_id', 'FROM' => 'glpi_projectteams', 'WHERE' => ['itemtype' => 'User', 'items_id' => self::$me]])],
            ];
            $groups = array_map('intval', (array) ($_SESSION['glpigroups'] ?? []));
            if ($groups !== []) {
                $or[] = ['p.groups_id' => $groups];
                $or[] = ['p.id' => new QuerySubQuery(['SELECT' => 'projects_id', 'FROM' => 'glpi_projectteams', 'WHERE' => ['itemtype' => 'Group', 'items_id' => $groups]])];
            }
            if ($GLOBALS['DB']->tableExists('glpi_plugin_ativacentral_projectviewers')) {
                $or[] = ['p.id' => new QuerySubQuery(['SELECT' => 'projects_id', 'FROM' => 'glpi_plugin_ativacentral_projectviewers', 'WHERE' => ['users_id' => self::$me]])];
            }
            $where[] = ['OR' => $or];
        }
        return $where;
    }

    private static function projectUrl(int $id): string
    {
        return Shell::url('/front/project.view.php?id=' . $id);
    }

    public static function projects(array $a): array
    {
        global $DB;
        if (!\Project::canView()) {
            return ['erro' => 'Sem permissão para ver projetos.'];
        }
        $where = self::projectScope();
        $join = ['glpi_projectstates AS ps' => ['ON' => ['ps' => 'id', 'p' => 'projectstates_id']]];
        $now = date('Y-m-d H:i:s');
        $open = ['OR' => [['ps.is_finished' => 0], ['ps.is_finished' => null]]];
        switch (self::pick((string) ($a['situacao'] ?? ''), ['abertos', 'atrasados', 'concluidos', 'todos'], 'abertos')) {
            case 'todos':
                break;
            case 'concluidos':
                $where['ps.is_finished'] = 1;
                break;
            case 'atrasados':
                $where[] = $open;
                $where[] = ['p.plan_end_date' => ['<', $now]];
                break;
            default:
                $where[] = $open;
        }
        $text = trim((string) ($a['texto'] ?? ''));
        if ($text !== '') {
            $where[] = ['OR' => [['p.name' => ['LIKE', '%' . $text . '%']], ['p.code' => ['LIKE', '%' . $text . '%']]]];
        }
        if (trim((string) ($a['gerente'] ?? '')) !== '') {
            $ids = self::userIds((string) $a['gerente']);
            if ($ids === []) {
                return ['total' => 0, 'itens' => [], 'aviso' => 'Ninguém encontrado com esse nome.'];
            }
            $where['p.users_id'] = $ids;
        }
        $base = ['FROM' => 'glpi_projects AS p', 'LEFT JOIN' => $join, 'WHERE' => $where];
        $total = (int) ($DB->request($base + ['COUNT' => 'n'])->current()['n'] ?? 0);
        $rows = iterator_to_array($DB->request($base + [
            'SELECT' => ['p.id', 'p.name', 'p.code', 'p.users_id', 'p.percent_done', 'p.plan_start_date', 'p.plan_end_date', 'p.real_end_date', 'p.date', 'ps.name AS state', 'ps.is_finished'],
            'ORDER'  => 'p.date DESC', 'LIMIT' => self::limit($a),
        ]), false);
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $counts = [];
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['projects_id', 'percent_done'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $ids]]) as $r) {
                $c = &$counts[(int) $r['projects_id']];
                $c[0] = ($c[0] ?? 0) + 1;
                $c[1] = ($c[1] ?? 0) + ((int) $r['percent_done'] >= 100 ? 1 : 0);
                unset($c);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $late = !(int) $r['is_finished'] && !empty($r['plan_end_date']) && $r['plan_end_date'] < $now;
            $out[] = array_filter([
                'id' => $id, 'nome' => (string) $r['name'], 'codigo' => $r['code'] ?: null,
                'status' => $r['state'] ?: 'sem status', 'andamento' => (int) $r['percent_done'] . '%',
                'gerente' => self::uname((int) $r['users_id']) ?: null,
                'inicio_planejado' => self::date($r['plan_start_date'] ?? null, false),
                'fim_planejado' => self::date($r['plan_end_date'] ?? null, false),
                'fim_real' => self::date($r['real_end_date'] ?? null, false),
                'atrasado' => $late ? true : null,
                'tarefas' => isset($counts[$id]) ? $counts[$id][1] . ' de ' . $counts[$id][0] . ' concluídas' : null,
                'url' => self::projectUrl($id),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return ['total' => $total, 'mostrando' => count($out), 'itens' => $out];
    }

    public static function project(array $a): array
    {
        global $DB;
        $id = (int) ($a['id'] ?? 0);
        if ($id <= 0 && trim((string) ($a['nome'] ?? '')) !== '') {
            $where = self::projectScope();
            $where['p.name'] = ['LIKE', '%' . trim((string) $a['nome']) . '%'];
            $found = iterator_to_array($DB->request(['SELECT' => ['p.id', 'p.name'], 'FROM' => 'glpi_projects AS p', 'WHERE' => $where, 'LIMIT' => 10]), false);
            if (count($found) > 1) {
                return ['aviso' => 'Mais de um projeto com esse nome; escolha pelo id.', 'projetos' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'nome' => $r['name']], $found)];
            }
            $id = (int) ($found[0]['id'] ?? 0);
        }
        $p = new \Project();
        if ($id <= 0 || !$p->getFromDB($id) || (int) $p->fields['is_deleted'] === 1) {
            return ['erro' => 'Projeto não encontrado.'];
        }
        if (!$p->canViewItem()) {
            return ['erro' => 'Você não tem permissão para ver este projeto.'];
        }
        $f = $p->fields;
        $states = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'is_finished'], 'FROM' => 'glpi_projectstates']) as $r) {
            $states[(int) $r['id']] = (string) $r['name'];
        }
        $team = [];
        foreach ($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_projectteams', 'WHERE' => ['projects_id' => $id]]) as $r) {
            $team[] = $r['itemtype'] === 'User' ? self::uname((int) $r['items_id']) : (string) \Dropdown::getDropdownName(getTableForItemType((string) $r['itemtype']), (int) $r['items_id']);
        }
        $tasks = iterator_to_array($DB->request(['FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => $id], 'ORDER' => ['projecttasks_id', 'id'], 'LIMIT' => 400]), false);
        $tids = array_map(static fn ($r) => (int) $r['id'], $tasks);
        $names = array_column($tasks, 'name', 'id');
        $tteam = [];
        if ($tids !== []) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => $tids]]) as $r) {
                $tteam[(int) $r['projecttasks_id']][] = $r['itemtype'] === 'User' ? self::uname((int) $r['items_id']) : (string) \Dropdown::getDropdownName(getTableForItemType((string) $r['itemtype']), (int) $r['items_id']);
            }
        }
        $now = date('Y-m-d H:i:s');
        $list = [];
        foreach ($tasks as $t) {
            $tid = (int) $t['id'];
            $done = (int) $t['percent_done'] >= 100;
            $list[] = array_filter([
                'id' => $tid, 'tarefa' => (string) $t['name'],
                'fase' => (int) $t['projecttasks_id'] > 0 ? ($names[(int) $t['projecttasks_id']] ?? null) : null,
                'status' => $states[(int) $t['projectstates_id']] ?? null,
                'andamento' => (int) $t['percent_done'] . '%',
                'prazo' => self::date($t['plan_end_date'] ?? null, false),
                'atrasada' => !$done && !empty($t['plan_end_date']) && $t['plan_end_date'] < $now ? true : null,
                'concluida_em' => self::date($t['real_end_date'] ?? null, false),
                'equipe' => implode(', ', $tteam[$tid] ?? []) ?: null,
                'url' => TaskForm::editUrl($tid),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return array_filter([
            'id' => $id, 'nome' => (string) $f['name'], 'codigo' => $f['code'] ?: null,
            'status' => $states[(int) $f['projectstates_id']] ?? 'sem status',
            'andamento' => (int) $f['percent_done'] . '%',
            'gerente' => self::uname((int) $f['users_id']) ?: null,
            'criado_em' => self::date($f['date'] ?? null, false),
            'inicio_planejado' => self::date($f['plan_start_date'] ?? null, false),
            'fim_planejado' => self::date($f['plan_end_date'] ?? null, false),
            'fim_real' => self::date($f['real_end_date'] ?? null, false),
            'descricao' => self::text((string) ($f['content'] ?? ''), 2500) ?: null,
            'equipe' => $team ?: null,
            'tarefas' => $list,
            'url' => self::projectUrl($id),
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    public static function tasks(array $a): array
    {
        global $DB;
        if (!\Project::canView() && !\ProjectTask::canView()) {
            return ['erro' => 'Sem permissão para ver tarefas de projeto.'];
        }
        $person = trim((string) ($a['pessoa'] ?? 'eu')) ?: 'eu';
        $all = in_array(Memory::norm($person), ['todos', 'todas', 'equipe', 'todo mundo', 'geral'], true);
        $where = self::projectScope();
        if (!$all) {
            $ids = self::userIds($person);
            if ($ids === []) {
                return ['total' => 0, 'itens' => [], 'aviso' => 'Ninguém encontrado com esse nome.'];
            }
            $where[] = ['pt.id' => new QuerySubQuery(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'items_id' => $ids]])];
        }
        $now = date('Y-m-d H:i:s');
        switch (self::pick((string) ($a['situacao'] ?? ''), ['abertas', 'atrasadas', 'concluidas', 'todas'], 'abertas')) {
            case 'todas':
                break;
            case 'concluidas':
                $where['pt.percent_done'] = ['>=', 100];
                break;
            case 'atrasadas':
                $where['pt.percent_done'] = ['<', 100];
                $where[] = ['pt.plan_end_date' => ['<', $now]];
                break;
            default:
                $where['pt.percent_done'] = ['<', 100];
        }
        $text = trim((string) ($a['texto'] ?? ''));
        if ($text !== '') {
            $where[] = ['OR' => [['pt.name' => ['LIKE', '%' . $text . '%']], ['p.name' => ['LIKE', '%' . $text . '%']]]];
        }
        $base = ['FROM' => 'glpi_projecttasks AS pt', 'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['p' => 'id', 'pt' => 'projects_id']]], 'WHERE' => $where];
        $total = (int) ($DB->request($base + ['COUNT' => 'n'])->current()['n'] ?? 0);
        $out = [];
        $rows = iterator_to_array($DB->request($base + ['SELECT' => ['pt.id', 'pt.name', 'pt.percent_done', 'pt.plan_end_date', 'pt.real_end_date', 'p.id AS pid', 'p.name AS project'], 'ORDER' => 'pt.plan_end_date', 'LIMIT' => self::limit($a)]), false);
        $team = [];
        if ($rows !== []) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'projecttasks_id' => array_column($rows, 'id')]]) as $m) {
                $team[(int) $m['projecttasks_id']][] = self::personName((int) $m['items_id']);
            }
        }
        foreach ($rows as $t) {
            $done = (int) $t['percent_done'] >= 100;
            $out[] = array_filter([
                'id' => (int) $t['id'], 'tarefa' => (string) $t['name'], 'projeto' => (string) $t['project'],
                'equipe' => implode(', ', $team[(int) $t['id']] ?? []) ?: null,
                'andamento' => (int) $t['percent_done'] . '%',
                'prazo' => self::date($t['plan_end_date'] ?? null, false),
                'atrasada' => !$done && !empty($t['plan_end_date']) && $t['plan_end_date'] < $now ? true : null,
                'concluida_em' => self::date($t['real_end_date'] ?? null, false),
                'url' => TaskForm::editUrl((int) $t['id']),
                'url_projeto' => self::projectUrl((int) $t['pid']),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return ['total' => $total, 'mostrando' => count($out), 'itens' => $out];
    }

    // ------------------------------------------------------------ pessoas e ativos

    public static function people(array $a): array
    {
        global $DB;
        if (!Session::haveRight('user', READ)) {
            return ['erro' => 'Sem permissão para ver usuários.'];
        }
        $text = trim((string) ($a['texto'] ?? ''));
        $where = ['u.is_deleted' => 0];
        if (empty($a['incluir_inativos'])) {
            $where['u.is_active'] = 1;
        }
        $where[] = ['u.id' => new QuerySubQuery(['SELECT' => 'users_id', 'FROM' => 'glpi_profiles_users', 'WHERE' => getEntitiesRestrictCriteria('glpi_profiles_users', '', '', true)])];
        foreach (preg_split('/\s+/', $text) ?: [] as $w) {
            if ($w === '') {
                continue;
            }
            $like = ['LIKE', '%' . $w . '%'];
            $where[] = ['OR' => [['u.realname' => $like], ['u.firstname' => $like], ['u.name' => $like],
                ['u.id' => new QuerySubQuery(['SELECT' => 'users_id', 'FROM' => 'glpi_useremails', 'WHERE' => ['email' => $like]])]]];
        }
        $rows = iterator_to_array($DB->request(['SELECT' => ['u.*'], 'FROM' => 'glpi_users AS u', 'WHERE' => $where, 'ORDER' => ['u.realname', 'u.firstname'], 'LIMIT' => self::limit($a, 20)]), false);
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $mails = $groups = [];
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['users_id', 'email'], 'FROM' => 'glpi_useremails', 'WHERE' => ['users_id' => $ids], 'ORDER' => 'is_default DESC']) as $r) {
                $mails[(int) $r['users_id']] ??= (string) $r['email'];
            }
            foreach ($DB->request(['SELECT' => ['gu.users_id', 'g.completename'], 'FROM' => 'glpi_groups_users AS gu', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['g' => 'id', 'gu' => 'groups_id']]], 'WHERE' => ['gu.users_id' => $ids]]) as $r) {
                $groups[(int) $r['users_id']][] = (string) $r['completename'];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $out[] = array_filter([
                'nome' => self::uname($id), 'login' => (string) $r['name'],
                'cargo' => (int) $r['usertitles_id'] > 0 ? \Dropdown::getDropdownName('glpi_usertitles', (int) $r['usertitles_id']) : null,
                'email' => $mails[$id] ?? null,
                'telefone' => $r['phone'] ?: null, 'telefone2' => $r['phone2'] ?: null, 'celular' => $r['mobile'] ?: null,
                'setor' => isset($groups[$id]) ? implode(', ', $groups[$id]) : null,
                'local' => (int) $r['locations_id'] > 0 ? \Dropdown::getDropdownName('glpi_locations', (int) $r['locations_id']) : null,
                'ativo' => (int) $r['is_active'] === 1 ? null : false,
                'ultimo_acesso' => self::date($r['last_login'] ?? null),
                'url' => Shell::url('/front/user.view.php?id=' . $id),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return ['mostrando' => count($out), 'itens' => $out];
    }

    public static function computers(array $a): array
    {
        global $DB;
        if (!\Computer::canView()) {
            return ['erro' => 'Sem permissão para ver computadores.'];
        }
        $where = ['c.is_deleted' => 0, 'c.is_template' => 0] + getEntitiesRestrictCriteria('c', '', '', true);
        foreach (preg_split('/\s+/', trim((string) ($a['texto'] ?? ''))) ?: [] as $w) {
            if ($w === '') {
                continue;
            }
            $like = ['LIKE', '%' . $w . '%'];
            $where[] = ['OR' => [['c.name' => $like], ['c.serial' => $like], ['c.otherserial' => $like], ['c.contact' => $like],
                ['c.users_id' => new QuerySubQuery(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['OR' => [['realname' => $like], ['firstname' => $like], ['name' => $like]]]])]]];
        }
        if (trim((string) ($a['local'] ?? '')) !== '') {
            $where[] = ['c.locations_id' => new QuerySubQuery(['SELECT' => 'id', 'FROM' => 'glpi_locations', 'WHERE' => ['completename' => ['LIKE', '%' . trim((string) $a['local']) . '%']]])];
        }
        $base = ['FROM' => 'glpi_computers AS c', 'WHERE' => $where];
        $total = (int) ($DB->request($base + ['COUNT' => 'n'])->current()['n'] ?? 0);
        $rows = iterator_to_array($DB->request($base + ['SELECT' => ['c.*'], 'ORDER' => 'c.name', 'LIMIT' => self::limit($a, 20)]), false);
        $os = [];
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['items_id', 'operatingsystems_id', 'operatingsystemversions_id'], 'FROM' => 'glpi_items_operatingsystems', 'WHERE' => ['itemtype' => 'Computer', 'items_id' => $ids]]) as $r) {
                $os[(int) $r['items_id']] = trim(\Dropdown::getDropdownName('glpi_operatingsystems', (int) $r['operatingsystems_id']) . ' ' . ((int) $r['operatingsystemversions_id'] > 0 ? \Dropdown::getDropdownName('glpi_operatingsystemversions', (int) $r['operatingsystemversions_id']) : ''));
            }
        }
        $dd = static fn (string $table, $v) => (int) $v > 0 ? \Dropdown::getDropdownName($table, (int) $v) : null;
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $out[] = array_filter([
                'nome' => (string) $r['name'], 'usuario' => self::uname((int) $r['users_id']) ?: null,
                'conta_windows' => $r['contact'] ?: null,
                'local' => $dd('glpi_locations', $r['locations_id']),
                'tipo' => $dd('glpi_computertypes', $r['computertypes_id']),
                'fabricante' => $dd('glpi_manufacturers', $r['manufacturers_id']),
                'modelo' => $dd('glpi_computermodels', $r['computermodels_id']),
                'serie' => $r['serial'] ?: null, 'patrimonio' => $r['otherserial'] ?: null,
                'sistema' => ($os[$id] ?? '') ?: null,
                'situacao' => $dd('glpi_states', $r['states_id']),
                'ultimo_inventario' => self::date($r['last_inventory_update'] ?? null),
                'url' => Shell::url('/front/computer.view.php?id=' . $id),
            ], static fn ($v) => $v !== null && $v !== '');
        }
        return ['total' => $total, 'mostrando' => count($out), 'itens' => $out];
    }

    public static function knowledge(array $a): array
    {
        global $DB;
        $words = array_values(array_filter(explode(' ', Memory::norm((string) ($a['texto'] ?? ''))), static fn ($w) => mb_strlen($w) >= 3));
        if ($words === []) {
            return ['erro' => 'Diga o assunto.'];
        }
        $criteria = \KnowbaseItem::getVisibilityCriteria();
        $criteria['SELECT'] = ['glpi_knowbaseitems.id', 'glpi_knowbaseitems.name', 'glpi_knowbaseitems.answer', 'glpi_knowbaseitems.is_faq', 'glpi_knowbaseitems.date_mod'];
        $criteria['DISTINCT'] = true;
        $criteria['FROM'] = 'glpi_knowbaseitems';
        $or = [];
        foreach ($words as $w) {
            $or[] = ['glpi_knowbaseitems.name' => ['LIKE', '%' . $w . '%']];
            $or[] = ['glpi_knowbaseitems.answer' => ['LIKE', '%' . $w . '%']];
        }
        $criteria['WHERE'] = array_merge((array) ($criteria['WHERE'] ?? []), [['OR' => $or]]);
        $criteria['LIMIT'] = 200;
        $scored = [];
        foreach ($DB->request($criteria) as $r) {
            $name = Memory::norm((string) $r['name']);
            $body = Memory::norm(self::text((string) $r['answer'], 20000));
            $score = 0;
            foreach ($words as $w) {
                $score += (str_contains($name, $w) ? 3 : 0) + (str_contains($body, $w) ? 1 : 0);
            }
            $scored[] = [$score, $r];
        }
        usort($scored, static fn ($x, $y) => $y[0] <=> $x[0]);
        $out = [];
        foreach (array_slice($scored, 0, 6) as [, $r]) {
            $out[] = ['id' => (int) $r['id'], 'titulo' => (string) $r['name'], 'faq' => (bool) $r['is_faq'], 'atualizado' => self::date($r['date_mod'] ?? null, false),
                'texto' => self::text((string) $r['answer'], 2500), 'url' => Shell::url('/front/knowledge.view.php?id=' . (int) $r['id'])];
        }
        return ['encontrados' => count($scored), 'artigos' => $out];
    }

    public static function summary(array $a): string
    {
        if (!class_exists(\GlpiPlugin\Ativacentral\Janet::class)) {
            return 'Resumo indisponível.';
        }
        $html = \GlpiPlugin\Ativacentral\Janet::summary(self::$me);
        // Links viram Markdown antes de tirar o HTML
        $html = (string) preg_replace_callback('/<a\s+href="([^"]+)"[^>]*>(.*?)<\/a>/is', static fn ($m) => '[' . strip_tags($m[2]) . '](' . html_entity_decode($m[1]) . ')', $html);
        $html = (string) preg_replace('/<li>/i', "\n- ", $html);
        $html = (string) preg_replace('/<small>/i', ' — ', $html);
        return self::text($html, 8000);
    }

    /**
     * O dia de hoje de quem pergunta (resumo do fim do dia).
     *
     * @return array<string, mixed>
     */
    public static function myDay(array $a): array
    {
        global $DB;
        $me = self::$me;
        $today = date('Y-m-d 00:00:00');
        $tomorrow = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $after = date('Y-m-d 00:00:00', strtotime('+2 days'));
        $hasImp = self::kindsReady() && $DB->tableExists(Improvements::TABLE);
        $join = $hasImp ? ['LEFT JOIN' => [Improvements::TABLE . ' AS im' => ['ON' => ['im' => 'tickets_id', 't' => 'id']]]] : [];
        $select = ['t.id', 't.name', 't.status', 't.priority', 't.date', 't.solvedate', 't.closedate', 't.time_to_resolve', 't.itilcategories_id', 't.date_mod'];
        if ($hasImp) {
            $select = array_merge($select, ['im.number AS imp_number', 'im.status AS imp_status', 'im.it_due_date', 'im.hours']);
        }
        $mine = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $me, 'type' => 2]])];
        $only = static function (array $kind, array $extra, string $order, int $limit) use ($DB, $select, $join, $mine): array {
            $where = self::ticketScope();
            $where[] = $mine;
            if ($kind !== []) {
                $where[] = $kind;
            }
            foreach ($extra as $k => $v) {
                if (is_int($k)) {
                    $where[] = $v;
                } else {
                    $where[$k] = $v;
                }
            }
            $base = ['FROM' => 'glpi_tickets AS t', 'WHERE' => $where] + $join;
            $total = (int) ($DB->request($base + ['COUNT' => 'n'])->current()['n'] ?? 0);
            $rows = iterator_to_array($DB->request($base + ['SELECT' => $select, 'ORDER' => $order, 'LIMIT' => $limit]), false);
            return ['total' => $total, 'itens' => self::ticketRows($rows)];
        };
        // Chamados e melhorias separados em cada parte
        $query = static function (array $extra, string $order, int $limit) use ($only, $hasImp): array {
            if (!$hasImp) {
                return ['chamados' => $only([], $extra, $order, $limit)];
            }
            $imps = new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']]);
            return ['chamados' => $only(['NOT' => ['t.id' => $imps]], $extra, $order, $limit), 'melhorias' => $only(['t.id' => $imps], $extra, $order, $limit)];
        };
        $solved = $query([['t.solvedate' => ['>=', $today]]], 't.solvedate DESC', 30);
        // Respostas publicas ou notas que a pessoa escreveu hoje
        $replied = [];
        foreach ($DB->request(['SELECT' => ['items_id'], 'DISTINCT' => true, 'FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'users_id' => $me, 'date' => ['>=', $today]]]) as $r) {
            $replied[] = (int) $r['items_id'];
        }
        $answered = $replied === [] ? ['chamados' => ['total' => 0, 'itens' => []], 'melhorias' => ['total' => 0, 'itens' => []]] : $query([['t.id' => $replied]], 't.date_mod DESC', 30);
        // Abertos com a pessoa que nao mexeram hoje (nem resposta dela nem alteracao)
        $stale = $query(array_filter([['t.status' => self::OPEN], ['t.date_mod' => ['<', $today]], $replied ? ['NOT' => ['t.id' => $replied]] : null]), 't.date_mod ASC', 15);
        $dueTomorrow = $query([['t.status' => self::OPEN], ['OR' => array_filter([
            ['AND' => [['t.time_to_resolve' => ['>=', $tomorrow]], ['t.time_to_resolve' => ['<', $after]]]],
            $hasImp ? ['im.it_due_date' => date('Y-m-d', strtotime('+1 day'))] : null,
        ])]], 't.time_to_resolve', 20);
        // Tarefas de projeto da pessoa: concluidas hoje e que vencem amanha
        $taskWhere = ['pt.is_deleted' => 0, 'p.is_deleted' => 0, 'pt.id' => new QuerySubQuery(['SELECT' => 'projecttasks_id', 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['itemtype' => 'User', 'items_id' => $me]])];
        $tasks = static function (array $extra) use ($DB, $taskWhere): array {
            $out = [];
            foreach ($DB->request(['SELECT' => ['pt.id', 'pt.name', 'pt.plan_end_date', 'p.name AS project'], 'FROM' => 'glpi_projecttasks AS pt',
                'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['p' => 'id', 'pt' => 'projects_id']]], 'WHERE' => $taskWhere + $extra, 'LIMIT' => 20]) as $t) {
                $out[] = ['tarefa' => (string) $t['name'], 'projeto' => (string) $t['project'], 'prazo' => self::date($t['plan_end_date'] ?? null, false), 'url' => TaskForm::editUrl((int) $t['id'])];
            }
            return $out;
        };
        $done = $tasks([['OR' => [['pt.real_end_date' => ['>=', $today]], ['AND' => [['pt.percent_done' => ['>=', 100]], ['pt.date_mod' => ['>=', $today]]]]]]]);
        $tasksTomorrow = $tasks([['pt.percent_done' => ['<', 100]], ['pt.plan_end_date' => ['>=', $tomorrow]], ['pt.plan_end_date' => ['<', $after]]]);
        return [
            'hoje' => date('d/m/Y'),
            'resolvidos_hoje' => $solved,
            'respondidos_hoje' => $answered,
            'parados_comigo' => $stale + ['explicacao' => 'em aberto com você e sem nenhuma alteração nem resposta sua hoje (os mais antigos primeiro)'],
            'vencem_amanha' => $dueTomorrow,
            'tarefas_concluidas_hoje' => $done,
            'tarefas_vencem_amanha' => $tasksTomorrow,
        ];
    }

    // ------------------------------------------------------------ memoria

    public static function memorySearch(array $a): array
    {
        return ['memorias' => Memory::search(self::$me, (string) ($a['texto'] ?? ''))];
    }

    public static function memorySave(array $a): array
    {
        $general = ($a['escopo'] ?? 'pessoal') === 'geral';
        $r = Memory::save(self::$me, (string) ($a['texto'] ?? ''), (string) ($a['tipo'] ?? ($general ? 'conhecimento' : 'pessoal')), $general);
        return ['ok' => true, 'id' => $r['id'], 'situacao' => $r['novo'] ? 'guardada' : 'já sabia, atualizada'];
    }

    public static function memoryForget(array $a): array
    {
        $ok = Memory::forget(self::$me, (int) ($a['id'] ?? 0), JanetConfig::canManage());
        return ['ok' => $ok] + ($ok ? [] : ['erro' => 'Memória não encontrada ou de outra pessoa.']);
    }

    // ------------------------------------------------------------ banco (administradores)

    /** Tabelas e colunas que nunca saem (senhas, tokens, segredos, cofre). */
    private const BLOCK_TABLES = '/(vault|perfphoto|perfdays|perfskips|perfparams|firstrepl|secret|credential|oauth|apiclient|crypt|token|glpi_configs|_configs?\b|authldap|authmail|janetia_jobs|information_schema|performance_schema|mysql\.|sys\.)/i';

    private const BLOCK_COLUMNS = '/(password|passwd|token|secret|cookie|hash|crypt|private_key|_key$|apikey|api_key|credential)/i';

    public static function sql(array $a): array
    {
        global $DB;
        $sql = trim((string) ($a['sql'] ?? ''));
        $sql = rtrim($sql, "; \n\t");
        $low = strtolower((string) preg_replace('/\s+/', ' ', $sql));
        if (!preg_match('/^(select|with)\b/', $low)) {
            return ['erro' => 'Só consultas SELECT (ou WITH ... SELECT).'];
        }
        if (str_contains($sql, ';') || preg_match('/\b(insert|update|delete|replace|drop|alter|create|truncate|grant|revoke|rename|lock|unlock|call|handler|load_file|outfile|dumpfile|sleep|benchmark|get_lock|set\s+@)\b/', $low)) {
            return ['erro' => 'Consulta recusada: só leitura, uma instrução por vez.'];
        }
        if (preg_match(self::BLOCK_TABLES, $low)) {
            return ['erro' => 'Consulta recusada: essa tabela guarda dados confidenciais.'];
        }
        $rows = [];
        $cut = false;
        try {
            // Limite de 15 s: MySQL (max_execution_time) ou MariaDB (max_statement_time)
            foreach (['SET SESSION MAX_EXECUTION_TIME=15000', 'SET SESSION max_statement_time=15'] as $limit) {
                try {
                    $DB->doQuery($limit);
                    break;
                } catch (\Throwable) {
                }
            }
            $DB->doQuery('START TRANSACTION READ ONLY');
            $res = $DB->doQuery($sql);
            while ($res && ($r = $res->fetch_assoc())) {
                if (count($rows) >= 200) {
                    $cut = true;
                    break;
                }
                foreach (array_keys($r) as $k) {
                    if (preg_match(self::BLOCK_COLUMNS, (string) $k)) {
                        unset($r[$k]);
                    } elseif (is_string($r[$k]) && mb_strlen($r[$k]) > 1500) {
                        $r[$k] = mb_substr($r[$k], 0, 1500) . '…';
                    }
                }
                $rows[] = $r;
            }
        } catch (\Throwable $e) {
            return ['erro' => 'Erro no SQL: ' . $e->getMessage()];
        } finally {
            try {
                $DB->doQuery('ROLLBACK');
            } catch (\Throwable) {
            }
        }
        return ['linhas' => count($rows), 'cortado_em_200' => $cut, 'dados' => $rows];
    }

    public static function schema(array $a): array
    {
        global $DB;
        $table = trim((string) ($a['tabela'] ?? ''));
        if ($table !== '') {
            if (!preg_match('/^glpi_[a-z0-9_]+$/', $table) || preg_match(self::BLOCK_TABLES, $table) || !$DB->tableExists($table)) {
                return ['erro' => 'Tabela inválida ou bloqueada.'];
            }
            $cols = [];
            foreach ($DB->request(['SELECT' => ['COLUMN_NAME', 'COLUMN_TYPE'], 'FROM' => 'information_schema.columns', 'WHERE' => ['TABLE_SCHEMA' => $DB->dbdefault, 'TABLE_NAME' => $table], 'ORDER' => 'ORDINAL_POSITION']) as $c) {
                if (!preg_match(self::BLOCK_COLUMNS, (string) $c['COLUMN_NAME'])) {
                    $cols[] = $c['COLUMN_NAME'] . ' ' . $c['COLUMN_TYPE'];
                }
            }
            return ['tabela' => $table, 'colunas' => $cols];
        }
        $filter = trim((string) ($a['filtro'] ?? ''));
        $out = [];
        foreach ($DB->request(['SELECT' => ['TABLE_NAME', 'TABLE_ROWS'], 'FROM' => 'information_schema.tables', 'WHERE' => ['TABLE_SCHEMA' => $DB->dbdefault] + ($filter !== '' ? ['TABLE_NAME' => ['LIKE', '%' . $filter . '%']] : []), 'ORDER' => 'TABLE_NAME']) as $t) {
            if (!preg_match(self::BLOCK_TABLES, (string) $t['TABLE_NAME'])) {
                $out[] = $t['TABLE_NAME'] . ' (~' . (int) $t['TABLE_ROWS'] . ' linhas)';
            }
        }
        return ['tabelas' => array_slice($out, 0, 400), 'total' => count($out)];
    }
}
