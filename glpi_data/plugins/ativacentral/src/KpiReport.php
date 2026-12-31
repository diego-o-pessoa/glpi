<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Session;
use Ticket;

/**
 * Relatorios > Indicadores de T.I.: tabela de KPIs de janeiro ate o mes escolhido.
 * Tudo sai de consulta ao banco, sem IA (a IA so le os chamados recorrentes,
 * Janetia\Recurrence). Sem dado = null na tela "N/D", nunca zero.
 * O que o GLPI nao mede (backup, uptime, custos...) o gestor preenche por mes.
 * Alertas, recorrentes, cruzamentos e sugestoes ficam em KpiInsights.
 */
final class KpiReport
{
    public const TABLE = 'glpi_plugin_ativacentral_kpivalues';
    private const GOALS_KEY = 'kpi_goals';
    /** Melhoria parada ha mais que isto (dias) entra em Pendentes antigas. */
    public const OLD_DAYS = 60;

    public const MONTHS = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    /** Texto que a abertura guiada grava no chamado de virus. */
    private const VIRUS = 'Vírus ou comportamento estranho';

    private const FILL = 'Botão Preencher dados e metas, nesta tela';

    /**
     * chave => [area, grupo, nome, unidade, melhor (up, down ou ''), o que falta quando N/D, onde registrar, preenchido a mao?]
     * Unidades: pct, h (horas uteis), d (dias), ms, n, note, money, idx.
     */
    public const KPIS = [
        'srv_up'       => ['Infraestrutura', 'Performance e disponibilidade', 'Disponibilidade de servidores', 'pct', 'up', 'O GLPI não monitora o tempo no ar dos servidores', self::FILL, true],
        'net_up'       => ['Infraestrutura', 'Performance e disponibilidade', 'Disponibilidade de rede / Wi-Fi', 'pct', 'up', 'O GLPI não monitora o tempo no ar da rede', self::FILL, true],
        'latency'      => ['Infraestrutura', 'Performance e disponibilidade', 'Latência média até o GLPI', 'ms', 'down', 'Nenhuma medição dos computadores guardada no mês', 'Ativa Workspace instalado e enviando (uma medição por dia)', false],
        'srv_cpu'      => ['Infraestrutura', 'Performance e disponibilidade', 'Uso de CPU (servidor do GLPI)', 'pct', 'down', 'Nenhuma medição guardada no mês', 'Automático, uma medição por dia a partir desta versão', false],
        'srv_mem'      => ['Infraestrutura', 'Performance e disponibilidade', 'Uso de memória (servidor do GLPI)', 'pct', 'down', 'Nenhuma medição guardada no mês', 'Automático, uma medição por dia a partir desta versão', false],
        'srv_disk'     => ['Infraestrutura', 'Performance e disponibilidade', 'Uso de disco (servidor do GLPI)', 'pct', 'down', 'Nenhuma medição guardada no mês', 'Automático, uma medição por dia a partir desta versão', false],
        'crit_infra'   => ['Infraestrutura', 'Performance e disponibilidade', 'Incidentes críticos de infraestrutura', 'n', 'down', 'Sem chamados no mês', 'Chamados: tipo Incidente, categoria Infraestrutura, prioridade Urgente', false],
        'capacity'     => ['Infraestrutura', 'Capacidade e continuidade', 'Capacidade utilizada vs. total', 'pct', 'down', 'Capacidade dos servidores e do armazenamento', self::FILL, true],
        'restore'      => ['Infraestrutura', 'Capacidade e continuidade', 'Tempo médio de restauração (h)', 'num', 'down', 'Testes de restauração de backup', self::FILL, true],
        'backup'       => ['Infraestrutura', 'Capacidade e continuidade', 'Sucesso de backup', 'pct', 'up', 'Resultado das rotinas de backup', self::FILL, true],
        'cost_user'    => ['Infraestrutura', 'Custos', 'Custo de infraestrutura por usuário', 'money', 'down', 'Custo mensal da infraestrutura', self::FILL, true],

        'sla_tto'      => ['Suporte técnico / Help Desk', 'Atendimento', 'SLA de atendimento (1ª resposta)', 'pct', 'up', 'Nenhum chamado do mês com prazo de 1ª resposta vencido ou cumprido', 'Cadastros › SLA dos chamados', false],
        'sla_ttr'      => ['Suporte técnico / Help Desk', 'Atendimento', 'SLA de resolução', 'pct', 'up', 'Nenhum chamado aberto no mês foi resolvido com prazo', 'Cadastros › SLA dos chamados', false],
        'first_reply'  => ['Suporte técnico / Help Desk', 'Atendimento', 'Tempo de primeira resposta', 'h', 'down', 'Nenhum chamado do mês com 1ª resposta', 'Resposta pública no chamado', false],
        'tma'          => ['Suporte técnico / Help Desk', 'Atendimento', 'Tempo médio de atendimento (TMA)', 'h', 'down', 'Nenhum chamado resolvido no mês tem tempo trabalhado', 'Duração nas tarefas do chamado', false],
        'tmr'          => ['Suporte técnico / Help Desk', 'Atendimento', 'Tempo médio de resolução (TMR)', 'h', 'down', 'Nenhum chamado resolvido no mês', 'Finalizar o chamado', false],
        'csat'         => ['Suporte técnico / Help Desk', 'Qualidade e satisfação', 'Nível de satisfação (1 a 5)', 'note', 'up', 'Nenhuma nota de chamado no mês', 'Nota do solicitante ao aprovar a entrega', false],
        'reopen'       => ['Suporte técnico / Help Desk', 'Qualidade e satisfação', 'Reabertura de chamados', 'pct', 'down', 'Nenhum chamado finalizado no mês', 'Finalizar o chamado', false],
        'incidents'    => ['Suporte técnico / Help Desk', 'Qualidade e satisfação', 'Incidentes abertos', 'n', 'down', 'Sem chamados no mês', 'Tipo Incidente no chamado', false],
        'critical'     => ['Suporte técnico / Help Desk', 'Qualidade e satisfação', 'Incidentes críticos', 'n', 'down', 'Sem chamados no mês', 'Tipo Incidente e prioridade Urgente no chamado', false],
        'recurrent'    => ['Suporte técnico / Help Desk', 'Qualidade e satisfação', 'Problemas recorrentes', 'n', 'down', 'A leitura dos chamados deste mês ainda não foi feita', 'Botão Ler os chamados com a IA, nesta tela', false],
        'per_tech'     => ['Suporte técnico / Help Desk', 'Produtividade', 'Chamados resolvidos por técnico (média)', 'num', '', 'Nenhum chamado resolvido no mês com responsável', 'Responsável do chamado', false],
        'one_touch'    => ['Suporte técnico / Help Desk', 'Produtividade', 'Resolvidos no primeiro contato', 'pct', 'up', 'Nenhum chamado resolvido no mês', 'Finalizar o chamado', false],
        'backlog'      => ['Suporte técnico / Help Desk', 'Produtividade', 'Backlog de chamados no fim do mês', 'n', 'down', 'Sem chamados até o fim do mês', 'Chamados', false],

        'erp_up'       => ['Sistemas / ERP / Desenvolvimento', 'Performance dos sistemas', 'Disponibilidade do ERP', 'pct', 'up', 'O GLPI não monitora o tempo no ar do Protheus', self::FILL, true],
        'erp_critical' => ['Sistemas / ERP / Desenvolvimento', 'Performance dos sistemas', 'Erros críticos do ERP', 'n', 'down', 'Sem chamados no mês', 'Tipo Incidente, categoria Protheus e prioridade Urgente', false],
        'erp_module'   => ['Sistemas / ERP / Desenvolvimento', 'Performance dos sistemas', 'Incidentes do ERP (por módulo abaixo)', 'n', 'down', 'Sem chamados no mês', 'Tipo Incidente e Módulo no chamado do Protheus', false],
        'imp_done'     => ['Sistemas / ERP / Desenvolvimento', 'Demanda e entrega', 'Melhorias atendidas vs. pendentes', 'pair', '', 'Nenhuma melhoria aprovada até o mês', 'Melhorias', false],
        'imp_lead'     => ['Sistemas / ERP / Desenvolvimento', 'Demanda e entrega', 'Lead time das melhorias', 'd', 'down', 'Nenhuma melhoria entregue no mês', 'Finalizar a melhoria', false],
        'velocity'     => ['Sistemas / ERP / Desenvolvimento', 'Demanda e entrega', 'Velocidade (story points por sprint)', 'num', 'up', 'O GLPI não registra story points', self::FILL, true],
        'imp_ontime'   => ['Sistemas / ERP / Desenvolvimento', 'Demanda e entrega', 'Melhorias entregues no prazo', 'pct', 'up', 'Nenhuma melhoria com prazo entregue no mês', 'Previsão T.I. na melhoria', false],
        'imp_old'      => ['Sistemas / ERP / Desenvolvimento', 'Demanda e entrega', 'Pendentes há mais de ' . self::OLD_DAYS . ' dias', 'n', 'down', 'Nenhuma melhoria aprovada até o mês', 'Melhorias', false],
        'deploy_fail'  => ['Sistemas / ERP / Desenvolvimento', 'Qualidade', 'Falhas pós-deploy', 'pct', 'down', 'O GLPI não liga o erro à entrega que o causou', self::FILL, true],
        'imp_rework'   => ['Sistemas / ERP / Desenvolvimento', 'Qualidade', 'Retrabalho (entregas recusadas)', 'pct', 'down', 'Nenhuma melhoria finalizada no mês', 'Aceite do solicitante na melhoria', false],
        'coverage'     => ['Sistemas / ERP / Desenvolvimento', 'Qualidade', 'Cobertura de testes automatizados', 'pct', 'up', 'Resultado dos testes automatizados', self::FILL, true],

        'sec_incidents' => ['Segurança da informação', 'Incidentes e vulnerabilidades', 'Incidentes de segurança', 'n', 'down', 'Sem chamados no mês', 'Vírus na abertura guiada ou categoria com "Segurança" no nome', false],
        'sec_reply'    => ['Segurança da informação', 'Incidentes e vulnerabilidades', 'Tempo de resposta a incidentes', 'h', 'down', 'Nenhum incidente de segurança respondido no mês', 'Vírus na abertura guiada ou categoria com "Segurança" no nome', false],
        'vulns'        => ['Segurança da informação', 'Incidentes e vulnerabilidades', 'Vulnerabilidades críticas pendentes', 'n', 'down', 'Resultado da varredura de vulnerabilidades', self::FILL, true],
        'patches'      => ['Segurança da informação', 'Incidentes e vulnerabilidades', 'Taxa de correção de patches', 'pct', 'up', 'Situação das atualizações dos computadores e servidores', self::FILL, true],
        'compliance'   => ['Segurança da informação', 'Proteção e conformidade', 'Desvios de conformidade (políticas / GRC)', 'n', 'down', 'Resultado das auditorias de política', self::FILL, true],
        'standards'    => ['Segurança da informação', 'Proteção e conformidade', 'Aderência a normas (ISO, LGPD etc.)', 'pct', 'up', 'Avaliação de aderência às normas', self::FILL, true],
        'behavior'     => ['Segurança da informação', 'Proteção e conformidade', 'Comportamento dos usuários', 'pct', 'up', 'Resultado de testes de phishing ou campanhas', self::FILL, true],
        'training'     => ['Segurança da informação', 'Proteção e conformidade', 'Treinamentos concluídos', 'pct', 'up', 'Controle de treinamentos', self::FILL, true],

        'itil'         => ['Governança / ITSM', '', 'Aderência aos processos ITIL', 'pct', 'up', 'Avaliação dos processos', self::FILL, true],
        'chg_emerg'    => ['Governança / ITSM', '', 'Mudanças emergenciais vs. planejadas', 'pair', '', 'Nenhuma mudança registrada no mês', 'Mudanças do GLPI (Assistência › Mudanças)', false],
        'chg_ok'       => ['Governança / ITSM', '', 'Sucesso de mudanças', 'pct', 'up', 'Nenhuma mudança finalizada no mês', 'Mudanças do GLPI (Assistência › Mudanças)', false],
        'it_cost'      => ['Governança / ITSM', '', 'Custo total de T.I. como % do faturamento', 'pct', 'down', 'Custo de T.I. e faturamento do mês', self::FILL, true],

        'prj_ontime'   => ['Projetos (PMO)', 'Entrega e prazos', 'Projetos entregues no prazo', 'pct', 'up', 'Nenhum projeto com prazo entregue no mês', 'Data de fim planejada do projeto', false],
        'mil_ontime'   => ['Projetos (PMO)', 'Entrega e prazos', 'Marcos concluídos no prazo', 'pct', 'up', 'Nenhum marco com prazo concluído no mês', 'Tarefa do tipo Marco com data de fim planejada', false],
        'prj_lead'     => ['Projetos (PMO)', 'Entrega e prazos', 'Lead time total do projeto', 'd', 'down', 'Nenhum projeto entregue no mês', 'Encerrar o projeto', false],
        'prj_budget'   => ['Projetos (PMO)', 'Orçamento', 'Projetos dentro do orçamento', 'pct', 'up', 'O projeto não tem campo de orçamento', self::FILL, true],
        'prj_cost'     => ['Projetos (PMO)', 'Orçamento', 'Desvio de custos', 'pct', 'down', 'Orçamento e custo real dos projetos', self::FILL, true],
        'spi'          => ['Projetos (PMO)', 'Performance', 'Índice de performance do cronograma (SPI)', 'idx', 'up', 'Nenhuma tarefa prevista até o fim do mês em projeto em andamento', 'Data de fim planejada nas tarefas', false],
        'cpi'          => ['Projetos (PMO)', 'Performance', 'Índice de performance de custos (CPI)', 'idx', 'up', 'Custo real dos projetos', self::FILL, true],
        'prj_hours'    => ['Projetos (PMO)', 'Performance', 'Horas planejadas x executadas', 'pair', '', 'Nenhuma tarefa entregue no mês com as duas durações', 'Duração planejada e duração efetiva na tarefa do projeto', false],
        'risks'        => ['Projetos (PMO)', 'Riscos e qualidade', 'Riscos críticos abertos', 'n', 'down', 'O GLPI não tem registro de riscos do projeto', self::FILL, true],
        'scope'        => ['Projetos (PMO)', 'Riscos e qualidade', 'Mudanças de escopo', 'n', 'down', 'O GLPI não tem registro de mudança de escopo', self::FILL, true],
        'prj_csat'     => ['Projetos (PMO)', 'Riscos e qualidade', 'Satisfação do cliente interno (1 a 5)', 'note', 'up', 'Nenhum projeto avaliado no mês', 'Nota do solicitante no encerramento do projeto', false],
    ];

