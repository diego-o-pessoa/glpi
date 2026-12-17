<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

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
    ];

    private const STATUS = [
        'aberto'   => ['label' => 'em aberto', 'words' => ['aberto', 'abertos', 'aberta', 'abertas', 'pendente', 'pendentes', 'andamento', 'ativo', 'ativos']],
        'fechado'  => ['label' => 'encerrados', 'words' => ['fechado', 'fechados', 'concluido', 'concluidos', 'concluida', 'concluidas', 'encerrado', 'encerrados', 'finalizado', 'finalizados', 'entregue', 'entregues']],
        'atrasado' => ['label' => 'atrasados', 'words' => ['atrasado', 'atrasados', 'atrasada', 'atrasadas', 'vencido', 'vencidos', 'vencida', 'vencidas']],
    ];
    private const COUNT_WORDS = ['numero', 'quantos', 'quantas', 'quantidade', 'contar', 'conta', 'total', 'contagem'];
    private const LIST_WORDS = ['listar', 'lista', 'liste', 'mostrar', 'mostre', 'mostra', 'quais', 'nomes', 'relacao'];
    /** Palavras ignoradas ao comparar perguntas (artigos, preposicoes) */
    private const ARTICLES = ['o', 'a', 'os', 'as', 'do', 'da', 'dos', 'das', 'de', 'um', 'uma', 'e', 'janet', 'por', 'favor', 'pfv'];
    /** Onde termina o nome/valor depois do filtro ("solicitante Carlos abriu") */
    private const VALUE_END = ['abriu', 'abriram', 'abre', 'tem', 'tinha', 'teve', 'possui', 'pediu', 'pediram', 'esta', 'estao', 'que', 'com', 'no', 'na', 'nos', 'nas', 'em', 'ja', 'ainda', 'hoje', 'ate', 'agora', 'aberto', 'abertos', 'abertas', 'atrasados', 'atrasadas'];
    private const ME_WORDS = ['eu', 'meu', 'meus', 'minha', 'minhas', 'mim', 'comigo'];
    private const YES = ['sim', 's', 'isso', 'certo', 'correto', 'pode', 'ok', 'exato', 'isso mesmo', 'pode sim', 'sim pode', 'perfeito', 'confirmo', 'pode guardar'];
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
        return array_values(array_filter($words, static fn ($w) => !in_array($w, self::ARTICLES, true)));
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
                $cache[(int) $u['id']] = ['name' => $name, 'words' => $words];
            }
        }
        return $cache;
    }

    /**
     * Pessoa pelas palavras (nome + sobrenomes em qualquer parte do nome).
     * @param list<string> $span
     * @return array{id:int, many:list<string>}
     */
    private static function personOf(array $span): array
    {
        $span = array_values(array_filter($span, static fn ($w) => !in_array($w, self::ARTICLES, true)));
        if ($span === []) {
            return ['id' => 0, 'many' => []];
        }
        $hits = [];
        foreach (self::people() as $id => $p) {
            if ($p['words'][0] === $span[0] && array_diff($span, $p['words']) === []) {
                $hits[$id] = $p;
            }
        }
        if (count($hits) === 1) {
            return ['id' => (int) array_key_first($hits), 'many' => []];
        }
        foreach ($hits as $id => $p) {
            if ($p['words'] === $span) {
                return ['id' => (int) $id, 'many' => []];
            }
        }
        return ['id' => 0, 'many' => array_slice(array_values(array_map(static fn ($p) => $p['name'], $hits)), 0, 6)];
    }

    /**
     * Acha o pedaco da pergunta que e o valor do filtro.
     * @param list<string> $words
     * @return array{start:int, len:int, id:int, many:list<string>}|null
     */
    private static function findValue(array $words, string $type, array $fieldWords): ?array
    {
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
                }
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

        if ($pending !== null) {
            if (in_array($n, self::CANCEL, true) || ($pending['step'] === 'teach' && $n === 'nao')) {
                $st['pending'] = null;
                return ['Tudo bem, deixei pra lá. Pode perguntar outra coisa.', []];
            }
            if ($pending['step'] === 'confirm') {
                if (in_array($n, self::YES, true)) {
                    $st['pending'] = null;
                    $saved = JanetMemory::saveQuestion($pending['recipe'], $pending['pattern'], $pending['taught'], $me);
                    $file = self::e(JanetMemory::rel($saved['file']));
                    return [($saved['created'] ? '<b>Aprendi!</b> Da próxima vez eu já respondo.' : '<b>Anotado!</b> Juntei esse jeito de perguntar ao que eu já sabia.')
                        . '<div class="jn-file"><i class="ti ti-file-text"></i> Memória/' . $file . '</div>', []];
                }
                if (in_array($n, ['nao', 'n', 'errado', 'nao e isso', 'nao era isso'], true)) {
                    $st['pending'] = ['step' => 'teach', 'question' => $pending['question']];
                    return ['Então me explica de novo o que eu devo fazer para responder <i>"' . self::e($pending['question']) . '"</i>.' . self::vocabHint(), ['Cancelar']];
                }
                // Mandou outra explicacao em vez de sim/nao: tenta de novo com ela
                $pending = ['step' => 'teach', 'question' => $pending['question']];
            }
            if ($pending['step'] === 'teach') {
                $lesson = self::learn($pending['question'], $text, $me);
                if ($lesson['ok']) {
                    $st['pending'] = ['step' => 'confirm', 'question' => $pending['question'], 'recipe' => $lesson['recipe'], 'pattern' => $lesson['pattern'], 'taught' => $text];
                    return [$lesson['html'], ['Sim', 'Não', 'Cancelar']];
                }
                // Nao era explicacao: talvez seja outra pergunta que ela ja sabe
                $other = self::known($text, $n, $me);
                if ($other !== null) {
                    $st['pending'] = null;
                    return $other;
                }
                return [$lesson['html'], ['Cancelar']];
            }
        }

        return self::known($text, $n, $me) ?? self::unknown($text, $me);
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
            JanetMemory::savePersonal($me, 'Apelido', trim($m[1]));
            return ['Combinado, vou te chamar de <b>' . self::e(trim($m[1])) . '</b>.' . self::savedIn(JanetMemory::userDir($me) . '/Apelido.md'), []];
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
        // "qual é o meu ramal"
        if (preg_match('/^(qual|quais|quem|como|onde) (e|sao|fica|ficam) (o |a |os |as )?(meu|minha|meus|minhas) (.+)$/', $n, $m)) {
            $item = JanetMemory::personal($me)[$m[5]] ?? null;
            return $item
                ? [ucfirst($m[4]) . ' ' . self::e($item['key']) . ': <b>' . self::e($item['value']) . '</b>', []]
                : ['Você ainda não me contou ' . $m[4] . ' ' . self::e($m[5]) . '. Me diga assim: <i>"' . $m[4] . ' ' . self::e($m[5]) . ' é …"</i>', []];
        }
        // "meu ramal é 2045"
        if (preg_match('/^(o |a |os |as )?(meu|minha|meus|minhas)\s+(.{1,40}?)\s+(é|e|são|sao|fica em|ficam em)\s+(.+)$/iu', $raw, $m)) {
            $key = trim($m[3]);
            $file = JanetMemory::savePersonal($me, $key, trim($m[5]));
            return ['Guardei: ' . self::e(mb_strtolower($m[2]) . ' ' . $key) . ' = <b>' . self::e(trim($m[5])) . '</b>.' . self::savedIn($file), []];
        }
        // "aprenda que o ramal do T.I. é 2000" (vale para todos)
        if (preg_match('/^(aprenda|aprende|saiba|guarde|guarda|lembre a todos|lembra a todos)( que)?\s+(.{1,60}?)\s+(é|e|são|sao|fica|ficam)\s+(.+)$/iu', $raw, $m)) {
            $key = trim((string) preg_replace('/^(o|a|os|as)\s+/iu', '', trim($m[3])));
            $file = JanetMemory::saveFact($key, trim($m[5]), $me);
            return ['Aprendi para todo mundo: <b>' . self::e($key) . '</b> → ' . self::e(trim($m[5])) . '.' . self::savedIn($file), []];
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
        // Perguntas aprendidas
        return self::matchQuestion($n, $me);
    }

    private static function unknown(string $text, int $me): array
    {
        $st = &self::state();
        $st['pending'] = ['step' => 'teach', 'question' => $text];
        JanetMemory::logUnknown($text, $me);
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
        $qw = self::words($question);
        $source = self::firstOf($lw, array_map(static fn ($s) => $s['words'], self::SOURCES)) ?? self::firstOf($qw, array_map(static fn ($s) => $s['words'], self::SOURCES));
        if ($source === null) {
            return ['ok' => false, 'html' => 'Não entendi onde devo procurar. Diga se é em <b>projetos</b>, <b>chamados</b>, <b>melhorias</b> ou <b>computadores</b>.'];
        }
        $fields = self::FIELDS[$source];
        $field = self::firstOf($lw, array_map(static fn ($f) => $f[2], $fields)) ?? self::firstOf($qw, array_map(static fn ($f) => $f[2], $fields));
        $status = self::firstOf($lw, array_map(static fn ($s) => $s['words'], self::STATUS)) ?? self::firstOf($qw, array_map(static fn ($s) => $s['words'], self::STATUS));
        $op = self::firstOf($lw, ['contar' => self::COUNT_WORDS, 'listar' => self::LIST_WORDS])
            ?? (in_array($qw[0] ?? '', ['quantos', 'quantas'], true) ? 'contar' : 'listar');

        $recipe = ['fonte' => $source, 'filtro' => (string) $field, 'valor' => '', 'situacao' => (string) $status, 'resultado' => $op];
        $patternWords = $qw;
        $value = '';
        $note = '';
        if ($field !== null) {
            [, $type, $fWords] = $fields[$field];
            $found = self::findValue($qw, $type, $fWords);
            $hasMe = array_intersect($qw, self::ME_WORDS) !== [];
            if ($found === null && $type === 'pessoa' && $hasMe) {
                $recipe['valor'] = 'eu';
                $value = 'eu';
            } elseif ($found === null) {
                return ['ok' => false, 'html' => 'Entendi que é em <b>' . self::SOURCES[$source]['label'] . '</b> filtrando por <b>' . $fields[$field][0] . '</b>, mas não achei na pergunta <i>"' . self::e($question) . '"</i> qual é ' . ($type === 'pessoa' ? 'a pessoa' : 'o valor') . '. Pergunte de novo citando ' . ($type === 'pessoa' ? 'o nome' : 'o valor') . ' e me ensine outra vez.'];
            } else {
                $recipe['valor'] = '{' . $type . '}';
                $value = implode(' ', array_slice($qw, $found['start'], $found['len']));
                array_splice($patternWords, $found['start'], $found['len'], ['{' . $type . '}']);
                if ($type === 'pessoa' && $found['id'] === 0) {
                    $note = $found['many'] !== []
                        ? 'Achei mais de uma pessoa com "' . self::e($value) . '" (' . self::e(implode(', ', $found['many'])) . '); na próxima use o nome e o sobrenome.'
                        : 'Não achei ninguém chamado "' . self::e($value) . '", mas guardo o jeito de perguntar mesmo assim.';
                }
            }
        }
        $pattern = implode(' ', $patternWords);
        $result = self::run($recipe, $recipe['valor'] === 'eu' ? 'eu' : $value, $me);
        $html = '<b>Entendi assim:</b> ' . self::describe($recipe)
            . '<div class="jn-teach"><span>Pergunta</span><code>' . self::e($pattern) . '</code></div>'
            . ($note !== '' ? '<div class="jn-note">' . $note . '</div>' : '')
            . '<div class="jn-sub">Resultado agora:</div>' . $result['html']
            . '<b>Está certo?</b> Se sim, eu guardo na memória.';
        return ['ok' => true, 'html' => $html, 'recipe' => $recipe, 'pattern' => $pattern];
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
        $st = ($r['situacao'] ?? '') !== '' ? ' ' . (self::STATUS[$r['situacao']]['label'] ?? $r['situacao']) : '';
        $f = ($r['filtro'] ?? '') !== '' ? ' por ' . mb_strtolower(self::FIELDS[$r['fonte']][$r['filtro']][0] ?? $r['filtro']) : '';
        $me = ($r['valor'] ?? '') === 'eu' ? ' (eu)' : '';
        return $src . $st . $f . $me . ' - ' . (($r['resultado'] ?? '') === 'listar' ? 'listar' : 'contar');
    }

    private static function describe(array $r): string
    {
        $src = self::SOURCES[$r['fonte']]['label'];
        $parts = ['ir em <b>' . $src . '</b>'];
        if (($r['filtro'] ?? '') !== '') {
            $who = match ($r['valor'] ?? '') {
                'eu' => 'você', '{pessoa}' => 'a pessoa da pergunta', default => 'o valor da pergunta',
            };
            $parts[] = 'filtrar por <b>' . self::FIELDS[$r['fonte']][$r['filtro']][0] . '</b> = ' . $who;
        }
        if (($r['situacao'] ?? '') !== '') {
            $parts[] = 'só os <b>' . self::STATUS[$r['situacao']]['label'] . '</b>';
        }
        $parts[] = ($r['resultado'] ?? '') === 'listar' ? '<b>listar</b> os itens' : 'mostrar o <b>número</b>';
        return implode(', ', $parts) . '.';
    }

    private static function vocabHint(): string
    {
        $fields = [];
        foreach (self::FIELDS as $src => $list) {
            $fields[] = '<b>' . self::SOURCES[$src]['label'] . '</b>: ' . implode(', ', array_map(static fn ($f) => mb_strtolower($f[0]), $list));
        }
        return '<div class="jn-vocab"><div>Eu reconheço estas palavras:</div><ul><li>' . implode('</li><li>', $fields)
            . '</li><li><b>Situação</b>: abertos, encerrados, atrasados</li><li><b>Resultado</b>: número/quantos ou listar/quais</li></ul></div>';
    }

    // --------------------------------------------------------------- perguntas

    private static function matchQuestion(string $n, int $me): ?array
    {
        $q = self::canon(explode(' ', $n));
        if ($q === []) {
            return null;
        }
        foreach (JanetMemory::questions() as $item) {
            foreach ($item['patterns'] as $pattern) {
                $value = self::matchPattern($q, $pattern);
                if ($value === null) {
                    continue;
                }
                $recipe = $item['recipe'];
                $val = $recipe['valor'] === 'eu' ? 'eu' : $value;
                $res = self::run($recipe, $val, $me);
                return [$res['lead'] . $res['html']
                    . '<div class="jn-src"><i class="ti ti-brain"></i> Aprendido em Memória/' . self::e(JanetMemory::rel($item['file'])) . '</div>', []];
            }
        }
        return null;
    }

    /** Casa a pergunta com um jeito guardado; devolve o valor do marcador ('' sem marcador) ou null. */
    private static function matchPattern(array $q, string $pattern): ?string
    {
        $p = self::canon(explode(' ', self::norm($pattern)));
        $holder = null;
        foreach ($p as $i => $w) {
            if ($w === '{pessoa}' || $w === '{texto}') {
                $holder = $i;
            }
        }
        if ($holder === null) {
            return $p === $q || (count($p) >= 2 && array_diff($p, $q) === [] && array_diff($q, $p) === []) ? '' : null;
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
        if (count($fixed) >= 2 && array_diff($fixed, $q) === []) {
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
        global $DB;
        $source = (string) ($r['fonte'] ?? '');
        $field = (string) ($r['filtro'] ?? '');
        $status = (string) ($r['situacao'] ?? '');
        $label = self::SOURCES[$source]['label'] ?? $source;
        if (!isset(self::SOURCES[$source])) {
            return ['lead' => '', 'html' => '<div class="jn-note">Essa memória está com a fonte errada.</div>'];
        }
        $type = $field !== '' ? (self::FIELDS[$source][$field][1] ?? 'texto') : '';
        $who = '';
        $userId = 0;
        if ($type === 'pessoa') {
            if ($value === 'eu' || in_array($value, self::ME_WORDS, true)) {
                $userId = $me;
            } else {
                $hit = self::personOf(explode(' ', self::norm($value)));
                if ($hit['id'] <= 0) {
                    // Palavras a mais junto do nome ("atrasados carlos mendes"): procura o nome dentro
                    $vw = explode(' ', self::norm($value));
                    for ($len = min(4, count($vw)); $len >= 1 && $hit['id'] <= 0; $len--) {
                        for ($i = 0; $i + $len <= count($vw); $i++) {
                            $try = self::personOf(array_slice($vw, $i, $len));
                            if ($try['id'] > 0) {
                                $hit = $try;
                                $value = implode(' ', array_slice($vw, $i, $len));
                                break;
                            }
                        }
                    }
                }
                if ($hit['id'] <= 0) {
                    $msg = $hit['many'] !== []
                        ? 'Achei mais de uma pessoa com "' . self::e($value) . '": ' . self::e(implode(', ', $hit['many'])) . '. Qual delas? Pergunte com o nome e o sobrenome.'
                        : 'Não achei ninguém chamado "' . self::e($value) . '".';
                    return ['lead' => '', 'html' => '<div class="jn-note">' . $msg . '</div>'];
                }
                $userId = $hit['id'];
            }
            $who = UserNames::clean((string) getUserName($userId));
        }

        $now = date('Y-m-d H:i:s');
        $where = [];
        $join = [];
        $rows = [];
        $count = 0;
        $statusWord = $status !== '' ? ' ' . (self::STATUS[$status]['label'] ?? '') : '';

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
            } elseif ($field === 'ferramenta' || $field === 'modulo') {
                $where[] = ['t.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => [$field === 'ferramenta' ? 'tool' : 'module' => ['LIKE', '%' . $value . '%']]])];
            }
            if ($status === 'aberto') {
                $where['t.status'] = [1, 2, 3, 4];
            } elseif ($status === 'fechado') {
                $where['t.status'] = [5, 6];
            } elseif ($status === 'atrasado') {
                $where['t.status'] = [1, 2, 3, 4];
                $where['t.time_to_resolve'] = ['<', $now];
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
            $count = (int) ($DB->request(['COUNT' => 'n', 'FROM' => 'glpi_computers AS c', 'LEFT JOIN' => $join, 'WHERE' => $where])->current()['n'] ?? 0);
            foreach ($DB->request(['SELECT' => ['c.id', 'c.name', 'l.completename AS loc'], 'FROM' => 'glpi_computers AS c', 'LEFT JOIN' => $join, 'WHERE' => $where, 'ORDER' => 'c.name', 'LIMIT' => 15]) as $c) {
                $rows[] = [(string) $c['name'], ComputerPage::url((int) $c['id']), (string) $c['loc']];
            }
            $statusWord = '';
        }

        // Frase de resposta
        $what = mb_strtolower($label) . $statusWord;
        $fieldLabel = $field !== '' ? mb_strtolower(self::FIELDS[$source][$field][0]) : '';
        $filterTxt = $field === '' ? '' : ($type === 'pessoa'
            ? ' com ' . ($userId === $me ? 'você' : '<b>' . self::e($who) . '</b>') . ' como ' . $fieldLabel
            : ' com ' . $fieldLabel . ' "' . self::e($value) . '"');
        $lead = '<p>' . ($count === 0 ? 'Não encontrei ' . self::e($what) : 'Encontrei <b>' . $count . '</b> ' . self::e($what)) . $filterTxt . '.</p>';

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
