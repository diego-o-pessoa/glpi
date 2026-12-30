<?php

declare(strict_types=1);

use Glpi\Plugin\Hooks;
use GlpiPlugin\Ativacentral\Mail;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativacentral\ProjectClosure;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Statuses;

define('PLUGIN_ATIVACENTRAL_VERSION', '1.0.0');
define('PLUGIN_ATIVACENTRAL_MIN_GLPI', '11.0.0');
define('PLUGIN_ATIVACENTRAL_MAX_GLPI', '12.0.0');
define('PLUGIN_ATIVACENTRAL_DIR', __DIR__);

/**
 * Ativa Central: novo visual da interface de administracao do GLPI (barra
 * lateral, topo, pagina inicial e telas de modulo com botoes).
 *
 * Nada do nucleo do GLPI e alterado: tudo entra por ganchos de plugin e pode
 * ser desligado em Configurar > Plugins > Ativa Central (ou desativando o
 * plugin). Com ele desligado o GLPI volta exatamente ao visual original.
 */
function plugin_init_ativacentral(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['ativacentral'] = true;
    // Requisicoes lentas (> 1,5 s) vao para files/_log/ativacentral-slow.log
    \GlpiPlugin\Ativacentral\Perf::register();
    \GlpiPlugin\Ativacentral\Perf::mark('init');

    $plugin = new Plugin();
    if (!$plugin->isActivated('ativacentral')) {
        return;
    }

    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['ativacentral'] = 'front/config.php';
    // Ultimo acesso: o login pelo SSO (SAML) nao grava a data no GLPI
    $PLUGIN_HOOKS[Hooks::POST_INIT]['ativacentral'] = [\GlpiPlugin\Ativacentral\Shell::class, 'postInit'];

    // Listas de usuarios do GLPI: so "Nome - Ativa Locação", sem o sufixo.
    $PLUGIN_HOOKS[Hooks::FILTER_ACTORS]['ativacentral'] = [\GlpiPlugin\Ativacentral\UserNames::class, 'filterActors'];
    if (Session::getLoginUserID() !== false) {
        \GlpiPlugin\Ativacentral\UserNames::listen();
    }

    // E-mail "voce foi adicionado ao projeto" (o GLPI nao tem esse aviso).
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['ativacentral'] = [
        // E-mail + aviso no sino ("voce foi adicionado ao projeto/tarefa").
        'ProjectTeam'        => [NotificationsMenu::class, 'onProjectTeamAdd'],
        'ProjectTaskTeam'    => [NotificationsMenu::class, 'onTaskTeamAdd'],
        // Aceite do projeto: pede a avaliacao ao solicitante quando as tarefas terminam.
        'ProjectTask'        => [ProjectClosure::class, 'onTaskChange'],
        // SLA: prazos de 1o atendimento e encerramento do chamado novo.
        'Ticket'             => [\GlpiPlugin\Ativacentral\Sla::class, 'onTicketAdd'],
        // Envia os e-mails na hora, sem esperar a acao automatica.
        'QueuedNotification' => [Mail::class, 'onQueued'],
        // Resposta no chamado: aviso no sino dos visualizadores.
        'ITILFollowup'       => [\GlpiPlugin\Ativacentral\People::class, 'onFollowupAdd'],
        // Notificacao do Windows (Guardian): solucao, atendente e pedido de aprovacao.
        'ITILSolution'       => [\GlpiPlugin\Ativacentral\DesktopAlerts::class, 'onSolutionAdd'],
        'Ticket_User'        => [\GlpiPlugin\Ativacentral\DesktopAlerts::class, 'onTicketUserAdd'],
        'TicketValidation'   => [\GlpiPlugin\Ativacentral\DesktopAlerts::class, 'onValidationAdd'],
    ];
    // Assunto: sem o prefixo "[GLPI #...]" e com "[Chamado #12]".
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['ativacentral'] = ['QueuedNotification' => [Mail::class, 'beforeQueued']];
    // E-mails: ##ticket.id## = numero proprio do chamado (#1, #2...), nao o ID do GLPI.
    $PLUGIN_HOOKS[Hooks::ITEM_GET_DATA]['ativacentral'] = ['NotificationTargetTicket' => [\GlpiPlugin\Ativacentral\TicketNumbers::class, 'onNotificationData']];
    // Etapa de encerramento obrigatoria: nao sai do lugar nem pode ser excluida.
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['ativacentral'] = [
        // Aceite do projeto + aviso aos visualizadores (People chama ProjectClosure).
        'ProjectTask' => [\GlpiPlugin\Ativacentral\People::class, 'onTaskUpdate'],
        // Prioridade na melhoria + status para os visualizadores (People chama Improvements).
        'Ticket'      => [\GlpiPlugin\Ativacentral\People::class, 'onTicketUpdate'],
        // Aprovacao antes do atendimento (liberar rotina do Protheus): libera ou cancela.
        'TicketValidation' => [\GlpiPlugin\Ativacentral\OpenApproval::class, 'onValidationUpdate'],
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['ativacentral'] = [
        'ProjectTask'      => [ProjectClosure::class, 'beforeTaskUpdate'],
        // Melhoria so e aprovada pela tela propria (horas, prioridade, ferramenta, modulo).
        'TicketValidation' => [\GlpiPlugin\Ativacentral\Improvements::class, 'beforeValidationUpdate'],
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_DELETE]['ativacentral'] = ['ProjectTask' => [ProjectClosure::class, 'beforeTaskDelete']];
    // Chamado excluido de vez por qualquer tela: tira os dados do plugin dele
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['ativacentral'] = ['Ticket' => [\GlpiPlugin\Ativacentral\Desk::class, 'onTicketPurge']];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['ativacentral'] = [
        'ProjectTask' => [ProjectClosure::class, 'beforeTaskDelete'],
        'Project'     => [ProjectClosure::class, 'beforeProjectPurge'],
    ];
    // Modelos de e-mail dos chamados (instala uma vez por versao).
    if (Session::getLoginUserID() !== false) {
        try {
            Mail::ensureTemplates();
            Statuses::ensure();
            // Numero proprio dos chamados (numera os que ja existem 1x)
            \GlpiPlugin\Ativacentral\TicketNumbers::ensure();
            \GlpiPlugin\Ativacentral\People::ensure();
            // Melhorias 219 e 220 fechadas sem o aceite: voltam para a aprovacao da entrega (1x)
            \GlpiPlugin\Ativacentral\Improvements::reaskAcceptOnce();
            \GlpiPlugin\Ativacentral\Improvements::restoreAccept50Once();
            \GlpiPlugin\Ativacentral\Improvements::cleanConvertedNamesOnce();
            // Tipos de tarefa: so Fase, Tarefa, Validacao e Marco (1x)
            \GlpiPlugin\Ativacentral\TaskTypes::migrateOnce();
            // Projetos que estavam na lixeira: apagados de vez (1x)
            \GlpiPlugin\Ativacentral\TaskForm::purgeTrashedProjectsOnce();
            // Anexos: qualquer extensao, menos as que executam codigo (1x)
            \GlpiPlugin\Ativacentral\DocumentTypes::ensure();
            // Limite geral dos anexos: 5 MB (1x)
            \GlpiPlugin\Ativacentral\DocumentTypes::raiseSizeOnce();
            // Chamado que herdou o cancelamento de um excluido com o mesmo id (1x)
            \GlpiPlugin\Ativacentral\Desk::fixInheritedOnce();
            \GlpiPlugin\Ativacentral\Desk::fixInheritedClosedOnce();
            // Modulos do Protheus com o numero na frente ("05-Faturamento", 1x)
            \GlpiPlugin\Ativacentral\TicketCategories::numberModules();
            // Alerta do servidor por e-mail (acao automatica, registrada 1x).
            \GlpiPlugin\Ativacentral\ServerHealth::ensureCron();
            // Escalonamento de chamado parado (acao automatica, registrada 1x).
            \GlpiPlugin\Ativacentral\Escalation::ensureCron();
            // Lembrete da nota a cada 2 dias (acao automatica, registrada 1x).
            \GlpiPlugin\Ativacentral\AcceptReminder::ensureCron();
            // Lembrete diario do aceite do projeto (acao automatica, registrada 1x).
            ProjectClosure::ensureCron();
            // Diario do plantao: salva os sabados sozinho (acao automatica, registrada 1x).
            \GlpiPlugin\Ativacentral\ShiftLog::ensureCron();
            // Desempenho do T.I.: foto mensal dos chamados abertos (acao automatica, registrada 1x).
            \GlpiPlugin\Ativacentral\PerformanceSnapshot::ensureCron();
        } catch (Throwable $exception) {
            Toolbox::logInFile('ativacentral', 'Falha nos modelos de e-mail: ' . $exception->getMessage() . "\n");
        }
    }

    // O visual novo nunca pode derrubar o GLPI: qualquer falha aqui e
    // registrada e a pagina segue com o visual original.
    try {
        Shell::boot();
    } catch (Throwable $exception) {
        Toolbox::logInFile('ativacentral', 'Falha ao iniciar o Ativa Central: ' . $exception->getMessage() . "\n");
    }
}

function plugin_version_ativacentral(): array
{
    return [
        'name'         => 'Ativa Central',
        'version'      => PLUGIN_ATIVACENTRAL_VERSION,
        'author'       => 'Ativa Locacao',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ATIVACENTRAL_MIN_GLPI,
                'max' => PLUGIN_ATIVACENTRAL_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_ativacentral_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_ATIVACENTRAL_MIN_GLPI, '<') || version_compare(GLPI_VERSION, PLUGIN_ATIVACENTRAL_MAX_GLPI, '>=')) {
        echo 'Este plugin requer o GLPI >= ' . PLUGIN_ATIVACENTRAL_MIN_GLPI . ' e < ' . PLUGIN_ATIVACENTRAL_MAX_GLPI;
        return false;
    }
    return true;
}

function plugin_ativacentral_check_config(): bool
{
    return true;
}
