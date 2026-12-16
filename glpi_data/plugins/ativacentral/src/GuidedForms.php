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
 * 'msg_join' => [outro campo, ' – texto: '] junta os dois numa linha da mensagem
 * (o outro tem 'in_msg' => false); no assunto {campo:N} = primeiras N palavras.
 * 'req_if' => [campo => [valores]] (obrigatorio so nesses casos).
 * 'note': aviso na tela (com 'show'), nao vai para o chamado; 'prefill' =>
 * 'email' traz o e-mail do usuario; no assunto {_user} = nome de quem abre e
 * 'subject_empty' => [campo => texto] quando o campo fica vazio/escondido.
 * Tipo e prioridade: lista de ['if' => [campo => [valores]], 'then' => x],
 * vale a primeira que bater, senao o padrao. A prioridade e so sugestao: o
 * usuario so ve; tipo e prioridade sao fixos.
 * Tambem: 'number' (so digitos; 'ticket' => true confere se o chamado existe),
 * 'prefill' => 'computer'|'phone' (patrimonio do cadastro do usuario),
 * files com 'msg'/'empty', 'msg_join' com varios campos, 'link_item' (liga o
 * item escolhido ao chamado) e 'link_tickets' (liga os chamados informados).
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
    public const KINDS = ['incident' => 'Incidente', 'service' => 'Serviço', 'improvement' => 'Melhoria', 'project' => 'Projeto'];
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
        'bi-acessos' => [
            'cat' => 'Dados / BI', 'sub' => 'Acessos e Senhas',
            'notice' => ['warn', 'Acesso a painéis depende de aprovação do gestor dono dos dados. Se o painel abre mas está sem dados, abra em Melhorias ou fale com a TI.'],
            'subject' => '[BI] Acesso – {need} – {email}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['login']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['login', 'remove']], 'then' => 4]]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'panel'  => ['Acesso a painel existente', 'fa-solid fa-chart-column'],
                    'login'  => ['Senha / login', 'fa-solid fa-key'],
                    'remove' => ['Remover acesso', 'fa-solid fa-user-slash'],
                    'copy'   => ['Acesso igual a outro usuário', 'fa-solid fa-user-group'],
                ]],
                'panel' => ['type' => 'text', 'label' => 'Nome do painel ou relatório', 'msg' => 'Nome do painel', 'show' => ['need' => ['panel', 'remove']], 'required' => true, 'placeholder' => 'Ex.: Frota disponível', 'half' => true],
                'email' => ['type' => 'text', 'label' => 'E-mail do usuário que vai acessar', 'msg' => 'E-mail do usuário', 'required' => true, 'placeholder' => 'nome@ativalocacao.com.br', 'half' => true],
                'copy_from' => ['type' => 'text', 'label' => 'Copiar acesso de qual usuário?', 'msg' => 'Copiar acesso de', 'show' => ['need' => ['copy']], 'required' => true, 'placeholder' => 'Nome ou e-mail de quem tem os mesmos acessos', 'half' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
            ],
        ],
        'bi-melhorias' => [
            'cat' => 'Dados / BI', 'sub' => 'Melhorias',
            'notice' => ['info', 'Melhorias passam por análise e priorização com a diretoria e a TI. Não há prazo de entrega na abertura; você recebe um retorno se entrou na lista de melhorias, que pode ser acompanhada no sistema. Se for um painel novo, use "Novo".'],
            'subject' => '[BI] Melhoria – {panel} – {adjust}',
            'kind' => ['default' => 'improvement', 'rules' => [['if' => ['adjust' => ['fix']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['adjust' => ['fix']], 'then' => 4]]],
            'fields' => [
                'panel' => ['type' => 'text', 'label' => 'Nome do painel', 'required' => true, 'placeholder' => 'Ex.: Frota disponível', 'half' => true],
                'adjust' => ['type' => 'select', 'label' => 'Tipo de ajuste', 'required' => true, 'half' => true, 'options' => [
                    'indicator' => 'Novo indicador', 'filter' => 'Novo filtro', 'fix' => 'Correção de número', 'layout' => 'Layout', 'other' => 'Outro',
                ]],
                'change' => ['type' => 'textarea', 'label' => 'O que precisa mudar?', 'msg' => 'O que precisa mudar', 'required' => true],
                'values' => ['type' => 'textarea', 'label' => 'Se é correção: qual valor aparece e qual o correto?', 'msg' => 'Valor que aparece × correto', 'show' => ['adjust' => ['fix']], 'required' => true],
                'due' => ['type' => 'date', 'label' => 'Prazo desejado', 'half' => true, 'msg_join' => ['due_why', ' – motivo: ']],
                'due_why' => ['type' => 'text', 'label' => 'Motivo do prazo', 'half' => true, 'in_msg' => false, 'placeholder' => 'Ex.: reunião de resultados'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Print ou exemplo', 'hint' => 'Opcional: print do painel ou exemplo do que precisa.'],
            ],
        ],
        'bi-novo' => [
            'cat' => 'Dados / BI', 'sub' => 'Novo',
            'notice' => ['info', 'Painéis novos são tratados como projeto: há levantamento de requisitos com a área antes do desenvolvimento.'],
            'subject' => '[BI] Novo painel – {area} – {decision:6}',
            'kind' => ['default' => 'project'],
            'prio' => ['default' => 3],
            'fields' => [
                'area' => ['type' => 'select', 'source' => 'sectors', 'label' => 'Área solicitante', 'required' => true, 'half' => true],
                'decision' => ['type' => 'textarea', 'label' => 'Qual decisão ou pergunta o painel deve responder?', 'msg' => 'Decisão que o painel apoia', 'required' => true],
                'kpis' => ['type' => 'textarea', 'label' => 'Principais indicadores (ex.: faturamento, frota disponível, inadimplência)', 'msg' => 'Principais indicadores', 'required' => true],
                'sources' => ['type' => 'multi', 'label' => 'De onde vêm os dados?', 'msg' => 'De onde vêm os dados', 'required' => true, 'options' => ['Protheus' => 'Protheus', 'CRM' => 'CRM', 'Outro sistema' => 'Outro sistema']],
                'who' => ['type' => 'multi', 'source' => 'sectors', 'label' => 'Quem vai acessar?', 'msg' => 'Quem vai acessar', 'required' => true],
                'exists' => ['type' => 'seg', 'options' => ['yes' => 'Sim (anexar)', 'no' => 'Não'], 'default' => 'no', 'label' => 'Já existe planilha ou relatório que faz isso hoje?', 'msg' => 'Já existe planilha'],
                'due' => ['type' => 'date', 'label' => 'Prazo desejado', 'half' => true, 'msg_join' => ['due_why', ' – motivo: ']],
                'due_why' => ['type' => 'text', 'label' => 'Motivo do prazo', 'half' => true, 'in_msg' => false, 'placeholder' => 'Ex.: planejamento de 2027'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Planilha ou relatório de hoje', 'req_if' => ['exists' => ['yes']], 'show' => ['exists' => ['yes']], 'hint' => 'Anexe a planilha ou o relatório usado hoje.'],
            ],
        ],
        'sw-email' => [
            'cat' => 'Software Diversos', 'sub' => 'E-mail',
            'notice' => ['warn', 'Recebeu e-mail suspeito pedindo senha, pagamento ou com anexo estranho? Não clique, não responda e marque a opção "E-mail suspeito". Criação de conta nova é feita pelo Onboarding.'],
            'subject' => '[E-mail] {need} – {email}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['send', 'full', 'phishing']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['need' => ['send', 'phishing']], 'then' => 4],
                ['if' => ['need' => ['signature']], 'then' => 2],
            ]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'send'      => ['Não envia/recebe', 'fa-solid fa-envelope-circle-check'],
                    'full'      => ['Caixa cheia', 'fa-solid fa-inbox'],
                    'phishing'  => ['E-mail suspeito/phishing', 'fa-solid fa-shield-halved'],
                    'shared'    => ['Acesso a caixa compartilhada', 'fa-solid fa-users'],
                    'list'      => ['Criar lista/grupo', 'fa-solid fa-list-ul'],
                    'forward'   => ['Redirecionamento ou resposta automática', 'fa-solid fa-share'],
                    'signature' => ['Assinatura', 'fa-solid fa-signature'],
                ]],
                'email' => ['type' => 'text', 'label' => 'E-mail afetado ou caixa desejada', 'msg' => 'E-mail afetado', 'required' => true, 'prefill' => 'email', 'placeholder' => 'nome@ativalocacao.com.br', 'hint' => 'Já vem o seu; troque se o pedido for para uma caixa compartilhada ou outra pessoa.'],
                'desc' => ['type' => 'textarea', 'label' => 'Mensagem de erro / descrição', 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Anexo', 'hint' => 'Opcional: print da mensagem ou do e-mail.'],
            ],
        ],
        'sw-m365' => [
            'cat' => 'Software Diversos', 'sub' => 'Microsoft 365',
            'notice' => ['info', 'Para Teams, OneDrive, SharePoint, Word/Excel/PowerPoint e licenças.'],
            'subject' => '[M365] {app} – {need}',
            // Senha e MFA valem para a conta toda
            'subject_empty' => ['app' => 'Conta Microsoft'],
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['error']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['error', 'mfa', 'password']], 'then' => 4]]],
            'fields' => [
                'app' => ['type' => 'select', 'label' => 'Qual aplicativo?', 'msg' => 'Qual aplicativo', 'required' => true, 'hide' => ['need' => ['mfa', 'password']], 'options' => [
                    'Teams' => 'Teams', 'OneDrive' => 'OneDrive', 'SharePoint' => 'SharePoint', 'Word/Excel/PowerPoint' => 'Word/Excel/PowerPoint',
                    'Licença' => 'Licença', 'Autenticação (MFA)' => 'Autenticação (MFA)', 'Outro' => 'Outro',
                ]],
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'error'    => ['Erro/não funciona', 'fa-solid fa-triangle-exclamation'],
                    'install'  => ['Instalar/licenciar', 'fa-solid fa-download'],
                    'access'   => ['Acesso a pasta/site/equipe', 'fa-solid fa-folder-open'],
                    'mfa'      => ['Reconfigurar MFA / troca de celular', 'fa-solid fa-mobile-screen'],
                    'recover'  => ['Recuperar arquivo apagado', 'fa-solid fa-trash-arrow-up'],
                    'password' => ['Senha', 'fa-solid fa-key'],
                ]],
                'desc' => ['type' => 'textarea', 'label' => 'Descrição / mensagem de erro', 'msg' => 'Descrição', 'required' => true],
                'recover_file' => ['type' => 'text', 'label' => 'Para recuperação: nome do arquivo', 'msg' => 'Arquivo e data aproximada', 'show' => ['need' => ['recover']], 'required' => true, 'half' => true, 'msg_join' => ['recover_date', ' – ']],
                'recover_date' => ['type' => 'date', 'label' => 'Data aproximada', 'show' => ['need' => ['recover']], 'half' => true, 'in_msg' => false],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
            ],
        ],
        'sw-vpn' => [
            'cat' => 'Software Diversos', 'sub' => 'VPN',
            'notice' => ['info', 'Antes de abrir por erro, confira se a internet está funcionando e reinicie o computador.'],
            'subject' => '[VPN] {need} – {_user}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['noconn', 'nosys', 'drops']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['noconn', 'nosys', 'password']], 'then' => 4]]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'noconn'   => ['Não conecta', 'fa-solid fa-plug-circle-xmark'],
                    'nosys'    => ['Conecta mas não acessa sistemas', 'fa-solid fa-server'],
                    'drops'    => ['Cai com frequência', 'fa-solid fa-wifi'],
                    'grant'    => ['Liberar acesso VPN', 'fa-solid fa-user-shield'],
                    'install'  => ['Instalar em novo equipamento', 'fa-solid fa-laptop'],
                    'password' => ['Senha', 'fa-solid fa-key'],
                ]],
                'internet' => ['type' => 'seg', 'options' => self::YN, 'label' => 'A internet funciona sem a VPN?', 'msg' => 'A internet funciona sem a VPN', 'show' => ['need' => ['noconn', 'nosys', 'drops']], 'required' => true],
                'internet_tip' => ['type' => 'note', 'tone' => 'warn', 'show' => ['need' => ['noconn', 'nosys', 'drops'], 'internet' => ['no']], 'text' => 'Sem internet a VPN não conecta: o problema parece ser a conexão de casa. Teste outra rede (ex.: o roteador do celular) antes de enviar.'],
                'error' => ['type' => 'textarea', 'label' => 'Mensagem de erro', 'show' => ['need' => ['noconn', 'nosys', 'drops']]],
                'manager' => ['type' => 'text', 'label' => 'Gestor que aprova', 'show' => ['need' => ['grant']], 'required' => true, 'placeholder' => 'Nome do seu gestor'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Print', 'show' => ['need' => ['noconn', 'nosys', 'drops']], 'hint' => 'Opcional: print da mensagem de erro.'],
            ],
        ],
        'sw-outros' => [
            'cat' => 'Software Diversos', 'sub' => 'Outros',
            'notice' => ['warn', 'Para softwares que não estão na lista. Instalação de software novo precisa de aprovação do gestor e pode exigir compra de licença (ver Compras).'],
            'subject' => '[Software] {name} – {need}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['error']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['update', 'uninstall']], 'then' => 2]]],
            'link_asset' => ['asset' => 'Computer'],
            'fields' => [
                'name' => ['type' => 'text', 'label' => 'Nome do software', 'required' => true, 'placeholder' => 'Ex.: AutoCAD, 7-Zip'],
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'error'     => ['Erro/não funciona', 'fa-solid fa-triangle-exclamation'],
                    'install'   => ['Instalar', 'fa-solid fa-download'],
                    'update'    => ['Atualizar', 'fa-solid fa-rotate'],
                    'uninstall' => ['Desinstalar', 'fa-solid fa-trash-can'],
                ]],
                'license' => ['type' => 'seg', 'options' => ['free' => 'Gratuito', 'paid' => 'Pago', 'unknown' => 'Não sei'], 'label' => 'É gratuito ou precisa de licença?', 'msg' => 'Gratuito ou pago', 'show' => ['need' => ['install']], 'required' => true],
                'license_tip' => ['type' => 'note', 'tone' => 'warn', 'show' => ['need' => ['install'], 'license' => ['paid']], 'text' => 'Software pago pode precisar de compra de licença: talvez seja preciso abrir também um chamado em Administrativo › Compras.'],
                'usage' => ['type' => 'textarea', 'label' => 'Para que vai usar?', 'msg' => 'Para que vai usar', 'show' => ['need' => ['install']], 'required' => true],
                'asset' => ['type' => 'text', 'label' => 'Patrimônio', 'msg' => 'Patrimônio / computador', 'prefill' => 'computer', 'placeholder' => 'Ex.: ATV-0123', 'hint' => 'Já vem o do seu computador; troque se for outro equipamento. Vazio = o computador do seu cadastro.'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
            ],
        ],
        'infra-computador' => [
            'cat' => 'Infraestrutura', 'sub' => 'Computador e Notebook',
            'notice' => ['info', 'Antes de abrir, reinicie o equipamento. Troca ou equipamento novo depende de aprovação do gestor e pode exigir compra (até 30 dias úteis).'],
            'subject' => '[Computador] {need} – {asset}',
            // Computador do patrimonio (ou o do usuario) fica ligado ao chamado
            'link_asset' => ['asset' => 'Computer'],
            'kind' => ['default' => 'incident'],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['noboot', 'crash', 'virus']], 'then' => 4]]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que está acontecendo?', 'msg' => 'O que está acontecendo', 'required' => true, 'options' => [
                    'noboot' => ['Não liga', 'fa-solid fa-power-off'],
                    'slow'   => ['Lento', 'fa-solid fa-hourglass-half'],
                    'crash'  => ['Tela azul / reinicia', 'fa-solid fa-rotate'],
                    'av'     => ['Sem som ou vídeo', 'fa-solid fa-volume-xmark'],
                    'hw'     => ['Tela/teclado/bateria com defeito', 'fa-solid fa-keyboard'],
                    'virus'  => ['Vírus ou comportamento estranho', 'fa-solid fa-virus'],
                    'other'  => ['Outro', 'fa-solid fa-ellipsis'],
                ]],
                'virus_tip' => ['type' => 'note', 'tone' => 'warn', 'show' => ['need' => ['virus']], 'text' => 'Desconecte o cabo de rede ou o Wifi e não desligue o computador até a TI responder.'],
                'device' => ['type' => 'seg', 'options' => ['Desktop' => 'Desktop', 'Notebook' => 'Notebook'], 'label' => 'Tipo de equipamento', 'required' => true],
                'asset' => ['type' => 'text', 'label' => 'Patrimônio', 'prefill' => 'computer', 'placeholder' => 'Ex.: ATV-0123', 'hint' => 'Já vem o do seu computador; troque se for outro equipamento. Vazio = o computador do seu cadastro.'],
                'damage' => ['type' => 'seg', 'options' => self::YN, 'label' => 'Teve queda, líquido ou dano físico?', 'msg' => 'Teve queda, líquido ou dano físico', 'show' => ['need' => ['noboot', 'hw']], 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
                'files' => ['type' => 'files', 'label' => 'Fotos ou print', 'hint' => 'Opcional: foto do equipamento ou print da tela.'],
            ],
        ],
        'infra-impressoras' => [
            'cat' => 'Infraestrutura', 'sub' => 'Impressoras',
            'notice' => ['info', 'Falta de papel é com o setor de compras. Falta de toner, atolamento ou erro na impressora são com a TI.'],
            'subject' => '[Impressora] {need} – {printer_model}',
            // Impressora escolhida fica ligada ao chamado
            'kind' => ['default' => 'incident', 'rules' => [['if' => ['need' => ['toner', 'install']], 'then' => 'service']]],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['need' => ['noprint', 'scan'], 'scope' => ['all']], 'then' => 4],
                ['if' => ['need' => ['install']], 'then' => 2],
            ]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que está acontecendo?', 'msg' => 'O que está acontecendo', 'required' => true, 'options' => [
                    'noprint' => ['Não imprime', 'fa-solid fa-print'],
                    'jam'     => ['Atolamento de papel', 'fa-solid fa-file-circle-exclamation'],
                    'toner'   => ['Toner/tinta acabando', 'fa-solid fa-droplet'],
                    'faded'   => ['Impressão falhada/manchada', 'fa-solid fa-brush'],
                    'scan'    => ['Scanner não envia', 'fa-solid fa-file-import'],
                    'install' => ['Instalar impressora no meu computador', 'fa-solid fa-plug'],
                ]],
                // Lista filtrada pela filial; "Outra" pede o modelo
                'printer_model' => ['type' => 'text', 'label' => 'Qual o modelo da impressora?', 'msg' => 'Modelo da impressora', 'required' => true, 'placeholder' => 'Ex.: HP LaserJet M428 (fica na etiqueta da frente)'],
                'scope' => ['type' => 'seg', 'options' => ['me' => 'Só o meu', 'all' => 'Todos'], 'label' => 'Afeta só o seu computador ou todos?', 'msg' => 'Afeta', 'hide' => ['need' => ['toner', 'install']], 'required' => true],
                'display' => ['type' => 'text', 'label' => 'Mensagem no visor', 'hide' => ['need' => ['toner', 'install']], 'placeholder' => 'O que aparece no painel da impressora'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
                'files' => ['type' => 'files', 'label' => 'Foto', 'hide' => ['need' => ['toner', 'install']], 'hint' => 'Opcional: foto do visor ou da impressão.'],
            ],
        ],
        'infra-internet' => [
            'cat' => 'Infraestrutura', 'sub' => 'Internet e Wifi',
            'notice' => ['warn', 'Antes de abrir, veja se o celular ou outro computador conecta na mesma rede. Se a filial inteira estiver sem internet, avise também a TI por telefone{ti_phone}.'],
            'subject' => '[Internet] {need} – {branch}',
            'kind' => ['default' => 'incident', 'rules' => [['if' => ['need' => ['guest']], 'then' => 'service']]],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['need' => ['down'], 'others' => ['yes']], 'then' => 5],
                ['if' => ['need' => ['down', 'nowifi']], 'then' => 4],
                ['if' => ['need' => ['slow', 'drops'], 'others' => ['yes']], 'then' => 4],
                ['if' => ['need' => ['guest']], 'then' => 2],
            ]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que está acontecendo?', 'msg' => 'O que está acontecendo', 'required' => true, 'options' => [
                    'down'   => ['Sem internet', 'fa-solid fa-plug-circle-xmark'],
                    'slow'   => ['Lenta', 'fa-solid fa-gauge-simple'],
                    'drops'  => ['Cai com frequência', 'fa-solid fa-arrow-trend-down'],
                    'nowifi' => ['Não conecta no Wifi', 'fa-solid fa-wifi'],
                    'site'   => ['Site específico não abre', 'fa-solid fa-globe'],
                    'guest'  => ['Liberar Wifi para dispositivo', 'fa-solid fa-mobile-screen'],
                ]],
                'conn' => ['type' => 'seg', 'options' => ['Cabo' => 'Cabo', 'Wifi' => 'Wifi'], 'label' => 'Conexão', 'hide' => ['need' => ['guest']], 'required' => true],
                'branch' => ['type' => 'select', 'source' => 'branches', 'label' => 'Filial', 'required' => true, 'half' => true],
                'site' => ['type' => 'text', 'label' => 'Site ou sistema que não abre', 'show' => ['need' => ['site']], 'required' => true, 'half' => true],
                'others' => ['type' => 'seg', 'options' => self::YNU, 'label' => 'Afeta outras pessoas no mesmo local?', 'msg' => 'Afeta outras pessoas', 'hide' => ['need' => ['guest']], 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação', 'hide' => ['need' => ['guest']]],
                'device' => ['type' => 'textarea', 'label' => 'Tipo de dispositivo e para quem é', 'msg' => 'Observação', 'show' => ['need' => ['guest']], 'required' => true, 'placeholder' => 'Ex.: celular do visitante João, da empresa X, até sexta'],
            ],
        ],
        'infra-perifericos' => [
            'cat' => 'Infraestrutura', 'sub' => 'Periféricos',
            'notice' => ['info', 'Troca de periférico com defeito: devolva o item antigo à TI. Itens novos sem estoque entram em Compras.'],
            'subject' => '[Periférico] {item} – {need}',
            'kind' => ['default' => 'incident', 'rules' => [['if' => ['need' => ['new']], 'then' => 'service']]],
            'prio' => ['default' => 3, 'rules' => [['if' => ['need' => ['new']], 'then' => 2]]],
            'fields' => [
                'item' => ['type' => 'select', 'label' => 'Qual item?', 'msg' => 'Qual item', 'required' => true, 'options' => [
                    'Mouse' => 'Mouse', 'Teclado' => 'Teclado', 'Fone/headset' => 'Fone/headset', 'Monitor' => 'Monitor',
                    'Webcam' => 'Webcam', 'Dock/adaptador' => 'Dock/adaptador', 'Cabo' => 'Cabo', 'Outro' => 'Outro',
                ]],
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'defect' => ['Está com defeito', 'fa-solid fa-triangle-exclamation'],
                    'new'    => ['Preciso de um novo/adicional', 'fa-solid fa-box-open'],
                ]],
                'defect' => ['type' => 'textarea', 'label' => 'Descreva o defeito', 'msg' => 'Descrição do defeito', 'show' => ['need' => ['defect']], 'required' => true],
                'why' => ['type' => 'text', 'label' => 'Justificativa', 'show' => ['need' => ['new']], 'required' => true],
                'branch' => ['type' => 'select', 'source' => 'branches', 'label' => 'Filial para entrega', 'required' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
            ],
        ],
        'infra-telefonia' => [
            'cat' => 'Infraestrutura', 'sub' => 'Telefonia',
            'notice' => ['warn', 'Celular corporativo novo depende de aprovação e exige compra. Em caso de perda ou roubo, o chamado já abre com prioridade Urgente para bloqueio imediato.'],
            'subject' => '[Telefonia] {need} – {number}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['ramal', 'phone', 'lost']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['need' => ['lost']], 'then' => 5],
                ['if' => ['need' => ['ramal', 'phone']], 'then' => 4],
            ]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'ramal'     => ['Ramal sem linha/defeito', 'fa-solid fa-phone-slash'],
                    'phone'     => ['Celular corporativo com problema', 'fa-solid fa-mobile-screen'],
                    'lost'      => ['Perda ou roubo', 'fa-solid fa-user-secret'],
                    'newramal'  => ['Novo ramal', 'fa-solid fa-phone'],
                    'newphone'  => ['Novo celular/chip', 'fa-solid fa-sim-card'],
                    'transfer'  => ['Transferir linha', 'fa-solid fa-right-left'],
                ]],
                'number' => ['type' => 'text', 'label' => 'Número ou ramal', 'msg' => 'Número', 'hide' => ['need' => ['newramal', 'newphone']], 'required' => true, 'half' => true],
                'imei' => ['type' => 'text', 'label' => 'Patrimônio / IMEI', 'show' => ['need' => ['phone', 'lost']], 'prefill' => 'phone', 'half' => true],
                'desc' => ['type' => 'textarea', 'label' => 'Descrição', 'required' => true],
                'bo' => ['type' => 'files', 'label' => 'Boletim de ocorrência', 'msg' => 'Boletim de ocorrência', 'empty' => 'a anexar', 'show' => ['need' => ['lost']], 'hint' => 'Pode anexar depois, no chamado, para não atrasar o bloqueio.'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
            ],
        ],
        'adm-compras' => [
            'cat' => 'Administrativo', 'sub' => 'Compras',
            'notice' => ['warn', 'Compras de TI levam até 30 dias úteis entre cotação, aprovação e entrega. A TI define a especificação técnica; compras sem aprovação não seguem.'],
            'subject' => '[Compras] {item} – {qty} – {who}',
            // Chamados informados ficam ligados ao de compras
            'link_tickets' => ['defect_ticket'],
            // Nao vai direto para Compras: fica com o gestor do T.I. (PurchaseRequest)
            'to_manager' => true,
            'kind' => ['default' => 'service'],
            'prio' => ['default' => 3, 'rules' => [['if' => ['reason' => ['replace']], 'then' => 4]]],
            'fields' => [
                'item' => ['type' => 'select', 'label' => 'O que precisa comprar?', 'msg' => 'O que precisa comprar', 'required' => true, 'half' => true, 'options' => [
                    'Computador/Notebook' => 'Computador/Notebook', 'Monitor' => 'Monitor', 'Periférico' => 'Periférico', 'Celular' => 'Celular',
                    'Licença de software' => 'Licença de software', 'Equipamento de rede' => 'Equipamento de rede', 'Outro' => 'Outro',
                ]],
                'qty' => ['type' => 'number', 'label' => 'Quantidade', 'required' => true, 'half' => true, 'default' => '1'],
                'desc' => ['type' => 'textarea', 'label' => 'Descrição / modelo sugerido', 'msg' => 'Descrição / modelo', 'required' => true],
                'who' => ['type' => 'text', 'label' => 'Para quem / qual setor?', 'msg' => 'Para quem / setor', 'required' => true],
                'reason' => ['type' => 'choice', 'label' => 'Motivo', 'required' => true, 'msg_join' => [['defect_ticket', ' – chamado do defeito #']], 'options' => [
                    'replace' => ['Substituição por defeito', 'fa-solid fa-screwdriver-wrench'],
                    'expand'  => ['Expansão', 'fa-solid fa-up-right-and-down-left-from-center'],
                    'project' => ['Projeto', 'fa-solid fa-diagram-project'],
                ]],
                'defect_ticket' => ['type' => 'number', 'label' => 'Número do chamado do defeito', 'ticket' => true, 'show' => ['reason' => ['replace']], 'required' => true, 'in_msg' => false, 'half' => true],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
            ],
        ],
        'adm-assinatura' => [
            'cat' => 'Administrativo', 'sub' => 'Assinatura de e-mail',
            'notice' => ['info', 'Adicione as pessoas e o novo cargo de cada uma. O pedido passa pela aprovação do T.I. e, aprovado, a assinatura de cada uma é atualizada sozinha no Outlook.'],
            'subject' => '[Assinatura] {_people}',
            // RhRequests (Ativa Assinatura): o Jarbas assume e o T.I. aprova em Contas Microsoft
            'signature_request' => true,
            'kind' => ['default' => 'service'],
            'prio' => ['default' => 3],
            'fields' => [
                // Uma linha por pessoa com o cargo novo dela (id do usuario => cargo)
                'people' => ['type' => 'people_roles', 'source' => 'people', 'label' => 'Pessoas e novos cargos', 'msg' => 'Pessoas e novos cargos', 'required' => true],
                'notes' => ['type' => 'textarea', 'label' => 'Observação'],
            ],
        ],
        'infra-redes' => [
            'cat' => 'Infraestrutura', 'sub' => 'Redes e Servidores',
            'notice' => ['warn', 'Acesso a pasta compartilhada depende da aprovação do gestor do setor dono da pasta. Recuperação de arquivo depende do backup: informe o caminho e a data aproximada.'],
            'subject' => '[Rede] {need} – {path} – {system}',
            'kind' => ['default' => 'service', 'rules' => [['if' => ['need' => ['noaccess', 'down']], 'then' => 'incident']]],
            'prio' => ['default' => 3, 'rules' => [
                ['if' => ['need' => ['down'], 'scope' => ['many']], 'then' => 5],
                ['if' => ['need' => ['down']], 'then' => 4],
                ['if' => ['need' => ['noaccess'], 'scope' => ['many']], 'then' => 4],
            ]],
            'fields' => [
                'need' => ['type' => 'choice', 'label' => 'O que você precisa?', 'msg' => 'O que você precisa', 'required' => true, 'options' => [
                    'noaccess' => ['Pasta de rede não abre', 'fa-solid fa-folder-minus'],
                    'grant'    => ['Liberar acesso a pasta', 'fa-solid fa-folder-plus'],
                    'recover'  => ['Recuperar arquivo apagado', 'fa-solid fa-trash-arrow-up'],
                    'down'     => ['Servidor ou sistema fora do ar', 'fa-solid fa-server'],
                    'space'    => ['Pasta cheia / sem espaço', 'fa-solid fa-hard-drive'],
                ]],
                'path' => ['type' => 'text', 'label' => 'Caminho da pasta', 'msg' => 'Pasta', 'hide' => ['need' => ['down']], 'required' => true, 'placeholder' => 'Ex.: \\\\servidor\\Financeiro'],
                'system' => ['type' => 'text', 'label' => 'Qual servidor ou sistema?', 'msg' => 'Servidor / sistema', 'show' => ['need' => ['down']], 'required' => true],
                'perm' => ['type' => 'seg', 'options' => ['read' => 'Só leitura', 'write' => 'Leitura e escrita'], 'label' => 'Tipo de acesso', 'msg' => 'Tipo de acesso', 'show' => ['need' => ['grant']], 'required' => true],
                'manager' => ['type' => 'text', 'label' => 'Gestor que aprova', 'show' => ['need' => ['grant']], 'required' => true, 'placeholder' => 'Gestor do setor dono da pasta'],
                'file' => ['type' => 'text', 'label' => 'Nome do arquivo', 'msg' => 'Arquivo e data aproximada', 'show' => ['need' => ['recover']], 'required' => true, 'half' => true, 'msg_join' => ['file_date', ' – ']],
                'file_date' => ['type' => 'date', 'label' => 'Data aproximada', 'show' => ['need' => ['recover']], 'half' => true, 'in_msg' => false],
                'scope' => ['type' => 'seg', 'options' => ['me' => 'Só comigo', 'many' => 'Vários colegas'], 'label' => 'Acontece com quem?', 'msg' => 'Acontece com', 'show' => ['need' => ['noaccess', 'down']], 'required' => true],
                'desc' => ['type' => 'textarea', 'label' => 'Mensagem de erro / descrição'],
                'priority' => ['type' => 'priority', 'label' => 'Prioridade'],
                'files' => ['type' => 'files', 'label' => 'Print', 'hint' => 'Opcional: print da mensagem de erro.'],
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
        if (isset($field['other'])) {
            $f = $field;
            unset($f['other']);
            return self::options($f) + ['other' => $field['other'][0]];
        }
        if (isset($field['options'])) {
            return array_map(static fn ($o) => is_array($o) ? $o[0] : $o, $field['options']);
        }
        $list = [];
        if (($field['source'] ?? '') === 'modules') {
            $list = TicketCategories::MODULES;
        } elseif (($field['source'] ?? '') === 'printers') {
            return array_map(static fn (array $p): string => $p['label'], self::printerList());
        } elseif (($field['source'] ?? '') === 'sectors') {
            $list = self::sectors();
        } elseif (($field['source'] ?? '') === 'people') {
            return self::people();
        } elseif (($field['source'] ?? '') === 'branches') {
            try {
                $list = Vault::branchOptions();
            } catch (\Throwable $e) {
                $list = [];
            }
        }
        return array_combine($list, $list) ?: [];
    }

    /** Filial de cada opcao (Branch::rank) para filtrar uma lista pela outra; 100 = sem filial. */
    public static function optionRanks(array $field): array
    {
        $out = [];
        if (($field['source'] ?? '') === 'printers') {
            $out = array_map(static fn (array $p): int => $p['rank'], self::printerList());
        } elseif (($field['source'] ?? '') === 'branches') {
            foreach (self::options($field) as $k => $n) {
                $out[(string) $k] = Branch::rank((string) $n);
            }
        }
        return $out;
    }

    /**
     * Impressoras do Ativa Print (modelo e setor de cada filial): 'ap<id>' =>
     * [label, rank da filial, id da impressora no GLPI]. Sem o Ativa Print,
     * as impressoras do GLPI.
     */
    public static function printerList(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        try {
            if ($DB->tableExists('glpi_plugin_ativaprint_printers')) {
                PrinterBranches::ensure();
                $info = [];
                foreach ($DB->request([
                    'SELECT'    => ['a.id', 'a.name', 'a.model', 'a.sector', 'a.ip', 'a.branch', 'a.printers_id', 'l.completename AS location'],
                    'FROM'      => 'glpi_plugin_ativaprint_printers AS a',
                    'LEFT JOIN' => [
                        'glpi_printers AS p'  => ['ON' => ['p' => 'id', 'a' => 'printers_id']],
                        'glpi_locations AS l' => ['ON' => ['l' => 'id', 'p' => 'locations_id']],
                    ],
                    'WHERE'     => ['a.is_active' => 1],
                ]) as $r) {
                    $name = trim((string) $r['name']);
                    $model = trim((string) $r['model']);
                    $sector = trim((string) $r['sector']);
                    // Filial: local no GLPI, setor ou nome; senao pelas maquinas que a usam (PrinterBranches)
                    $info[(int) $r['id']] = ['ip' => trim((string) $r['ip']), 'text' => trim((string) $r['location'] . ' ' . $sector . ' ' . $name), 'stored' => trim((string) $r['branch'])];
                    $rank = 100;
                    $label = $model !== '' && mb_stripos($name, $model) === false ? $model . ' (' . $name . ')' : ($name !== '' ? $name : $model);
                    $room = $sector !== '' && $sector !== 'Geral' && Branch::rank($sector) === 100 ? $sector : '';
                    $out['ap' . $r['id']] = ['label' => $label . ($room !== '' ? ' — ' . $room : ''), 'rank' => $rank, 'glpi' => (int) $r['printers_id']];
                }
                foreach (PrinterBranches::ranks($info) as $id => $rk) {
                    $out['ap' . $id]['rank'] = $rk;
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Impressoras do Ativa Print: ' . $e->getMessage() . "\n");
        }
        if ($out === []) {
            foreach (PrinterRequest::printers() as $id => $pr) {
                $loc = trim((string) preg_replace('/^.*>\s*/', '', $pr['location']));
                $room = $loc !== '' && Branch::rank($loc) === 100 ? $loc : '';
                $out[(string) $id] = ['label' => PrinterRequest::label($pr) . ($room !== '' ? ' — ' . $room : ''), 'rank' => Branch::rank($pr['location']), 'glpi' => (int) $id];
            }
        }
        uasort($out, static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: strnatcasecmp($a['label'], $b['label']));
        return $cache = $out;
    }

    /** Filial do usuario (Branch::rank) pelo local do cadastro ou, sem local, pela entidade; 100 = nao sabe. */
    public static function userRank(int $uid): int
    {
        try {
            $u = new \User();
            if (!$u->getFromDB($uid)) {
                return 100;
            }
            $loc = new \Location();
            if ((int) $u->fields['locations_id'] > 0 && $loc->getFromDB((int) $u->fields['locations_id'])) {
                $rank = Branch::rank((string) $loc->fields['completename']);
                if ($rank !== 100) {
                    return $rank;
                }
            }
            // Sem local no cadastro: a filial do computador dele no Ativa Rede
            $rank = PrinterBranches::userMachineRank($uid);
            if ($rank !== 100) {
                return $rank;
            }
            $ent = new \Entity();
            if ($ent->getFromDB((int) ($_SESSION['glpiactive_entity'] ?? $u->fields['entities_id']))) {
                return Branch::rank((string) $ent->fields['completename']);
            }
        } catch (\Throwable $e) {
            return 100;
        }
        return 100;
    }

    /** Filial do cadastro do usuario (nome da lista de filiais). */
    public static function branchOf(int $uid): string
    {
        $rank = self::userRank($uid);
        if ($rank === 100) {
            return '';
        }
        foreach (self::options(['source' => 'branches']) as $k => $n) {
            if (Branch::rank((string) $n) === $rank) {
                return (string) $k;
            }
        }
        return '';
    }

    /**
     * Pessoas da Ativa (id => nome sem o "- Ativa Locacao"), ativas, em ordem.
     * Quando o cadastro usa o sufixo da empresa, so entram as que tem.
     */
    public static function people(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $all = [];
        $company = [];
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        try {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'firstname', 'realname'], 'FROM' => 'glpi_users',
                'WHERE'  => ['is_active' => 1, 'is_deleted' => 0, ['NOT' => ['id' => $jarbas > 0 ? $jarbas : -1]]],
            ]) as $u) {
                $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
                if ($full === '') {
                    continue;
                }
                $all[(int) $u['id']] = UserNames::clean($full);
                if (UserNames::isCompany($full)) {
                    $company[(int) $u['id']] = $all[(int) $u['id']];
                }
            }
        } catch (\Throwable $e) {
            $all = [];
        }
        $list = $company !== [] ? $company : $all;
        uasort($list, static fn (string $a, string $b): int => strcoll($a, $b) ?: strcasecmp($a, $b));
        return $cache = $list;
    }

    /** Setores (grupos do GLPI), nome curto, em ordem. */
    private static function sectors(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        try {
            foreach ($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_groups', 'ORDER' => 'name']) as $g) {
                $n = trim((string) $g['name']);
                if ($n !== '') {
                    $out[mb_strtolower($n)] = $n;
                }
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        return $cache = array_values($out);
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
            } elseif ($f['type'] === 'people_roles') {
                // id da pessoa => cargo; so pessoas da lista, cargo obrigatorio em cada uma
                $opts = self::options($f);
                $values[$key] = [];
                foreach ((array) ($p[$key] ?? []) as $uid => $role) {
                    if (isset($opts[(int) $uid])) {
                        $values[$key][(int) $uid] = mb_substr(trim((string) $role), 0, 80);
                    }
                }
                $noRole = array_keys(array_filter($values[$key], static fn (string $r): bool => $r === ''));
                if ($noRole !== []) {
                    throw new \InvalidArgumentException('Informe o novo cargo de ' . implode(', ', array_map(static fn (int $u): string => $opts[$u], $noRole)) . '.');
                }
            } elseif (!in_array($f['type'], ['files', 'note'], true)) {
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
                $values[$key] = in_array($f['type'], ['multi', 'people_roles'], true) ? [] : '';
                continue;
            }
            $v = $values[$key] ?? null;
            // Valor fora da lista conta como vazio
            if (in_array($f['type'], ['select', 'choice', 'seg'], true) && $v !== '' && !isset(self::options($f)[$v])) {
                $values[$key] = $v = '';
            }
            if ($f['type'] === 'number' && $v !== '') {
                $v = ltrim((string) $v, '#');
                $values[$key] = $v = ctype_digit($v) && (int) $v > 0 ? (string) (int) $v : '';
                // Numero de chamado: precisa existir
                if ($v !== '' && !empty($f['ticket']) && TicketNumbers::idOf((int) $v) === 0) {
                    throw new \InvalidArgumentException('Chamado #' . $v . ' não encontrado (' . $f['label'] . ').');
                }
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

        // Patrimonio vazio: usa o computador/celular do cadastro do usuario
        foreach ($shown as $key => $f) {
            if (in_array($f['prefill'] ?? '', ['computer', 'phone'], true) && ($values[$key] ?? '') === '') {
                $values[$key] = self::assetOf($uid, (string) $f['prefill']);
            }
        }
        $kind = (string) self::rule($form['kind'], $values);
        // Nome de quem abre, para o assunto ({_user})
        $values['_user'] = TaskApproval::userName($uid);
        // Nomes das pessoas (assunto do pedido de assinatura)
        foreach ($shown as $key => $f) {
            if ($f['type'] === 'people_roles') {
                $names = array_map(static fn (int $u): string => (string) (self::options($f)[$u] ?? ''), array_keys((array) $values[$key]));
                $values['_people'] = count($names) > 3 ? implode(', ', array_slice($names, 0, 3)) . ' e mais ' . (count($names) - 3) : implode(', ', $names);
            }
        }
        // Prioridade fixa pela regra (o usuario nao escolhe)
        $priority = (int) self::rule($form['prio'], $values);

        // Mensagem: cabecalho + "Pergunta: resposta"
        $lines = [];
        foreach ($shown as $key => $f) {
            if (in_array($f['type'], ['priority', 'note'], true) || ($f['in_msg'] ?? true) === false) {
                continue;
            }
            $label = $f['msg'] ?? $f['label'];
            // Anexos ja ficam no chamado: na mensagem so o aviso de "a anexar" (ex.: B.O.)
            if ($f['type'] === 'files') {
                if ($fileNames === [] && isset($f['empty'], $f['msg'])) {
                    $lines[] = [$f['msg'], $f['empty']];
                }
                continue;
            }
            $d = self::display($f, $values[$key] ?? '');
            // Dois campos numa linha ("Prazo desejado: 10/01/2027 – motivo: ...")
            if (isset($f['msg_join'])) {
                $joins = is_array($f['msg_join'][0]) ? $f['msg_join'] : [$f['msg_join']];
                $d = $d !== '' ? $d : '—';
                foreach ($joins as [$other, $glue]) {
                    $o = isset($shown[$other]) ? self::display($form['fields'][$other], $values[$other] ?? '') : '';
                    $d .= $o !== '' ? $glue . $o : '';
                }
                $d = trim($d) === '—' ? '' : trim($d);
            }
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
        if (!empty($form['to_manager'])) {
            $opt = static fn (string $k): string => (string) (self::options($form['fields'][$k])[$values[$k] ?? ''] ?? ($values[$k] ?? ''));
            $html = PurchaseRequest::summary($uid, trim(($values['qty'] ?? '1') . ' × ' . $opt('item') . (($values['desc'] ?? '') !== '' ? ' (' . $values['desc'] . ')' : '')), (string) ($values['who'] ?? ''), mb_strtolower($opt('reason'))) . $html;
        }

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
        self::links($form, $values, $id, $uid);
        if (!empty($form['to_manager'])) {
            PurchaseRequest::toManager($id, (string) $input['name']);
        }
        if ($approval !== null) {
            OpenApproval::request($id, $approval, (string) $form['approval']['what']);
        }
        // Assinatura de e-mail: o Jarbas assume e pede a aprovacao do T.I.
        if (!empty($form['signature_request']) && class_exists(\GlpiPlugin\Ativaassinatura\RhRequests::class) && \Plugin::isPluginActive('ativaassinatura')) {
            try {
                \GlpiPlugin\Ativaassinatura\RhRequests::open($id, (array) ($values['people'] ?? []), $uid);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Pedido de assinatura: ' . $e->getMessage() . "\n");
            }
        }
        return $id;
    }

    /** Liga ao chamado o item escolhido (link_item) e os chamados informados (link_tickets). */
    private static function links(array $form, array $values, int $id, int $uid): void
    {
        global $DB;
        try {
            foreach ($form['link_asset'] ?? [] as $key => $itemtype) {
                $iid = self::findAsset($itemtype, (string) ($values[$key] ?? ''), $uid);
                if ($iid > 0) {
                    $DB->insert('glpi_items_tickets', ['itemtype' => $itemtype, 'items_id' => $iid, 'tickets_id' => $id]);
                }
            }
            foreach ($form['link_item'] ?? [] as $key => $itemtype) {
                $v = (string) ($values[$key] ?? '');
                // Impressora do Ativa Print: liga a do GLPI correspondente
                $iid = ($form['fields'][$key]['source'] ?? '') === 'printers' ? (int) (self::printerList()[$v]['glpi'] ?? 0) : (int) $v;
                if ($iid > 0) {
                    $DB->insert('glpi_items_tickets', ['itemtype' => $itemtype, 'items_id' => $iid, 'tickets_id' => $id]);
                }
            }
            foreach ($form['link_tickets'] ?? [] as $key) {
                // Valor digitado = numero do chamado (#1, #2...)
                $other = TicketNumbers::idOf((int) ($values[$key] ?? 0));
                if ($other > 0 && $other !== $id) {
                    $DB->insert('glpi_tickets_tickets', ['tickets_id_1' => $id, 'tickets_id_2' => $other, 'link' => 1]);
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Ligacoes da abertura guiada: ' . $e->getMessage() . "\n");
        }
    }

    /** Item pelo patrimonio ou nome (o do usuario primeiro); sem texto, o do usuario. */
    private static function findAsset(string $itemtype, string $text, int $uid): int
    {
        global $DB;
        $table = $itemtype === 'Phone' ? 'glpi_phones' : 'glpi_computers';
        $text = trim($text);
        $where = ['is_deleted' => 0, 'is_template' => 0];
        $rows = [];
        $where[] = $text !== '' ? ['OR' => ['otherserial' => $text, 'name' => $text]] : ['users_id' => $uid];
        foreach ($DB->request([
            'SELECT' => ['id', 'users_id'], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => 'date_mod DESC', 'LIMIT' => 5,
        ]) as $r) {
            $rows[] = $r;
        }
        if (empty($rows)) {
            return 0;
        }
        foreach ($rows as $r) {
            if ((int) $r['users_id'] === $uid) {
                return (int) $r['id'];
            }
        }
        return (int) $rows[0]['id'];
    }

    /** Patrimonio do cadastro do usuario: computador ou celular mais recente dele. */
    public static function assetOf(int $uid, string $kind): string
    {
        global $DB;
        $table = $kind === 'phone' ? 'glpi_phones' : 'glpi_computers';
        try {
            foreach ($DB->request([
                'SELECT' => ['name', 'otherserial'], 'FROM' => $table,
                'WHERE'  => ['users_id' => $uid, 'is_deleted' => 0, 'is_template' => 0],
                'ORDER'  => 'date_mod DESC', 'LIMIT' => 1,
            ]) as $r) {
                return trim((string) $r['otherserial']) !== '' ? trim((string) $r['otherserial']) : trim((string) $r['name']);
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /** Assunto pelo modelo; partes vazias saem. */
    public static function subject(array $form, array $values): string
    {
        $parts = [];
        foreach (explode(' – ', $form['subject']) as $part) {
            $empty = false;
            $txt = preg_replace_callback('/\{(\w+)(?::(\d+))?\}/', static function (array $m) use ($form, $values, &$empty): string {
                $f = $form['fields'][$m[1]] ?? null;
                if ($f === null) {
                    // {_user} e outros valores que nao sao campos
                    $v = str_starts_with($m[1], '_') ? trim((string) ($values[$m[1]] ?? '')) : '';
                } else {
                    $v = self::visible($f, $values) ? self::display($f, $values[$m[1]] ?? '') : '';
                    // Opcao "Outra": no assunto vai o que a pessoa escreveu
                    if (isset($f['other']) && ($values[$m[1]] ?? '') === 'other' && trim((string) ($values[$f['other'][1]] ?? '')) !== '') {
                        $v = trim((string) $values[$f['other'][1]]);
                    }
                }
                if ($v === '' && isset($form['subject_empty'][$m[1]])) {
                    $v = $form['subject_empty'][$m[1]];
                }
                // {campo:N}: so as primeiras N palavras, numa linha
                if (($m[2] ?? '') !== '' && $v !== '') {
                    $words = preg_split('/\s+/u', trim($v)) ?: [];
                    $v = implode(' ', array_slice($words, 0, (int) $m[2])) . (count($words) > (int) $m[2] ? '…' : '');
                }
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
        if (is_array($v) && $f['type'] === 'people_roles') {
            // Uma linha por pessoa: "Nome → cargo"
            $opts = self::options($f);
            return implode("\n", array_map(static fn ($u, $r): string => ($opts[(int) $u] ?? '#' . $u) . ' → ' . $r, array_keys($v), $v));
        }
        if (is_array($v)) {
            // Lista com chave diferente do nome (ex.: pessoas por id): mostra o nome
            $opts = ($f['source'] ?? '') === 'people' ? self::options($f) : [];
            return $v !== [] ? implode(', ', array_map(static fn ($x): string => (string) ($opts[$x] ?? $x), $v)) : '';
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
