<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Ticket;
use Toolbox;

/**
 * Abertura guiada do Self-Service (cards da Visao Geral): cada subcategoria
 * tem um formulario com as perguntas certas e vira um chamado ja organizado.
 * Tela unica em painel/front/guided.php?f=<chave>.
 *
 * Campos: text, textarea, date, select (lista), multi (varios), choice
 * (botoes grandes), seg (Sim/Nao), priority e files.
 * Regras: 'show'/'hide' => [campo => [valores]] (campo escondido nao vale),
 * 'req_if' => [campo => [valores]] (obrigatorio so nesses casos).
 * Tipo e prioridade: lista de ['if' => [campo => [valores]], 'then' => x],
 * vale a primeira que bater, senao o padrao. A prioridade e so sugestao: o
 * usuario so ve; tipo e prioridade sao fixos.
 */
final class GuidedForms
{
    /** prioridade do GLPI => [nome, ajuda] */
    public const PRIORITIES = [
        5 => ['Urgente', 'A empresa, uma filial ou várias pessoas estão paradas.'],
        4 => ['Alta', 'Você está parado ou tem prazo hoje (ex.: nota fiscal que precisa sair hoje).'],
        3 => ['Normal', 'Atrapalha, mas dá para seguir trabalhando.'],
        2 => ['Baixa', 'Dúvida ou pedido sem pressa.'],
    ];
    public const KINDS = ['incident' => 'Incidente', 'service' => 'Serviço', 'improvement' => 'Melhoria'];
    private const YN = ['yes' => 'Sim', 'no' => 'Não'];
    private const YNU = ['yes' => 'Sim', 'no' => 'Não', 'unknown' => 'Não sei'];

