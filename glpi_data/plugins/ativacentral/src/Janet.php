<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Session;

/**
 * Janet (teste, pode ser removida): chat do T.I. que aprende sem IA.
 * - Entende so o que foi ensinado: perguntas guardadas em .md (JanetMemory)
 *   com uma "receita" (fonte, filtro, valor, situacao, resultado).
 * - Nao entendeu = pede para ensinar; a explicacao e lida por palavras
 *   conhecidas (projetos/chamados/melhorias/computadores, solicitante,
 *   responsavel, categoria..., abertos/atrasados, numero/listar), ela mostra o
 *   que entendeu com o resultado e so grava depois do "sim".
 * - Coisas pessoais ("me chame de", "meu ramal e", "lembre que") vao para a
 *   pasta do atendente; "aprenda que X e Y" vale para todos.
 * So le o GLPI (nunca altera chamados/projetos), dentro das entidades da pessoa.
 * Para remover: este arquivo, JanetMemory.php, front/janet.php,
 * templates/janet.html.twig e a linha do menu em Nav.php.
 */
final class Janet
{
    private const SESSION = 'ac_janet';

    public const SOURCES = [
        'projetos'     => ['label' => 'Projetos', 'words' => ['projeto', 'projetos']],
        'chamados'     => ['label' => 'Chamados', 'words' => ['chamado', 'chamados', 'ticket', 'tickets']],
        'melhorias'    => ['label' => 'Melhorias', 'words' => ['melhoria', 'melhorias']],
        'computadores' => ['label' => 'Computadores', 'words' => ['computador', 'computadores', 'maquina', 'maquinas', 'notebook', 'notebooks', 'desktop', 'desktops', 'pc', 'pcs']],
        // Plugins (so aparecem se o plugin estiver ativo, sourceReady)
        'ramais'       => ['label' => 'Ramais', 'words' => ['ramal', 'ramais'], 'plugin' => 'Ativa Ramal'],
        'impressoras'  => ['label' => 'Impressoras', 'words' => ['impressora', 'impressoras', 'print'], 'plugin' => 'Ativa Print'],
        'celulares'    => ['label' => 'Celulares', 'words' => ['celular', 'celulares', 'smartphone', 'smartphones', 'telefonia']],
        'certificados' => ['label' => 'Certificados', 'words' => ['certificado', 'certificados']],
        'contratos'    => ['label' => 'Contratos', 'words' => ['contrato', 'contratos']],
        'fornecedores' => ['label' => 'Fornecedores', 'words' => ['fornecedor', 'fornecedores', 'parceiro', 'parceiros']],
        // Por ultimo: "usuario" tambem e filtro de outras fontes (sourceOf da preferencia as outras)
        'usuarios'     => ['label' => 'Usuários', 'words' => ['usuario', 'usuarios', 'pessoas', 'colaborador', 'colaboradores', 'funcionario', 'funcionarios', 'email', 'emails', 'mail']],
    ];

    /** Filtros de cada fonte: chave => [rotulo, tipo, palavras] */
    public const FIELDS = [
        'projetos' => [
            'solicitante' => ['Solicitante', 'pessoa', ['solicitante', 'solicitantes', 'requerente']],
            'gerente'     => ['Gerente', 'pessoa', ['gerente', 'responsavel', 'dono']],
        ],
        'chamados' => [
            'solicitante' => ['Solicitante', 'pessoa', ['solicitante', 'solicitantes', 'requerente']],
            'responsavel' => ['Responsável', 'pessoa', ['responsavel', 'atendente', 'tecnico']],
            'categoria'   => ['Categoria', 'texto', ['categoria', 'subcategoria']],
            'modulo'      => ['Módulo', 'texto', ['modulo']],
        ],
        'melhorias' => [
            'solicitante' => ['Solicitante', 'pessoa', ['solicitante', 'solicitantes', 'requerente']],
            'responsavel' => ['Responsável', 'pessoa', ['responsavel', 'atendente', 'tecnico']],
            'ferramenta'  => ['Ferramenta', 'texto', ['ferramenta', 'sistema']],
            'modulo'      => ['Módulo', 'texto', ['modulo']],
        ],
        'computadores' => [
            'usuario' => ['Usuário', 'pessoa', ['usuario', 'pessoa', 'dono']],
            'local'   => ['Local', 'texto', ['local', 'filial', 'cidade']],
        ],
        'ramais' => [
            'pessoa' => ['Pessoa', 'pessoa', ['usuario', 'pessoa', 'nome', 'colaborador', 'funcionario']],
            'numero' => ['Número', 'numero', ['numero']],
            'filial' => ['Filial', 'texto', ['filial', 'cidade', 'unidade']],
            'setor'  => ['Setor', 'texto', ['setor', 'departamento', 'area']],
        ],
        'impressoras' => [
            'setor'  => ['Setor', 'texto', ['setor', 'departamento', 'area']],
            'filial' => ['Filial', 'texto', ['filial', 'cidade', 'unidade', 'local']],
            'modelo' => ['Modelo', 'texto', ['modelo', 'marca']],
        ],
        'celulares' => [
            'usuario' => ['Usuário', 'pessoa', ['usuario', 'pessoa', 'dono']],
            'local'   => ['Local', 'texto', ['local', 'filial', 'cidade']],
        ],
        'certificados' => [
            'usuario' => ['Usuário', 'pessoa', ['usuario', 'pessoa', 'instalado']],
            'nome'    => ['Nome', 'texto', ['nome', 'empresa']],
        ],
        'contratos' => [
            'fornecedor' => ['Fornecedor', 'texto', ['fornecedor', 'empresa']],
            'tipo'       => ['Tipo', 'texto', ['tipo']],
            'nome'       => ['Nome', 'texto', ['nome']],
        ],
        'fornecedores' => [
            'nome'   => ['Nome', 'texto', ['nome']],
            'tipo'   => ['Tipo', 'texto', ['tipo']],
            'cidade' => ['Cidade', 'texto', ['cidade', 'local']],
        ],
        'usuarios' => [
            'pessoa' => ['Pessoa', 'pessoa', ['nome', 'pessoa']],
            'setor'  => ['Setor', 'texto', ['setor', 'departamento', 'area', 'grupo', 'equipe']],
            'local'  => ['Local', 'texto', ['local', 'filial', 'cidade', 'unidade']],
            'cargo'  => ['Cargo', 'texto', ['cargo', 'funcao', 'titulo']],
        ],
    ];