    public static function url(array $params = []): string
    {
        return Shell::url('/front/kpi.report.php') . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    /** Junta chamados, projetos e computadores: precisa enxergar os tres. */
    public static function canView(): bool
    {
        return Session::haveRight('ticket', Ticket::READALL) && Session::haveRight('project', \Project::READALL) && Session::haveRight('computer', READ);
    }

    /** Preenche os indicadores a mao e as metas: o gestor do T.I. */
    public static function canEdit(): bool
    {
        return ShiftLog::canApprove();
    }

    // ------------------------------------------------------------------
    // Leitura (uma vez por pedido)
    // ------------------------------------------------------------------

    /**
     * Chamados (sem melhorias) que contam entre $from e $to: abertos ate $to e
     * ainda abertos, ou resolvidos, a partir de $from.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tickets(string $from, string $to): array
    {
        global $DB;
        $where = [
            't.is_deleted' => 0,
            ['t.date' => ['<=', $to]],
            ['OR' => [['t.date' => ['>=', $from]], ['t.solvedate' => null], ['t.solvedate' => ['>=', $from]]]],
        ];
        $ex = Improvements::excludeCriteria('t');
        if ($ex !== []) {
            $where[] = $ex;
        }
        TicketCategories::ensure();
        Sla::ensureTables();
        $rows = [];
        foreach ($DB->request([
            'SELECT'    => ['t.id', 't.name', 't.date', 't.solvedate', 't.closedate', 't.status', 't.type', 't.priority', 't.actiontime', 't.time_to_own', 't.time_to_resolve',
                'c.completename AS category', 'm.module', 'k.kind', 's.start_at', 's.first_reply_at', 's.paused_at'],
            'FROM'      => 'glpi_tickets AS t',
            'LEFT JOIN' => [
                'glpi_itilcategories AS c' => ['ON' => ['c' => 'id', 't' => 'itilcategories_id']],
                TicketCategories::MODULE_TABLE . ' AS m' => ['ON' => ['m' => 'tickets_id', 't' => 'id']],
                'glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 't' => 'id']],
                Sla::STATE_TABLE . ' AS s' => ['ON' => ['s' => 'tickets_id', 't' => 'id']],
            ],
            'WHERE'     => $where,
            'ORDER'     => 't.id',
        ]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        if ($rows === []) {
            return [];
        }
        $ids = array_keys($rows);
        $cancelled = Statuses::cancelled($ids);
        $techs = Performance::techs($ids);
        $numbers = TicketNumbers::map($ids);
        $virus = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $ids, ['content' => ['LIKE', '%' . self::VIRUS . '%']]]]) as $r) {
            $virus[(int) $r['id']] = true;
        }
        $out = [];
        foreach ($rows as $id => $r) {
            $parts = array_map('trim', explode('>', (string) ($r['category'] ?? '')));
            $kind = (string) ($r['kind'] ?? '') ?: ((int) $r['type'] === Ticket::INCIDENT_TYPE ? 'incident' : 'service');
            $done = (int) $r['status'] >= Ticket::SOLVED ? (string) ($r['solvedate'] ?: $r['closedate'] ?: '') : '';
            $out[$id] = [
                'id'        => $id,
                'number'    => (int) ($numbers[$id] ?? $id),
                'name'      => (string) $r['name'],
                'date'      => (string) $r['date'],
                'done'      => $done,
                'kind'      => $kind,
                'incident'  => $kind === 'incident',
                'critical'  => $kind === 'incident' && (int) $r['priority'] >= 5,
                'priority'  => (int) $r['priority'],
                'cat'       => $parts[0] !== '' ? $parts[0] : 'Sem categoria',
                'sub'       => $parts[1] ?? '',
                'module'    => (string) ($r['module'] ?? ''),
                'tech'      => $techs[$id] ?? 0,
                'cancelled' => isset($cancelled[$id]),
                'security'  => isset($virus[$id]) || mb_stripos((string) ($r['category'] ?? ''), 'segurança') !== false,
                'work'      => (int) $r['actiontime'],
                'start'     => (string) ($r['start_at'] ?: $r['date']),
                'reply'     => (string) ($r['first_reply_at'] ?? ''),
                'tto_due'   => (string) ($r['time_to_own'] ?? ''),
                'ttr_due'   => (string) ($r['time_to_resolve'] ?? ''),
                'paused'    => !empty($r['paused_at']),
            ];
        }
        return $out;
    }

    /**
     * Quando cada chamado foi finalizado e reaberto (historico do GLPI e eventos).
     *
     * @param list<int> $ids
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>}
     */
    private static function turns(array $ids): array
    {
        global $DB;
        $finals = [];
        $reopens = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request(['SELECT' => ['items_id', 'old_value', 'new_value', 'date_mod'], 'FROM' => 'glpi_logs',
                'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $chunk, 'id_search_option' => 12], 'ORDER' => 'id']) as $r) {
                $was = (int) $r['old_value'] >= Ticket::SOLVED;
                $is = (int) $r['new_value'] >= Ticket::SOLVED;
                if (!$was && $is) {
                    $finals[(int) $r['items_id']][] = (string) $r['date_mod'];
                } elseif ($was && !$is && (int) $r['new_value'] > 0) {
                    $reopens[(int) $r['items_id']][] = (string) $r['date_mod'];
                }
            }
            if ($DB->tableExists('glpi_plugin_ativacentral_ticketevents')) {
                // A reabertura pelo Self-Service pode gravar direto no banco, sem historico
                foreach ($DB->request(['SELECT' => ['tickets_id', 'date'], 'FROM' => 'glpi_plugin_ativacentral_ticketevents',
                    'WHERE' => ['tickets_id' => $chunk, 'OR' => [['text' => ['LIKE', 'Solicitante reabriu%']], ['text' => ['LIKE', 'Solicitante recusou a entrega%']]]]]) as $r) {
                    $reopens[(int) $r['tickets_id']][] = (string) $r['date'];
                }
            }
        }
        return [$finals, $reopens];
    }

    /** @return array<int, array<string, mixed>> projetos visiveis com as tarefas */
    private static function projects(): array
    {
        global $DB;
        $finished = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_projectstates', 'WHERE' => ['is_finished' => 1]]) as $s) {
            $finished[(int) $s['id']] = true;
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'users_id', 'date', 'date_creation', 'date_mod', 'plan_start_date', 'plan_end_date', 'real_start_date', 'real_end_date', 'projectstates_id', 'percent_done'],
            'FROM' => 'glpi_projects', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0] + getEntitiesRestrictCriteria('glpi_projects', '', '', true), 'ORDER' => 'id']) as $r) {
            $day = static fn (string $k): string => substr((string) ($r[$k] ?? ''), 0, 10);
            $closed = isset($finished[(int) $r['projectstates_id']]) || (int) $r['percent_done'] >= 100;
            $out[(int) $r['id']] = [
                'id'    => (int) $r['id'],
                'name'  => (string) $r['name'],
                'uid'   => (int) $r['users_id'],
                'start' => $day('real_start_date') ?: $day('plan_start_date') ?: $day('date') ?: $day('date_creation'),
                'due'   => $day('plan_end_date'),
                // Mesma regra do relatorio Entregas no prazo
                'done'  => $day('real_end_date') ?: ($closed ? $day('date_mod') : ''),
                'url'   => ProjectPage::url((int) $r['id']),
                'tasks' => [],
            ];
        }
        if ($out === []) {
            return [];
        }
        $extra = [];
        $milestone = TaskTypes::ids(false)['milestone'] ?? 0;
        foreach ($DB->request(['SELECT' => ['id', 'projecttasktypes_id', 'planned_duration', 'effective_duration'], 'FROM' => 'glpi_projecttasks', 'WHERE' => ['projects_id' => array_keys($out), 'is_deleted' => 0]]) as $t) {
            $extra[(int) $t['id']] = ['milestone' => $milestone > 0 && (int) $t['projecttasktypes_id'] === $milestone, 'planned' => (int) $t['planned_duration'], 'spent' => (int) $t['effective_duration'], 'users' => []];
        }
        if ($extra !== []) {
            foreach ($DB->request(['SELECT' => ['projecttasks_id', 'items_id'], 'FROM' => 'glpi_projecttaskteams', 'WHERE' => ['projecttasks_id' => array_keys($extra), 'itemtype' => 'User']]) as $m) {
                $extra[(int) $m['projecttasks_id']]['users'][] = (int) $m['items_id'];
            }
        }
        foreach (DeliveryReport::tasks(array_keys($out)) as $pid => $tasks) {
            foreach ($tasks as $t) {
                $out[$pid]['tasks'][] = ['due' => $t['due'], 'done' => $t['delivered']] + ($extra[(int) $t['id']] ?? ['milestone' => false, 'planned' => 0, 'spent' => 0, 'users' => []]);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Contas
    // ------------------------------------------------------------------

    /**
     * Tudo o que a tela usa. $month = AAAA-MM.
     *
     * @return array<string, mixed>
     */
    public static function load(string $month): array
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $year = substr($month, 0, 4);
        $last = (int) substr($month, 5, 2);
        $ref = min($now, date('Y-m-t 23:59:59', (int) strtotime($month . '-01')));
        // Dois meses antes de janeiro: janela de 30 dias dos recorrentes e a tendencia deles
        $tickets = self::tickets(($year - 1) . '-11-01 00:00:00', $ref);
        $count = array_filter($tickets, static fn ($t) => !$t['cancelled']);
        [$finals, $reopens] = self::turns(array_keys($count));
        $sla = SlaReport::tickets($year . '-01-01', date('Y-m-01', (int) strtotime($month . '-01 +1 month')), (int) strtotime($ref));
        $improvements = ImprovementReport::items();
        $projects = self::projects();

        $firstTicket = (string) ($DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('MIN(`date`) AS d')], 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0]])->current()['d'] ?? '');
        $firstImp = $improvements === [] ? '9999' : min(array_column($improvements, 'open'));
        $ratings = self::ratings($year);
        $refused = self::refusedDeliveries($year);
        $changes = $DB->tableExists('glpi_changes') ? iterator_to_array($DB->request(['SELECT' => ['id', 'date', 'solvedate', 'closedate', 'status', 'priority', 'urgency'], 'FROM' => 'glpi_changes', 'WHERE' => ['is_deleted' => 0]]), false) : [];
        $contact = self::oneTouch($count, $reopens, $year . '-01-01');
        $saved = self::saved($year);

        $cells = [];
        for ($m = 1; $m <= $last; $m++) {
            $key = sprintf('%s-%02d', $year, $m);
            $a = $key . '-01 00:00:00';
            $b = min($ref, date('Y-m-t 23:59:59', (int) strtotime($a)));
            $da = substr($a, 0, 10);
            $db = substr($b, 0, 10);
            $c = [];
            $has = $firstTicket !== '' && $firstTicket <= $b;
            if ($has) {
                $c = self::ticketCells($count, $finals, $reopens, $contact, $a, $b);
                $s = SlaReport::summary(array_filter($sla, static fn ($t) => $t['month'] === $key));
                $c['sla_tto'] = self::pct($s['tto_in'], $s['tto_in'] + $s['tto_out']);
                $c['sla_ttr'] = self::pct($s['ttr_in'], $s['ttr_in'] + $s['ttr_out']);
                $c['backlog'] = self::num(count(array_filter($tickets, static fn ($t) => self::openAt($t, $b))));
            }
            $c['csat'] = self::avg($ratings['ticket'][$key] ?? [], 'note');
            $c['prj_csat'] = self::avg($ratings['project'][$key] ?? [], 'note');

            // Melhorias aprovadas
            if ($firstImp <= $db) {
                $out = array_filter($improvements, static fn ($i) => $i['done'] >= $da && $i['done'] !== '' && $i['done'] <= $db);
                $pend = array_filter($improvements, static fn ($i) => $i['open'] <= $db && ($i['done'] === '' || $i['done'] > $db));
                $c['imp_done'] = ['v' => null, 't' => count($out) . ' / ' . count($pend), 'n' => '', 'has' => true];
                $c['imp_lead'] = self::avg(array_map(static fn ($i) => (float) self::days($i['open'], $i['done']), $out), 'd');
                $due = array_filter($out, static fn ($i) => $i['due'] !== '');
                $c['imp_ontime'] = self::pct(count(array_filter($due, static fn ($i) => $i['done'] <= $i['due'])), count($due));
                $c['imp_old'] = self::num(count(array_filter($pend, static fn ($i) => self::days($i['open'], $db) > self::OLD_DAYS)));
                $ref2 = $refused[$key] ?? [];
                $c['imp_rework'] = self::pct(count($ref2), count(array_unique(array_merge(array_keys($ref2), array_column($out, 'id')))));
            }

            // Mudancas do GLPI
            $in = array_filter($changes, static fn ($x) => (string) $x['date'] >= $a && (string) $x['date'] <= $b);
            if ($in !== []) {
                $em = count(array_filter($in, static fn ($x) => (int) $x['priority'] >= 5 || (int) $x['urgency'] >= 5));
                $c['chg_emerg'] = ['v' => null, 't' => $em . ' / ' . (count($in) - $em), 'n' => 'emergenciais / planejadas', 'has' => true];
            }
            $end = static fn ($x): string => (string) ($x['solvedate'] ?: $x['closedate'] ?: '');
            $ended = array_filter($changes, static fn ($x) => $end($x) >= $a && $end($x) !== '' && $end($x) <= $b);
            $c['chg_ok'] = self::pct(count(array_filter($ended, static fn ($x) => in_array((int) $x['status'], [\Change::SOLVED, \Change::CLOSED], true))), count($ended));

            $c += self::projectCells($projects, $da, $db);

            // Medidos pelos agentes e preenchidos a mao
            foreach (self::KPIS as $k => $def) {
                if (!isset($c[$k]) && isset($saved[$key][$k])) {
                    $c[$k] = ['v' => $saved[$key][$k]['value'], 't' => self::fmt($saved[$key][$k]['value'], $def[3]), 'n' => $def[7] ? '' : $saved[$key][$k]['samples'] . ' med.', 'has' => true, 'hand' => $def[7]];
                }
            }
            $cells[$m] = array_filter($c);
        }
        return compact('month', 'year', 'last', 'ref', 'now', 'tickets', 'improvements', 'projects', 'cells', 'sla', 'reopens');
    }

    /** Aberto no fim do dia pedido? */
    public static function openAt(array $t, string $at): bool
    {
        return $t['date'] <= $at && ($t['done'] === '' || $t['done'] > $at);
    }

    /** @return array<string, ?array<string, mixed>> */
    private static function ticketCells(array $tickets, array $finals, array $reopens, array $contact, string $a, string $b): array
    {
        $in = array_filter($tickets, static fn ($t) => $t['date'] >= $a && $t['date'] <= $b);
        $solved = array_filter($tickets, static fn ($t) => $t['done'] !== '' && $t['done'] >= $a && $t['done'] <= $b);
        $secs = static fn (string $x, string $y): float => (float) Sla::businessSeconds((int) strtotime($x), (int) strtotime($y));

        // Finalizados no mes (mesmo os que voltaram depois) e quantos deles foram reabertos
        $done = [];
        $back = 0;
        foreach ($tickets as $id => $t) {
            $ends = array_filter([...($finals[$id] ?? []), $t['done']], static fn ($d) => $d !== '' && $d >= $a && $d <= $b);
            if ($ends !== []) {
                $done[$id] = true;
                $first = min($ends);
                $back += array_filter($reopens[$id] ?? [], static fn ($d) => $d >= $first) !== [] ? 1 : 0;
            }
        }
        $techs = array_filter(array_column($solved, 'tech'));
        $replied = array_filter($in, static fn ($t) => $t['reply'] !== '');
        $security = array_filter($in, static fn ($t) => $t['security']);
        $erp = array_filter($in, static fn ($t) => $t['incident'] && $t['cat'] === TicketCategories::PROTHEUS);
        $n = static fn (iterable $list, callable $f): int => count(array_filter([...$list], $f));
        $crit = static fn ($t) => $t['critical'];
        $reply = static fn (array $list): array => array_map(static fn ($t) => $secs($t['start'], $t['reply']), array_filter($list, static fn ($t) => $t['reply'] !== ''));
        return [
            'first_reply'   => self::avg($reply($replied), 'h'),
            'tma'           => self::avg(array_map('floatval', array_filter(array_column($solved, 'work'))), 'h'),
            'tmr'           => self::avg(array_map(static fn ($t) => $secs($t['date'], $t['done']), $solved), 'h'),
            'reopen'        => self::pct($back, count($done)),
            'incidents'     => self::num($n($in, static fn ($t) => $t['incident']), 'de ' . count($in)),
            'critical'      => self::num($n($in, $crit)),
            'crit_infra'    => self::num($n($in, static fn ($t) => $t['critical'] && $t['cat'] === 'Infraestrutura')),
            'per_tech'      => $techs === [] ? null : ['v' => count($techs) / count(array_unique($techs)), 't' => self::fmt(count($techs) / count(array_unique($techs)), 'num'), 'n' => count($techs) . '/' . count(array_unique($techs)), 'has' => true],
            'one_touch'     => self::pct(count(array_intersect_key($contact, $solved)), count($solved)),
            'erp_critical'  => self::num($n($erp, $crit)),
            'erp_module'    => self::num(count($erp)),
            'sec_incidents' => self::num(count($security)),
            'sec_reply'     => self::avg($reply($security), 'h'),
        ];
    }

    /** @return array<string, ?array<string, mixed>> */
    private static function projectCells(array $projects, string $a, string $b): array
    {
        $in = static fn (string $d): bool => $d !== '' && $d >= $a && $d <= $b;
        $done = array_filter($projects, static fn ($p) => $in($p['done']));
        $due = array_filter($done, static fn ($p) => $p['due'] !== '');
        $tasks = array_merge(...array_values(array_column($projects, 'tasks')) ?: [[]]);
        $mil = array_filter($tasks, static fn ($t) => $t['milestone'] && $t['due'] !== '' && $in($t['done']));
        $timed = array_filter($tasks, static fn ($t) => $in($t['done']) && $t['planned'] > 0 && $t['spent'] > 0);
        // Sem custo no GLPI, o valor e medido em tarefas: feitas ate a data / previstas ate a data
        $ev = $pv = 0;
        foreach ($projects as $p) {
            if ($p['done'] !== '' && $p['done'] < $a) {
                continue;
            }
            foreach ($p['tasks'] as $t) {
                if ($t['due'] !== '') {
                    $pv += $t['due'] <= $b ? 1 : 0;
                    $ev += $t['done'] !== '' && $t['done'] <= $b ? 1 : 0;
                }
            }
        }
        $h = static fn (string $k): string => self::fmt(array_sum(array_column($timed, $k)) / 3600, 'num');
        return [
            'prj_ontime' => self::pct(count(array_filter($due, static fn ($p) => $p['done'] <= $p['due'])), count($due)),
            'mil_ontime' => self::pct(count(array_filter($mil, static fn ($t) => $t['done'] <= $t['due'])), count($mil)),
            'prj_lead'   => self::avg(array_map(static fn ($p) => (float) self::days($p['start'], $p['done']), array_filter($done, static fn ($p) => $p['start'] !== '')), 'd'),
            'spi'        => $pv > 0 ? ['v' => round($ev / $pv, 2), 't' => self::fmt($ev / $pv, 'idx'), 'n' => $ev . '/' . $pv, 'has' => true] : null,
            'prj_hours'  => $timed === [] ? null : ['v' => null, 't' => $h('planned') . ' x ' . $h('spent') . ' h', 'n' => count($timed) . ' tar.', 'has' => true],
        ];
    }

    /**
     * Resolvidos no primeiro contato: ate uma resposta do T.I. alem da solucao, o
     * solicitante nao precisou escrever de novo e o chamado nao voltou.
     *
     * @return array<int, true>
     */
    private static function oneTouch(array $tickets, array $reopens, string $from): array
    {
        global $DB;
        $ids = array_keys(array_filter($tickets, static fn ($t) => $t['done'] !== '' && $t['done'] >= $from));
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $asker = [];
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $chunk, 'type' => \CommonITILActor::REQUESTER]]) as $r) {
                $asker[(int) $r['tickets_id']][(int) $r['users_id']] = true;
            }
            $team = $user = [];
            foreach ($DB->request(['SELECT' => ['items_id', 'users_id'], 'FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $chunk, 'is_private' => 0]]) as $r) {
                $id = (int) $r['items_id'];
                if (isset($asker[$id][(int) $r['users_id']])) {
                    $user[$id] = true;
                } else {
                    $team[$id] = ($team[$id] ?? 0) + 1;
                }
            }
            foreach ($chunk as $id) {
                if (!isset($user[$id]) && ($team[$id] ?? 0) <= 1 && empty($reopens[$id])) {
                    $out[$id] = true;
                }
            }
        }
        return $out;
    }

    /** Notas de chamados (sem melhorias) e de projetos, por mes da avaliacao. */
    private static function ratings(string $year): array
    {
        global $DB;
        $out = ['ticket' => [], 'project' => []];
        $range = static fn (string $f): array => [[$f => ['>=', $year . '-01-01 00:00:00']], [$f => ['<=', $year . '-12-31 23:59:59']]];
        if ($DB->tableExists(RatingReport::TABLE)) {
            $where = ['t.is_deleted' => 0, 'r.rating' => ['>', 0], ...$range('r.date')];
            $ex = Improvements::excludeCriteria('t');
            if ($ex !== []) {
                $where[] = $ex;
            }
            foreach ($DB->request(['SELECT' => ['r.rating', 'r.date'], 'FROM' => RatingReport::TABLE . ' AS r', 'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['t' => 'id', 'r' => 'tickets_id']]], 'WHERE' => $where]) as $r) {
                $out['ticket'][substr((string) $r['date'], 0, 7)][] = (float) $r['rating'];
            }
        }
        if ($DB->tableExists(ProjectClosure::TABLE)) {
            foreach ($DB->request(['SELECT' => ['c.rating', 'c.rated_at'], 'FROM' => ProjectClosure::TABLE . ' AS c', 'INNER JOIN' => ['glpi_projects AS p' => ['ON' => ['p' => 'id', 'c' => 'projects_id']]],
                'WHERE' => ['p.is_deleted' => 0, 'c.rating' => ['>', 0], ...$range('c.rated_at')]]) as $r) {
                $out['project'][substr((string) $r['rated_at'], 0, 7)][] = (float) $r['rating'];
            }
        }
        return $out;
    }

    /** Melhorias cuja entrega o solicitante recusou: mes => [id => true]. */
    private static function refusedDeliveries(string $year): array
    {
        global $DB;
        $out = [];
        if (!$DB->tableExists('glpi_plugin_ativacentral_ticketevents')) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['e.tickets_id', 'e.date'], 'FROM' => 'glpi_plugin_ativacentral_ticketevents AS e',
            'INNER JOIN' => ['glpi_plugin_ativacentral_ticketkinds AS k' => ['ON' => ['k' => 'tickets_id', 'e' => 'tickets_id']]],
            'WHERE' => ['k.kind' => 'improvement', ['e.text' => ['LIKE', 'Solicitante recusou a entrega%']], ['e.date' => ['>=', $year . '-01-01 00:00:00']]]]) as $r) {
            $out[substr((string) $r['date'], 0, 7)][(int) $r['tickets_id']] = true;
        }
        return $out;
    }

    public static function days(string $a, string $b): int
    {
        return (int) round((strtotime(substr($b, 0, 10)) - strtotime(substr($a, 0, 10))) / 86400);
    }

    private static function num(int $v, string $note = ''): array
    {
        return ['v' => $v, 't' => number_format($v, 0, ',', '.'), 'n' => $note, 'has' => true];
    }

    private static function pct(int $part, int $total): ?array
    {
        return $total > 0 ? ['v' => round($part * 100 / $total, 1), 't' => self::fmt($part * 100 / $total, 'pct'), 'n' => $part . '/' . $total, 'has' => true] : null;
    }

    /** Media, com a mediana e a quantidade ao lado. @param array<float> $list */
    private static function avg(array $list, string $unit): ?array
    {
        $list = array_values($list);
        $n = count($list);
        if ($n === 0) {
            return null;
        }
        sort($list);
        $mid = intdiv($n, 2);
        $median = $n % 2 ? $list[$mid] : ($list[$mid - 1] + $list[$mid]) / 2;
        $avg = array_sum($list) / $n;
        return ['v' => round($avg, 2), 't' => self::fmt($avg, $unit), 'n' => $unit === 'note' ? $n . ' aval.' : 'med. ' . self::fmt($median, $unit), 'tip' => 'Mediana ' . self::fmt($median, $unit) . ' · ' . $n . ' registro' . ($n === 1 ? '' : 's'), 'has' => true];
    }

    public static function fmt(float $v, string $unit): string
    {
        $dec = static fn (float $x, int $d): string => str_contains($s = number_format($x, $d, ',', '.'), ',') ? rtrim(rtrim($s, '0'), ',') : $s;
        return match ($unit) {
            'pct'   => $dec(round($v, 1), 1) . '%',
            'h'     => $v < 3600 ? (int) round($v / 60) . ' min' : $dec(round($v / 3600, 1), 1) . ' h',
            'd'     => $dec(round($v, 1), 1) . ' d',
            'ms'    => $dec(round($v), 0) . ' ms',
            'note'  => number_format($v, 1, ',', '.'),
            'idx'   => number_format($v, 2, ',', '.'),
            'money' => 'R$ ' . number_format($v, 2, ',', '.'),
            default => $dec(round($v, 1), 1),
        };
    }

    // ------------------------------------------------------------------
    // Medidos por dia, preenchidos a mao e metas
    // ------------------------------------------------------------------

    /** @return array<string, array<string, array{value: float, samples: int}>> [mes][chave] */
    private static function saved(string $year): array
    {
        global $DB;
        $out = [];
        if (self::ensureTable()) {
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => [['month' => ['LIKE', $year . '-%']]]]) as $r) {
                $out[(string) $r['month']][(string) $r['kpi']] = ['value' => (float) $r['value'], 'samples' => (int) $r['samples']];
            }
        }
        return $out;
    }

    /**
     * Uma medicao por dia (acao automatica e ao abrir a tela): latencia dos
     * computadores e uso do servidor do GLPI. O mes mostra a media delas.
     */
    public static function capture(): void
    {
        global $DB;
        try {
            if (!self::ensureTable()) {
                return;
            }
            $month = date('Y-m');
            $rows = [];
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['month' => $month, 'kpi' => ['latency', 'srv_cpu', 'srv_mem', 'srv_disk']]]) as $r) {
                $rows[(string) $r['kpi']] = $r;
                if (substr((string) $r['date_mod'], 0, 10) === date('Y-m-d')) {
                    return;
                }
            }
            $m = ServerHealth::measure();
            $new = ['srv_cpu' => $m['cpu'], 'srv_mem' => $m['mem'], 'srv_disk' => $m['disk'], 'latency' => self::latency()];
            foreach ($new as $k => $v) {
                if ($v === null) {
                    continue;
                }
                $n = (int) ($rows[$k]['samples'] ?? 0);
                $avg = ((float) ($rows[$k]['value'] ?? 0) * $n + min($k === 'latency' ? 1e6 : 100, (float) $v)) / ($n + 1);
                $DB->updateOrInsert(self::TABLE, ['value' => sprintf('%.4F', $avg), 'samples' => $n + 1, 'date_mod' => date('Y-m-d H:i:s')], ['month' => $month, 'kpi' => $k]);
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Indicadores (medicao do dia): ' . $e->getMessage() . "\n");
        }
    }

    private static function latency(): ?float
    {
        global $DB;
        $table = 'glpi_plugin_ativaworkspace_inventory';
        if (!$DB->tableExists($table)) {
            return null;
        }
        $list = [];
        foreach ($DB->request(['SELECT' => 'data', 'FROM' => $table, 'WHERE' => [['reported_at' => ['>=', date('Y-m-d H:i:s', time() - 86400)]]]]) as $r) {
            $ms = json_decode((string) $r['data'], true)['network']['latency_ms'] ?? null;
            if (is_numeric($ms)) {
                $list[] = (float) $ms;
            }
        }
        return $list === [] ? null : array_sum($list) / count($list);
    }

    /** Metas: as do gestor; sem elas, so as que o GLPI ja usa (SLA 90%, nota 4). @return array<string, float> */
    public static function goals(): array
    {
        $raw = Config::getConfigurationValues(Settings::CONTEXT, [self::GOALS_KEY])[self::GOALS_KEY] ?? '';
        $saved = json_decode((string) $raw, true);
        return is_array($saved) ? array_map('floatval', $saved) : ['sla_tto' => (float) SlaReport::GOAL, 'sla_ttr' => (float) SlaReport::GOAL, 'csat' => RatingReport::GOAL];
    }

    /** @throws \InvalidArgumentException */
    public static function save(string $month, array $post): void
    {
        global $DB;
        if (!self::canEdit()) {
            throw new \InvalidArgumentException('Só o gestor do T.I. preenche os indicadores e as metas.');
        }
        if (!self::ensureTable()) {
            throw new \InvalidArgumentException('Não foi possível gravar os indicadores.');
        }
        $read = static function (mixed $raw, array $def): ?float {
            $s = str_replace(['R$', '%', ' ', "\u{a0}"], '', trim((string) (is_scalar($raw) ? $raw : '')));
            if ($s === '') {
                return null;
            }
            $s = str_contains($s, ',') ? str_replace(['.', ','], ['', '.'], $s) : $s;
            if (!is_numeric($s) || (float) $s < 0 || (float) $s > 1e9) {
                throw new \InvalidArgumentException('Valor inválido em "' . $def[2] . '".');
            }
            // Desvio de custos pode passar de 100%
            if ($def[3] === 'pct' && (float) $s > 100 && $def[2] !== self::KPIS['prj_cost'][2]) {
                throw new \InvalidArgumentException('"' . $def[2] . '" vai de 0 a 100%.');
            }
            return (float) $s;
        };
        $values = $goals = [];
        foreach (self::KPIS as $k => $def) {
            if ($def[7]) {
                $values[$k] = $read($post['v'][$k] ?? '', $def);
            }
            if ($def[4] !== '' && ($g = $read($post['g'][$k] ?? '', $def)) !== null) {
                // Na tela a meta de tempo e em horas; a conta e em segundos
                $goals[$k] = $def[3] === 'h' ? $g * 3600 : $g;
            }
        }
        foreach ($values as $k => $v) {
            if ($v === null) {
                $DB->delete(self::TABLE, ['month' => $month, 'kpi' => $k]);
            } else {
                $DB->updateOrInsert(self::TABLE, ['value' => sprintf('%.4F', $v), 'samples' => 1, 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => date('Y-m-d H:i:s')], ['month' => $month, 'kpi' => $k]);
            }
        }
        Config::setConfigurationValues(Settings::CONTEXT, [self::GOALS_KEY => (string) json_encode((object) $goals)]);
    }

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok === null) {
            try {
                if (!$DB->tableExists(self::TABLE)) {
                    $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                        `month` char(7) NOT NULL,
                        `kpi` varchar(32) NOT NULL,
                        `value` decimal(16,4) NOT NULL DEFAULT 0,
                        `samples` int unsigned NOT NULL DEFAULT 1,
                        `users_id` int unsigned NOT NULL DEFAULT 0,
                        `date_mod` timestamp NULL DEFAULT NULL,
                        PRIMARY KEY (`month`, `kpi`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
                $ok = true;
            } catch (\Throwable $e) {
                \Toolbox::logInFile('ativacentral', 'Tabela dos indicadores: ' . $e->getMessage() . "\n");
                $ok = false;
            }
        }
        return $ok;
    }

    // ------------------------------------------------------------------
    // Tela
    // ------------------------------------------------------------------

    /** Situacao contra a meta: ok, warn (ate 10% da meta) ou bad; '' = sem meta. */
    public static function status(?float $v, ?float $goal, string $better): string
    {
        if ($v === null || $goal === null || $better === '') {
            return '';
        }
        if ($better === 'up') {
            return $v >= $goal ? 'ok' : ($v >= $goal * 0.9 ? 'warn' : 'bad');
        }
        return $v <= $goal ? 'ok' : ($v <= $goal * 1.1 ? 'warn' : 'bad');
    }

    public static function monthOf(mixed $raw): string
    {
        $m = is_string($raw) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $raw) ? $raw : date('Y-m');
        return min($m, date('Y-m'));
    }

    /** @return array<string, mixed> */
    public static function data(array $get): array
    {
        global $DB;
        $month = self::monthOf($get['month'] ?? '');
        if ($month === date('Y-m')) {
            self::capture();
        }
        $l = self::load($month);
        $recurring = KpiInsights::recurring($l);
        foreach (KpiInsights::recurringHistory($l) as $m => $n) {
            $l['cells'][$m]['recurrent'] = self::num($n);
        }

        $goals = self::goals();
        $areas = [];
        $missing = [];
        $form = [];
        foreach (self::KPIS as $k => [$area, $group, $label, $unit, $better, $what, $where, $hand]) {
            $row = ['key' => $k, 'label' => $label, 'hand' => $hand, 'cells' => []];
            for ($m = 1; $m <= 12; $m++) {
                $row['cells'][$m] = $m > $l['last'] ? null : ($l['cells'][$m][$k] ?? ['has' => false]);
            }
            $now = $l['cells'][$l['last']][$k]['v'] ?? null;
            $prev = $l['last'] > 1 ? ($l['cells'][$l['last'] - 1][$k]['v'] ?? null) : null;
            $goal = $goals[$k] ?? null;
            $row['goal'] = $goal === null ? '' : ($better === 'up' ? '≥ ' : '≤ ') . self::fmt($goal, $unit);
            $row['status'] = self::status($now === null ? null : (float) $now, $goal, $better);
            $row['trend'] = self::trend($now, $prev, $better);
            $areas[$area][$group][] = $row;
            if (empty($l['cells'][$l['last']][$k]['has'])) {
                $missing[] = ['area' => $area, 'label' => $label, 'what' => $what, 'where' => $where];
            }
            if ($hand || $better !== '') {
                $v = $hand ? ($l['cells'][$l['last']][$k]['v'] ?? null) : null;
                $plain = static fn (?float $x): string => $x === null ? '' : rtrim(rtrim(number_format($x, 2, ',', ''), '0'), ',');
                $form[$area][] = ['key' => $k, 'label' => $label, 'hand' => $hand, 'better' => $better, 'unit' => ['pct' => '%', 'h' => 'h', 'd' => 'dias', 'ms' => 'ms', 'money' => 'R$'][$unit] ?? '',
                    'value' => $plain($v === null ? null : (float) $v), 'goal' => $plain($goal === null ? null : ($unit === 'h' ? $goal / 3600 : $goal))];
            }
        }

        $first = (string) ($DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('MIN(`date`) AS d')], 'FROM' => 'glpi_tickets', 'WHERE' => ['is_deleted' => 0]])->current()['d'] ?? '') ?: date('Y-m-d');
        $months = [];
        for ($t = strtotime(date('Y-m-01')), $i = 0; $i < 36 && date('Y-m', $t) >= min(substr($first, 0, 7), $month); $t = strtotime('-1 month', $t), $i++) {
            $months[date('Y-m', $t)] = self::MONTHS[(int) date('n', $t)] . ' ' . date('Y', $t);
        }
        return [
            'month'      => $month,
            'month_name' => self::MONTHS[$l['last']] . ' de ' . $l['year'],
            'last'       => $l['last'],
            'partial'    => $month === date('Y-m') && date('Y-m-d') !== date('Y-m-t'),
            'ref'        => date('d/m/Y', (int) strtotime($l['ref'])),
            'months'     => $months,
            'labels'     => array_map(static fn ($n) => mb_substr($n, 0, 3), self::MONTHS),
            'areas'      => $areas,
            'missing'    => $missing,
            'form'       => $form,
            'can_edit'   => self::canEdit(),
            'old_days'   => self::OLD_DAYS,
            'sla'        => self::slaText(),
            'recurring'  => $recurring,
        ] + KpiInsights::build($l, $recurring, $goals);
    }

    /** @return ?array{icon: string, text: string, tone: string} */
    private static function trend(int|float|null $now, int|float|null $prev, string $better): ?array
    {
        if ($now === null || $prev === null) {
            return null;
        }
        if (abs($now - $prev) <= abs($prev) * 0.02) {
            return ['icon' => '→', 'text' => 'Estável', 'tone' => ''];
        }
        $up = $now > $prev;
        $good = $better === '' ? null : $up === ($better === 'up');
        return ['icon' => $up ? '↑' : '↓', 'text' => $good === null ? ($up ? 'Subiu' : 'Caiu') : ($good ? 'Melhorou' : 'Piorou'), 'tone' => $good === null ? '' : ($good ? 'ok' : 'bad')];
    }

    /** SLA que vale: 1a resposta e as horas do Padrao por prioridade. */
    private static function slaText(): string
    {
        $h = static fn (?float $v): string => $v === null ? 'sem prazo' : self::fmt($v, 'num') . ' h';
        $tto = $h(Sla::ttoHours());
        $out = [];
        foreach ([5 => 'Crítica (Urgente)', 4 => 'Alta', 3 => 'Média (Normal)', 2 => 'Baixa'] as $p => $name) {
            $out[] = $name . ' ' . $tto . ' / ' . $h(Sla::hoursFor(0, $p)['ttr']);
        }
        return implode(' · ', $out);
    }

    public static function csv(array $d): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="indicadores-ti-' . $d['month'] . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Área', 'Grupo', 'Indicador', ...array_values($d['labels']), 'Meta', 'Status', 'Tendência'], ';');
        foreach ($d['areas'] as $area => $groups) {
            foreach ($groups as $group => $rows) {
                foreach ($rows as $r) {
                    $line = [$area, $group, $r['label']];
                    foreach ($r['cells'] as $c) {
                        $line[] = $c === null ? '' : ($c['has'] ? $c['t'] . (preg_match('~^\d+/\d+$~', (string) ($c['n'] ?? '')) ? ' (' . $c['n'] . ')' : '') : 'N/D');
                    }
                    fputcsv($out, [...$line, $r['goal'] ?: 'sem meta', ['ok' => 'Na meta', 'warn' => 'Perto da meta', 'bad' => 'Fora da meta'][$r['status']] ?? '', $r['trend']['text'] ?? ''], ';');
                }
            }
        }
        fclose($out);
    }
}