    public const FORMS = [
        'protheus-acessos' => [
            'cat' => 'Protheus', 'sub' => 'Acessos e Senhas',
            'notice' => ['warn', 'Liberar rotina passa antes pela aprovação do gestor do módulo; depois de aprovado, o pedido segue para o T.I.'],
            'subject' => '[Protheus] Acesso – {need} – {login}',
            // Aprovacao antes do atendimento (OpenApproval): gestor do modulo escolhido
            'approval' => ['if' => ['need' => ['routine']], 'by' => 'module', 'what' => 'Liberar rotina no Protheus'],
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['reset']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['reset', 'remove']], 'then' => 4]]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'reset'   => ['Desbloquear/resetar senha', 'fa-solid fa-unlock-keyhole'],
                    'routine' => ['Liberar rotina', 'fa-solid fa-list-check'],
                    'branch'  => ['Liberar filial/empresa', 'fa-solid fa-building'],
                    'remove'  => ['Remover acesso', 'fa-solid fa-user-slash'],
                    'copy'    => ['Copiar perfil de outro usuário', 'fa-solid fa-user-group'],
                ]],
                'login' => ['type' => 'text', 'label' => 'Usuário Protheus (login)', 'msg' => 'Usuário Protheus', 'required' => true, 'placeholder' => 'Ex.: carlos.lima', 'half' => true],
                'module' => ['type' => 'select', 'source' => 'modules', 'label' => 'Módulo', 'show' => ['need' => ['routine', 'branch']], 'req_if' => ['need' => ['routine']], 'half' => true],
                'routine' => ['type' => 'text', 'label' => 'Rotina', 'show' => ['need' => ['routine']], 'required' => true, 'placeholder' => 'Ex.: MATA410', 'half' => true],
                'branches' => ['type' => 'multi', 'source' => 'branches', 'label' => 'Filial(is)', 'show' => ['need' => ['routine', 'branch']], 'req_if' => ['need' => ['branch']]],
                'copy_from' => ['type' => 'text', 'label' => 'Copiar perfil de qual usuário?', 'msg' => 'Copiar perfil de', 'show' => ['need' => ['copy']], 'required' => true, 'placeholder' => 'Nome ou login de quem tem os mesmos acessos'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação', 'hide' => ['need' => ['copy']]],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
            ],
        ],
        'protheus-duvidas' => [
            'cat' => 'Protheus', 'sub' => 'Dúvidas',
            'notice' => ['info', 'Antes de abrir, consulte o manual/base de conhecimento do Protheus no GLPI (em implementação).'],
            'subject' => '[Protheus] Dúvida – {module} – {subject}',
            'kind' => ['default' => 'service'],
            'prio' => ['default' => 2],
            'fields' => [
                'subject' => ['type' => 'text', 'label' => 'Assunto', 'required' => true, 'placeholder' => 'Resumo em poucas palavras'],
                'module' => ['type' => 'select', 'source' => 'modules', 'label' => 'Módulo', 'required' => true, 'half' => true],
                'routine' => ['type' => 'text', 'label' => 'Rotina ou tela', 'half' => true],
                'question' => ['type' => 'textarea', 'label' => 'Qual a sua dúvida?', 'msg' => 'Qual a sua dúvida', 'required' => true],
                'tried' => ['type' => 'textarea', 'label' => 'O que você já tentou?', 'msg' => 'O que já tentou'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Anexos', 'hint' => 'Opcional: print da tela ajuda a entender a dúvida.'],
            ],
        ],
        'protheus-erro-operacional' => [
            'cat' => 'Protheus', 'sub' => 'Erro Operacional',
            'notice' => ['warn', 'Erro operacional é quando o sistema funciona, mas o processo foi feito incorreto. Anexe o print da tela. Sem print e número do documento o atendimento atrasa.'],
            'subject' => '[Protheus] Erro Operacional – {module} – {subject}',
            'kind' => ['default' => 'incident'],
            'prio' => ['default' => 3],
            'fields' => [
                'subject' => ['type' => 'text', 'label' => 'Assunto', 'required' => true, 'placeholder' => 'Resumo em poucas palavras'],
                'module' => ['type' => 'select', 'source' => 'modules', 'label' => 'Módulo', 'required' => true, 'half' => true],
                'routine' => ['type' => 'text', 'label' => 'Rotina ou código', 'half' => true],
                'branch' => ['type' => 'select', 'source' => 'branches', 'label' => 'Filial', 'half' => true],
                'doc' => ['type' => 'text', 'label' => 'Número do documento (NF, pedido, título, contrato, etc.)', 'msg' => 'Número do documento', 'half' => true],
                'doing' => ['type' => 'textarea', 'label' => 'O que você estava fazendo?', 'msg' => 'O que estava fazendo', 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Anexo', 'required' => true, 'hint' => 'Obrigatório: print da tela com o erro.'],
            ],
        ],
        'protheus-erro-sistema' => [
            'cat' => 'Protheus', 'sub' => 'Erro Sistema',
            'notice' => ['info', 'Erro de sistema é quando o Protheus trava, fecha, fica lento ou mostra erro técnico (error.log, "THREAD ERROR", falha de conexão).'],
            'subject' => '[Protheus] Erro Sistema – {symptom} – {module}',
            'kind' => ['default' => 'incident'],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['symptom' => ['noopen', 'crash'], 'others' => ['yes']], 'then' => 5],
                ['if' => ['symptom' => ['noopen', 'crash']], 'then' => 4],
                ['if' => ['symptom' => ['slow', 'tech'], 'others' => ['yes']], 'then' => 4],
            ]],
            'fields' => [
                'symptom' => ['type' => 'choice', 'label' => 'O que está acontecendo?', 'msg' => 'O que está acontecendo', 'required' => true, 'options' => [
                    'noopen' => ['Não abre / não conecta', 'fa-solid fa-plug-circle-xmark'],
                    'crash'  => ['Travou ou fechou', 'fa-solid fa-snowflake'],
                    'slow'   => ['Lentidão', 'fa-solid fa-hourglass-half'],
                    'tech'   => ['Mensagem de erro técnico', 'fa-solid fa-bug'],
                    'report' => ['Relatório não gera', 'fa-solid fa-file-circle-xmark'],
                ]],
                'module' => ['type' => 'select', 'source' => 'modules', 'label' => 'Módulo', 'required' => true, 'half' => true],
                'routine' => ['type' => 'text', 'label' => 'Rotina', 'half' => true],
                'error' => ['type' => 'textarea', 'label' => 'Mensagem de erro (copie o texto)', 'msg' => 'Mensagem de erro'],
                'others' => ['type' => 'seg', 'options' => self::YNU, 'default' => 'unknown', 'label' => 'Acontece com outros colegas?', 'msg' => 'Acontece com outros colegas'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
                'files' => ['type' => 'files', 'label' => 'Print', 'hint' => 'Print da tela ou da mensagem de erro.'],
            ],
        ],
        'protheus-melhorias' => [
            'cat' => 'Protheus', 'sub' => 'Melhorias',
            'notice' => ['info', 'Melhorias passam por análise e priorização com a diretoria e a TI. Não há prazo de entrega na abertura; você recebe um retorno se entrou na lista de melhorias, que pode ser acompanhada no sistema (aba Melhorias). Se a TI estimar mais de 80 h, ela vira Projeto.'],
            'subject' => '[Protheus] Melhoria – {module} – {subject}',
            'subject_extra' => ['legal_date' => 'prazo legal {v}'],
            'kind' => ['default' => 'improvement'],
            'prio' => ['default' => 2, 'rules' => [['if' => ['legal' => ['yes']], 'then' => 4]]],
            'fields' => [
                'subject' => ['type' => 'text', 'label' => 'Assunto', 'required' => true, 'placeholder' => 'Resumo em poucas palavras'],
                'module' => ['type' => 'select', 'source' => 'modules', 'label' => 'Módulo', 'required' => true, 'half' => true],
                'imptype' => ['type' => 'select', 'label' => 'Tipo de melhoria', 'required' => true, 'half' => true, 'options' => [
                    'Novo relatório' => 'Novo relatório', 'Novo campo' => 'Novo campo', 'Alteração de rotina' => 'Alteração de rotina',
                    'Automação' => 'Automação', 'Integração' => 'Integração', 'Outro' => 'Outro',
                ]],
                'today' => ['type' => 'textarea', 'label' => 'Como é feito hoje?', 'msg' => 'Como é hoje', 'required' => true],
                'should' => ['type' => 'textarea', 'label' => 'Como deveria ser?', 'msg' => 'Como deveria ser', 'required' => true],
                'gain' => ['type' => 'textarea', 'label' => 'Ganho esperado (tempo, erros evitados, obrigação legal)', 'msg' => 'Ganho esperado'],
                'legal' => ['type' => 'seg', 'options' => self::YN, 'default' => 'no', 'label' => 'É obrigação legal/fiscal?', 'msg' => 'Obrigação legal/fiscal'],
                'legal_date' => ['type' => 'date', 'label' => 'Prazo da obrigação', 'msg' => 'Prazo legal', 'show' => ['legal' => ['yes']], 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Anexo (exemplo / modelo)', 'hint' => 'Opcional.'],
            ],
        ],
    ];

    /** Card da Visao Geral (categoria/subcategoria) => chave do formulario. */
    public static function slugFor(string $cat, string $sub): string
    {
        foreach (self::FORMS as $slug => $f) {
            if ($f['cat'] === $cat && $f['sub'] === $sub) {
                return $slug;
            }
        }
        return '';
    }

    public static function form(string $slug): ?array
    {
        return self::FORMS[$slug] ?? null;
    }

    /** Opcoes de um campo de lista (valor => nome). */
    public static function options(array $field): array
    {
        if (isset($field['options'])) {
            return array_map(static fn ($o) => is_array($o) ? $o[0] : $o, $field['options']);
        }
        $list = [];
        if (($field['source'] ?? '') === 'modules') {
            $list = TicketCategories::MODULES;
        } elseif (($field['source'] ?? '') === 'branches') {
            try {
                $list = Vault::branchOptions();
            } catch (\Throwable $e) {
                $list = [];
            }
        }
        return array_combine($list, $list) ?: [];
    }

    /** Primeira regra que bate (tipo ou prioridade). */
    public static function rule(array $def, array $values)
    {
        foreach ($def['rules'] ?? [] as $r) {
            $ok = true;
            foreach ($r['if'] as $k => $vals) {
                if (!in_array((string) ($values[$k] ?? ''), $vals, true)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $r['then'];
            }
        }
        return $def['default'];
    }

    private static function match(array $cond, array $values): bool
    {
        foreach ($cond as $k => $vals) {
            if (!in_array((string) ($values[$k] ?? ''), $vals, true)) {
                return false;
            }
        }
        return true;
    }

    public static function visible(array $field, array $values): bool
    {
        if (isset($field['show']) && !self::match($field['show'], $values)) {
            return false;
        }
        return !(isset($field['hide']) && self::match($field['hide'], $values));
    }

    public static function required(array $field, array $values): bool
    {
        return !empty($field['required']) || (isset($field['req_if']) && self::match($field['req_if'], $values));
    }

    /**
     * Abre o chamado do formulario.
     *
     * @throws \InvalidArgumentException campo obrigatorio faltando
     */
    public static function create(string $slug, array $p, array $files, int $uid): int
    {
        $form = self::form($slug);
        if ($form === null) {
            throw new \InvalidArgumentException('Formulário não encontrado.');
        }
        // So vale o que o usuario podia responder
        $values = [];
        foreach ($form['fields'] as $key => $f) {
            if ($f['type'] === 'multi') {
                $values[$key] = array_values(array_intersect(array_keys(self::options($f)), array_map('strval', (array) ($p[$key] ?? []))));
            } elseif ($f['type'] !== 'files') {
                $values[$key] = trim((string) ($p[$key] ?? ($f['default'] ?? '')));
            }
        }
        $fileNames = [];
        foreach ((array) ($files['name'] ?? []) as $i => $n) {
            if ((int) ($files['error'][$i] ?? 1) === UPLOAD_ERR_OK && $n !== '') {
                $fileNames[] = (string) $n;
            }
        }

        $missing = [];
        $shown = [];
        foreach ($form['fields'] as $key => $f) {
            if (!self::visible($f, $values)) {
                // Escondido: nao vai para o chamado nem para o modulo
                $values[$key] = $f['type'] === 'multi' ? [] : '';
                continue;
            }
            $v = $values[$key] ?? null;
            // Valor fora da lista conta como vazio
            if (in_array($f['type'], ['select', 'choice', 'seg'], true) && $v !== '' && !isset(self::options($f)[$v])) {
                $values[$key] = $v = '';
            }
            if ($f['type'] === 'date' && $v !== '' && !\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $v)) {
                $values[$key] = $v = '';
            }
            $empty = $f['type'] === 'files' ? $fileNames === [] : ($v === '' || $v === []);
            if ($empty && self::required($f, $values)) {
                $missing[] = $f['label'];
            }
            $shown[$key] = $f;
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException('Preencha: ' . implode(', ', $missing) . '.');
        }

        $kind = (string) self::rule($form['kind'], $values);
        // Prioridade fixa pela regra (o usuario nao escolhe)
        $priority = (int) self::rule($form['prio'], $values);

        // Mensagem: cabecalho + "Pergunta: resposta"
        $lines = [];
        foreach ($shown as $key => $f) {
            if ($f['type'] === 'priority') {
                continue;
            }
            $label = $f['msg'] ?? $f['label'];
            if ($f['type'] === 'files') {
                $lines[] = ['Anexos', $fileNames !== [] ? implode(', ', $fileNames) : 'Nenhum'];
                continue;
            }
            $d = self::display($f, $values[$key] ?? '');
            $lines[] = [$label, $d !== '' ? $d : '—'];
        }
        // Aprovacao antes do atendimento: quem vai aprovar entra na mensagem
        $approval = isset($form['approval']) && self::match($form['approval']['if'], $values) ? (string) ($values[$form['approval']['by']] ?? '') : null;
        if ($approval !== null) {
            $names = array_map([TaskApproval::class, 'userName'], Managers::moduleApprovers($approval));
            $lines[] = ['Aprovação', $names !== [] ? 'Aguardando ' . implode(', ', $names) . ' (gestor do módulo ' . $approval . ')' : 'Sem gestor cadastrado para o módulo ' . $approval . '; segue direto para o T.I.'];
        }
        $html = '<p><b>' . self::e('Aberto pela abertura guiada – ' . $form['cat'] . ' / ' . $form['sub']) . '</b><br>'
            . self::e('Tipo: ' . self::KINDS[$kind] . ' · Prioridade: ' . self::PRIORITIES[$priority][0]) . '</p><p>';
        foreach ($lines as [$k, $v]) {
            $html .= '<b>' . self::e($k) . ':</b> ' . nl2br(self::e($v)) . '<br>';
        }
        $html .= '</p>';

        $catId = TicketCategories::idOf($form['cat'], $form['sub']);
        $input = [
            'name'                => mb_substr(self::subject($form, $values), 0, 250),
            'content'             => $html,
            'itilcategories_id'   => $catId,
            'priority'            => $priority,
            'urgency'             => $priority,
            'type'                => $kind === 'incident' ? Ticket::INCIDENT_TYPE : Ticket::DEMAND_TYPE,
            'users_id_recipient'  => $uid,
            '_users_id_requester' => $uid,
            'requesttypes_id'     => 1,
            'entities_id'         => (int) ($_SESSION['glpiactive_entity'] ?? 0),
        ];
        try {
            $id = (int) (new Ticket())->add($input);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Abertura guiada ' . $slug . ': ' . $e->getMessage() . "\n");
            $id = 0;
        }
        if ($id <= 0) {
            throw new \InvalidArgumentException('Não foi possível abrir o chamado. Tente de novo.');
        }
        // Melhoria: o saveKind pede a aprovacao do gestor como no chamado comum
        Statuses::saveKind($id, $kind);
        if (($values['module'] ?? '') !== '') {
            try {
                TicketCategories::saveModule($id, $catId, (string) $values['module'], false);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Modulo da abertura guiada: ' . $e->getMessage() . "\n");
            }
        }
        PrinterRequest::attach($id, $files, $uid);
        if ($approval !== null) {
            OpenApproval::request($id, $approval, (string) $form['approval']['what']);
        }
        return $id;
    }

    /** Assunto pelo modelo; partes vazias saem. */
    public static function subject(array $form, array $values): string
    {
        $parts = [];
        foreach (explode(' – ', $form['subject']) as $part) {
            $empty = false;
            $txt = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use ($form, $values, &$empty): string {
                $f = $form['fields'][$m[1]] ?? null;
                $v = $f !== null && self::visible($f, $values) ? self::display($f, $values[$m[1]] ?? '') : '';
                $empty = $empty || $v === '';
                return $v;
            }, $part);
            if (!$empty) {
                $parts[] = $txt;
            }
        }
        foreach ($form['subject_extra'] ?? [] as $key => $tpl) {
            $f = $form['fields'][$key];
            $v = self::visible($f, $values) ? self::display($f, $values[$key] ?? '') : '';
            if ($v !== '') {
                $parts[] = str_replace('{v}', $v, $tpl);
            }
        }
        return implode(' – ', $parts);
    }

    /** Valor como o usuario viu (nome da opcao, data dd/mm/aaaa). */
    public static function display(array $f, $v): string
    {
        if (is_array($v)) {
            return $v !== [] ? implode(', ', $v) : '';
        }
        $v = (string) $v;
        if ($v === '') {
            return '';
        }
        if (in_array($f['type'], ['select', 'choice', 'seg'], true)) {
            return (string) (self::options($f)[$v] ?? $v);
        }
        if ($f['type'] === 'date') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return $d ? $d->format('d/m/Y') : $v;
        }
        return $v;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