    private const STATUS = [
        'aberto'   => ['label' => 'em aberto', 'words' => ['aberto', 'abertos', 'aberta', 'abertas', 'pendente', 'pendentes', 'andamento', 'ativo', 'ativos', 'vigente', 'vigentes', 'valido', 'validos']],
        'fechado'  => ['label' => 'encerrados', 'words' => ['fechado', 'fechados', 'concluido', 'concluidos', 'concluida', 'concluidas', 'encerrado', 'encerrados', 'finalizado', 'finalizados', 'entregue', 'entregues']],
        'atrasado' => ['label' => 'atrasados', 'words' => ['atrasado', 'atrasados', 'atrasada', 'atrasadas', 'vencido', 'vencidos', 'vencida', 'vencidas']],
        'online'   => ['label' => 'online', 'words' => ['online', 'ligado', 'ligados', 'ligada', 'ligadas', 'conectado', 'conectados']],
        'vencendo' => ['label' => 'vencendo', 'words' => ['vencendo', 'vencem', 'vence', 'expirando', 'expira', 'expiram']],
        'sla'      => ['label' => 'com SLA estourado', 'words' => ['estourado', 'estourados', 'estourada', 'estouradas', 'estourou', 'estouraram', 'sla']],
        'offline'  => ['label' => 'offline', 'words' => ['offline', 'desligado', 'desligados', 'desligada', 'desligadas', 'desconectado', 'desconectados']],
    ];
    /** Situacoes que valem em cada fonte (e o nome mostrado nela) */
    private const STATUS_BY_SOURCE = [
        'projetos'     => ['aberto' => 'em aberto', 'fechado' => 'encerrados', 'atrasado' => 'atrasados'],
        'chamados'     => ['aberto' => 'em aberto', 'fechado' => 'encerrados', 'atrasado' => 'atrasados', 'sla' => 'com SLA estourado'],
        'melhorias'    => ['aberto' => 'em aberto', 'fechado' => 'encerradas', 'atrasado' => 'atrasadas'],
        'certificados' => ['aberto' => 'vigentes', 'vencendo' => 'vencendo em 30 dias', 'atrasado' => 'vencidos'],
        'contratos'    => ['aberto' => 'vigentes', 'vencendo' => 'vencendo em 30 dias', 'atrasado' => 'vencidos', 'fechado' => 'encerrados'],
        'ramais'       => ['online' => 'online', 'offline' => 'offline'],
        'impressoras'  => ['online' => 'online', 'offline' => 'offline'],
    ];
    /** Primeira palavra de pergunta (pergunta nova cancela o ensino pendente) */
    private const ASK_FIRST = ['quantos', 'quantas', 'qual', 'quais', 'quem', 'onde', 'como', 'quando', 'existe', 'existem', 'cade', 'tem', 'ha'];
    /** Verbos de explicacao ("va nos projetos", "filtre por", "busque") */
    private const TEACH_WORDS = ['va', 'vai', 'ir', 'entre', 'entra', 'abra', 'abre', 'filtre', 'filtra', 'filtrar', 'filtrando', 'busque', 'busca', 'buscar', 'procure', 'procura', 'procurar', 'pesquise', 'pesquisa', 'pesquisar', 'conte', 'contar', 'liste', 'listar', 'veja', 'olhe', 'olha', 'pegue', 'pega', 'use', 'usa', 'traga', 'traz'];
    private const COUNT_WORDS = ['numero', 'quantos', 'quantas', 'quantidade', 'contar', 'conta', 'total', 'contagem'];
    /** Media da nota da entrega (chamados e melhorias) */
    private const AVG_WORDS = ['media', 'medias', 'nota', 'notas', 'avaliacao', 'avaliacoes', 'satisfacao', 'estrela', 'estrelas'];
    private const RATING_TABLE = 'glpi_plugin_ativacentral_ticketratings';
    private const LIST_WORDS = ['listar', 'lista', 'liste', 'mostrar', 'mostre', 'mostra', 'quais', 'nomes', 'relacao'];
    /** Palavras ignoradas ao comparar perguntas (artigos, preposicoes) */
    private const ARTICLES = ['o', 'a', 'os', 'as', 'do', 'da', 'dos', 'das', 'de', 'um', 'uma', 'e', 'janet', 'por', 'favor', 'pfv'];
    /** Onde termina o nome/valor depois do filtro ("solicitante Carlos abriu") */
    private const VALUE_END = ['abriu', 'abriram', 'abre', 'tem', 'tinha', 'teve', 'possui', 'pediu', 'pediram', 'esta', 'estao', 'que', 'com', 'no', 'na', 'nos', 'nas', 'em', 'ja', 'ainda', 'hoje', 'ate', 'agora', 'aberto', 'abertos', 'abertas', 'atrasados', 'atrasadas'];
    private const ME_WORDS = ['eu', 'meu', 'meus', 'minha', 'minhas', 'mim', 'comigo'];
    private const YES = ['sim', 's', 'isso', 'certo', 'correto', 'pode', 'ok', 'exato', 'isso mesmo', 'pode sim', 'sim pode', 'perfeito', 'confirmo', 'pode guardar'];
    /** Mesma palavra escrita de outro jeito (comparacao das perguntas) */
    private const SYN = ['quantas' => 'quantos', 'quais' => 'qual', 'minha' => 'meu', 'meus' => 'meu', 'minhas' => 'meu', 'sao' => 'e', 'eh' => 'e',
        'mostra' => 'mostre', 'liste' => 'mostre', 'lista' => 'mostre', 'fale' => 'diga', 'fala' => 'diga', 'informe' => 'diga', 'informa' => 'diga'];
    /** Palavras de pedido ignoradas na forma solta */
    private const FILLERS = ['me', 'diga', 'dizer', 'voce', 'sabe', 'saberia', 'qual', 'que', 'oque', 'ai', 'la', 'entao', 'mostre', 'agora', 'tem', 'temos', 'existe', 'existem', 'ha', 'possui'];
    /** Assuntos com outros nomes */
    private const TOPIC_SYN = [
        ['apelido', 'nome'],
        ['ramal', 'extensao', 'numero do ramal'],
        ['email', 'e mail', 'endereco de email'],
        ['celular', 'whatsapp', 'zap', 'telefone celular', 'numero do celular'],
        ['telefone', 'fone', 'numero de telefone'],
        ['aniversario', 'data de nascimento', 'nascimento'],
        ['cargo', 'funcao'],
        ['setor', 'departamento', 'area'],
    ];
    private const MONTHS = ['janeiro' => 1, 'fevereiro' => 2, 'marco' => 3, 'abril' => 4, 'maio' => 5, 'junho' => 6, 'julho' => 7, 'agosto' => 8, 'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12];
    /** Palavras de continuacao ("e o Carlos?", "e as atrasadas?") que nao sao valor */
    private const FOLLOW_SKIP = ['e', 'agora', 'tambem', 'entao', 'so', 'somente', 'apenas', 'mas', 'pra', 'para', 'com', 'como', 'sem', 'todos', 'todas', 'qualquer',
        'fez', 'fizeram', 'atende', 'atendeu', 'atenderam', 'quanto', 'periodo', 'sempre', 'desde', 'mes', 'semana', 'ano', 'dia', 'dias', 'isso', 'esse', 'essa', 'mesmo', 'mesma'];
    /** Verbos de quem pediu ("quem mais abriu chamados" = solicitante) */
    private const ASKER_VERBS = ['abriu', 'abriram', 'abre', 'abrem', 'abrir', 'pediu', 'pediram', 'pede', 'pedem', 'solicitou', 'solicitaram', 'solicita', 'pedido', 'pedidos'];
    private const RANK_WORDS = ['ranking', 'top', 'mais', 'menos', 'melhor', 'melhores', 'pior', 'piores', 'maior', 'menor', 'primeiros', 'lideres'];
    /** Verbos de quem atende ("quem mais resolveu chamados" = responsavel) */
    private const DOER_VERBS = ['fez', 'fizeram', 'faz', 'atendeu', 'atenderam', 'atende', 'resolveu', 'resolveram', 'resolve', 'fechou', 'fecharam', 'entregou', 'entregaram', 'cuida', 'cuidou', 'pegou', 'assumiu'];
    /** Dado da pessoa/fornecedor que a pergunta quer ("qual o e-mail do Bruno") => rotulo do cartao */
    private const ATTRS = ['email' => 'E-mail', 'mail' => 'E-mail', 'emails' => 'E-mail', 'telefone' => 'Telefone', 'fone' => 'Telefone', 'telefones' => 'Telefone',
        'whatsapp' => 'Celular', 'site' => 'Site', 'cargo' => 'Cargo', 'funcao' => 'Cargo', 'setor' => 'Setor', 'departamento' => 'Setor', 'local' => 'Local', 'cidade' => 'Cidade', 'contato' => 'Telefone'];
    /** Palavras de ligacao que podem sobrar numa pergunta direta */
    private const GLUE = ['no', 'na', 'nos', 'nas', 'pelo', 'pela', 'pelos', 'pelas', 'por', 'foram', 'foi', 'sao', 'esta', 'estao', 'ser', 'sendo', 'trabalha', 'trabalham',
        'fica', 'ficam', 'tenho', 'temos', 'sobre', 'cada', 'dele', 'dela', 'deles', 'delas', 'seu', 'sua', 'seus', 'suas', 'para', 'pra', 'igual', 'tipo', 'existentes',
        'cadastrados', 'cadastradas', 'cadastrado', 'cadastrada', 'ativas', 'ativos', 'atual', 'atuais', 'quais', 'quantidade', 'aqui', 'ativa', 'locacao', 'de', 'parte', 'faz'];
    private const WRONG = ['nao era isso', 'errou', 'errado', 'resposta errada', 'ta errado', 'esta errado', 'nao e isso', 'voce errou'];
    private const CANCEL = ['cancelar', 'cancela', 'deixa', 'deixa pra la', 'esquece', 'esqueca', 'nada', 'deixa quieto'];

    public static function canUse(): bool
    {
        return Session::getCurrentInterface() === 'central'
            && (Vault::isTI() || (bool) Session::haveRight('config', UPDATE));
    }

    public static function url(): string
    {
        return Shell::url('/front/janet.php');
    }

    // ----------------------------------------------------------------- texto

    /** minusculas, sem acento, sem pontuacao ({} ficam para os marcadores) */
    public static function norm(string $s): string
    {
        $s = mb_strtolower($s);
        if (class_exists(\Normalizer::class)) {
            $s = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($s, \Normalizer::FORM_D));
        }
        $s = (string) preg_replace('/[^a-z0-9{}\s]+/u', ' ', $s);
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /** @return list<string> */
    private static function words(string $s): array
    {
        $n = self::norm($s);
        return $n === '' ? [] : explode(' ', $n);
    }

    /** palavras sem artigos (forma de comparar perguntas) */
    private static function canon(array $words): array
    {
        $words = array_map(static fn ($w) => self::SYN[$w] ?? $w, $words);
        return array_values(array_filter($words, static fn ($w) => !in_array($w, self::ARTICLES, true)));
    }

    /**
     * Forma "solta" para comparar perguntas: sem artigos e sem palavras de
     * pedido ("me diga", "voce sabe", "qual"), "numero de"/"quantidade de" = quantos.
     * @return list<string>
     */
    private static function core(array $words): array
    {
        $w = array_values(array_filter(self::canon($words), static fn ($x) => !in_array($x, self::FILLERS, true)));
        if (in_array($w[0] ?? '', ['numero', 'quantidade', 'total'], true) && count($w) > 1) {
            $w[0] = 'quantos';
        }
        return $w;
    }

    /** A pergunta bate com algum dos jeitos guardados (forma solta)? */
    private static function asksMatch(string $n, array $patterns): bool
    {
        $q = self::core(explode(' ', $n));
        if ($q === []) {
            return false;
        }
        foreach ($patterns as $pat) {
            if (self::core(explode(' ', self::norm((string) $pat))) === $q) {
                return true;
            }
        }
        return false;
    }

    /**
     * Periodo citado na pergunta ("hoje", "mes passado", "em novembro",
     * "nos ultimos 30 dias"). Devolve o periodo e as palavras sem ele.
     * @param list<string> $words
     * @return array{0:?array{from:string, to:string, label:string}, 1:list<string>}
     */
    public static function period(array $words): array
    {
        $s = ' ' . implode(' ', $words) . ' ';
        $pre = '(?:(?:em|de|do|da|no|na|nos|nas|dos|das|para|desde|durante|ate)\s+)*';
        $day = 86400;
        $today = (int) strtotime('today');
        $fmt = static fn (int $from, int $to, string $label): array => ['from' => date('Y-m-d H:i:s', $from), 'to' => date('Y-m-d H:i:s', $to), 'label' => $label];
        $month = static function (int $y, int $m): array {
            $from = (int) mktime(0, 0, 0, $m, 1, $y);
            return [$from, (int) mktime(0, 0, 0, $m + 1, 1, $y)];
        };
        $y = (int) date('Y');
        $mNow = (int) date('n');
        $rules = [
            '/ ' . $pre . 'hoje /' => static fn () => $fmt($today, $today + $day, 'hoje'),
            '/ ' . $pre . 'ontem /' => static fn () => $fmt($today - $day, $today, 'ontem'),
            '/ ' . $pre . '(?:(?:n|d)?(?:esta|essa) semana|semana atual) /' => static fn () => $fmt((int) strtotime('monday this week'), $today + $day, 'nesta semana'),
            '/ ' . $pre . '(?:semana passada|ultima semana) /' => static fn () => $fmt((int) strtotime('monday this week') - 7 * $day, (int) strtotime('monday this week'), 'na semana passada'),
            '/ ' . $pre . '(?:(?:n|d)?(?:este|esse) mes|mes atual) /' => static fn () => $fmt(...[...$month($y, $mNow), 'neste mês']),
            '/ ' . $pre . '(?:mes passado|ultimo mes) /' => static fn () => $fmt(...[...$month($y, $mNow - 1), 'no mês passado']),
            '/ ' . $pre . '(?:(?:n|d)?(?:este|esse) ano|ano atual) /' => static fn () => $fmt((int) mktime(0, 0, 0, 1, 1, $y), (int) mktime(0, 0, 0, 1, 1, $y + 1), 'neste ano'),
            '/ ' . $pre . '(?:ano passado|ultimo ano) /' => static fn () => $fmt((int) mktime(0, 0, 0, 1, 1, $y - 1), (int) mktime(0, 0, 0, 1, 1, $y), 'no ano passado'),
            '/ ' . $pre . '(?:os |as )?ultim[oa]s (\d{1,3}) (dias|semanas|meses) /' => static function (array $m) use ($fmt, $today, $day) {
                $n = max(1, (int) $m[1]);
                $from = match ($m[2]) { 'semanas' => $today - $n * 7 * $day, 'meses' => (int) strtotime('-' . $n . ' months', $today), default => $today - ($n - 1) * $day };
                return $fmt($from, $today + $day, 'nos últimos ' . $n . ' ' . $m[2]);
            },
            '/ ' . $pre . '(?:mes de )?(' . implode('|', array_keys(self::MONTHS)) . ')(?: (?:de |do ano de )?(20\d\d))? /' => static function (array $m) use ($fmt, $month, $y, $mNow) {
                $mo = self::MONTHS[$m[1]];
                // Mes ainda por vir sem ano = o do ano passado
                $yy = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : ($mo > $mNow ? $y - 1 : $y);
                return $fmt(...[...$month($yy, $mo), 'em ' . $m[1] . ' de ' . $yy]);
            },
            '/ ' . $pre . '(?:ano de )?(20\d\d) /' => static fn (array $m) => $fmt((int) mktime(0, 0, 0, 1, 1, (int) $m[1]), (int) mktime(0, 0, 0, 1, 1, (int) $m[1] + 1), 'em ' . $m[1]),
        ];
        foreach ($rules as $re => $make) {
            if (preg_match($re, $s, $m)) {
                $per = $make($m);
                if ($per['label'] === 'em marco de ' . substr($per['label'], -4)) {
                    $per['label'] = 'em março de ' . substr($per['label'], -4);
                }
                $rest = trim((string) preg_replace('/\s+/', ' ', str_replace($m[0], ' ', $s)));
                return [$per, $rest === '' ? [] : explode(' ', $rest)];
            }
        }
        return [null, $words];
    }

    /** Palavras parecidas (erro de digitacao: uma letra trocada, faltando ou sobrando). */
    private static function close(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        // Compara o radical (sem plural e sem a/o do fim): "qunatas" ~ "quantos", "melhoria" ~ "melhorias"
        $stem = static fn (string $w): string => (string) preg_replace('/[ao]$/', '', (string) preg_replace('/s$/', '', $w));
        $x = $stem($a);
        $y = $stem($b);
        $l = min(strlen($x), strlen($y));
        if ($l < 3 || $x[0] !== $y[0] || preg_match('/\d/', $a . $b)) {
            return false;
        }
        return levenshtein($x, $y) <= ($l >= 5 ? 2 : ($l >= 4 ? 1 : 0));
    }

    /** Outros nomes do mesmo assunto ("apelido" = "nome", "celular" = "whatsapp"). @return list<string> */
    private static function topics(string $key): array
    {
        $k = self::norm($key);
        foreach (self::TOPIC_SYN as $group) {
            if (in_array($k, $group, true)) {
                return $group;
            }
        }
        return [$k];
    }

    /** Jeitos de perguntar um dado pessoal, gerados ao guardar. @return list<string> */
    public static function personalAsks(string $key): array
    {
        $out = self::norm($key) === 'apelido' ? ['qual é o meu nome', 'como me chamo', 'como você me chama', 'quem sou eu'] : [];
        foreach (self::topics($key) as $t) {
            $out[] = 'qual é meu ' . $t;
            $out[] = 'me diga meu ' . $t;
            $out[] = 'você sabe meu ' . $t;
        }
        return array_values(array_unique($out));
    }

    /** Jeitos de perguntar um fato geral. @return list<string> */
    public static function factAsks(string $key): array
    {
        $k = self::norm((string) preg_replace('/^(o|a|os|as)\s+/iu', '', $key));
        return [$k, 'qual é ' . $k, 'o que é ' . $k, 'me diga ' . $k, 'você sabe ' . $k];
    }

    /** Outros jeitos da pergunta ensinada (gravados junto). @return list<string> */
    public static function questionVariants(string $pattern): array
    {
        $w = explode(' ', self::norm($pattern));
        $first = $w[0] ?? '';
        $rest = implode(' ', array_slice($w, 1));
        $out = [];
        if ($rest === '') {
            return [];
        }
        if (in_array($first, ['quantos', 'quantas'], true)) {
            $out[] = 'qual o número de ' . $rest;
            $out[] = 'me diga quantos ' . $rest;
        } elseif (in_array($first, ['qual', 'quais'], true)) {
            $out[] = 'me diga ' . $rest;
            $out[] = 'me mostre ' . $rest;
        } else {
            $out[] = 'me diga ' . implode(' ', $w);
            $out[] = 'você sabe ' . implode(' ', $w);
        }
        return array_values(array_diff(array_unique($out), [$pattern]));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    // --------------------------------------------------------------- pessoas

    /** @return array<int, array{name:string, words:list<string>}> */
    private static function people(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0, 'is_active' => 1]]) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            $name = UserNames::clean($full !== '' ? $full : (string) $u['name']);
            $words = self::words($name);
            if ($words !== []) {
                // login ("fernando.marques") = cadastro sem nome e sobrenome
                $cache[(int) $u['id']] = ['name' => $name, 'words' => $words, 'login' => $full === ''];
            }
        }
        return $cache;
    }

    /**
     * Pessoa pelas palavras (nome + sobrenomes em qualquer parte do nome).
     * @param list<string> $span
     * Sem ninguem pelo primeiro nome, tenta pelo sobrenome ("o Pessoa").
     * @return array{id:int, many:array<int,string>}  many = id => nome quando ha mais de uma
     */
    private static function personOf(array $span): array
    {
        $span = array_values(array_filter($span, static fn ($w) => !in_array($w, self::ARTICLES, true)));
        if ($span === [] || in_array($span[0], self::vocab(), true)) {
            return ['id' => 0, 'many' => []];
        }
        $hits = [];
        foreach (self::people() as $id => $p) {
            if ($p['words'][0] === $span[0] && array_diff($span, $p['words']) === []) {
                $hits[$id] = $p;
            }
        }
        if ($hits === [] && mb_strlen($span[0]) >= 3) {
            foreach (self::people() as $id => $p) {
                if (array_diff($span, $p['words']) === []) {
                    $hits[$id] = $p;
                }
            }
        }
        // Com nome de verdade na lista, os cadastros so com login saem
        $proper = array_filter($hits, static fn ($p) => empty($p['login']));
        if ($proper !== [] && count($proper) < count($hits)) {
            $hits = $proper;
        }
        if (count($hits) === 1) {
            return ['id' => (int) array_key_first($hits), 'many' => []];
        }
        foreach ($hits as $id => $p) {
            if ($p['words'] === $span) {
                return ['id' => (int) $id, 'many' => []];
            }
        }
        $many = [];
        foreach ($hits as $id => $p) {
            $many[(int) $id] = $p['name'];
        }
        asort($many, SORT_NATURAL | SORT_FLAG_CASE);
        return ['id' => 0, 'many' => array_slice($many, 0, 10, true)];
    }

    /** Palavras do vocabulario (nunca sao nome de pessoa). */
    private static function vocab(): array
    {
        static $v = null;
        if ($v === null) {
            $v = array_merge(self::COUNT_WORDS, self::AVG_WORDS, self::LIST_WORDS, self::VALUE_END, self::ME_WORDS, self::ASK_FIRST, self::TEACH_WORDS,
                ['ativa', 'locacao', 'glpi', 'plugin', 'sistema', 'veja', 'ver', 'qual', 'voce', 'quero', 'pelo', 'pela', 'nele', 'nela',
                    'hoje', 'ontem', 'semana', 'ranking', 'top', 'mais', 'menos', 'melhor', 'melhores', 'pior', 'piores', 'maior', 'menor', 'primeiros', 'resumo', 'mes', 'ano', 'passado', 'passada', 'ultimo', 'ultimos', 'ultima', 'ultimas', 'este', 'esta', 'neste', 'nesta'],
                array_keys(self::MONTHS), self::FOLLOW_SKIP, self::DOER_VERBS, array_keys(self::ATTRS), ['plantao', 'plantonista', 'escala', 'sabado']);
            foreach (self::SOURCES as $s) {
                $v = array_merge($v, $s['words']);
            }
            foreach (self::FIELDS as $list) {
                foreach ($list as $f) {
                    $v = array_merge($v, $f[2]);
                }
            }
            foreach (self::STATUS as $s) {
                $v = array_merge($v, $s['words']);
            }
            $v = array_values(array_unique($v));
        }
        return $v;
    }

    /** Fonte disponivel (plugins precisam estar ativos). */
    private static function sourceReady(string $source): bool
    {
        global $DB;
        return match ($source) {
            'ramais'       => class_exists(\GlpiPlugin\Ativaramal\Directory::class) && \Plugin::isPluginActive('ativaramal'),
            'impressoras'  => \Plugin::isPluginActive('ativaprint') && $DB->tableExists('glpi_plugin_ativaprint_printers'),
            'certificados' => $DB->tableExists(Certificates::INFO),
            default        => isset(self::SOURCES[$source]),
        };
    }

    /** @return array<string, array{label:string, words:list<string>}> */
    private static function readySources(): array
    {
        return array_filter(self::SOURCES, static fn ($k) => self::sourceReady((string) $k), ARRAY_FILTER_USE_KEY);
    }

    /** Escolhe a pessoa da lista pelo que foi respondido; 0 = nenhuma. */
    private static function pickOption(string $n, array $options): int
    {
        $w = self::canon(explode(' ', $n));
        if ($w === []) {
            return 0;
        }
        $hits = [];
        foreach ($options as $id => $name) {
            $ow = self::words((string) $name);
            if (self::norm((string) $name) === $n) {
                return (int) $id;
            }
            if (array_diff($w, $ow) === []) {
                $hits[] = (int) $id;
            }
        }
        return count($hits) === 1 ? $hits[0] : 0;
    }

    /**
     * Acha o pedaco da pergunta que e o valor do filtro.
     * @param list<string> $words
     * @return array{start:int, len:int, id:int, many:list<string>}|null
     */
    private static function findValue(array $words, string $type, array $fieldWords): ?array
    {
        if ($type === 'numero') {
            foreach ($words as $i => $w) {
                if (preg_match('/^\d{2,}$/', $w)) {
                    return ['start' => $i, 'len' => 1, 'id' => 0, 'many' => []];
                }
            }
            return null;
        }
        $from = 0;
        foreach ($words as $i => $w) {
            if (in_array($w, $fieldWords, true)) {
                $from = $i + 1;
                break;
            }
        }
        $hasField = $from > 0;
        if ($type === 'pessoa') {
            // Nome conhecido: o trecho mais longo (ate 4 palavras) que da uma pessoa so
            $limit = $hasField ? min(count($words), $from + 6) : count($words);
            $amb = null;
            for ($len = 4; $len >= 1; $len--) {
                for ($i = $from; $i + $len <= $limit; $i++) {
                    $span = array_slice($words, $i, $len);
                    if (in_array($span[0], self::ARTICLES, true) || in_array($span[0], self::VALUE_END, true)) {
                        continue;
                    }
                    $hit = self::personOf($span);
                    if ($hit['id'] > 0) {
                        return ['start' => $i, 'len' => $len, 'id' => $hit['id'], 'many' => []];
                    }
                    if ($amb === null && $hit['many'] !== []) {
                        // Varias pessoas com esse nome ("alexandre"): guarda, a Janet pergunta qual
                        $amb = ['start' => $i, 'len' => $len, 'id' => 0, 'many' => $hit['many']];
                    }
                }
            }
            if ($amb !== null) {
                return $amb;
            }
            if (!$hasField) {
                return null;
            }
        } elseif (!$hasField) {
            return null;
        }
        // Sem nome conhecido: as palavras depois do filtro ate um verbo/fim
        $i = $from;
        while ($i < count($words) && in_array($words[$i], self::ARTICLES, true)) {
            $i++;
        }
        $len = 0;
        while ($i + $len < count($words) && $len < 4 && !in_array($words[$i + $len], self::VALUE_END, true)) {
            $len++;
        }
        if ($len === 0) {
            return null;
        }
        $many = $type === 'pessoa' ? self::personOf(array_slice($words, $i, $len))['many'] : [];
        return ['start' => $i, 'len' => $len, 'id' => 0, 'many' => $many];
    }

    // ---------------------------------------------------------------- sessao

    private static function &state(): array
    {
        if (!isset($_SESSION[self::SESSION]) || !is_array($_SESSION[self::SESSION])) {
            $_SESSION[self::SESSION] = ['log' => [], 'pending' => null];
        }
        return $_SESSION[self::SESSION];
    }

    /** @return list<array{who:string, html:string, at:string, chips?:list<string>}> */
    public static function log(): array
    {
        return self::state()['log'];
    }

    private static function push(string $who, string $html, array $chips = []): array
    {
        $st = &self::state();
        $msg = ['who' => $who, 'html' => $html, 'at' => date('H:i'), 'chips' => $chips];
        $st['log'][] = $msg;
        $st['log'] = array_slice($st['log'], -40);
        return $msg;
    }

    public static function clear(): void
    {
        $_SESSION[self::SESSION] = ['log' => [], 'pending' => null];
    }

    public static function nickname(int $me): string
    {
        $p = JanetMemory::personal($me)['apelido'] ?? null;
        if ($p && $p['value'] !== '') {
            return $p['value'];
        }
        return explode(' ', UserNames::clean((string) getUserName($me)))[0];
    }

    // ------------------------------------------------------------- conversa

    /** Trata uma mensagem e devolve a resposta da Janet. */
    public static function ask(string $text, int $me): array
    {
        $text = trim(mb_substr($text, 0, 500));
        if ($text === '') {
            return ['who' => 'janet', 'html' => '', 'at' => date('H:i'), 'chips' => []];
        }
        self::push('me', nl2br(self::e($text)));
        [$html, $chips] = self::answer($text, $me);
        return self::push('janet', $html, $chips);
    }

    /** @return array{0:string, 1:list<string>} */
    private static function answer(string $text, int $me): array
    {
        $st = &self::state();
        $n = self::norm($text);
        $pending = $st['pending'];
        $lastq = $st['lastq'] ?? null;
        $st['lastq'] = null;

        // "Não era isso": tira o jeito que respondeu errado e pede para ensinar
        if (in_array($n, self::WRONG, true) && is_array($lastq) && ($pending === null || $pending['step'] === 'pick')) {
            $msg = '';
            if (!empty($lastq['strict'])) {
                $msg = JanetMemory::removePattern($lastq['file'], $lastq['pattern'])
                    ? 'Tirei o jeito <i>"' . self::e($lastq['pattern']) . '"</i> de Memória/' . self::e(JanetMemory::rel($lastq['file'])) . '. ' : '';
            }
            $st['pending'] = ['step' => 'teach', 'question' => $lastq['question']];
            return [$msg . 'Desculpe! Me explica o que eu devia ter feito para responder <i>"' . self::e($lastq['question']) . '"</i>.' . self::vocabHint(), ['Cancelar']];
        }
        // Escolheu uma sugestao do "Você quis dizer?": responde e guarda o jeito original
        if ($pending !== null && $pending['step'] === 'suggest') {
            foreach ((array) $pending['options'] as $o) {
                if (self::norm($o['chip']) !== $n) {
                    continue;
                }
                $st['pending'] = null;
                $recipe = $o['recipe'];
                $pattern = self::patternFrom($pending['question'], $recipe, (string) $o['value']);
                $saved = '';
                if ($pattern !== '' && self::core(explode(' ', $pattern)) !== []) {
                    $file = JanetMemory::saveQuestion($recipe, $pattern, $pending['question'] . ' (escolheu "' . $o['chip'] . '")', $me)['file'];
                    $saved = '<div class="jn-sub">Guardei <i>"' . self::e($pattern) . '"</i> como mais um jeito de perguntar isso.</div>';
                }
                [$html, $chips] = self::answerRecipe($recipe, (string) $o['value'], $me, JanetMemory::rel($o['file']), '', $o['per'] ?? null);
                if ($saved !== '') {
                    self::remember(self::norm($pending['question']), $file, $pattern, true);
                }
                return [$html . $saved, $chips];
            }
            if (in_array($n, array_merge(['nenhuma', 'nenhuma vou te ensinar', 'nenhuma delas', 'nao'], self::WRONG), true)) {
                $st['pending'] = ['step' => 'teach', 'question' => $pending['question']];
                return ['Tudo bem. Me explica o que eu devo fazer para responder <i>"' . self::e($pending['question']) . '"</i>.' . self::vocabHint(), ['Cancelar']];
            }
            // Outra mensagem: vale como explicacao (ou pergunta nova)
            $pending = ['step' => 'teach', 'question' => $pending['question']];
            $st['pending'] = $pending;
        }

        if ($pending !== null) {
            $w = self::words($text);
            $isLesson = array_intersect($w, self::TEACH_WORDS) !== [];
            $isQuestion = !$isLesson && (str_ends_with(trim($text), '?') || in_array($w[0] ?? '', self::ASK_FIRST, true)
                || in_array(implode(' ', array_slice($w, 0, 2)), ['o que', 'me diga', 'me fala', 'me mostre'], true));
            if (in_array($n, self::CANCEL, true) || ($pending['step'] === 'teach' && $n === 'nao')) {
                $st['pending'] = null;
                return ['Tudo bem, deixei pra lá. Pode perguntar outra coisa.', []];
            }
            if ($pending['step'] === 'pick') {
                // "Qual Alexandre?": a resposta escolhe a pessoa; outra coisa = pergunta nova
                $id = self::pickOption($n, (array) $pending['options']);
                $st['pending'] = null;
                if ($id > 0) {
                    $res = self::run($pending['recipe'], '@' . $id, $me);
                    $rc = $pending['recipe'];
                    $pp = is_array($rc['periodo'] ?? null) ? $rc['periodo'] : null;
                    unset($rc['periodo']);
                    $st['last'] = ['recipe' => $rc, 'value' => '@' . $id, 'periodo' => $pp];
                    return [$res['lead'] . $res['html'] . ($pending['file'] !== '' ? '<div class="jn-src"><i class="ti ti-brain"></i> Aprendido em Memória/' . self::e($pending['file']) . '</div>' : ''), []];
                }
                return self::known($text, $n, $me) ?? self::unknown($text, $me);
            }
            if ($pending['step'] === 'confirm') {
                if (in_array($n, self::YES, true)) {
                    $st['pending'] = null;
                    $variants = self::questionVariants($pending['pattern']);
                    $saved = JanetMemory::saveQuestion($pending['recipe'], $pending['pattern'], $pending['taught'], $me, $variants);
                    $file = JanetMemory::rel($saved['file']);
                    $html = ($saved['created'] ? '<b>Aprendi!</b> Da próxima vez eu já respondo.' : '<b>Anotado!</b> Juntei esse jeito de perguntar ao que eu já sabia.')
                        . self::alsoAsk(array_map(static fn ($x) => str_replace(['{pessoa}', '{texto}', '{numero}'], ['…', '…', '…'], $x), $variants))
                        . '<div class="jn-file"><i class="ti ti-file-text"></i> Memória/' . self::e($file) . '</div>';
                    if (!empty($pending['pick'])) {
                        $st['pending'] = ['step' => 'pick', 'recipe' => $pending['recipe'], 'options' => $pending['pick'], 'file' => $file];
                        return [$html . self::pickHtml((string) ($pending['pick_word'] ?? ''), $pending['pick']), self::pickChips($pending['pick'])];
                    }
                    return [$html, []];
                }
                if (in_array($n, ['nao', 'n', 'errado', 'nao e isso', 'nao era isso'], true)) {
                    $st['pending'] = ['step' => 'teach', 'question' => $pending['question']];
                    return ['Então me explica de novo o que eu devo fazer para responder <i>"' . self::e($pending['question']) . '"</i>.' . self::vocabHint(), ['Cancelar']];
                }
                if (!$isLesson) {
                    // Nao respondeu sim/nao nem explicou de novo: e outra pergunta
                    $st['pending'] = null;
                    return self::known($text, $n, $me) ?? self::unknown($text, $me);
                }
                // Mandou outra explicacao em vez de sim/nao: tenta de novo com ela
                $pending = ['step' => 'teach', 'question' => $pending['question']];
            }
            if ($pending['step'] === 'teach') {
                if ($isQuestion) {
                    // Pergunta nova: esquece o ensino pendente
                    $st['pending'] = null;
                    return self::known($text, $n, $me) ?? self::unknown($text, $me);
                }
                if (!$isLesson) {
                    // Sem verbo de explicacao e algo que ela ja sabe ("oi", "qual meu nome"): responde isso
                    $other = self::known($text, $n, $me);
                    if ($other !== null) {
                        $st['pending'] = null;
                        return $other;
                    }
                }
                $lesson = self::learn($pending['question'], $text, $me);
                if ($lesson['ok']) {
                    $st['pending'] = ['step' => 'confirm', 'question' => $pending['question'], 'recipe' => $lesson['recipe'], 'pattern' => $lesson['pattern'], 'taught' => $text,
                        'pick' => $lesson['pick'] ?? [], 'pick_word' => $lesson['pick_word'] ?? ''];
                    return [$lesson['html'], ['Sim', 'Não', 'Cancelar']];
                }
                // Nao era explicacao: e outra pergunta
                $other = self::known($text, $n, $me);
                if ($other !== null || !$isLesson) {
                    $st['pending'] = null;
                    return $other ?? self::unknown($text, $me);
                }
                return [$lesson['html'] . '<div class="jn-sub">Ou pergunte outra coisa, que eu deixo esta de lado.</div>', ['Cancelar']];
            }
        }

        return self::known($text, $n, $me) ?? self::unknown($text, $me);
    }

    /**
     * Media das notas (1 a 5) que os solicitantes deram ao aprovar a entrega.
     * @return array{lead:string, html:string}
     */
    private static function ratingAverage(array $where, string $source, string $what, string $filterTxt): array
    {
        global $DB;
        if (!$DB->tableExists(self::RATING_TABLE)) {
            return ['lead' => '<p>Ainda não há notas de entrega.</p>', 'html' => ''];
        }
        $where['r.rating'] = ['>', 0];
        $all = iterator_to_array($DB->request([
            'SELECT' => ['t.id', 't.name', 'r.rating', 'r.date'],
            'FROM' => 'glpi_tickets AS t',
            'INNER JOIN' => [self::RATING_TABLE . ' AS r' => ['ON' => ['r' => 'tickets_id', 't' => 'id']]],
            'WHERE' => $where,
            'ORDER' => 'r.date DESC',
        ]), false);
        $what = mb_strtolower($what);
        if ($all === []) {
            return ['lead' => '<p>' . ($source === 'melhorias' ? 'Nenhuma das ' : 'Nenhum dos ') . self::e($what) . $filterTxt . ' tem nota ainda.</p>', 'html' => ''];
        }
        $n = count($all);
        $avg = array_sum(array_map(static fn ($x) => (int) $x['rating'], $all)) / $n;
        $low = count(array_filter($all, static fn ($x) => (int) $x['rating'] <= 3));
        $avgTxt = number_format($avg, 1, ',', '');
        $stars = str_repeat('★', (int) round($avg)) . str_repeat('☆', 5 - (int) round($avg));
        $lead = '<p>A nota média ' . ($source === 'melhorias' ? 'das ' : 'dos ') . self::e($what) . $filterTxt . ' é <b>' . $avgTxt . '</b> de 5, em ' . $n . ' ' . ($n === 1 ? 'avaliação' : 'avaliações')
            . ($low > 0 ? ' (' . $low . ' com nota até 3)' : '') . '.</p>';
        $ids = array_map(static fn ($x) => (int) $x['id'], $all);
        $numbers = [];
        if ($source === 'melhorias') {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'number'], 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => array_slice($ids, 0, 15)]]) as $i) {
                $numbers[(int) $i['tickets_id']] = (int) $i['number'];
            }
        } else {
            $numbers = TicketNumbers::map(array_slice($ids, 0, 15));
        }
        $html = '<div class="jn-res"><div class="jn-num"><b>' . $avgTxt . '</b><span>' . $stars . ' · nota média · ' . $n . ' ' . ($n === 1 ? 'avaliação' : 'avaliações') . '</span></div><ul class="jn-list is-fold">';
        foreach (array_slice($all, 0, 15) as $x) {
            $id = (int) $x['id'];
            $html .= '<li><a href="' . self::e(TicketView::url($id)) . '">#' . ($numbers[$id] ?? $id) . ' ' . self::e((string) $x['name']) . '</a><small>nota ' . (int) $x['rating']
                . ($x['date'] ? ' · ' . date('d/m/Y', (int) strtotime((string) $x['date'])) : '') . '</small></li>';
        }
        $html .= '</ul>' . ($n > 15 ? '<div class="jn-more">mostrando as 15 mais recentes</div>' : '') . '</div>';
        return ['lead' => $lead, 'html' => $html];
    }

    /** Lista do Ativa Ramal (uma vez por pergunta). */
    private static function ramalData(): array
    {
        static $data = null;
        return $data ??= \GlpiPlugin\Ativaramal\Directory::payload();
    }

    private static function ramalList(): array
    {
        try {
            return (array) (self::ramalData()['ramais'] ?? []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** "Achei 3 pessoas chamadas Alexandre. Qual delas?" */
    private static function pickHtml(string $word, array $options): string
    {
        $word = $word !== '' ? $word : 'esse nome';
        return '<p>Achei <b>' . count($options) . '</b> pessoas com <b>' . self::e(mb_convert_case($word, MB_CASE_TITLE)) . '</b> no nome. <b>Qual delas?</b></p>';
    }

    /** @return list<string> */
    private static function pickChips(array $options): array
    {
        return array_merge(array_values(array_map('strval', $options)), ['Cancelar']);
    }

    /** Responde o que ja sabe (comandos, memoria pessoal, fatos, perguntas). */
    private static function known(string $text, string $n, int $me): ?array
    {
        $raw = trim((string) preg_replace('/[?!.]+$/u', '', $text));
        $nick = self::e(self::nickname($me));

        if (preg_match('/^(oi|ola|bom dia|boa tarde|boa noite|e ai|hey|opa|salve)( janet)?$/', $n)) {
            return ['Olá, ' . $nick . '! Pergunte algo ou me ensine uma coisa nova.', ['O que você aprendeu?', 'O que você sabe sobre mim?', 'Ajuda']];
        }
        if (preg_match('/^(ajuda|help|como (voce )?funciona|o que voce faz|o que voce sabe fazer)$/', $n)) {
            return [self::helpHtml(), ['O que você aprendeu?']];
        }
        if (preg_match('/^o que (voce )?(sabe|lembra) (sobre|de) mim$/', $n)) {
            return [self::aboutMe($me), []];
        }
        if (preg_match('/^o que (voce )?(aprendeu|sabe|ja sabe|ja aprendeu)$/', $n)) {
            return [self::whatILearned(), []];
        }
        // "me chame de Di"
        if (preg_match('/^me chame? de\s+(.+)$/iu', $raw, $m)) {
            JanetMemory::savePersonal($me, 'Apelido', trim($m[1]), self::personalAsks('Apelido'));
            return ['Combinado, vou te chamar de <b>' . self::e(trim($m[1])) . '</b>.' . self::alsoAsk(self::personalAsks('Apelido'))
                . self::savedIn(JanetMemory::userDir($me) . '/Apelido.md'), []];
        }
        // "lembre que...", "anote que..."
        if (preg_match('/^(lembre(-se)?|lembra|anote|anota|guarde|guarda)( de)?( que)?\s+(.+)$/iu', $raw, $m) && !preg_match('/^(lembre|lembra|guarde|guarda) a todos/iu', $raw)) {
            $file = JanetMemory::addReminder($me, trim($m[5]));
            return ['Anotado nos seus lembretes.' . self::savedIn($file), ['O que você sabe sobre mim?']];
        }
        // "esqueça meu ramal"
        if (preg_match('/^esque[cç]a (d?[oa] )?(meu|minha|meus|minhas) (.+)$/iu', $raw, $m)) {
            $key = self::norm($m[3]);
            $item = JanetMemory::personal($me)[$key] ?? null;
            if ($item) {
                @unlink($item['file']);
                return ['Pronto, esqueci ' . self::e(mb_strtolower($m[2])) . ' ' . self::e($item['key']) . '.', []];
            }
            return ['Eu não tinha nada guardado sobre ' . self::e($m[2] . ' ' . $m[3]) . '.', []];
        }
        // Jeitos guardados com o dado pessoal ou o fato ("qual meu nome", "como me chamo")
        foreach (JanetMemory::personal($me) as $item) {
            if (self::asksMatch($n, array_merge($item['patterns'] ?? [], self::personalAsks($item['key'])))) {
                $label = self::norm($item['key']) === 'apelido' ? 'Você me pediu para te chamar de' : 'Seu ' . self::e(mb_strtolower($item['key'])) . ':';
                return [$label . ' <b>' . self::e($item['value']) . '</b>.', []];
            }
        }
        foreach (JanetMemory::facts() as $item) {
            if (self::asksMatch($n, array_merge($item['patterns'] ?? [], self::factAsks($item['key'])))) {
                return [self::e($item['key']) . ': <b>' . self::e($item['value']) . '</b>', []];
            }
        }
        // "qual é o meu ramal"
        if (preg_match('/^(qual|quais|quem|como|onde)( e| sao| fica| ficam)? (o |a |os |as )?(meu|minha|meus|minhas) (.+)$/', $n, $m)) {
            $item = JanetMemory::personal($me)[$m[5]] ?? null;
            if ($item) {
                return [ucfirst($m[4]) . ' ' . self::e($item['key']) . ': <b>' . self::e($item['value']) . '</b>', []];
            }
            // Nao guardado: pergunta aprendida ou a fonte com o nome ("meu ramal" = Ramais da pessoa)
            $learned = self::matchQuestion($n, $me) ?? self::direct($n, $me, false);
            if ($learned !== null) {
                return $learned;
            }
            $mine = self::mySource(explode(' ', $m[5]), $me, self::period(explode(' ', $n))[0]);
            if ($mine !== null) {
                return $mine;
            }
            return ['Você ainda não me contou ' . $m[4] . ' ' . self::e($m[5]) . '. Me diga assim: <i>"' . $m[4] . ' ' . self::e($m[5]) . ' é …"</i>', []];
        }
        // "meu ramal é 2045"
        if (preg_match('/^(o |a |os |as )?(meu|minha|meus|minhas)\s+(.{1,40}?)\s+(é|e|são|sao|fica em|ficam em)\s+(.+)$/iu', $raw, $m)) {
            $key = trim($m[3]);
            $file = JanetMemory::savePersonal($me, $key, trim($m[5]), self::personalAsks($key));
            return ['Guardei: ' . self::e(mb_strtolower($m[2]) . ' ' . $key) . ' = <b>' . self::e(trim($m[5])) . '</b>.' . self::alsoAsk(self::personalAsks($key)) . self::savedIn($file), []];
        }
        // "aprenda que o ramal do T.I. é 2000" (vale para todos)
        if (preg_match('/^(aprenda|aprende|saiba|guarde|guarda|lembre a todos|lembra a todos)( que)?\s+(.{1,60}?)\s+(é|e|são|sao|fica|ficam)\s+(.+)$/iu', $raw, $m)) {
            $key = trim((string) preg_replace('/^(o|a|os|as)\s+/iu', '', trim($m[3])));
            $file = JanetMemory::saveFact($key, trim($m[5]), $me, self::factAsks($key));
            return ['Aprendi para todo mundo: <b>' . self::e($key) . '</b> → ' . self::e(trim($m[5])) . '.' . self::alsoAsk(self::factAsks($key)) . self::savedIn($file), []];
        }
        // "o que é X" / "qual é X" / "quem é X": fato geral
        if (preg_match('/^(o que|qual|quem|quais|onde|como) (e|sao|fica|ficam) (o |a |os |as )?(.+)$/', $n, $m)) {
            $facts = JanetMemory::facts();
            $hit = $facts[$m[4]] ?? null;
            if ($hit === null) {
                foreach ($facts as $k => $f) {
                    if (self::norm(preg_replace('/^(o|a|os|as)\s+/u', '', $k) ?? $k) === $m[4]) {
                        $hit = $f;
                    }
                }
            }
            if ($hit) {
                return [self::e($hit['key']) . ': <b>' . self::e($hit['value']) . '</b>', []];
            }
        }
        // "resumo", "o que tenho hoje": pendencias de quem pergunta
        if (preg_match('/^(meu |o )?resumo( do dia| de hoje)?$|^(o que|oque) (eu )?tenho (pra |para )?(hoje|fazer)$|^minhas pendencias$|^como (eu )?estou( hoje)?$/', $n)) {
            return [self::summary($me), []];
        }
        // "quem mais abriu chamados", "top 5 atendentes por nota", "qual filial tem mais impressoras offline"
        $rank = self::rankAsk($n, $me);
        if ($rank !== null) {
            return $rank;
        }
        // Plantao: "quem esta de plantao sabado?", "quando e meu plantao?"
        $shift = self::shiftAsk($n, $me);
        if ($shift !== null) {
            return $shift;
        }
        // Perguntas aprendidas: jeito igual primeiro; com dois filtros ou mais a pergunta direta
        // vem antes do jeito parecido ("melhorias do Carlos no Protheus" nao vira nome "carlos no protheus")
        $learned = self::matchQuestion($n, $me, 'strict') ?? self::direct($n, $me, true) ?? self::matchQuestion($n, $me, 'loose')
            ?? self::direct($n, $me, false) ?? self::matchQuestion($n, $me, 'cross');
        if ($learned !== null) {
            return $learned;
        }
        // "... meu ramal", "minhas melhorias": a fonte filtrada por quem pergunta
        if (preg_match('/\b(meu|minha|meus|minhas) (\w+)/', $n, $m)) {
            $mine = self::mySource([$m[2]], $me, self::period(explode(' ', $n))[0]);
            if ($mine !== null) {
                return $mine;
            }
        }
        // "e o Carlos?", "e as atrasadas?", "e no mes passado?": continua a ultima pergunta
        return self::followUp($n, $me);
    }

    // ------------------------------------------------- perguntas diretas

    /** Fonte citada (a primeira na frase); "usuario" so vale sem outra fonte ("computadores do usuario X"). */
    private static function sourceOf(array $w): ?string
    {
        $ready = self::readySources();
        $other = array_diff_key($ready, ['usuarios' => true]);
        $src = self::firstOf($w, array_map(static fn ($x) => $x['words'], $other));
        if ($src === null && isset($ready['usuarios'])) {
            $src = self::firstOf($w, ['usuarios' => self::SOURCES['usuarios']['words']]);
        }
        return $src;
    }

    /**
     * Filtro de pessoa quando a pergunta nao diz qual: pelo verbo (abriu = solicitante,
     * fez/atendeu = responsavel); sem verbo, quem e do T.I. e o responsavel.
     */
    private static function personField(string $src, int $uid, array $w): string
    {
        $fields = array_keys(array_filter(self::FIELDS[$src] ?? [], static fn ($f) => $f[1] === 'pessoa'));
        if (count($fields) <= 1) {
            return (string) ($fields[0] ?? '');
        }
        if (array_intersect($w, self::ASKER_VERBS) !== [] && in_array('solicitante', $fields, true)) {
            return 'solicitante';
        }
        $doer = in_array('responsavel', $fields, true) ? 'responsavel' : (in_array('gerente', $fields, true) ? 'gerente' : $fields[0]);
        if (array_intersect($w, self::DOER_VERBS) !== []) {
            return $doer;
        }
        if ($src === 'projetos') {
            return 'gerente';
        }
        static $team = null;
        try {
            $team ??= Managers::improvementTeam();
        } catch (\Throwable $e) {
            $team = [];
        }
        return $uid > 0 && in_array($uid, $team, true) ? $doer : 'solicitante';
    }

    /** Pessoa de um filtro extra ('@id', 'eu' ou nome). @return array{0:int, 1:string} id e erro */
    private static function personId(string $value, int $me): array
    {
        if ($value === 'eu' || in_array($value, self::ME_WORDS, true)) {
            return [$me, ''];
        }
        if (preg_match('/^@(\d+)$/', $value, $m)) {
            return [(int) $m[1], ''];
        }
        $hit = self::personOf(explode(' ', self::norm($value)));
        if ($hit['id'] > 0) {
            return [$hit['id'], ''];
        }
        if ($hit['many'] !== []) {
            return [0, 'Achei mais de uma pessoa com "' . self::e($value) . '": ' . self::e(implode(', ', array_slice($hit['many'], 0, 5))) . '. Pergunte de novo com o sobrenome.'];
        }
        return [0, 'Não achei ninguém chamado "' . self::e($value) . '".'];
    }

    /**
     * Filtros a mais (alem do principal) nas fontes do banco.
     * @return array{where?:list<array>, txt?:string, error?:string}
     */
    private static function extraWhere(string $source, string $field, string $value, int $me): array
    {
        global $DB;
        $f = self::FIELDS[$source][$field] ?? null;
        if ($f === null) {
            return [];
        }
        $uid = 0;
        $who = '';
        if ($f[1] === 'pessoa') {
            [$uid, $err] = self::personId($value, $me);
            if ($uid <= 0) {
                return ['error' => $err];
            }
            $who = $uid === $me ? 'você' : '<b>' . self::e(self::people()[$uid]['name'] ?? UserNames::clean((string) getUserName($uid))) . '</b>';
        }
        $like = ['LIKE', '%' . $value . '%'];
        $actor = static fn (int $type): array => [['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $uid, 'type' => $type]])]];
        $where = match ($source . '.' . $field) {
            'projetos.solicitante' => $DB->tableExists(ProjectClosure::TABLE) ? [['p.id' => new QuerySubQuery(['SELECT' => 'projects_id', 'FROM' => ProjectClosure::TABLE, 'WHERE' => ['requester_id' => $uid]])]] : [['p.id' => 0]],
            'projetos.gerente' => [['p.users_id' => $uid]],
            'chamados.solicitante', 'melhorias.solicitante' => $actor(1),
            'chamados.responsavel', 'melhorias.responsavel' => $actor(2),
            'chamados.categoria' => [['t.itilcategories_id' => new QuerySubQuery(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['completename' => $like]])]],
            'chamados.modulo' => [['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => TicketCategories::MODULE_TABLE, 'WHERE' => ['module' => $like]])]],
            'melhorias.ferramenta' => [['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => ['tool' => $like]])]],
            'melhorias.modulo' => [['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => ['module' => $like]])]],
            'computadores.usuario', 'celulares.usuario' => [['c.users_id' => $uid]],
            'computadores.local', 'celulares.local' => [['l.completename' => $like]],
            'certificados.usuario' => [['c.id' => new QuerySubQuery(['SELECT' => 'certificates_id', 'FROM' => Certificates::INSTALLS, 'WHERE' => ['users_id' => $uid]])]],
            'certificados.nome' => [['c.name' => $like]],
            'impressoras.setor' => [['p.sector' => $like]],
            'impressoras.modelo' => [['p.model' => $like]],
            'impressoras.filial' => [['OR' => array_merge([['p.name' => $like], ['p.sector' => $like]], $DB->fieldExists('glpi_plugin_ativaprint_printers', 'branch') ? [['p.branch' => $like]] : [])]],
            default => [],
        };
        return ['where' => $where, 'txt' => ' e ' . mb_strtolower($f[0]) . ' ' . ($f[1] === 'pessoa' ? $who : '"' . self::e($value) . '"')];
    }

    /**
     * Valores conhecidos de um filtro de texto, para achar na pergunta sem a palavra
     * do filtro ("chamados de impressoras" = categoria, "melhorias de faturamento" = modulo).
     * @return list<string>
     */
    private static function dict(string $src, string $field): array
    {
        global $DB;
        static $cache = [];
        $key = $src . '.' . $field;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $out = [];
        $col = static function (string $table, string $column, array $where = []) use ($DB): array {
            if (!$DB->tableExists($table)) {
                return [];
            }
            $vals = [];
            foreach ($DB->request(['SELECT' => [$column], 'DISTINCT' => true, 'FROM' => $table, 'WHERE' => $where + [$column => ['<>', '']]]) as $r) {
                $vals[] = (string) $r[$column];
            }
            return $vals;
        };
        try {
            $out = match ($key) {
                'chamados.categoria' => $col('glpi_itilcategories', 'name'),
                'chamados.modulo', 'melhorias.modulo' => array_map(static fn ($m) => (string) preg_replace('/^\d+-/', '', $m), TicketCategories::MODULES),
                'melhorias.ferramenta' => array_merge(Improvements::TOOLS, $col(Improvements::TABLE, 'tool')),
                'computadores.local', 'celulares.local', 'usuarios.local', 'ramais.filial', 'impressoras.filial' => Branch::ORDER,
                'usuarios.setor' => $col('glpi_groups', 'name'),
                'usuarios.cargo' => $col('glpi_usertitles', 'name'),
                'ramais.setor' => array_values(array_unique(array_filter(array_map(static fn ($x) => (string) ($x['setor'] ?? ''), self::ramalList())))),
                'impressoras.setor' => $col('glpi_plugin_ativaprint_printers', 'sector'),
                'impressoras.modelo' => $col('glpi_plugin_ativaprint_printers', 'model'),
                'contratos.fornecedor', 'fornecedores.nome' => $col('glpi_suppliers', 'name', ['is_deleted' => 0]),
                'contratos.tipo' => $col('glpi_contracttypes', 'name'),
                'fornecedores.tipo' => $col('glpi_suppliertypes', 'name'),
                'fornecedores.cidade' => $col('glpi_suppliers', 'town', ['is_deleted' => 0]),
                default => [],
            };
        } catch (\Throwable $e) {
            $out = [];
        }
        return $cache[$key] = array_values(array_unique(array_filter($out, static fn ($v) => trim((string) $v) !== '')));
    }

    /** Pessoa que comeca na posicao $j (ate 4 palavras). @return array{len:int, id:int, many:array}|null */
    private static function personSpan(array $w, int $j): ?array
    {
        for ($len = min(4, count($w) - $j); $len >= 1; $len--) {
            $span = array_slice($w, $j, $len);
            if (in_array($span[0], self::ARTICLES, true) || in_array($span[0], self::vocab(), true) || in_array($span[0], self::GLUE, true)) {
                return null;
            }
            $hit = self::personOf($span);
            if ($hit['id'] > 0 || $hit['many'] !== []) {
                return ['len' => $len, 'id' => $hit['id'], 'many' => $hit['many']];
            }
        }
        return null;
    }

    /**
     * Pergunta direta, sem precisar ensinar: fonte + filtros (com ou sem a palavra
     * do filtro) + situacao + periodo. "melhorias do Carlos no Protheus",
     * "chamados abertos pelo Bruno na categoria Impressoras", "qual o e-mail do Bruno",
     * "quantos chamados estouraram o SLA este mes", "contratos que vencem este mes".
     * So responde se entendeu todas as palavras; com $multiOnly, so com 2 filtros ou mais.
     */
    private static function direct(string $n, int $me, bool $multiOnly): ?array
    {
        [$per, $w] = self::period(explode(' ', $n));
        $w = array_values(array_filter($w, static fn ($x) => $x !== ''));
        if ($w === []) {
            return null;
        }
        $src = self::sourceOf($w);
        if ($src === null) {
            // "quem e do setor comercial", "quem trabalha em limeira", "qual o telefone do Bruno"
            if (!self::sourceReady('usuarios') || (!in_array('quem', $w, true) && array_intersect($w, array_keys(self::ATTRS)) === [])) {
                return null;
            }
            $src = 'usuarios';
        }
        $fields = self::FIELDS[$src];
        $count = count($w);
        $used = array_fill(0, $count, false);
        $filters = [];
        $attr = '';
        $asker = false;
        // Fonte ("e-mail" e fonte e tambem o dado pedido)
        foreach ($w as $i => $x) {
            if (in_array($x, self::SOURCES[$src]['words'], true)) {
                $used[$i] = true;
                if ($src === 'usuarios' && isset(self::ATTRS[$x])) {
                    $attr = self::ATTRS[$x];
                }
            }
        }
        // Situacao ("abertos pelo X" e verbo, nao situacao)
        $status = '';
        foreach ($w as $i => $x) {
            foreach (array_intersect_key(self::STATUS, self::STATUS_BY_SOURCE[$src] ?? []) as $k => $st) {
                if (in_array($x, $st['words'], true)) {
                    if ($k === 'aberto' && in_array($w[$i + 1] ?? '', ['pelo', 'pela', 'por'], true) && in_array($x, ['aberto', 'abertos', 'aberta', 'abertas'], true)) {
                        $asker = true;
                    } elseif ($status === '') {
                        $status = $k;
                    }
                    $used[$i] = true;
                }
            }
        }
        $skipStart = array_merge(self::ARTICLES, ['no', 'na', 'nos', 'nas', 'em', 'pelo', 'pela', 'por', 'igual', 'chamado', 'chamada']);
        // 1) com a palavra do filtro: "categoria impressoras", "solicitante Bruno", "setor do Bruno" (= dado do Bruno)
        for ($i = 0; $i < $count; $i++) {
            if ($used[$i]) {
                continue;
            }
            foreach ($fields as $k => $f) {
                if (!in_array($w[$i], $f[2], true) || isset($filters[$k])) {
                    continue;
                }
                $j = $i + 1;
                while ($j < $count && in_array($w[$j], $skipStart, true)) {
                    $j++;
                }
                $hit = $j < $count ? self::personSpan($w, $j) : null;
                if ($f[1] !== 'pessoa' && $hit !== null && isset(self::ATTRS[$w[$i]]) && in_array($src, ['usuarios', 'fornecedores'], true)) {
                    // "setor do Bruno": quer o setor da pessoa
                    $attr = self::ATTRS[$w[$i]];
                    $used[$i] = true;
                    break;
                }
                if ($f[1] === 'pessoa') {
                    if ($j < $count && in_array($w[$j], self::ME_WORDS, true)) {
                        $filters[$k] = 'eu';
                        $used[$i] = $used[$j] = true;
                    } elseif ($hit !== null) {
                        $filters[$k] = $hit['id'] > 0 ? '@' . $hit['id'] : implode(' ', array_slice($w, $j, $hit['len']));
                        for ($x = $i; $x < $j + $hit['len']; $x++) {
                            $used[$x] = true;
                        }
                    }
                    break;
                }
                if ($f[1] === 'numero') {
                    if ($j < $count && preg_match('/^\d{2,}$/', $w[$j])) {
                        $filters[$k] = $w[$j];
                        for ($x = $i; $x <= $j; $x++) {
                            $used[$x] = true;
                        }
                    }
                    break;
                }
                // Texto: ate um verbo, outra palavra conhecida ou o fim (ate 4 palavras)
                $stop = array_merge(self::VALUE_END, self::GLUE, ['e', 'com', 'sem', 'que'], self::SOURCES[$src]['words']);
                foreach ($fields as $f2) {
                    $stop = array_merge($stop, $f2[2]);
                }
                foreach (self::STATUS as $st) {
                    $stop = array_merge($stop, $st['words']);
                }
                $end = $j;
                while ($end < $count && $end - $j < 4 && !in_array($w[$end], $stop, true) && !$used[$end]) {
                    $end++;
                }
                if ($end > $j) {
                    $filters[$k] = implode(' ', array_slice($w, $j, $end - $j));
                    for ($x = $i; $x < $end; $x++) {
                        $used[$x] = true;
                    }
                } elseif (isset(self::ATTRS[$w[$i]]) && in_array($src, ['usuarios', 'fornecedores'], true)) {
                    $attr = self::ATTRS[$w[$i]];
                    $used[$i] = true;
                }
                break;
            }
        }
        // 2) valores conhecidos sem a palavra do filtro ("chamados de impressoras", "melhorias do faturamento")
        foreach ($fields as $k => $f) {
            if ($f[1] !== 'texto' || isset($filters[$k])) {
                continue;
            }
            $best = null;
            foreach (self::dict($src, $k) as $val) {
                $vw = self::words($val);
                $vw = array_values(array_filter($vw, static fn ($x) => !in_array($x, ['ltda', 'me', 'sa', 'eireli', 'epp'], true)));
                $tries = [$vw];
                if (in_array($k, ['fornecedor', 'nome'], true) && count($vw) > 1) {
                    $tries[] = [$vw[0]]; // "Dell" acha "Dell Computadores do Brasil"
                }
                foreach ($tries as $tw) {
                    $len = count($tw);
                    if ($len === 0 || ($len === 1 && mb_strlen($tw[0]) < 4) || ($len === 1 && in_array($tw[0], self::vocab(), true) && !in_array($tw[0], ['impressora', 'impressoras'], true))) {
                        continue;
                    }
                    for ($i = 0; $i + $len <= $count; $i++) {
                        if (array_slice($w, $i, $len) === $tw && !in_array(true, array_slice($used, $i, $len), true) && ($best === null || $len > $best['len'])) {
                            $best = ['i' => $i, 'len' => $len, 'value' => $len === count($vw) ? $val : implode(' ', $tw)];
                        }
                    }
                }
            }
            if ($best !== null) {
                $filters[$k] = $best['value'];
                for ($x = $best['i']; $x < $best['i'] + $best['len']; $x++) {
                    $used[$x] = true;
                }
            }
        }
        // 3) pessoas sem a palavra do filtro ("melhorias do Carlos") e "meus"/"eu"
        $pFields = array_keys(array_filter($fields, static fn ($f) => $f[1] === 'pessoa'));
        $verbW = $asker ? array_merge($w, ['abriu']) : $w;
        for ($i = 0; $i < $count && $pFields !== []; $i++) {
            if ($used[$i]) {
                continue;
            }
            if (in_array($w[$i], self::ME_WORDS, true)) {
                $pf = self::personField($src, $me, $verbW);
                if (!isset($filters[$pf])) {
                    $filters[$pf] = 'eu';
                }
                $used[$i] = true;
                continue;
            }
            $hit = self::personSpan($w, $i);
            if ($hit === null) {
                continue;
            }
            $pf = self::personField($src, $hit['id'], $verbW);
            if (isset($filters[$pf])) {
                $free = array_values(array_diff($pFields, array_keys($filters)));
                if ($free === []) {
                    continue;
                }
                $pf = $free[0];
            }
            $filters[$pf] = $hit['id'] > 0 ? '@' . $hit['id'] : implode(' ', array_slice($w, $i, $hit['len']));
            for ($x = $i; $x < $i + $hit['len']; $x++) {
                $used[$x] = true;
            }
            $i += $hit['len'] - 1;
        }
        // Dado pedido ("e-mail", "telefone") sem ter virado filtro
        foreach ($w as $i => $x) {
            if (!$used[$i] && isset(self::ATTRS[$x]) && in_array($src, ['usuarios', 'fornecedores'], true)) {
                $attr = $attr !== '' ? $attr : self::ATTRS[$x];
                $used[$i] = true;
            }
        }
        // Tudo entendido? Palavra que sobra = nao e pergunta direta
        $skip = array_merge(self::ARTICLES, self::FILLERS, self::ASK_FIRST, self::VALUE_END, self::COUNT_WORDS, self::LIST_WORDS, self::AVG_WORDS,
            self::FOLLOW_SKIP, self::ME_WORDS, self::ASKER_VERBS, self::DOER_VERBS, self::GLUE, ['quem', 'quais', 'mostrar', 'liste', 'ver', 'veja']);
        foreach (self::SOURCES as $sx) {
            $skip = array_merge($skip, $sx['words']);
        }
        foreach ($w as $i => $x) {
            if (!$used[$i] && !in_array($x, $skip, true)) {
                return null;
            }
        }
        if ($multiOnly && count($filters) < 2) {
            return null;
        }
        if ($filters === [] && $status === '' && $per === null && $attr === '' && array_intersect($w, array_merge(self::COUNT_WORDS, self::LIST_WORDS, self::AVG_WORDS, ['quais'])) === []) {
            return null; // so o nome da fonte: deixa para o resto
        }
        $op = array_intersect($w, self::AVG_WORDS) !== [] && in_array($src, ['chamados', 'melhorias'], true) ? 'media'
            : (array_intersect($w, ['quantos', 'quantas', 'quantidade', 'numero', 'total']) !== [] ? 'contar' : 'listar');
        // Filtro principal: o de pessoa primeiro (tem o "Qual delas?")
        uksort($filters, static fn ($a, $b) => [($fields[$a][1] ?? '') === 'pessoa' ? 0 : 1] <=> [($fields[$b][1] ?? '') === 'pessoa' ? 0 : 1]);
        $main = array_key_first($filters);
        $value = $main !== null ? (string) $filters[$main] : '';
        $recipe = ['fonte' => $src, 'filtro' => (string) $main, 'valor' => $main === null ? '' : ($value === 'eu' ? 'eu' : '{' . $fields[$main][1] . '}'), 'situacao' => $status, 'resultado' => $op];
        $extra = [];
        foreach ($filters as $k => $v) {
            if ($k !== $main) {
                $extra[] = ['filtro' => $k, 'valor' => (string) $v];
            }
        }
        if ($extra !== []) {
            $recipe['extra'] = $extra;
        }
        if ($attr !== '') {
            $recipe['atributo'] = $attr;
        }
        self::remember($n, '', '', false);
        [$html, $chips] = self::answerRecipe($recipe, $value, $me, '', 'Entendi: ' . self::describePlain($recipe, $value, $per) . '.', $per);
        return [$html, $chips === [] ? ['Não era isso'] : $chips];
    }

    /**
     * Itens das fontes lidas inteiras (poucos registros): usuarios, contratos e fornecedores.
     * @return list<array{name:string, url:string, sub:string, f:array<string,string>, uid:int, status:list<string>, date:string, card:array<string,string>}>
     */
    private static function items(string $source): array
    {
        global $DB;
        static $cache = [];
        if (isset($cache[$source])) {
            return $cache[$source];
        }
        $out = [];
        if ($source === 'usuarios') {
            $groups = [];
            foreach ($DB->request(['SELECT' => ['gu.users_id', 'g.name'], 'FROM' => 'glpi_groups_users AS gu', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]]]) as $g) {
                $groups[(int) $g['users_id']][] = (string) $g['name'];
            }
            $emails = [];
            foreach ($DB->request(['SELECT' => ['users_id', 'email'], 'FROM' => 'glpi_useremails', 'ORDER' => ['is_default DESC', 'id ASC']]) as $m) {
                $emails[(int) $m['users_id']] ??= (string) $m['email'];
            }
            $ramais = self::sourceReady('ramais') ? self::ramalList() : [];
            foreach ($DB->request([
                'SELECT' => ['u.id', 'u.name', 'u.firstname', 'u.realname', 'u.phone', 'u.mobile', 'u.date_creation', 'l.completename AS loc', 't.name AS title'],
                'FROM' => 'glpi_users AS u',
                'LEFT JOIN' => ['glpi_locations AS l' => ['ON' => ['u' => 'locations_id', 'l' => 'id']], 'glpi_usertitles AS t' => ['ON' => ['u' => 'usertitles_id', 't' => 'id']]],
                'WHERE' => ['u.is_deleted' => 0, 'u.is_active' => 1, 'NOT' => ['u.name' => 'jarbas']],
                'ORDER' => ['u.firstname', 'u.realname'],
            ]) as $u) {
                $id = (int) $u['id'];
                $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
                if ($full === '') {
                    continue; // so login, sem nome
                }
                $name = UserNames::clean($full);
                $loc = trim((string) preg_replace('/^.*>\s*/', '', (string) $u['loc']));
                $grp = implode(', ', $groups[$id] ?? []);
                // Ramal pelo nome e sobrenome (a mesma regra da pergunta de ramal)
                $ramal = '';
                $nw = self::words($name);
                foreach ($ramais as $x) {
                    $rw = self::words((string) ($x['pessoa'] ?? '') . ' ' . (string) ($x['nome'] ?? ''));
                    if ($nw !== [] && in_array($nw[0], $rw, true) && array_intersect(array_slice($nw, 1), $rw) !== []) {
                        $ramal = (string) $x['ramal'];
                        break;
                    }
                }
                $out[] = [
                    'name' => $name, 'url' => UserPage::url($id), 'uid' => $id, 'status' => [], 'date' => (string) ($u['date_creation'] ?? ''),
                    'sub' => implode(' · ', array_filter([(string) $u['title'], $grp, $loc, $emails[$id] ?? ''])),
                    'f' => ['pessoa' => $name, 'setor' => $grp, 'local' => (string) $u['loc'], 'cargo' => (string) $u['title']],
                    'card' => ['E-mail' => $emails[$id] ?? '', 'Telefone' => (string) $u['phone'], 'Celular' => (string) $u['mobile'], 'Ramal' => $ramal,
                        'Cargo' => (string) $u['title'], 'Setor' => $grp, 'Local' => $loc],
                ];
            }
        } elseif ($source === 'contratos') {
            $opt = SupplierPage::contractOptions();
            $where = ['is_deleted' => 0, 'is_template' => 0];
            $ent = getEntitiesRestrictCriteria('glpi_contracts', '', '', true);
            $rows = [];
            foreach ($DB->request(['FROM' => 'glpi_contracts', 'WHERE' => $ent === [] ? $where : [$where, $ent], 'ORDER' => 'name']) as $row) {
                $rows[(int) $row['id']] = $row;
            }
            $sup = [];
            if ($rows !== []) {
                foreach ($DB->request(['SELECT' => ['cs.contracts_id', 's.name'], 'FROM' => 'glpi_contracts_suppliers AS cs', 'INNER JOIN' => ['glpi_suppliers AS s' => ['ON' => ['cs' => 'suppliers_id', 's' => 'id']]],
                    'WHERE' => ['cs.contracts_id' => array_keys($rows), 's.is_deleted' => 0]]) as $x) {
                    $sup[(int) $x['contracts_id']][] = (string) $x['name'];
                }
            }
            // Encerrado = status Encerrada/Encerrado, Rescindido ou Cancelado (como na lista de contratos)
            $closed = [];
            foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_states']) as $st) {
                foreach (explode('>', (string) $st['completename']) as $part) {
                    if (preg_match('/^(encerrad|rescindid|cancelad)/u', mb_strtolower(trim($part))) === 1) {
                        $closed[(int) $st['id']] = true;
                    }
                }
            }
            foreach ($rows as $id => $row) {
                $c = SupplierPage::contractRow($row, $opt['types'], $opt['states'], $opt['locations'], $opt['renewals']);
                $begin = (string) ($row['begin_date'] ?? '');
                $end = $begin !== '' && (int) $row['duration'] > 0 ? date('Y-m-d', (int) strtotime($begin . ' +' . (int) $row['duration'] . ' months')) : '';
                $tone = $c['situation']['tone'];
                $status = isset($closed[(int) $row['states_id']]) ? ['fechado'] : match ($tone) { 'red' => ['atrasado'], 'orange' => ['vencendo', 'aberto'], default => ['aberto'] };
                $supTxt = implode(', ', $sup[$id] ?? []);
                $out[] = [
                    'name' => (string) $row['name'] . ((string) $row['num'] !== '' ? ' (' . $row['num'] . ')' : ''), 'url' => ContractPage::url($id), 'uid' => 0,
                    'status' => $status, 'date' => $end,
                    'sub' => implode(' · ', array_filter([$supTxt, $c['type_label'], in_array('fechado', $status, true) ? 'Encerrado' : $c['situation']['label']])),
                    'f' => ['fornecedor' => $supTxt, 'tipo' => $c['type_label'], 'nome' => (string) $row['name'] . ' ' . (string) $row['num']],
                    'card' => ['Fornecedor' => $supTxt, 'Tipo' => $c['type_label'], 'Início' => $c['begin_text'], 'Fim' => $c['end_text'], 'Situação' => $c['situation']['label'], 'Número' => (string) $row['num']],
                ];
            }
        } elseif ($source === 'fornecedores') {
            $where = ['s.is_deleted' => 0, 's.is_template' => 0];
            $ent = getEntitiesRestrictCriteria('s', '', '', true);
            $nContracts = [];
            foreach ($DB->request(['SELECT' => ['suppliers_id', new QueryExpression('COUNT(*) AS n')], 'FROM' => 'glpi_contracts_suppliers', 'GROUPBY' => 'suppliers_id']) as $x) {
                $nContracts[(int) $x['suppliers_id']] = (int) $x['n'];
            }
            foreach ($DB->request(['SELECT' => ['s.id', 's.name', 's.phonenumber', 's.email', 's.website', 's.town', 's.date_creation', 'st.name AS type'], 'FROM' => 'glpi_suppliers AS s',
                'LEFT JOIN' => ['glpi_suppliertypes AS st' => ['ON' => ['s' => 'suppliertypes_id', 'st' => 'id']]], 'WHERE' => $ent === [] ? $where : [$where, $ent], 'ORDER' => 's.name']) as $x) {
                $id = (int) $x['id'];
                $out[] = [
                    'name' => (string) $x['name'], 'url' => SupplierPage::url($id), 'uid' => 0, 'status' => [], 'date' => (string) ($x['date_creation'] ?? ''),
                    'sub' => implode(' · ', array_filter([(string) $x['type'], (string) $x['town'], (string) $x['phonenumber'], (string) $x['email']])),
                    'f' => ['nome' => (string) $x['name'], 'tipo' => (string) $x['type'], 'cidade' => (string) $x['town']],
                    'card' => ['Telefone' => (string) $x['phonenumber'], 'E-mail' => (string) $x['email'], 'Site' => (string) $x['website'], 'Cidade' => (string) $x['town'],
                        'Tipo' => (string) $x['type'], 'Contratos' => isset($nContracts[$id]) ? (string) $nContracts[$id] : ''],
                ];
            }
        }
        return $cache[$source] = $out;
    }

    /** Consulta nas fontes lidas inteiras (usuarios, contratos, fornecedores). @return array{lead:string, html:string} */
    private static function runList(string $source, array $r, string $field, string $value, int $userId, string $who, int $me, array $extra): array
    {
        $label = self::SOURCES[$source]['label'];
        $status = (string) ($r['situacao'] ?? '');
        if ($status !== '' && !isset(self::STATUS_BY_SOURCE[$source][$status])) {
            $status = '';
        }
        $per = is_array($r['periodo'] ?? null) ? $r['periodo'] : null;
        try {
            $items = self::items($source);
        } catch (\Throwable $e) {
            return ['lead' => '', 'html' => '<div class="jn-note">Não consegui ler ' . self::e(mb_strtolower($label)) . ' agora.</div>'];
        }
        $filters = $field !== '' ? [['filtro' => $field, 'valor' => $value, 'uid' => $userId]] : [];
        $txt = '';
        foreach ($extra as $x) {
            $uid = 0;
            if ((self::FIELDS[$source][$x['filtro']][1] ?? '') === 'pessoa') {
                [$uid, $err] = self::personId((string) $x['valor'], $me);
                if ($uid <= 0) {
                    return ['lead' => '', 'html' => '<div class="jn-note">' . $err . '</div>'];
                }
            }
            $filters[] = ['filtro' => (string) $x['filtro'], 'valor' => (string) $x['valor'], 'uid' => $uid];
        }
        foreach ($filters as $i => $f) {
            $isPerson = (self::FIELDS[$source][$f['filtro']][1] ?? '') === 'pessoa';
            $items = array_values(array_filter($items, static fn ($it) => $isPerson ? $it['uid'] === $f['uid']
                : str_contains(self::norm((string) ($it['f'][$f['filtro']] ?? '')), self::norm($f['valor']))));
            $fl = mb_strtolower(self::FIELDS[$source][$f['filtro']][0] ?? $f['filtro']);
            $txt .= ($i === 0 ? ' com ' : ' e ') . $fl . ' ' . ($isPerson ? ($f['uid'] === $me ? 'você' : '<b>' . self::e($i === 0 ? $who : (self::people()[$f['uid']]['name'] ?? '')) . '</b>') : '"' . self::e($f['valor']) . '"');
        }
        if ($status !== '') {
            $items = array_values(array_filter($items, static fn ($it) => in_array($status, $it['status'], true)));
        } elseif ($source === 'contratos') {
            $items = array_values(array_filter($items, static fn ($it) => !in_array('fechado', $it['status'], true))); // encerrados so pedindo
        }
        $perTxt = '';
        if ($per !== null) {
            $from = substr($per['from'], 0, 10);
            $to = substr($per['to'], 0, 10);
            $items = array_values(array_filter($items, static fn ($it) => $it['date'] !== '' && substr($it['date'], 0, 10) >= $from && substr($it['date'], 0, 10) < $to));
            $perTxt = ($source === 'contratos' ? ' que terminam ' : ' cadastrados ') . $per['label'];
        }
        $what = mb_strtolower($label) . ($status !== '' ? ' ' . self::statusLabel($source, $status) : '');
        if (($r['resultado'] ?? '') === 'ranking') {
            $g = (string) ($r['agrupar'] ?? '');
            $cnt = [];
            foreach ($items as $it) {
                foreach (array_filter(array_map('trim', explode(',', (string) ($it['f'][$g] ?? '')))) as $k) {
                    $cnt[$k] = ($cnt[$k] ?? 0) + 1;
                }
            }
            ($r['ordem'] ?? 'desc') === 'asc' ? asort($cnt) : arsort($cnt);
            $rows = [];
            foreach (array_slice($cnt, 0, max(1, min(20, (int) ($r['limite'] ?? 5))), true) as $k => $v) {
                $rows[] = ['label' => (string) $k, 'v' => (float) $v, 'n' => 0, 'user' => 0];
            }
            return self::rankHtml($source, $r, $rows, $what . strip_tags($txt), $perTxt);
        }
        $count = count($items);
        $attr = (string) ($r['atributo'] ?? '');
        // Um so (a pessoa ou o fornecedor da pergunta): cartao com os dados
        $byOne = $filters !== [] && in_array($filters[0]['filtro'], ['pessoa', 'nome'], true) && ($source !== 'contratos');
        if ($count === 1 && ($byOne || $attr !== '')) {
            $it = $items[0];
            $card = array_filter($it['card'], static fn ($v) => trim((string) $v) !== '');
            $lead = '';
            if ($attr !== '') {
                $keys = $attr === 'Telefone' ? ['Telefone', 'Celular', 'Ramal'] : [$attr];
                $vals = [];
                foreach ($keys as $k) {
                    if (($card[$k] ?? '') !== '') {
                        $vals[] = ($attr === 'Telefone' && $k !== 'Telefone' ? mb_strtolower($k) . ' ' : '') . '<b>' . self::e($card[$k]) . '</b>';
                    }
                }
                $whose = $it['uid'] === $me ? 'Seu ' . mb_strtolower($attr) : mb_strtolower($attr) . ' de <b>' . self::e($it['name']) . '</b>';
                $whose = $attr === 'E-mail' ? ($it['uid'] === $me ? 'Seu e-mail' : 'O e-mail de <b>' . self::e($it['name']) . '</b>') : ($it['uid'] === $me ? $whose : 'O ' . $whose);
                $lead = $vals === [] ? '<p>Não tenho ' . self::e(mb_strtolower($attr)) . ' de <b>' . self::e($it['name']) . '</b> no GLPI.</p>'
                    : '<p>' . $whose . ($attr === 'Setor' || $attr === 'Local' || $attr === 'Cidade' ? ': ' : ' é ') . implode(', ', $vals) . '.</p>';
            }
            $html = '<div class="jn-res"><div class="jn-num"><span><a href="' . self::e($it['url']) . '"><b style="font-size:15px">' . self::e($it['name']) . '</b></a></span></div><ul class="jn-list">';
            foreach ($card as $k => $v) {
                $html .= '<li><small>' . self::e($k) . '</small>' . self::e((string) $v) . '</li>';
            }
            return ['lead' => $lead, 'html' => $html . '</ul></div>'];
        }
        if ($attr !== '' && $count > 1) {
            $lead = '<p>Achei <b>' . $count . '</b> ' . self::e($what) . strip_tags($txt) . '. Diga de qual você quer ' . self::e(mb_strtolower($attr)) . ':</p>';
        } else {
            $lead = '<p>' . ($count === 0 ? 'Não encontrei ' . self::e($what) : 'Encontrei <b>' . $count . '</b> ' . self::e($what)) . $txt . self::e($perTxt) . '.</p>';
        }
        $html = '<div class="jn-res"><div class="jn-num"><b>' . $count . '</b><span>' . self::e(ucfirst($what)) . '</span></div>';
        if ($items !== []) {
            $html .= '<ul class="jn-list' . (($r['resultado'] ?? '') === 'contar' ? ' is-fold' : '') . '">';
            foreach (array_slice($items, 0, 15) as $it) {
                $html .= '<li><a href="' . self::e($it['url']) . '">' . self::e($it['name']) . '</a>' . ($it['sub'] !== '' ? '<small>' . self::e($it['sub']) . '</small>' : '') . '</li>';
            }
            $html .= '</ul>' . ($count > 15 ? '<div class="jn-more">mostrando 15 de ' . $count . '</div>' : '');
        }
        return ['lead' => $lead, 'html' => $html . '</div>'];
    }

    /**
     * Escala do plantao (sabados): "quem esta de plantao sabado?", "quem e o plantonista dia 19/12?",
     * "quando e meu plantao?", "quando o Bruno esta de plantao?", "qual a escala do plantao?".
     */
    private static function shiftAsk(string $n, int $me): ?array
    {
        global $DB;
        $w = explode(' ', $n);
        if (array_intersect($w, ['plantao', 'plantoes', 'plantonista', 'plantonistas', 'escala']) === []) {
            return null;
        }
        if (!$DB->tableExists(ShiftSchedule::TABLE)) {
            return ['A escala do plantão ainda não foi montada.', []];
        }
        $link = '<div class="jn-src"><i class="ti ti-calendar"></i> <a href="' . self::e(Shell::url('/front/shift.php')) . '">Diário do plantão e escala</a></div>';
        $nameOf = static fn (int $id): string => self::people()[$id]['name'] ?? UserNames::clean((string) getUserName($id));
        $fmt = static fn (string $d): string => date('d/m', (int) strtotime($d));
        $today = date('Y-m-d');

        // Quando a pessoa esta de plantao
        if (in_array('quando', $w, true) || preg_match('/\b(meus|minhas) plantoes\b/', $n) === 1) {
            $uid = $me;
            if (array_intersect($w, self::ME_WORDS) === []) {
                foreach ($w as $i => $x) {
                    $hit = self::personSpan($w, $i);
                    if ($hit !== null) {
                        if ($hit['id'] <= 0) {
                            return ['Achei mais de uma pessoa com esse nome: ' . self::e(implode(', ', array_slice($hit['many'], 0, 5))) . '. Pergunte de novo com o sobrenome.', []];
                        }
                        $uid = $hit['id'];
                        break;
                    }
                }
            }
            $days = [];
            foreach ($DB->request(['SELECT' => ['day'], 'FROM' => ShiftSchedule::TABLE, 'WHERE' => ['users_id' => $uid, 'day' => ['>=', $today]], 'ORDER' => 'day', 'LIMIT' => 5]) as $r) {
                $days[] = (string) $r['day'];
            }
            $who = $uid === $me ? 'Você' : '<b>' . self::e($nameOf($uid)) . '</b>';
            if ($days === []) {
                return ['<p>' . $who . ' não está na escala dos próximos sábados.</p>' . $link, []];
            }
            $first = $days[0] === $today ? 'hoje (' . $fmt($days[0]) . ')' : 'no sábado ' . $fmt($days[0]);
            $rest = array_map($fmt, array_slice($days, 1));
            return ['<p>' . ($uid === $me ? 'Seu próximo plantão é ' : 'O próximo plantão de ' . $who . ' é ') . '<b>' . $first . '</b>'
                . ($rest !== [] ? '; depois ' . implode(', ', $rest) : '') . '.</p>' . $link, []];
        }

        // Dia pedido: "19/12", "hoje", "amanha"; sem dia = o proximo sabado (hoje, se for sabado)
        $t = strtotime('today');
        $day = (int) date('w', $t) === 6 ? $t : strtotime('next saturday', $t);
        $asked = false;
        if (preg_match('/\b(\d{1,2}) (\d{1,2})(?: (\d{4}))?\b/', $n, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $y = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) date('Y');
            $day = (int) mktime(0, 0, 0, (int) $m[2], (int) $m[1], $y);
            if (!isset($m[3]) && $day < $t - 86400 * 60) {
                $day = (int) mktime(0, 0, 0, (int) $m[2], (int) $m[1], $y + 1);
            }
            $asked = true;
        } elseif (in_array('hoje', $w, true)) {
            $day = $t;
            $asked = true;
        } elseif (in_array('amanha', $w, true)) {
            $day = $t + 86400;
            $asked = true;
        } elseif ((int) date('w', $t) === 6 && preg_match('/\b(proximo sabado|sabado que vem)\b/', $n) === 1) {
            $day = $t + 7 * 86400;
        }
        // "qual a escala": os proximos sabados
        if (!$asked && in_array('escala', $w, true) && preg_match('/\bsabado\b/', $n) !== 1) {
            $html = '<p>Escala dos próximos sábados:</p><div class="jn-res"><ul class="jn-list">';
            foreach (array_slice(ShiftSchedule::upcoming(), 0, 6) as $u) {
                $html .= '<li>' . self::e($u['label']) . ' <small>' . self::e($u['when']) . ' · ' . ($u['people'] === [] ? 'ninguém na escala' : self::e(implode(', ', $u['people']))) . '</small></li>';
            }
            return [$html . '</ul></div>' . $link, []];
        }
        $note = '';
        if ((int) date('w', $day) !== 6) {
            $sat = (int) date('w', $day) === 0 ? $day - 86400 : strtotime('next saturday', $day);
            $note = 'O plantão é só aos sábados (' . $fmt(date('Y-m-d', $day)) . ' não é sábado). ';
            $day = $sat;
        }
        $d = date('Y-m-d', $day);
        $people = ShiftSchedule::people([$d])[$d] ?? [];
        $when = $d === $today ? 'Hoje (' . $fmt($d) . ')' : 'No sábado ' . $fmt($d);
        if ($people === []) {
            return ['<p>' . $note . 'Ainda não tem ninguém na escala ' . ($d === $today ? 'de hoje' : 'do sábado ' . $fmt($d)) . '.</p>' . $link, []];
        }
        $names = array_map(static fn ($x) => '<b>' . self::e((string) $x) . '</b>', array_values($people));
        $last = array_pop($names);
        return ['<p>' . $note . $when . ' o plantão é de ' . ($names === [] ? $last : implode(', ', $names) . ' e ' . $last) . (isset($people[$me]) ? ' (você está na escala)' : '') . '.</p>' . $link, []];
    }

    // ---------------------------------------------------------------- ranking

    /**
     * Ranking sem precisar ensinar: "quem mais abriu chamados", "top 5 atendentes
     * por nota", "qual categoria tem mais chamados", "qual filial tem mais
     * impressoras offline", "quem tem a pior nota nas melhorias".
     */
    private static function rankAsk(string $n, int $me): ?array
    {
        $w0 = explode(' ', $n);
        $isRank = in_array('ranking', $w0, true)
            || preg_match('/\btop \d+\b|^quem (mais|menos)\b|^quem (tem|teve|esta com|ficou com) (a |o |as |os )?(mais|menos|maior|menor|melhor|pior|melhores|piores)\b|^(qual|quais|que)\b.*\b(mais|menos|melhor|melhores|pior|piores|maior|menor)\b|\b(melhor|pior|melhores|piores) (nota|notas|media|avaliacao|avaliacoes)\b/', $n) === 1;
        if (!$isRank) {
            return null;
        }
        [$per, $w] = self::period($w0);
        $avg = array_intersect($w, self::AVG_WORDS) !== [] || preg_match('/\b(melhor|pior|melhores|piores) (atendente|atendentes|tecnico|tecnicos|responsavel)\b/', $n) === 1;
        $src = self::sourceOf($w);
        if ($src === null && $avg) {
            $src = 'chamados'; // "qual atendente tem a melhor nota"
        }
        if ($src === null) {
            return null;
        }
        if ($avg && !in_array($src, ['chamados', 'melhorias'], true)) {
            $avg = false;
        }
        $stWords = array_map(static fn ($x) => $x['words'], array_intersect_key(self::STATUS, self::STATUS_BY_SOURCE[$src] ?? []));
        $recipe = [
            'fonte' => $src, 'filtro' => '', 'valor' => '', 'situacao' => (string) self::firstOf($w, $stWords), 'resultado' => 'ranking',
            'agrupar' => self::rankGroup($src, $w),
            'ordem' => preg_match('/\b(menos|pior|piores|menor)\b/', $n) === 1 ? 'asc' : 'desc',
            'limite' => preg_match('/\b(?:top|primeiros|ultimos) (\d{1,2})\b|\b(\d{1,2}) (?:primeiros|maiores|menores|melhores|piores)\b/', $n, $m) === 1 ? max(1, min(20, (int) ($m[1] !== '' ? $m[1] : $m[2]))) : 5,
            'medida' => $avg ? 'media' : 'contar',
        ];
        if ($recipe['agrupar'] === '') {
            return ['Entendi que é um ranking de <b>' . self::e(mb_strtolower(self::SOURCES[$src]['label'])) . '</b>, mas não sei agrupar por isso. Dá para agrupar por: '
                . self::e(implode(', ', self::rankFields($src))) . '.', []];
        }
        return self::answerRecipe($recipe, '', $me, '', '', $per);
    }

    /** Filtros que servem para agrupar (numero do ramal nao). @return list<string> */
    private static function rankFields(string $src): array
    {
        $out = [];
        foreach (self::FIELDS[$src] ?? [] as $k => $f) {
            if ($f[1] !== 'numero' && !($src === 'ramais' && $k === 'pessoa') && !($k === 'nome' && in_array($src, ['certificados', 'contratos', 'fornecedores'], true))
                && !($src === 'usuarios' && $k === 'pessoa')) {
                $out[$k] = mb_strtolower($f[0]);
            }
        }
        return $out;
    }

    /** Por onde agrupar: palavra do filtro na pergunta, senao "quem" = pessoa (pelo verbo), senao o padrao da fonte. */
    private static function rankGroup(string $src, array $w): string
    {
        $fields = self::rankFields($src);
        $hit = self::firstOf($w, array_intersect_key(array_map(static fn ($f) => $f[2], self::FIELDS[$src]), $fields));
        if ($hit !== null) {
            return $hit;
        }
        $asker = array_intersect($w, self::ASKER_VERBS) !== [];
        return match ($src) {
            'chamados', 'melhorias' => $asker ? 'solicitante' : 'responsavel',
            'projetos' => $asker ? 'solicitante' : 'gerente',
            'computadores', 'celulares' => in_array('quem', $w, true) ? 'usuario' : 'local',
            'ramais' => isset($fields['setor']) && in_array('setor', $w, true) ? 'setor' : 'filial',
            'impressoras' => 'filial',
            'certificados' => 'usuario',
            'usuarios' => 'setor',
            'contratos' => 'fornecedor',
            'fornecedores' => 'tipo',
            default => (string) array_key_first($fields),
        };
    }

    /**
     * Executa o ranking sobre a consulta ja filtrada (fonte, situacao, periodo).
     * @return array{lead:string, html:string}
     */
    private static function rank(string $source, array $r, array $where, array $left, array $inner, string $what, string $perTxt): array
    {
        global $DB;
        $group = (string) ($r['agrupar'] ?? '');
        $desc = ($r['ordem'] ?? 'desc') !== 'asc';
        $limit = max(1, min(20, (int) ($r['limite'] ?? 5)));
        $avg = ($r['medida'] ?? '') === 'media' && in_array($source, ['chamados', 'melhorias'], true);
        [$from, $alias] = match ($source) {
            'projetos' => ['glpi_projects', 'p'],
            'chamados', 'melhorias' => ['glpi_tickets', 't'],
            'computadores' => ['glpi_computers', 'c'],
            'celulares' => ['glpi_phones', 'c'],
            'certificados' => ['glpi_certificates', 'c'],
            'impressoras' => ['glpi_plugin_ativaprint_printers', 'p'],
            default => ['', ''],
        };
        if ($from === '' || !isset(self::rankFields($source)[$group])) {
            return ['lead' => '<p>Não sei montar esse ranking.</p>', 'html' => ''];
        }
        $user = false;
        $key = '';
        if (in_array($source, ['chamados', 'melhorias'], true) && in_array($group, ['solicitante', 'responsavel'], true)) {
            $inner['glpi_tickets_users AS tu'] = ['ON' => ['tu' => 'tickets_id', 't' => 'id']];
            $where['tu.type'] = $group === 'solicitante' ? 1 : 2;
            [$key, $user] = ['tu.users_id', true];
        } elseif ($group === 'categoria') {
            $left['glpi_itilcategories AS ic'] = ['ON' => ['ic' => 'id', 't' => 'itilcategories_id']];
            $key = 'ic.completename';
        } elseif ($group === 'ferramenta' || $group === 'modulo') {
            $inner[Improvements::TABLE . ' AS im'] = ['ON' => ['im' => 'tickets_id', 't' => 'id']];
            $key = $group === 'ferramenta' ? 'im.tool' : 'im.module';
        } elseif ($source === 'projetos' && $group === 'gerente') {
            [$key, $user] = ['p.users_id', true];
        } elseif ($source === 'projetos' && $group === 'solicitante') {
            if (!$DB->tableExists(ProjectClosure::TABLE)) {
                return ['lead' => '<p>Ainda não há solicitantes cadastrados nos projetos.</p>', 'html' => ''];
            }
            $inner[ProjectClosure::TABLE . ' AS pc'] = ['ON' => ['pc' => 'projects_id', 'p' => 'id']];
            [$key, $user] = ['pc.requester_id', true];
        } elseif ($group === 'usuario' && $source === 'certificados') {
            $inner[Certificates::INSTALLS . ' AS ins'] = ['ON' => ['ins' => 'certificates_id', 'c' => 'id']];
            [$key, $user] = ['ins.users_id', true];
        } elseif ($group === 'usuario') {
            [$key, $user] = ['c.users_id', true];
        } elseif ($group === 'local') {
            $key = 'l.completename';
        } elseif ($source === 'impressoras') {
            $key = match ($group) {
                'setor' => 'p.sector',
                'modelo' => 'p.model',
                default => $DB->fieldExists($from, 'branch') ? 'p.branch' : 'p.sector',
            };
        }
        // Sem dono/sem valor fica de fora do ranking
        if ($user) {
            $where[] = [$key => ['>', 0]];
        } else {
            $where[] = ['NOT' => [$key => null]];
            $where[] = [$key => ['<>', '']];
        }
        if ($avg) {
            $inner[self::RATING_TABLE . ' AS rt'] = ['ON' => ['rt' => 'tickets_id', 't' => 'id']];
            $where['rt.rating'] = ['>', 0];
            $select = [$key . ' AS k', new QueryExpression('AVG(rt.rating) AS v'), new QueryExpression('COUNT(*) AS n')];
            $order = ['v ' . ($desc ? 'DESC' : 'ASC'), 'n DESC'];
        } else {
            $select = [$key . ' AS k', new QueryExpression('COUNT(DISTINCT ' . $alias . '.id) AS v')];
            $order = ['v ' . ($desc ? 'DESC' : 'ASC')];
        }
        $q = ['SELECT' => $select, 'FROM' => $from . ' AS ' . $alias, 'WHERE' => $where, 'GROUPBY' => $key, 'ORDER' => $order, 'LIMIT' => $limit];
        if ($left !== []) {
            $q['LEFT JOIN'] = $left;
        }
        if ($inner !== []) {
            $q['INNER JOIN'] = $inner;
        }
        $rows = [];
        foreach ($DB->request($q) as $x) {
            $label = $user ? (self::people()[(int) $x['k']]['name'] ?? UserNames::clean((string) getUserName((int) $x['k']))) : (string) $x['k'];
            $rows[] = ['label' => $label, 'v' => (float) $x['v'], 'n' => (int) ($x['n'] ?? 0), 'user' => $user ? (int) $x['k'] : 0];
        }
        return self::rankHtml($source, $r, $rows, $what, $perTxt);
    }

    /** Lista do ranking com barras. @param list<array{label:string, v:float, n:int, user:int}> $rows */
    private static function rankHtml(string $source, array $r, array $rows, string $what, string $perTxt): array
    {
        $avg = ($r['medida'] ?? '') === 'media';
        $desc = ($r['ordem'] ?? 'desc') !== 'asc';
        $by = self::rankFields($source)[(string) ($r['agrupar'] ?? '')] ?? '';
        $head = $avg ? ($desc ? 'Melhores notas' : 'Piores notas') : ($desc ? 'Mais' : 'Menos');
        $title = $head . ' por <b>' . self::e($by) . '</b> · ' . self::e(mb_strtolower($what)) . self::e($perTxt);
        if ($rows === []) {
            return ['lead' => '<p>' . $title . '</p><p>Não achei nada para esse ranking.</p>', 'html' => ''];
        }
        $max = max(array_map(static fn ($x) => $x['v'], $rows));
        $html = '<div class="jn-res"><ol class="jn-rank">';
        foreach ($rows as $i => $x) {
            $pct = $avg ? $x['v'] / 5 * 100 : ($max > 0 ? $x['v'] / $max * 100 : 0);
            $val = $avg ? number_format($x['v'], 1, ',', '') . ' ★<small>' . $x['n'] . ' ' . ($x['n'] === 1 ? 'avaliação' : 'avaliações') . '</small>' : (string) (int) $x['v'];
            $name = $x['user'] > 0 ? '<a href="' . self::e(UserPage::url($x['user'])) . '">' . self::e($x['label']) . '</a>' : self::e($x['label']);
            $html .= '<li><span class="jn-rk-p">' . ($i + 1) . '</span><span class="jn-rk-l">' . $name . '<i style="width:' . round($pct) . '%"></i></span><span class="jn-rk-v">' . $val . '</span></li>';
        }
        $html .= '</ol></div>';
        $other = array_values(array_diff(array_keys(self::rankFields($source)), [(string) ($r['agrupar'] ?? '')]))[0] ?? '';
        $tip = 'Peça ' . ($desc ? '"e do menor?"' : '"e do maior?"') . ($other !== '' ? ', "e por ' . self::rankFields($source)[$other] . '?"' : '') . ', "e no mês passado?" ou "top 10".';
        return ['lead' => '<p>' . $title . '</p>', 'html' => $html . '<div class="jn-sub">' . self::e($tip) . '</div>'];
    }

    // ---------------------------------------------------------------- resumo

    /**
     * Resumo de quem abre a Janet: chamados seus atrasados e que vencem hoje,
     * fila sem responsavel, melhorias atrasadas, tarefas de projeto atrasadas
     * e aprovacoes esperando a pessoa.
     */
    public static function summary(int $me): string
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $tomorrow = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $parts = [];
        $section = static function (string $icon, string $title, array $items, int $total) use (&$parts): void {
            if ($total <= 0) {
                return;
            }
            // "chamados seus atrasados|chamado seu atrasado": singular com 1
            $title = explode('|', $title)[$total === 1 && str_contains($title, '|') ? 1 : 0];
            $li = '';
            foreach (array_slice($items, 0, 5) as [$name, $url, $sub]) {
                $li .= '<li><a href="' . self::e($url) . '">' . self::e($name) . '</a>' . ($sub !== '' ? '<small>' . self::e($sub) . '</small>' : '') . '</li>';
            }
            $parts[] = '<div class="jn-res"><div class="jn-num"><b>' . $total . '</b><span><i class="ti ' . $icon . '"></i> ' . $title . '</span></div>'
                . ($li !== '' ? '<ul class="jn-list">' . $li . '</ul>' : '') . ($total > 5 ? '<div class="jn-more">mostrando 5 de ' . $total . '</div>' : '') . '</div>';
        };
        $tickets = static function (array $where, string $order) use ($DB): array {
            $n = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where])->current()['n'] ?? 0);
            $rows = $n > 0 ? iterator_to_array($DB->request(['SELECT' => ['t.id', 't.name', 't.time_to_resolve', 't.date'], 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where, 'ORDER' => $order, 'LIMIT' => 5]), false) : [];
            $nums = $rows !== [] ? TicketNumbers::map(array_map('intval', array_column($rows, 'id'))) : [];
            $items = [];
            foreach ($rows as $t) {
                $due = (string) ($t['time_to_resolve'] ?? '');
                $items[] = ['#' . ($nums[(int) $t['id']] ?? $t['id']) . ' ' . $t['name'], TicketView::url((int) $t['id']),
                    $due !== '' ? ($due < date('Y-m-d H:i:s') ? 'venceu em ' : 'vence às ') . date($due < date('Y-m-d 00:00:00') ? 'd/m/Y H:i' : 'H:i', (int) strtotime($due)) : 'aberto em ' . date('d/m/Y', (int) strtotime((string) $t['date']))];
            }
            return [$items, $n];
        };
        try {
            $base = ['t.is_deleted' => 0, 't.status' => [1, 2, 3, 4]] + getEntitiesRestrictCriteria('t', '', '', false) + Improvements::excludeCriteria('t');
            $mine = $base;
            $mine[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $me, 'type' => 2]])];
            $late = $mine;
            $late[] = ['t.time_to_resolve' => ['<', $now]];
            $section('ti-alarm', 'chamados seus atrasados|chamado seu atrasado', ...$tickets($late, 't.time_to_resolve'));
            $today = $mine;
            $today[] = ['t.time_to_resolve' => ['>=', $now]];
            $today[] = ['t.time_to_resolve' => ['<', $tomorrow]];
            $section('ti-hourglass', 'chamados seus vencem hoje|chamado seu vence hoje', ...$tickets($today, 't.time_to_resolve'));
            $queue = $base;
            $queue[] = ['NOT' => ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => 2]])]];
            $section('ti-inbox', 'chamados na fila sem responsável|chamado na fila sem responsável', ...$tickets($queue, 't.date'));
            $openMine = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $mine])->current()['n'] ?? 0);
        } catch (\Throwable $e) {
            $openMine = 0;
        }
        // Melhorias aprovadas com a pessoa e com o prazo vencido
        try {
            if ($DB->tableExists(Improvements::TABLE)) {
                $where = ['t.is_deleted' => 0, 't.status' => [1, 2, 3, 4], 'im.status' => 'approved'] + getEntitiesRestrictCriteria('t', '', '', false);
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $me, 'type' => 2]])];
                $where[] = ['OR' => [['im.it_due_date' => ['<', date('Y-m-d')]], ['AND' => ['im.it_due_date' => null, 't.time_to_resolve' => ['<', $now]]]]];
                $join = [Improvements::TABLE . ' AS im' => ['ON' => ['im' => 'tickets_id', 't' => 'id']]];
                $n = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_tickets AS t', 'INNER JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
                $items = [];
                if ($n > 0) {
                    foreach ($DB->request(['SELECT' => ['t.id', 't.name', 'im.number', 'im.it_due_date', 't.time_to_resolve'], 'FROM' => 'glpi_tickets AS t', 'INNER JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'im.it_due_date', 'LIMIT' => 5]) as $t) {
                        $due = (string) ($t['it_due_date'] ?: $t['time_to_resolve']);
                        $items[] = ['#' . (int) $t['number'] . ' ' . $t['name'], TicketView::url((int) $t['id']), $due !== '' ? 'prazo ' . date('d/m/Y', (int) strtotime($due)) : ''];
                    }
                }
                $section('ti-bulb', 'melhorias suas atrasadas|melhoria sua atrasada', $items, $n);
            }
        } catch (\Throwable $e) {
        }
        // Tarefas de projeto da pessoa com o prazo vencido
        try {
            $where = ['tm.itemtype' => 'User', 'tm.items_id' => $me, 'pt.percent_done' => ['<', 100], 'pt.plan_end_date' => ['<', $now], 'p.is_deleted' => 0];
            $join = ['glpi_projecttaskteams AS tm' => ['ON' => ['tm' => 'projecttasks_id', 'pt' => 'id']], 'glpi_projects AS p' => ['ON' => ['p' => 'id', 'pt' => 'projects_id']]];
            $n = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_projecttasks AS pt', 'INNER JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            $items = [];
            if ($n > 0) {
                foreach ($DB->request(['SELECT' => ['pt.id', 'pt.name', 'pt.plan_end_date', 'p.name AS project'], 'FROM' => 'glpi_projecttasks AS pt', 'INNER JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'pt.plan_end_date', 'LIMIT' => 5]) as $t) {
                    $items[] = [(string) $t['name'], TaskForm::editUrl((int) $t['id']), $t['project'] . ' · prazo ' . date('d/m/Y', (int) strtotime((string) $t['plan_end_date']))];
                }
            }
            $section('ti-subtask', 'tarefas de projeto suas atrasadas|tarefa de projeto sua atrasada', $items, $n);
        } catch (\Throwable $e) {
        }
        // Aprovacoes esperando a pessoa
        try {
            $pend = MyApprovals::pending($me, (array) ($_SESSION['glpigroups'] ?? []));
            $items = array_map(static fn ($a) => [(string) ($a['title'] ?? ''), (string) ($a['url'] ?? '#'), trim((string) ($a['kind'] ?? '') . ' · ' . (string) ($a['who'] ?? ''), ' ·')], $pend);
            $section('ti-checks', 'aprovações esperando você|aprovação esperando você', $items, count($pend));
        } catch (\Throwable $e) {
        }

        $nick = self::e(self::nickname($me));
        $hour = (int) date('G');
        $hello = ($hour < 12 ? 'Bom dia' : ($hour < 18 ? 'Boa tarde' : 'Boa noite')) . ', ' . $nick . '!';
        if ($parts === []) {
            return '<p>' . $hello . ' Tudo em dia: nada atrasado, vencendo hoje ou esperando você' . ($openMine > 0 ? ' (' . $openMine . ' chamado' . ($openMine > 1 ? 's' : '') . ' em aberto com você)' : '') . '.</p>';
        }
        return '<p>' . $hello . ' Seu resumo de agora' . ($openMine > 0 ? ' (' . $openMine . ' chamado' . ($openMine > 1 ? 's' : '') . ' em aberto com você)' : '') . ':</p>' . implode('', $parts);
    }

    /** Ao abrir a tela: o resumo uma vez por sessao (e de novo depois de 4 horas). */
    public static function greet(int $me): void
    {
        $st = &self::state();
        if (time() - (int) ($st['greeted'] ?? 0) < 4 * 3600) {
            return;
        }
        $st['greeted'] = time();
        try {
            self::push('janet', self::summary($me), ['Quem mais abriu chamados?', 'Ajuda']);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Continua a ultima pergunta trocando so o que mudou: "e o Carlos?",
     * "e as atrasadas?", "e em melhorias?", "e no mes passado?", "e como responsavel?".
     */
    private static function followUp(string $n, int $me): ?array
    {
        $st = &self::state();
        $last = $st['last'] ?? null;
        if (!is_array($last) || !isset(self::SOURCES[$last['recipe']['fonte'] ?? ''])) {
            return null;
        }
        $w = explode(' ', $n);
        $explicit = in_array($w[0] ?? '', ['e', 'agora', 'tambem', 'so', 'somente', 'apenas'], true) || in_array('tambem', $w, true);
        if (!$explicit && count($w) > 6) {
            return null;
        }
        $recipe = $last['recipe'];
        $value = (string) $last['value'];
        $periodo = $last['periodo'] ?? null;
        $changed = [];
        $known = []; // palavras usadas (nao sao valor)

        [$per, $w] = self::period($w);
        if ($per !== null) {
            $periodo = $per;
            $changed[] = $per['label'];
        } elseif (preg_match('/\b(qualquer (data|periodo)|todo (o )?periodo|desde sempre|sem periodo|tudo)\b/', $n) && $periodo !== null) {
            $periodo = null;
            $changed[] = 'sem período';
        }
        // Outra fonte
        $src = self::sourceOf($w);
        if ($src !== null) {
            $known = array_merge($known, self::SOURCES[$src]['words']);
            if ($src !== $recipe['fonte']) {
                $oldField = (string) ($recipe['filtro'] ?? '');
                if ($oldField !== '' && !isset(self::FIELDS[$src][$oldField])) {
                    // Mesmo tipo de filtro na outra fonte (usuario do computador = pessoa do ramal)
                    $oldType = self::FIELDS[$recipe['fonte']][$oldField][1] ?? '';
                    $recipe['filtro'] = '';
                    foreach (self::FIELDS[$src] as $k => $f) {
                        if ($f[1] === $oldType) {
                            $recipe['filtro'] = $k;
                            break;
                        }
                    }
                    if ($recipe['filtro'] === '') {
                        $value = '';
                        $recipe['valor'] = '';
                    }
                }
                if (($recipe['situacao'] ?? '') !== '' && !isset(self::STATUS_BY_SOURCE[$src][$recipe['situacao']])) {
                    $recipe['situacao'] = '';
                }
                if (($recipe['resultado'] ?? '') === 'media' && !in_array($src, ['chamados', 'melhorias'], true)) {
                    $recipe['resultado'] = 'contar';
                }
                if (($recipe['resultado'] ?? '') === 'ranking') {
                    if (!isset(self::rankFields($src)[$recipe['agrupar'] ?? ''])) {
                        $recipe['agrupar'] = self::rankGroup($src, $w);
                    }
                    if (!in_array($src, ['chamados', 'melhorias'], true)) {
                        $recipe['medida'] = 'contar';
                    }
                }
                $recipe['fonte'] = $src;
                $changed[] = mb_strtolower(self::SOURCES[$src]['label']);
            }
        }
        if (!$explicit && ($src !== null || (in_array($w[0] ?? '', self::ASK_FIRST, true) && ($w[0] ?? '') !== 'como' && count($w) > 2))) {
            // Pergunta completa ("quantos chamados abertos"), nao continuacao
            return null;
        }
        $source = $recipe['fonte'];
        // Situacao ("e as atrasadas?", "e todas?")
        $stWords = array_map(static fn ($s) => $s['words'], array_intersect_key(self::STATUS, self::STATUS_BY_SOURCE[$source] ?? []));
        $status = self::firstOf($w, $stWords);
        foreach (self::STATUS as $s) {
            $known = array_merge($known, $s['words']);
        }
        if ($status !== null && $status !== ($recipe['situacao'] ?? '')) {
            $recipe['situacao'] = $status;
            $changed[] = self::statusLabel($source, $status);
        } elseif ($status === null && array_intersect($w, ['todos', 'todas']) !== [] && ($recipe['situacao'] ?? '') !== '') {
            $recipe['situacao'] = '';
            $changed[] = 'todas as situações';
        }
        // Resultado ("e quantos?", "e quais?", "e a media?")
        $op = self::firstOf($w, ['media' => self::AVG_WORDS, 'contar' => ['quantos', 'quantas', 'quantidade', 'numero', 'total'], 'listar' => ['quais', 'liste', 'lista', 'listar', 'mostre', 'mostra', 'mostrar']]);
        if ($op === 'media' && !in_array($source, ['chamados', 'melhorias'], true)) {
            $op = null;
        }
        $isRank = ($recipe['resultado'] ?? '') === 'ranking';
        if ($isRank) {
            // Ranking: "e quem menos?", "e pela nota?", "top 10", "e por categoria?"
            if ($op === 'media' && ($recipe['medida'] ?? '') !== 'media') {
                $recipe['medida'] = 'media';
                $changed[] = 'pela nota';
            } elseif ($op === 'contar' && ($recipe['medida'] ?? '') === 'media') {
                $recipe['medida'] = 'contar';
                $changed[] = 'pela quantidade';
            }
            $op = null;
            $ord = self::firstOf($w, ['asc' => ['menos', 'pior', 'piores', 'menor'], 'desc' => ['mais', 'melhor', 'melhores', 'maior']]);
            if ($ord !== null && $ord !== ($recipe['ordem'] ?? 'desc')) {
                $recipe['ordem'] = $ord;
                $changed[] = $ord === 'asc' ? 'do menor' : 'do maior';
            }
            if (preg_match('/\b(?:top|primeiros) (\d{1,2})\b|\b(\d{1,2}) (?:primeiros|maiores|menores|melhores|piores)\b/', implode(' ', $w), $m) === 1) {
                $recipe['limite'] = max(1, min(20, (int) ($m[1] !== '' ? $m[1] : $m[2])));
                $changed[] = 'top ' . $recipe['limite'];
                $w = array_values(array_filter($w, static fn ($x) => !preg_match('/^\d{1,2}$/', $x)));
            }
            $gw = self::firstOf($w, array_intersect_key(array_map(static fn ($f) => $f[2], self::FIELDS[$source]), self::rankFields($source)));
            if ($gw !== null && $gw !== ($recipe['agrupar'] ?? '')) {
                $recipe['agrupar'] = $gw;
                $changed[] = 'por ' . self::rankFields($source)[$gw];
            }
        }
        if ($op !== null && $op !== ($recipe['resultado'] ?? '')) {
            $recipe['resultado'] = $op;
            $changed[] = match ($op) { 'media' => 'média da nota', 'listar' => 'lista', default => 'número' };
        }
        // Outro filtro ("e como responsavel?")
        $fieldWords = array_map(static fn ($f) => $f[2], self::FIELDS[$source]);
        $field = $isRank ? null : self::firstOf($w, $fieldWords);
        foreach (self::FIELDS[$source] as $f) {
            $known = array_merge($known, $f[2]);
        }
        // O que sobrou e o valor (nome, numero ou texto)
        $skip = array_merge($known, self::ARTICLES, self::FILLERS, self::FOLLOW_SKIP, self::VALUE_END, self::ASK_FIRST,
            self::AVG_WORDS, self::COUNT_WORDS, self::LIST_WORDS, self::RANK_WORDS, ['tudo', 'data', 'periodo', 'todo', 'pela', 'pelo', 'quantidade']);
        $hasMe = array_intersect($w, self::ME_WORDS) !== [];
        $rest = array_values(array_filter($w, static fn ($x) => $x !== '' && !in_array($x, $skip, true) && !in_array($x, self::ME_WORDS, true)));
        $newValue = null;
        $targetField = $field ?? (string) ($recipe['filtro'] ?? '');
        if ($targetField === '' && ($hasMe || $rest !== [])) {
            // Sem filtro antes: nome = primeiro filtro de pessoa da fonte
            foreach (self::FIELDS[$source] as $k => $f) {
                if ($f[1] === 'pessoa') {
                    $targetField = $k;
                    break;
                }
            }
        }
        $type = $targetField !== '' ? (self::FIELDS[$source][$targetField][1] ?? '') : '';
        if ($type === 'pessoa' && $hasMe) {
            $newValue = 'eu';
        } elseif ($rest !== [] && $type === 'pessoa') {
            $hit = self::personOf($rest);
            if ($hit['id'] <= 0 && $hit['many'] === [] && !$explicit) {
                return null;
            }
            $newValue = implode(' ', $rest);
        } elseif ($rest !== [] && $type === 'numero') {
            $digits = array_values(array_filter($rest, static fn ($x) => preg_match('/^\d{2,}$/', $x)));
            if ($digits === []) {
                return null;
            }
            $newValue = $digits[0];
        } elseif ($rest !== [] && $type === 'texto' && ($explicit || $field !== null)) {
            $newValue = implode(' ', $rest);
        } elseif ($rest !== []) {
            // Palavra que nao sei encaixar: nao e continuacao
            return null;
        }
        if ($field !== null && $field !== ($recipe['filtro'] ?? '')) {
            $oldType = ($recipe['filtro'] ?? '') !== '' ? (self::FIELDS[$source][$recipe['filtro']][1] ?? '') : '';
            if ($newValue === null && ($oldType !== $type || $value === '')) {
                return null; // filtro novo sem valor
            }
            $recipe['filtro'] = $field;
            $changed[] = 'por ' . mb_strtolower(self::FIELDS[$source][$field][0]);
        } elseif ($targetField !== '' && ($recipe['filtro'] ?? '') === '' && $newValue !== null) {
            $recipe['filtro'] = $targetField;
        }
        if ($newValue !== null) {
            $value = $newValue;
            $recipe['valor'] = $newValue === 'eu' ? 'eu' : '{' . $type . '}';
            $changed[] = $newValue === 'eu' ? 'você' : $newValue;
        }
        if ($changed === []) {
            return null;
        }
        return self::answerRecipe($recipe, $value, $me, '', 'Continuei a pergunta anterior: ' . self::describePlain($recipe, $value, $periodo) . '.', $periodo);
    }

    /** Resumo curto da receita ("melhorias atrasadas, responsável = Carlos, em novembro de 2026") */
    private static function describePlain(array $r, string $value, ?array $per): string
    {
        $src = mb_strtolower(self::SOURCES[$r['fonte']]['label'] ?? $r['fonte']);
        $parts = [$src . (($r['situacao'] ?? '') !== '' ? ' ' . self::statusLabel((string) $r['fonte'], (string) $r['situacao']) : '')];
        if (($r['filtro'] ?? '') !== '') {
            $who = $value === 'eu' ? 'você' : (preg_match('/^@(\d+)$/', $value, $m) ? (self::people()[(int) $m[1]]['name'] ?? $value) : $value);
            if ((self::FIELDS[$r['fonte']][$r['filtro']][1] ?? '') === 'pessoa' && $value !== 'eu' && !str_starts_with($value, '@')) {
                $hit = self::personOf(explode(' ', self::norm($value)));
                $who = $hit['id'] > 0 ? (self::people()[$hit['id']]['name'] ?? $value) : $value;
            }
            $parts[] = mb_strtolower(self::FIELDS[$r['fonte']][$r['filtro']][0] ?? $r['filtro']) . ' = ' . $who;
        }
        foreach ((array) ($r['extra'] ?? []) as $x) {
            $xf = self::FIELDS[$r['fonte']][$x['filtro'] ?? ''] ?? null;
            if ($xf !== null) {
                $xv = (string) $x['valor'];
                $xv = $xv === 'eu' ? 'você' : (preg_match('/^@(\d+)$/', $xv, $m) ? (self::people()[(int) $m[1]]['name'] ?? $xv) : $xv);
                $parts[] = mb_strtolower($xf[0]) . ' = ' . $xv;
            }
        }
        if (($r['atributo'] ?? '') !== '') {
            $parts[] = mb_strtolower((string) $r['atributo']);
        }
        if ($per !== null) {
            $parts[] = $per['label'];
        }
        if (($r['resultado'] ?? '') === 'ranking') {
            $parts[] = 'ranking por ' . (self::rankFields((string) $r['fonte'])[(string) ($r['agrupar'] ?? '')] ?? '?')
                . (($r['medida'] ?? '') === 'media' ? ' (nota)' : '') . (($r['ordem'] ?? '') === 'asc' ? ', do menor' : '');
        } elseif (($r['resultado'] ?? '') === 'media') {
            $parts[] = 'média da nota';
        }
        return implode(', ', $parts);
    }

    /**
     * Perguntas aprendidas parecidas com a que nao entendi (palavras em comum,
     * aceitando erro de digitacao). Pergunta com erro de digitacao que bate
     * inteira com um jeito guardado ja e respondida.
     * @return list<array{chip:string, recipe:array, value:string, file:string, pattern:string, exact:bool, score:float, per:?array}>
     */
    private static function suggest(string $n): array
    {
        [$per, $words] = self::period(explode(' ', $n));
        $q = self::core($words);
        if ($q === []) {
            return [];
        }
        $out = [];
        foreach (JanetMemory::questions() as $item) {
            $best = null;
            foreach ($item['patterns'] as $pattern) {
                $p = self::core(explode(' ', self::norm($pattern)));
                $holder = '';
                $fixed = [];
                foreach ($p as $x) {
                    if (in_array($x, ['{pessoa}', '{texto}', '{numero}'], true)) {
                        $holder = $x;
                    } else {
                        $fixed[] = $x;
                    }
                }
                if ($fixed === []) {
                    continue;
                }
                // Cada palavra da pergunta vira a palavra parecida do jeito guardado
                $fixedQ = [];
                $rest = [];
                $left = $fixed;
                foreach ($q as $x) {
                    $k = null;
                    foreach ($left as $i => $f) {
                        if (self::close($x, $f)) {
                            $k = $i;
                            break;
                        }
                    }
                    if ($k !== null) {
                        $fixedQ[] = $left[$k];
                        unset($left[$k]);
                    } else {
                        $rest[] = $x;
                    }
                }
                $hit = count($fixed) - count($left);
                if ($hit === 0 || ($holder !== '' && $rest === [])) {
                    continue;
                }
                $score = $hit / count($fixed) * (count($fixed) / (count($fixed) + ($holder === '' ? count($rest) : max(0, count($rest) - 3))));
                if ($score < 0.5) {
                    continue;
                }
                // Valor = o que sobrou sem palavras do vocabulario ("bruno abriu" -> "bruno")
                $value = $holder !== '' ? implode(' ', array_filter($rest, static fn ($x) => !in_array($x, self::vocab(), true))) : '';
                if ($holder !== '' && $value === '') {
                    continue;
                }
                $chip = $holder !== '' ? str_replace($holder, $value, self::norm($pattern)) : self::norm($pattern);
                $chip = str_replace(['{pessoa}', '{texto}', '{numero}'], '', $chip);
                if ($per !== null) {
                    $chip .= ' ' . self::norm($per['label']);
                }
                $exact = $left === [] && ($holder !== '' || $rest === []);
                if ($best === null || $score > $best['score']) {
                    $best = ['chip' => trim($chip), 'recipe' => $item['recipe'], 'value' => $value, 'file' => $item['file'], 'pattern' => $pattern, 'exact' => $exact, 'score' => $score, 'per' => $per];
                }
            }
            if ($best !== null) {
                $out[] = $best;
            }
        }
        usort($out, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($out, 0, 3);
    }

    /** Jeito novo de perguntar a partir da pergunta original (valor vira {pessoa}/{texto}). */
    private static function patternFrom(string $question, array $recipe, string $value): string
    {
        [, $w] = self::period(explode(' ', self::norm($question)));
        $type = ($recipe['filtro'] ?? '') !== '' ? (self::FIELDS[$recipe['fonte']][$recipe['filtro']][1] ?? 'texto') : '';
        if ($type !== '' && ($recipe['valor'] ?? '') !== 'eu' && $value !== '') {
            $vw = explode(' ', self::norm($value));
            for ($i = 0; $i + count($vw) <= count($w); $i++) {
                if (array_slice($w, $i, count($vw)) === $vw) {
                    array_splice($w, $i, count($vw), ['{' . $type . '}']);
                    return implode(' ', $w);
                }
            }
            return '';
        }
        return implode(' ', $w);
    }

    /** "meu ramal", "minhas melhorias": a fonte citada filtrada pela pessoa que pergunta. */
    private static function mySource(array $words, int $me, ?array $per = null): ?array
    {
        $src = self::sourceOf($words);
        if ($src === null) {
            return null;
        }
        $key = self::personField($src, $me, $words);
        if ($key === '') {
            return null;
        }
        $recipe = ['fonte' => $src, 'filtro' => $key, 'valor' => 'eu', 'situacao' => '', 'resultado' => 'listar'];
        return self::answerRecipe($recipe, 'eu', $me, '', '', $per);
    }

    private static function unknown(string $text, int $me): array
    {
        $st = &self::state();
        $sug = self::suggest(self::norm($text));
        if ($sug !== [] && $sug[0]['exact']) {
            // Erro de digitacao: a pergunta bate inteira com um jeito guardado
            $o = $sug[0];
            self::remember(self::norm($text), $o['file'], $o['pattern'], false);
            return self::answerRecipe($o['recipe'], $o['value'], $me, JanetMemory::rel($o['file']), 'Entendi como "' . $o['chip'] . '".', $o['per']);
        }
        JanetMemory::logUnknown($text, $me);
        if ($sug !== []) {
            $st['pending'] = ['step' => 'suggest', 'question' => $text, 'options' => $sug];
            $list = implode('', array_map(static fn ($o) => '<li>' . self::e($o['chip']) . '</li>', $sug));
            return ['Não tenho certeza do que você quis dizer. <b>Foi uma destas?</b><ul class="jn-help">' . $list . '</ul>'
                . '<div class="jn-sub">Se escolher uma, eu guardo o seu jeito de perguntar. Se não for nenhuma, me explique o que fazer.</div>',
                array_merge(array_map(static fn ($o) => $o['chip'], $sug), ['Nenhuma, vou te ensinar'])];
        }
        $st['pending'] = ['step' => 'teach', 'question' => $text];
        return ['Ainda não sei responder isso. <b>Me ensina o que fazer?</b> Explique do seu jeito, por exemplo: <i>"vá nos projetos, filtre por solicitante e conte quantos são"</i>.' . self::vocabHint(), ['Cancelar']];
    }

    // ----------------------------------------------------------------- ensino

    /**
     * Le a explicacao e monta a receita.
     * @return array{ok:bool, html:string, recipe?:array<string,string>, pattern?:string}
     */
    private static function learn(string $question, string $lesson, int $me): array
    {
        $lw = self::words($lesson);
        // Periodo da pergunta ("em novembro") nao entra no jeito guardado: vale para qualquer periodo
        [$per, $qw] = self::period(self::words($question));
        $source = self::sourceOf($lw) ?? self::sourceOf($qw);
        if ($source === null) {
            // Plugin desligado: avisa pelo nome
            $srcWords = array_map(static fn ($s) => $s['words'], self::SOURCES);
            $source = self::firstOf($lw, $srcWords) ?? self::firstOf($qw, $srcWords);
        }
        if ($source === null) {
            $names = array_map(static fn ($s) => '<b>' . mb_strtolower($s['label']) . '</b>', self::readySources());
            return ['ok' => false, 'html' => 'Não entendi onde devo procurar. Diga se é em ' . implode(', ', $names) . '.'];
        }
        if (!self::sourceReady($source)) {
            return ['ok' => false, 'html' => 'Entendi que é em <b>' . self::SOURCES[$source]['label'] . '</b>, mas o plugin ' . self::e(self::SOURCES[$source]['plugin'] ?? '') . ' não está ativo aqui.'];
        }
        $fields = self::FIELDS[$source];
        $field = self::firstOf($lw, array_map(static fn ($f) => $f[2], $fields)) ?? self::firstOf($qw, array_map(static fn ($f) => $f[2], $fields));
        $stWords = array_map(static fn ($s) => $s['words'], array_intersect_key(self::STATUS, self::STATUS_BY_SOURCE[$source] ?? []));
        $status = self::firstOf($lw, $stWords) ?? self::firstOf($qw, $stWords);
        // "pelo numero" do ramal e filtro, nao "contar"
        $countWords = $field === 'numero' ? array_diff(self::COUNT_WORDS, ['numero']) : self::COUNT_WORDS;
        $op = self::firstOf($lw, ['media' => self::AVG_WORDS, 'contar' => $countWords, 'listar' => self::LIST_WORDS])
            ?? (array_intersect($qw, self::AVG_WORDS) !== [] ? 'media' : null)
            ?? (in_array($qw[0] ?? '', ['quantos', 'quantas'], true) ? 'contar' : 'listar');
        if ($op === 'media' && !in_array($source, ['chamados', 'melhorias'], true)) {
            // So chamados e melhorias tem nota
            $op = in_array($qw[0] ?? '', ['quantos', 'quantas'], true) ? 'contar' : 'listar';
        }

        $recipe = ['fonte' => $source, 'filtro' => (string) $field, 'valor' => '', 'situacao' => (string) $status, 'resultado' => $op];
        $patternWords = $qw;
        $value = '';
        $note = '';
        if ($field !== null) {
            [, $type, $fWords] = $fields[$field];
            $found = self::findValue($qw, $type, $fWords);
            $hasMe = array_intersect($qw, self::ME_WORDS) !== [];
            if ($type === 'pessoa' && $hasMe && ($found === null || $found['id'] === 0)) {
                $recipe['valor'] = 'eu';
                $value = 'eu';
            } elseif ($found === null) {
                $what = match ($type) { 'pessoa' => ['a pessoa', 'o nome'], 'numero' => ['o número', 'o número'], default => ['o valor', 'o valor'] };
                $ex = $source === 'ramais' && $type === 'pessoa' ? ' Exemplo: <i>"qual o ramal do Alexandre"</i>.' : '';
                return ['ok' => false, 'html' => 'Entendi que é em <b>' . self::SOURCES[$source]['label'] . '</b> filtrando por <b>' . $fields[$field][0] . '</b>, mas na pergunta <i>"' . self::e($question) . '"</i> não tem ' . $what[0] . '. Pergunte de novo citando ' . $what[1] . ' e me ensine outra vez.' . $ex];
            } else {
                $recipe['valor'] = '{' . $type . '}';
                $value = implode(' ', array_slice($qw, $found['start'], $found['len']));
                array_splice($patternWords, $found['start'], $found['len'], ['{' . $type . '}']);
                if ($type === 'pessoa' && $found['id'] === 0 && $found['many'] === [] && $source !== 'ramais') {
                    $note = 'Não achei ninguém chamado "' . self::e($value) . '", mas guardo o jeito de perguntar mesmo assim.';
                }
            }
        }
        $pattern = implode(' ', $patternWords);
        $result = self::run($recipe + ['periodo' => $per], $recipe['valor'] === 'eu' ? 'eu' : $value, $me);
        $st = &self::state();
        $st['last'] = ['recipe' => $recipe, 'value' => $recipe['valor'] === 'eu' ? 'eu' : $value, 'periodo' => $per];
        if ($per !== null) {
            $note .= ($note !== '' ? ' ' : '') . 'O período (' . self::e($per['label']) . ') fica fora do jeito guardado: depois vale para qualquer período que você citar.';
        }
        $pick = $result['pick'] ?? [];
        if ($pick !== []) {
            $note = 'Achei ' . count($pick) . ' pessoas com "' . self::e($value) . '" no nome. Depois do sim eu pergunto qual delas.';
            $result['html'] = '';
        }
        $html = '<b>Entendi assim:</b> ' . self::describe($recipe)
            . '<div class="jn-teach"><span>Pergunta</span><code>' . self::e($pattern) . '</code></div>'
            . ($note !== '' ? '<div class="jn-note">' . $note . '</div>' : '')
            . ($result['html'] !== '' ? '<div class="jn-sub">Resultado agora:</div>' . $result['html'] : ($pick === [] ? $result['lead'] : ''))
            . '<b>Está certo?</b> Se sim, eu guardo na memória.';
        return ['ok' => true, 'html' => $html, 'recipe' => $recipe, 'pattern' => $pattern, 'pick' => $pick, 'pick_word' => $value];
    }

    /** Primeira chave cujas palavras aparecem (pela posicao no texto). */
    private static function firstOf(array $words, array $map): ?string
    {
        $best = null;
        $pos = PHP_INT_MAX;
        foreach ($map as $key => $list) {
            foreach ($words as $i => $w) {
                if (in_array($w, $list, true) && $i < $pos) {
                    $best = (string) $key;
                    $pos = $i;
                }
            }
        }
        return $best;
    }

    public static function recipeTitle(array $r): string
    {
        $src = self::SOURCES[$r['fonte']]['label'] ?? $r['fonte'];
        $st = ($r['situacao'] ?? '') !== '' ? ' ' . self::statusLabel((string) $r['fonte'], (string) $r['situacao']) : '';
        $f = ($r['filtro'] ?? '') !== '' ? ' por ' . mb_strtolower(self::FIELDS[$r['fonte']][$r['filtro']][0] ?? $r['filtro']) : '';
        $me = ($r['valor'] ?? '') === 'eu' ? ' (eu)' : '';
        return $src . $st . $f . $me . ' - ' . match ($r['resultado'] ?? '') { 'listar' => 'listar', 'media' => 'media da nota', default => 'contar' };
    }

    private static function describe(array $r): string
    {
        $src = self::SOURCES[$r['fonte']]['label'];
        $parts = ['ir em <b>' . $src . '</b>'];
        if (($r['filtro'] ?? '') !== '') {
            $who = match ($r['valor'] ?? '') {
                'eu' => 'você', '{pessoa}' => 'a pessoa da pergunta', '{numero}' => 'o número da pergunta', default => 'o valor da pergunta',
            };
            $parts[] = 'filtrar por <b>' . self::FIELDS[$r['fonte']][$r['filtro']][0] . '</b> = ' . $who;
        }
        if (($r['situacao'] ?? '') !== '') {
            $parts[] = 'só os <b>' . self::statusLabel((string) $r['fonte'], (string) $r['situacao']) . '</b>';
        }
        $parts[] = match ($r['resultado'] ?? '') {
            'listar' => '<b>listar</b> os itens',
            'media'  => 'mostrar a <b>média das notas</b> que os solicitantes deram na entrega',
            default  => 'mostrar o <b>número</b>',
        };
        return implode(', ', $parts) . '.';
    }

    private static function statusLabel(string $source, string $status): string
    {
        return self::STATUS_BY_SOURCE[$source][$status] ?? (self::STATUS[$status]['label'] ?? $status);
    }

    private static function vocabHint(): string
    {
        $fields = [];
        foreach (self::readySources() as $src => $s) {
            $line = '<b>' . $s['label'] . '</b>: ' . implode(', ', array_map(static fn ($f) => mb_strtolower($f[0]), self::FIELDS[$src]));
            if (!empty(self::STATUS_BY_SOURCE[$src])) {
                $line .= ' <span>(' . implode(', ', self::STATUS_BY_SOURCE[$src]) . ')</span>';
            }
            $fields[] = $line;
        }
        return '<div class="jn-vocab"><div>Eu reconheço estas palavras:</div><ul><li>' . implode('</li><li>', $fields)
            . '</li><li><b>Resultado</b>: número/quantos, listar/quais ou média da nota (chamados e melhorias)</li></ul></div>';
    }

    // --------------------------------------------------------------- perguntas

    private static function matchQuestion(string $n, int $me, string $mode = 'all'): ?array
    {
        $words = explode(' ', $n);
        [$per, $rest] = self::period($words);
        // Com periodo: primeiro sem ele ("abertos em novembro" vale para qualquer mes), depois a frase inteira
        $tries = $per !== null ? [[self::core($rest), $per], [self::core($words), null]] : [[self::core($words), null]];
        $tries = array_values(array_filter($tries, static fn ($t) => $t[0] !== []));
        if ($tries === []) {
            return null;
        }
        $items = JanetMemory::questions();
        // 1) jeito igual, 2) jeito parecido (mesmas palavras, outra ordem): o exato sempre ganha
        foreach ($mode === 'strict' ? [false] : ($mode === 'loose' ? [true] : ($mode === 'cross' ? [] : [false, true])) as $loose) {
            foreach ($tries as [$q, $p]) {
                foreach ($items as $item) {
                    foreach ($item['patterns'] as $pattern) {
                        $value = self::matchPattern($q, $pattern, $loose);
                        if ($value === null) {
                            continue;
                        }
                        self::remember($n, $item['file'], $pattern, !$loose);
                        return self::answerRecipe($item['recipe'], $value, $me, JanetMemory::rel($item['file']), '', $p);
                    }
                }
            }
        }
        if ($mode === 'strict' || $mode === 'loose') {
            return null;
        }
        // Mesma pergunta aprendida em outro lugar ("media da nota dos chamados" vale para melhorias):
        // troca so a palavra de onde procurar e usa a mesma receita nessa fonte
        foreach ($tries as [$q, $p]) {
            $qSrc = self::sourceOf($q);
            if ($qSrc === null) {
                continue;
            }
            foreach ($items as $item) {
                $recipe = $item['recipe'];
                $rf = (string) ($recipe['fonte'] ?? '');
                if ($rf === $qSrc || !isset(self::SOURCES[$rf])
                    || (($recipe['filtro'] ?? '') !== '' && !isset(self::FIELDS[$qSrc][$recipe['filtro']]))
                    || (($recipe['resultado'] ?? '') === 'media' && !in_array($qSrc, ['chamados', 'melhorias'], true))) {
                    continue;
                }
                foreach ($item['patterns'] as $pattern) {
                    $pw = self::core(explode(' ', self::norm($pattern)));
                    $srcWord = null;
                    foreach ($pw as $w) {
                        if (in_array($w, self::SOURCES[$rf]['words'], true)) {
                            $srcWord = $w;
                            break;
                        }
                    }
                    if ($srcWord === null) {
                        continue;
                    }
                    $q2 = $q;
                    foreach ($q2 as $i => $w) {
                        if (in_array($w, self::SOURCES[$qSrc]['words'], true)) {
                            $q2[$i] = $srcWord;
                            break;
                        }
                    }
                    $value = self::matchPattern($q2, $pattern, true);
                    if ($value === null) {
                        continue;
                    }
                    $recipe['fonte'] = $qSrc;
                    return self::answerRecipe($recipe, $value, $me, JanetMemory::rel($item['file']),
                        'Usei o que aprendi sobre ' . self::SOURCES[$rf]['label'] . ', agora em ' . self::SOURCES[$qSrc]['label'] . '.', $p);
                }
            }
        }
        return null;
    }

    /** Guarda qual jeito respondeu (para o "Não era isso"). */
    private static function remember(string $question, string $file, string $pattern, bool $strict): void
    {
        $st = &self::state();
        $st['lastq'] = ['question' => $question, 'file' => $file, 'pattern' => $pattern, 'strict' => $strict];
    }

    /** Roda a receita aprendida; nome com varias pessoas = "Qual delas?". */
    private static function answerRecipe(array $recipe, string $value, int $me, string $file, string $note, ?array $per = null): array
    {
        $val = ($recipe['valor'] ?? '') === 'eu' ? 'eu' : $value;
        unset($recipe['periodo']);
        $st = &self::state();
        $st['last'] = ['recipe' => $recipe, 'value' => $val, 'periodo' => $per];
        $res = self::run($recipe + ['periodo' => $per], $val, $me);
        if (!empty($res['pick'])) {
            // Mais de uma pessoa com o nome: pergunta qual (botoes com os nomes)
            $st['pending'] = ['step' => 'pick', 'recipe' => $recipe + ['periodo' => $per], 'options' => $res['pick'], 'file' => $file];
            return [$res['lead'] . $res['html'], self::pickChips($res['pick'])];
        }
        if ($file === '') {
            return [$res['lead'] . $res['html'] . ($note !== '' ? '<div class="jn-src"><i class="ti ti-arrow-forward-up"></i> ' . self::e($note) . '</div>' : ''), []];
        }
        return [$res['lead'] . $res['html']
            . '<div class="jn-src"><i class="ti ti-brain"></i> ' . ($note !== '' ? self::e($note) . ' ' : 'Aprendido em ') . 'Memória/' . self::e($file) . '</div>', ['Não era isso']];
    }

    /** Casa a pergunta com um jeito guardado; devolve o valor do marcador ('' sem marcador) ou null. */
    private static function matchPattern(array $q, string $pattern, bool $loose = true): ?string
    {
        $p = self::core(explode(' ', self::norm($pattern)));
        $holder = null;
        foreach ($p as $i => $w) {
            if ($w === '{pessoa}' || $w === '{texto}' || $w === '{numero}') {
                $holder = $i;
            }
        }
        if ($holder === null) {
            return $p === $q || ($loose && count($p) >= 2 && array_diff($p, $q) === [] && array_diff($q, $p) === []) ? '' : null;
        }
        // Mesma ordem: o que esta antes e depois do marcador bate
        $before = array_slice($p, 0, $holder);
        $after = array_slice($p, $holder + 1);
        if (count($q) > count($before) + count($after)
            && array_slice($q, 0, count($before)) === $before
            && ($after === [] || array_slice($q, -count($after)) === $after)) {
            return implode(' ', array_slice($q, count($before), count($q) - count($before) - count($after)));
        }
        // Jeito parecido: todas as palavras do jeito guardado estao na pergunta, o resto e o valor
        $fixed = array_merge($before, $after);
        if ($loose && count($fixed) >= 2 && array_diff($fixed, $q) === []) {
            $rest = [];
            $left = $fixed;
            foreach ($q as $w) {
                $k = array_search($w, $left, true);
                if ($k !== false) {
                    unset($left[$k]);
                } else {
                    $rest[] = $w;
                }
            }
            if ($rest !== []) {
                return implode(' ', $rest);
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- consulta

    /**
     * Executa a receita (so leitura, entidades da pessoa).
     * @return array{lead:string, html:string}
     */
    public static function run(array $r, string $value, int $me): array
    {
        global $DB, $CFG_GLPI;
        $source = (string) ($r['fonte'] ?? '');
        $field = (string) ($r['filtro'] ?? '');
        $status = (string) ($r['situacao'] ?? '');
        $label = self::SOURCES[$source]['label'] ?? $source;
        if (!isset(self::SOURCES[$source])) {
            return ['lead' => '', 'html' => '<div class="jn-note">Essa memória está com a fonte errada.</div>'];
        }
        if (!self::sourceReady($source)) {
            return ['lead' => '', 'html' => '<div class="jn-note">O plugin ' . self::e(self::SOURCES[$source]['plugin'] ?? $label) . ' não está ativo, então não consigo ver ' . self::e(mb_strtolower($label)) . '.</div>'];
        }
        if ($status !== '' && !isset(self::STATUS_BY_SOURCE[$source][$status])) {
            $status = '';
        }
        $type = $field !== '' ? (self::FIELDS[$source][$field][1] ?? 'texto') : '';
        $who = '';
        $userId = 0;
        $byName = false; // ramal sem pessoa do GLPI: procura pelo nome escrito
        if ($type === 'pessoa') {
            if ($value === 'eu' || in_array($value, self::ME_WORDS, true)) {
                $userId = $me;
            } elseif (preg_match('/^@(\d+)$/', $value, $m)) {
                $userId = (int) $m[1];
            } else {
                $vw = explode(' ', self::norm($value));
                $hit = self::personOf($vw);
                $many = $hit['many'];
                $manyWord = $value;
                if ($hit['id'] <= 0) {
                    // Palavras a mais junto do nome ("alexandre fez"): procura o nome dentro
                    for ($len = min(4, count($vw)); $len >= 1 && $hit['id'] <= 0; $len--) {
                        for ($i = 0; $i + $len <= count($vw); $i++) {
                            $try = self::personOf(array_slice($vw, $i, $len));
                            if ($try['id'] > 0) {
                                $hit = $try;
                                $value = implode(' ', array_slice($vw, $i, $len));
                                break;
                            }
                            if ($many === [] && $try['many'] !== []) {
                                $many = $try['many'];
                                $manyWord = implode(' ', array_slice($vw, $i, $len));
                            }
                        }
                    }
                }
                if ($hit['id'] <= 0 && $many !== [] && $source === 'ramais') {
                    // Ramais: so contam as pessoas que tem ramal
                    $list = self::ramalList();
                    $many = array_filter($many, static function ($name) use ($list) {
                        $pw = self::words((string) $name);
                        foreach ($list as $x) {
                            $rw = self::words((string) ($x['pessoa'] ?? '') . ' ' . (string) ($x['nome'] ?? ''));
                            if ($pw !== [] && in_array($pw[0], $rw, true) && (count($pw) === 1 || array_intersect(array_slice($pw, 1), $rw) !== [])) {
                                return true;
                            }
                        }
                        return false;
                    });
                    if (count($many) === 1) {
                        $hit = ['id' => (int) array_key_first($many), 'many' => []];
                        $many = [];
                    } elseif ($many === []) {
                        return ['lead' => '<p>Não achei ramal de <b>' . self::e($manyWord) . '</b> no Ativa Ramal.</p>', 'html' => ''];
                    }
                }
                if ($hit['id'] <= 0 && $many !== []) {
                    // Mais de uma pessoa: a Janet pergunta qual (botoes com os nomes)
                    return ['lead' => '', 'html' => self::pickHtml($manyWord, $many), 'pick' => $many];
                }
                if ($hit['id'] <= 0) {
                    if ($source !== 'ramais') {
                        return ['lead' => '', 'html' => '<div class="jn-note">Não achei ninguém chamado "' . self::e($value) . '".</div>'];
                    }
                    $byName = true;
                } else {
                    $userId = $hit['id'];
                }
            }
            $who = $byName ? $value : (self::people()[$userId]['name'] ?? UserNames::clean((string) getUserName($userId)));
        }

        $now = date('Y-m-d H:i:s');
        $where = [];
        $join = [];
        $rows = [];
        $count = 0;
        $statusWord = $status !== '' ? ' ' . self::statusLabel($source, $status) : '';
        $lead = '';
        // Periodo da pergunta ("em novembro", "hoje"): vale so para esta consulta
        $per = is_array($r['periodo'] ?? null) ? $r['periodo'] : null;
        $perTxt = '';
        $range = static function (string $col) use ($per): array {
            return [[$col => ['>=', $per['from']]], [$col => ['<', $per['to']]]];
        };
        $fem = $source === 'melhorias';
        $isRank = ($r['resultado'] ?? '') === 'ranking';
        // Filtros a mais da pergunta direta ("melhorias do Carlos no Protheus")
        $extra = array_values(array_filter((array) ($r['extra'] ?? []), static fn ($x) => is_array($x) && isset(self::FIELDS[$source][$x['filtro'] ?? ''])));
        $extraTxt = '';
        $extraErr = '';
        $applyExtra = static function (array &$where) use ($extra, $source, $me, &$extraTxt, &$extraErr): bool {
            foreach ($extra as $x) {
                $c = self::extraWhere($source, (string) $x['filtro'], (string) $x['valor'], $me);
                if (isset($c['error'])) {
                    $extraErr = $c['error'];
                    return false;
                }
                array_push($where, ...($c['where'] ?? []));
                $extraTxt .= $c['txt'] ?? '';
            }
            return true;
        };
        $extraFail = static fn (): array => ['lead' => '', 'html' => '<div class="jn-note">' . $extraErr . '</div>'];

        if ($source === 'projetos') {
            $where = ['p.is_deleted' => 0] + getEntitiesRestrictCriteria('p', '', '', true);
            $join['glpi_projectstates AS s'] = ['ON' => ['s' => 'id', 'p' => 'projectstates_id']];
            if ($field === 'solicitante') {
                if (!$DB->tableExists(ProjectClosure::TABLE)) {
                    return ['lead' => '', 'html' => '<div class="jn-note">Ainda não há solicitantes cadastrados nos projetos.</div>'];
                }
                $where[] = ['p.id' => new QuerySubQuery(['SELECT' => 'projects_id', 'FROM' => ProjectClosure::TABLE, 'WHERE' => ['requester_id' => $userId]])];
            } elseif ($field === 'gerente') {
                $where['p.users_id'] = $userId;
            }
            $open = ['OR' => [['s.is_finished' => 0], ['s.is_finished' => null]]];
            if ($status === 'aberto') {
                $where[] = $open;
            } elseif ($status === 'fechado') {
                $where['s.is_finished'] = 1;
            } elseif ($status === 'atrasado') {
                $where[] = $open;
                $where['p.plan_end_date'] = ['<', $now];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($per !== null) {
                array_push($where, ...$range($status === 'fechado' ? 'p.real_end_date' : 'p.date'));
                $perTxt = ($status === 'fechado' ? ' encerrados ' : ' criados ') . $per['label'];
            }
            if ($isRank) {
                return self::rank($source, $r, $where, $join, [], $label . $statusWord . $extraTxt, $perTxt);
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_projects AS p', 'LEFT JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            foreach ($DB->request(['SELECT' => ['p.id', 'p.name', 'p.plan_end_date', 's.name AS state'], 'FROM' => 'glpi_projects AS p', 'LEFT JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'p.id DESC', 'LIMIT' => 15]) as $p) {
                $rows[] = ['#' . (int) $p['id'] . ' ' . (string) $p['name'], ProjectPage::url((int) $p['id']),
                    trim((string) $p['state'] . ($p['plan_end_date'] ? ' · prazo ' . date('d/m/Y', (int) strtotime((string) $p['plan_end_date'])) : ''), ' ·')];
            }
        } elseif ($source === 'chamados' || $source === 'melhorias') {
            $where = ['t.is_deleted' => 0] + getEntitiesRestrictCriteria('t', '', '', false);
            if ($source === 'chamados') {
                $where += Improvements::excludeCriteria('t');
            } else {
                if (!$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
                    return ['lead' => '', 'html' => '<div class="jn-note">Não há melhorias cadastradas.</div>'];
                }
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_ativacentral_ticketkinds', 'WHERE' => ['kind' => 'improvement']])];
            }
            if ($field === 'solicitante' || $field === 'responsavel') {
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['users_id' => $userId, 'type' => $field === 'solicitante' ? 1 : 2]])];
            } elseif ($field === 'categoria') {
                $where[] = ['t.itilcategories_id' => new QuerySubQuery(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['completename' => ['LIKE', '%' . $value . '%']]])];
            } elseif ($field === 'modulo' && $source === 'chamados') {
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => TicketCategories::MODULE_TABLE, 'WHERE' => ['module' => ['LIKE', '%' . $value . '%']]])];
            } elseif ($field === 'ferramenta' || $field === 'modulo') {
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => [$field === 'ferramenta' ? 'tool' : 'module' => ['LIKE', '%' . $value . '%']]])];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($status === 'aberto') {
                $where['t.status'] = [1, 2, 3, 4];
            } elseif ($status === 'fechado') {
                $where['t.status'] = [5, 6];
            } elseif ($status === 'atrasado') {
                $where['t.status'] = [1, 2, 3, 4];
                $where['t.time_to_resolve'] = ['<', $now];
            } elseif ($status === 'sla') {
                // SLA de execucao estourado: solucionado depois do prazo ou em aberto com o prazo vencido
                $where[] = ['NOT' => ['t.time_to_resolve' => null]];
                $where[] = ['OR' => [
                    ['t.solvedate' => ['>', new QueryExpression($DB->quoteName('t.time_to_resolve'))]],
                    ['AND' => ['t.solvedate' => null, 't.status' => [1, 2, 3, 4], 't.time_to_resolve' => ['<', $now]]],
                ]];
            }
            if ($isRank) {
                $rkAvg = ($r['medida'] ?? '') === 'media';
                if ($per !== null) {
                    array_push($where, ...$range($rkAvg ? 'rt.date' : ($status === 'fechado' ? 't.solvedate' : 't.date')));
                    $perTxt = ($rkAvg ? ' avaliad' : ($status === 'fechado' ? ' encerrad' : ($status === 'aberto' ? ' criad' : ' abert'))) . ($fem ? 'as ' : 'os ') . $per['label'];
                }
                return self::rank($source, $r, $where, [], [], $label . $statusWord . $extraTxt, $perTxt);
            }
            if (($r['resultado'] ?? '') === 'media') {
                if ($per !== null) {
                    array_push($where, ...$range('r.date'));
                }
                return self::ratingAverage($where, $source, $label . $statusWord, ($field === '' ? '' : ($type === 'pessoa'
                    ? ' com ' . ($userId === $me ? 'você' : '<b>' . self::e($who) . '</b>') . ' como ' . mb_strtolower(self::FIELDS[$source][$field][0])
                    : ' com ' . mb_strtolower(self::FIELDS[$source][$field][0]) . ' "' . self::e($value) . '"')) . $extraTxt
                    . ($per !== null ? ' (avaliad' . ($fem ? 'as ' : 'os ') . self::e($per['label']) . ')' : ''));
            }
            if ($per !== null) {
                array_push($where, ...$range($status === 'fechado' ? 't.solvedate' : 't.date'));
                $perTxt = ($status === 'fechado' ? ' encerrad' : ($status === 'aberto' ? ' criad' : ' abert')) . ($fem ? 'as ' : 'os ') . $per['label'];
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where])->current()['n'] ?? 0);
            $found = iterator_to_array($DB->request(['SELECT' => ['t.id', 't.name', 't.date', 't.status'], 'FROM' => 'glpi_tickets AS t', 'WHERE' => $where, 'ORDER' => 't.id DESC', 'LIMIT' => 15]), false);
            $numbers = [];
            if ($source === 'melhorias' && $found !== []) {
                foreach ($DB->request(['SELECT' => ['tickets_id', 'number'], 'FROM' => Improvements::TABLE, 'WHERE' => ['tickets_id' => array_column($found, 'id')]]) as $i) {
                    $numbers[(int) $i['tickets_id']] = (int) $i['number'];
                }
            } elseif ($found !== []) {
                $numbers = TicketNumbers::map(array_map('intval', array_column($found, 'id')));
            }
            foreach ($found as $t) {
                $id = (int) $t['id'];
                $rows[] = ['#' . ($numbers[$id] ?? $id) . ' ' . (string) $t['name'], TicketView::url($id),
                    \Ticket::getStatus((int) $t['status']) . ' · aberto em ' . date('d/m/Y', (int) strtotime((string) $t['date']))];
            }
        } elseif ($source === 'computadores') {
            $where = ['c.is_deleted' => 0, 'c.is_template' => 0] + getEntitiesRestrictCriteria('c', '', '', true);
            $join['glpi_locations AS l'] = ['ON' => ['l' => 'id', 'c' => 'locations_id']];
            if ($field === 'usuario') {
                $where['c.users_id'] = $userId;
            } elseif ($field === 'local') {
                $where['l.completename'] = ['LIKE', '%' . $value . '%'];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($per !== null) {
                array_push($where, ...$range('c.date_creation'));
                $perTxt = ' cadastrados ' . $per['label'];
            }
            if ($isRank) {
                return self::rank($source, $r, $where, $join, [], $label . $extraTxt, $perTxt);
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_computers AS c', 'LEFT JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            foreach ($DB->request(['SELECT' => ['c.id', 'c.name', 'l.completename AS loc'], 'FROM' => 'glpi_computers AS c', 'LEFT JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'c.name', 'LIMIT' => 15]) as $c) {
                $rows[] = [(string) $c['name'], ComputerPage::url((int) $c['id']), (string) $c['loc']];
            }
            $statusWord = '';
        } elseif ($source === 'ramais') {
            try {
                $data = self::ramalData();
            } catch (\Throwable $e) {
                return ['lead' => '', 'html' => '<div class="jn-note">Não consegui ler o Ativa Ramal agora: ' . self::e($e->getMessage()) . '</div>'];
            }
            $list = (array) ($data['ramais'] ?? []);
            if ($list === [] && !empty($data['errors'])) {
                return ['lead' => '', 'html' => '<div class="jn-note">O Ativa Ramal não respondeu: ' . self::e((string) $data['errors'][0]) . '</div>'];
            }
            $pw = self::words($who);
            $nameOf = static fn (array $x): array => self::words((string) ($x['pessoa'] ?? '') . ' ' . (string) ($x['nome'] ?? ''));
            $test = static function (array $x, bool $loose) use ($field, $value, $pw, $nameOf): bool {
                if ($field === 'pessoa') {
                    $rw = $nameOf($x);
                    if ($pw === [] || !in_array($pw[0], $rw, true)) {
                        return false;
                    }
                    return $loose || count($pw) === 1 || array_intersect(array_slice($pw, 1), $rw) !== [];
                }
                if ($field === 'numero') {
                    return (string) $x['ramal'] === (string) preg_replace('/\D+/', '', $value);
                }
                if ($field === 'filial' || $field === 'setor') {
                    return str_contains(self::norm((string) $x[$field]), self::norm($value));
                }
                return true;
            };
            $hits = array_values(array_filter($list, static fn ($x) => $test($x, false)));
            if ($hits === [] && $field === 'pessoa') {
                // Ramal cadastrado so com o primeiro nome: so vale se o ramal tem so esse nome
                // e so uma pessoa do GLPI tem esse primeiro nome (senao seria de outra pessoa)
                $first = $pw[0] ?? '';
                $same = count(array_filter(self::people(), static fn ($p) => $p['words'][0] === $first));
                if ($first !== '' && ($byName || $same === 1)) {
                    $hits = array_values(array_filter($list, static fn ($x) => $nameOf($x) === [$first]));
                }
            }
            foreach ($extra as $x) {
                $xf = (string) $x['filtro'];
                if ($xf === 'filial' || $xf === 'setor') {
                    $xv = self::norm((string) $x['valor']);
                    $hits = array_values(array_filter($hits, static fn ($h) => str_contains(self::norm((string) ($h[$xf] ?? '')), $xv)));
                    $extraTxt .= ' e ' . $xf . ' "' . self::e((string) $x['valor']) . '"';
                }
            }
            if ($status === 'online') {
                $hits = array_values(array_filter($hits, static fn ($x) => !empty($x['online'])));
            } elseif ($status === 'offline') {
                $hits = array_values(array_filter($hits, static fn ($x) => empty($x['online'])));
            }
            if ($isRank) {
                // Ramais: agrupa na memoria pela filial ou setor
                $g = ($r['agrupar'] ?? '') === 'setor' ? 'setor' : 'filial';
                $cnt = [];
                foreach ($hits as $x) {
                    $k = trim((string) ($x[$g] ?? ''));
                    if ($k !== '') {
                        $cnt[$k] = ($cnt[$k] ?? 0) + 1;
                    }
                }
                ($r['ordem'] ?? 'desc') === 'asc' ? asort($cnt) : arsort($cnt);
                $rows = [];
                foreach (array_slice($cnt, 0, max(1, min(20, (int) ($r['limite'] ?? 5))), true) as $k => $v) {
                    $rows[] = ['label' => (string) $k, 'v' => (float) $v, 'n' => 0, 'user' => 0];
                }
                return self::rankHtml($source, $r + ['agrupar' => $g], $rows, $label . $statusWord, '');
            }
            $count = count($hits);
            $rurl = $CFG_GLPI['root_doc'] . '/plugins/ativaramal/front/lista.php';
            foreach (array_slice($hits, 0, 15) as $x) {
                $state = !empty($x['em_ligacao']) ? 'em ligação' : (!empty($x['tocando']) ? 'tocando' : (!empty($x['online']) ? 'online' : 'offline'));
                $rows[] = ['Ramal ' . $x['ramal'] . ' · ' . ((string) ($x['pessoa'] ?? '') !== '' ? $x['pessoa'] : $x['nome']), $rurl,
                    implode(' · ', array_filter([(string) $x['filial'], (string) $x['setor'], $state]))];
            }
            if ($field === 'pessoa' && $count >= 1 && $count <= 3) {
                $nums = array_map(static fn ($x) => '<b>' . self::e((string) $x['ramal']) . '</b>', $hits);
                $whoTxt = $userId === $me && !$byName ? 'Seu ramal' : 'O ramal de <b>' . self::e($who) . '</b>';
                $lead = '<p>' . ($count === 1 ? $whoTxt . ' é ' . $nums[0] : str_replace('O ramal', 'Os ramais', str_replace('Seu ramal', 'Seus ramais', $whoTxt)) . ' são ' . implode(', ', $nums)) . '.</p>';
            }
            if ($field === 'pessoa' && $count === 0 && $status === '') {
                $lead = '<p>' . ($userId === $me && !$byName ? 'Não achei ramal seu' : 'Não achei ramal de <b>' . self::e($who) . '</b>') . ' no Ativa Ramal.</p>';
                return ['lead' => $lead, 'html' => ''];
            }
            if ($field === 'numero' && $count === 1) {
                $x = $hits[0];
                $lead = '<p>O ramal <b>' . self::e((string) $x['ramal']) . '</b> é de <b>' . self::e((string) (($x['pessoa'] ?? '') !== '' ? $x['pessoa'] : $x['nome'])) . '</b>.</p>';
            }
        } elseif ($source === 'impressoras') {
            $where = ['p.is_active' => 1] + getEntitiesRestrictCriteria('p', '', '', true);
            if ($field === 'setor') {
                $where['p.sector'] = ['LIKE', '%' . $value . '%'];
            } elseif ($field === 'modelo') {
                $where['p.model'] = ['LIKE', '%' . $value . '%'];
            } elseif ($field === 'filial') {
                $or = [['p.name' => ['LIKE', '%' . $value . '%']], ['p.sector' => ['LIKE', '%' . $value . '%']]];
                if ($DB->fieldExists('glpi_plugin_ativaprint_printers', 'branch')) {
                    $or[] = ['p.branch' => ['LIKE', '%' . $value . '%']];
                }
                $where[] = ['OR' => $or];
            }
            if ($status === 'online') {
                $where['p.status'] = 'online';
            } elseif ($status === 'offline') {
                $where['p.status'] = ['<>', 'online'];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($isRank) {
                return self::rank($source, $r, $where, [], [], $label . $statusWord . $extraTxt, '');
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_plugin_ativaprint_printers AS p', 'WHERE' => $where])->current()['n'] ?? 0);
            $purl = $CFG_GLPI['root_doc'] . '/plugins/ativaprint/front/dashboard.php';
            foreach ($DB->request(['SELECT' => ['p.name', 'p.model', 'p.ip', 'p.sector', 'p.status', 'p.toner_level'], 'FROM' => 'glpi_plugin_ativaprint_printers AS p', 'WHERE' => $where, 'ORDER' => 'p.name', 'LIMIT' => 15]) as $x) {
                $rows[] = [trim((string) $x['name'] . ((string) $x['model'] !== '' ? ' · ' . $x['model'] : '')), $purl,
                    implode(' · ', array_filter([(string) $x['ip'], (string) $x['sector'], (string) $x['status'], $x['toner_level'] !== null ? 'toner ' . (int) $x['toner_level'] . '%' : '']))];
            }
        } elseif ($source === 'celulares') {
            $where = ['c.is_deleted' => 0, 'c.is_template' => 0] + getEntitiesRestrictCriteria('c', '', '', true);
            $join['glpi_locations AS l'] = ['ON' => ['l' => 'id', 'c' => 'locations_id']];
            if ($field === 'usuario') {
                $where['c.users_id'] = $userId;
            } elseif ($field === 'local') {
                $where['l.completename'] = ['LIKE', '%' . $value . '%'];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($per !== null) {
                array_push($where, ...$range('c.date_creation'));
                $perTxt = ' cadastrados ' . $per['label'];
            }
            if ($isRank) {
                return self::rank($source, $r, $where, $join, [], $label . $extraTxt, $perTxt);
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_phones AS c', 'LEFT JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            foreach ($DB->request(['SELECT' => ['c.id', 'c.name', 'c.users_id', 'l.completename AS loc'], 'FROM' => 'glpi_phones AS c', 'LEFT JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'c.name', 'LIMIT' => 15]) as $c) {
                $rows[] = [(string) $c['name'], PhonePage::url((int) $c['id']),
                    implode(' · ', array_filter([(int) $c['users_id'] > 0 ? UserNames::clean((string) getUserName((int) $c['users_id'])) : 'sem usuário', (string) $c['loc']]))];
            }
        } elseif ($source === 'certificados') {
            $where = ['c.is_deleted' => 0] + getEntitiesRestrictCriteria('c', '', '', true);
            $join[Certificates::INFO . ' AS i'] = ['ON' => ['i' => 'certificates_id', 'c' => 'id']];
            if ($DB->fieldExists(Certificates::INFO, 'registered')) {
                $where['i.registered'] = 1;
            }
            if ($field === 'usuario') {
                $where[] = ['c.id' => new QuerySubQuery(['SELECT' => 'certificates_id', 'FROM' => Certificates::INSTALLS, 'WHERE' => ['users_id' => $userId]])];
            } elseif ($field === 'nome') {
                $where['c.name'] = ['LIKE', '%' . $value . '%'];
            }
            if ($status === 'atrasado') {
                $where['i.valid_to'] = ['<', $now];
            } elseif ($status === 'aberto') {
                $where[] = ['OR' => [['i.valid_to' => ['>=', $now]], ['i.valid_to' => null]]];
            } elseif ($status === 'vencendo') {
                $where[] = ['i.valid_to' => ['>=', $now]];
                $where[] = ['i.valid_to' => ['<', date('Y-m-d H:i:s', strtotime('+30 days'))]];
            }
            if (!$applyExtra($where)) {
                return $extraFail();
            }
            if ($per !== null) {
                array_push($where, ...$range('i.valid_to'));
                $perTxt = ' com vencimento ' . $per['label'];
            }
            if ($isRank) {
                return self::rank($source, $r, $where, [], $join, $label . $statusWord . $extraTxt, $perTxt);
            }
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_certificates AS c', 'INNER JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            foreach ($DB->request(['SELECT' => ['c.id', 'c.name', 'i.valid_to'], 'FROM' => 'glpi_certificates AS c', 'INNER JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'i.valid_to', 'LIMIT' => 15]) as $c) {
                $rows[] = [(string) $c['name'], Certificates::url((int) $c['id']),
                    $c['valid_to'] ? ((string) $c['valid_to'] < $now ? 'venceu em ' : 'vence em ') . date('d/m/Y', (int) strtotime((string) $c['valid_to'])) : ''];
            }
        } elseif (in_array($source, ['usuarios', 'contratos', 'fornecedores'], true)) {
            return self::runList($source, $r, $field, $value, $userId, $who, $me, $extra);
        }

        // Frase de resposta
        $what = mb_strtolower($label) . $statusWord;
        $fieldLabel = $field !== '' ? mb_strtolower(self::FIELDS[$source][$field][0]) : '';
        $filterTxt = $field === '' ? '' : ($type === 'pessoa'
            ? ' com ' . ($userId === $me && !$byName ? 'você' : '<b>' . self::e($who) . '</b>') . ' como ' . $fieldLabel
            : ' com ' . $fieldLabel . ' "' . self::e($value) . '"');
        $filterTxt .= $extraTxt . self::e($perTxt);
        if ($lead === '') {
            $lead = '<p>' . ($count === 0 ? 'Não encontrei ' . self::e($what) : 'Encontrei <b>' . $count . '</b> ' . self::e($what)) . $filterTxt . '.</p>';
        }
        if ($per !== null && $perTxt === '') {
            $lead .= '<div class="jn-note">' . self::e(ucfirst($label)) . ' não têm data, então não filtrei pelo período (' . self::e($per['label']) . ').</div>';
        }

        $html = '<div class="jn-res"><div class="jn-num"><b>' . $count . '</b><span>' . self::e(ucfirst($what)) . '</span></div>';
        if ($rows !== []) {
            $html .= '<ul class="jn-list' . (($r['resultado'] ?? '') === 'listar' ? '' : ' is-fold') . '">';
            foreach ($rows as [$name, $url, $sub]) {
                $html .= '<li><a href="' . self::e($url) . '">' . self::e($name) . '</a>' . ($sub !== '' ? '<small>' . self::e($sub) . '</small>' : '') . '</li>';
            }
            $html .= '</ul>';
            if ($count > count($rows)) {
                $html .= '<div class="jn-more">mostrando os ' . count($rows) . ' mais recentes</div>';
            }
        }
        $html .= '</div>';
        return ['lead' => $lead, 'html' => $html];
    }

    // ------------------------------------------------------------- mensagens

    /** "Também vou entender: ..." (jeitos gerados e guardados juntos) */
    private static function alsoAsk(array $asks): string
    {
        $asks = array_slice(array_values(array_unique($asks)), 0, 6);
        return $asks === [] ? '' : '<div class="jn-sub">Também vou entender: ' . implode(' · ', array_map(static fn ($a) => '<i>"' . self::e($a) . '"</i>', $asks)) . '</div>';
    }

    private static function savedIn(string $file): string
    {
        return '<div class="jn-file"><i class="ti ti-file-text"></i> Memória/' . self::e(JanetMemory::rel($file)) . '</div>';
    }

    private static function helpHtml(): string
    {
        return '<p>Eu não uso IA: só sei o que vocês me ensinam, e guardo tudo na pasta <b>Memória</b>.</p><ul class="jn-help">'
            . '<li><b>Perguntar</b>: se eu não souber, eu peço para você explicar o que fazer e, depois do seu "sim", guardo.</li>'
            . '<li><b>Coisas suas</b>: "me chame de …", "meu ramal é …", "lembre que …", "qual é meu ramal?", "esqueça meu ramal".</li>'
            . '<li><b>Para todos</b>: "aprenda que o telefone do T.I. é …" e depois "qual é o telefone do T.I.?".</li>'
            . '<li><b>Continuar</b>: depois de uma resposta, "e o Carlos?", "e as atrasadas?", "e em chamados?", "e como solicitante?", "e eu?".</li>'
            . '<li><b>Períodos</b>: "hoje", "ontem", "esta semana", "mês passado", "em novembro", "neste ano", "nos últimos 30 dias" valem em qualquer pergunta aprendida.</li>'
            . '<li><b>Direto, sem ensinar</b>: "melhorias do Carlos no Protheus", "chamados abertos pelo Bruno na categoria Impressoras", "quantos chamados estouraram o SLA este mês?".</li>'
            . '<li><b>Pessoas e parceiros</b>: "qual o e-mail do Bruno?", "quem é do setor Comercial?", "contratos que vencem", "contratos da Dell", "telefone do fornecedor Vivo".</li>'
            . '<li><b>Plantão</b>: "quem está de plantão sábado?", "quando é meu plantão?", "qual a escala do plantão?".</li>'
            . '<li><b>Rankings</b>: "quem mais abriu chamados?", "top 5 atendentes pela nota", "qual categoria tem mais chamados?", "qual filial tem mais impressoras offline?", "quem tem menos melhorias atrasadas?".</li>'
            . '<li><b>Resumo</b>: ao abrir eu mostro o que está atrasado, vence hoje ou espera você. Peça de novo com "resumo".</li>'
            . '<li><b>Errou?</b> Clique em "Não era isso" e me ensine de novo. Se eu não entender, mostro as perguntas parecidas que já sei.</li>'
            . '<li><b>Ver a memória</b>: "o que você aprendeu?" e "o que você sabe sobre mim?", ou o painel Memória ao lado.</li></ul>';
    }

    private static function whatILearned(): string
    {
        $qs = JanetMemory::questions();
        $facts = JanetMemory::facts();
        if ($qs === [] && $facts === []) {
            return 'Ainda não aprendi nada. Me pergunte algo e, se eu não souber, você me ensina.';
        }
        $html = '';
        if ($qs !== []) {
            $html .= '<p><b>Perguntas que sei responder</b></p><ul class="jn-help">';
            foreach ($qs as $q) {
                $html .= '<li>' . self::e(self::recipeTitle($q['recipe'])) . '<small>' . self::e(implode(' · ', $q['patterns'])) . '</small></li>';
            }
            $html .= '</ul>';
        }
        if ($facts !== []) {
            $html .= '<p><b>Coisas que sei</b></p><ul class="jn-help">';
            foreach ($facts as $f) {
                $html .= '<li>' . self::e($f['key']) . ': ' . self::e($f['value']) . '</li>';
            }
            $html .= '</ul>';
        }
        return $html;
    }

    private static function aboutMe(int $me): string
    {
        $items = JanetMemory::personal($me);
        $rem = JanetMemory::reminders($me);
        if ($items === [] && $rem === []) {
            return 'Ainda não sei nada sobre você. Tente: <i>"me chame de …"</i> ou <i>"meu ramal é …"</i>.';
        }
        $html = '<ul class="jn-help">';
        foreach ($items as $i) {
            $html .= '<li>' . self::e($i['key']) . ': <b>' . self::e($i['value']) . '</b></li>';
        }
        foreach ($rem as $r) {
            $html .= '<li>Lembrete: ' . self::e($r) . '</li>';
        }
        return $html . '</ul>';
    }
}
