<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Group_User;
use NotificationTargetProject;
use Project;
use ProjectTeam;
use QueuedNotification;
use Session;
use Toolbox;
use User;
use UserEmail;

/**
 * E-mails da Ativa:
 * - modelos proprios para os avisos nativos de chamado (aberto, resposta do
 *   T.I. e solucionado), instalados uma vez por versao;
 * - aviso "voce foi adicionado ao projeto" (o GLPI nao tem esse evento),
 *   colocado na fila de e-mails do GLPI (enviado pela acao automatica).
 */
final class Mail
{
    private const VERSION_KEY = 'mail_templates_version';
    private const VERSION = '9';

    private static function layout(string $title, string $subtitle, string $content, string $button, string $url, string $footer): string
    {
        return '<div style="background:#eef1f5;padding:24px 12px;font-family:Segoe UI,Arial,sans-serif;color:#1f2937">'
            . '<div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden">'
            . '<div style="background:#0b5cad;color:#ffffff;padding:16px 20px"><div style="font-size:18px;font-weight:600">' . $title . '</div>'
            . '<div style="font-size:13px;opacity:.85">' . $subtitle . '</div></div>'
            . '<div style="padding:20px;font-size:15px;line-height:1.5">' . $content
            . '<p style="margin:18px 0 0"><a href="' . $url . '" style="background:#0b5cad;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block">' . $button . '</a></p></div>'
            . '<div style="padding:12px 20px;font-size:12px;color:#6b7280;border-top:1px solid #e5e7eb">' . $footer . '</div>'
            . '</div></div>';
    }

    /** Para outros avisos do plugin (ex.: alerta do servidor). */
    public static function layoutPublic(string $title, string $subtitle, string $content, string $button, string $url, string $footer): string
    {
        return self::layout($title, $subtitle, $content, $button, $url, $footer);
    }

    public static function tablePublic(array $rows): string
    {
        return self::table($rows);
    }

    /** E-mail do sistema (sem chamado/projeto): remetente padrao do GLPI. */
    public static function queueSystemMail(string $email, string $subject, string $html, string $text, string $event, string $itemtype = 'Config', int $itemsId = 0, bool $attach = false): void
    {
        $sender = \Config::getEmailSender();
        $reply = \Config::getReplyToEmailSender();
        // $attach: o GLPI anexa os documentos do item (ex.: prints do chamado) ao enviar
        (new QueuedNotification())->add([
            'itemtype'                 => $itemtype,
            'items_id'                 => $itemsId,
            'itemtype_trigger'         => $attach ? $itemtype : null,
            'items_id_trigger'         => $attach ? $itemsId : 0,
            'attach_documents'         => $attach ? \NotificationSetting::ATTACH_ALL_DOCUMENTS : \NotificationSetting::ATTACH_NO_DOCUMENT,
            'notificationtemplates_id' => 0,
            'entities_id'              => 0,
            'sender'                   => $sender['email'] ?? '',
            'sendername'               => $sender['name'] ?? '',
            'recipient'                => $email,
            'recipientname'            => $email,
            'replyto'                  => $reply['email'] ?? '',
            'replytoname'              => $reply['name'] ?? '',
            'name'                     => $subject,
            'body_html'                => $html,
            'body_text'                => $text,
            'mode'                     => 'mailing',
            'event'                    => $event,
            'headers'                  => [],
        ]);
    }

    private static function box(string $text): string
    {
        return '<div style="background:#f3f4f6;border-left:3px solid #0b5cad;padding:10px 12px;margin:12px 0;border-radius:4px">' . $text . '</div>';
    }

    private static function table(array $rows): string
    {
        $html = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="color:#6b7280;width:120px;padding:3px 0">' . $label . '</td><td style="padding:3px 0">' . $value . '</td></tr>';
        }
        return $html . '</table>';
    }

    /** @return array<string, array{name: string, subject: string, html: string, text: string}> modelos por evento */
    private static function ticketTemplates(): array
    {
        $foot = 'Não responda este e-mail. Equipe de T.I. — Ativa Locação.';
        return [
            'new' => [
                'name'    => 'Ativa - Chamado aberto',
                'subject' => '[Chamado ##ticket.id##] Recebemos sua solicitação: ##ticket.title## (Prioridade ##ticket.priority##)',
                'html'    => self::layout(
                    'Recebemos seu chamado',
                    'T.I. · Ativa Locação',
                    '<p>Olá, ##ticket.authors##.</p><p>Seu chamado foi aberto e a equipe de T.I. já foi avisada. Você será informado por e-mail a cada atualização.</p>'
                        . self::table(['Chamado' => '###ticket.id## — ##ticket.title##', 'Categoria' => '##ticket.category##', 'Prioridade' => '##ticket.priority##', 'Aberto em' => '##ticket.creationdate##'])
                        . self::box('##ticket.description##'),
                    'Acompanhar chamado',
                    '##ticket.url##',
                    $foot
                ),
                'text'    => "Olá, ##ticket.authors##.\n\nSeu chamado ###ticket.id## (##ticket.title##) foi aberto e a equipe de T.I. já foi avisada.\n\nAcompanhe em: ##ticket.url##",
            ],
            'add_followup' => [
                'name'    => 'Ativa - Resposta do T.I.',
                'subject' => '[Chamado ##ticket.id##] Nova resposta do T.I.',
                'html'    => self::layout(
                    'O T.I. respondeu seu chamado',
                    '###ticket.id## — ##ticket.title##',
                    '<p>Olá, ##ticket.authors##.</p>##FOREACH FIRST 1 followups##<p><b>##followup.author##</b> escreveu em ##followup.date##:</p>'
                        . self::box('##followup.description##') . '##ENDFOREACHfollowups##'
                        . '<p>Se precisar responder ou enviar algo, acesse o chamado.</p>',
                    'Responder no chamado',
                    '##ticket.url##',
                    $foot
                ),
                'text'    => "Olá, ##ticket.authors##.\n\n##FOREACH FIRST 1 followups####followup.author## escreveu em ##followup.date##:\n##followup.description##\n##ENDFOREACHfollowups##\nResponda em: ##ticket.url##",
            ],
            'solved' => [
                'name'    => 'Ativa - Chamado solucionado',
                'subject' => '[Chamado ##ticket.id##] Chamado solucionado',
                'html'    => self::layout(
                    'Seu chamado foi solucionado',
                    '###ticket.id## — ##ticket.title##',
                    '<p>Olá, ##ticket.authors##.</p><p>O T.I. finalizou seu chamado com a solução abaixo:</p>'
                        . self::box('##ticket.solution.description##')
                        . '<p>Acesse o chamado para <b>aprovar a entrega</b> dando uma nota de 1 a 5 ao atendimento, ou recusar contando o que faltou. Sem resposta em ' . People::AUTOCLOSE_DAYS . ' dias, a entrega é aprovada automaticamente.</p>',
                    'Aprovar ou recusar',
                    self::selfServiceUrl(),
                    'Obrigado! Equipe de T.I. — Ativa Locação.'
                ),
                'text'    => "Olá, ##ticket.authors##.\n\nO T.I. finalizou seu chamado ###ticket.id## (##ticket.title##):\n##ticket.solution.description##\n\nAprove a entrega (nota de 1 a 5) ou recuse em: " . self::selfServiceUrl(),
            ],
            'closed' => [
                'name'    => 'Ativa - Chamado encerrado',
                'subject' => '[Chamado ##ticket.id##] Chamado encerrado',
                'html'    => self::layout(
                    'Seu chamado foi encerrado',
                    '###ticket.id## — ##ticket.title##',
                    '<p>Olá, ##ticket.authors##.</p><p>Seu chamado foi encerrado.</p>'
                        . self::table(['Chamado' => '###ticket.id## — ##ticket.title##', 'Aberto em' => '##ticket.creationdate##', 'Encerrado em' => '##ticket.closedate##'])
                        . '##IFticket.solution.description##' . self::box('##ticket.solution.description##') . '##ENDIFticket.solution.description##',
                    'Ver chamado',
                    '##ticket.url##',
                    'Obrigado! Equipe de T.I. — Ativa Locação.'
                ),
                'text'    => "Olá, ##ticket.authors##.\n\nSeu chamado ###ticket.id## (##ticket.title##) foi encerrado em ##ticket.closedate##.\n\n##ticket.url##",
            ],
        ];
    }

    /**
     * Link do chamado no Self-Service (onde o solicitante aprova a entrega e da a nota).
     * Passa pelo index.php?redirect= para funcionar tambem sem estar logado.
     */
    private static function selfServiceUrl(): string
    {
        global $CFG_GLPI;
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        return $base === '' ? '##ticket.url##' : $base . '/index.php?redirect=' . rawurlencode('/plugins/painel/front/ticket.php?id=') . '##ticket.glpiid##';
    }

    /** Instala/atualiza os modelos dos chamados e liga os avisos nativos a eles (uma vez por versao). */
    public static function ensureTemplates(): void
    {
        global $DB;
        self::ensureOwnEmail();
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::VERSION_KEY]);
        global $CFG_GLPI;
        if (($config[self::VERSION_KEY] ?? '') === self::VERSION || empty($CFG_GLPI['url_base'])) {
            return;
        }
        foreach (self::ticketTemplates() as $event => $tpl) {
            $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['name' => $tpl['name'], 'itemtype' => 'Ticket']])->current();
            if ($row) {
                $tplId = (int) $row['id'];
            } else {
                $DB->insert('glpi_notificationtemplates', ['name' => $tpl['name'], 'itemtype' => 'Ticket', 'date_mod' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'), 'date_creation' => date('Y-m-d H:i:s')]);
                $tplId = (int) $DB->insertId();
            }
            $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $tplId]);
            $DB->insert('glpi_notificationtemplatetranslations', [
                'notificationtemplates_id' => $tplId,
                'language'                 => '',
                'subject'                  => $tpl['subject'],
                'content_text'             => $tpl['text'],
                'content_html'             => $tpl['html'],
            ]);
            $ids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => 'Ticket', 'event' => $event]])), 'id');
            if ($ids !== []) {
                $DB->update('glpi_notifications_notificationtemplates', ['notificationtemplates_id' => $tplId], ['notifications_id' => $ids, 'mode' => 'mailing']);
                // Solicitante e visualizadores (observadores), no e-mail do cadastro.
                $DB->delete('glpi_notificationtargets', ['notifications_id' => $ids]);
                foreach ($ids as $nid) {
                    foreach ([\Notification::AUTHOR, \Notification::OBSERVER] as $target) {
                        $DB->insert('glpi_notificationtargets', ['notifications_id' => $nid, 'type' => \Notification::USER_TYPE, 'items_id' => $target]);
                    }
                }
            }
        }
        // So os avisos pedidos ficam ligados (chamado aberto, resposta, solucionado,
        // encerrado); os demais sao desligados. Senha esquecida continua ativa.
        $DB->update('glpi_notifications', ['is_active' => 0], [
            'NOT' => ['OR' => [
                ['itemtype' => 'Ticket', 'event' => array_keys(self::ticketTemplates())],
                ['itemtype' => 'User', 'event' => ['passwordforget', 'passwordinit', 'passwordexpires']],
            ]],
        ]);
        $DB->update('glpi_notifications', ['is_active' => 1], ['itemtype' => 'Ticket', 'event' => array_keys(self::ticketTemplates())]);
        // Modelos antigos gravados com o HTML escapado (&lt;div&gt;) chegam
        // com o codigo aparecendo no e-mail: volta para HTML normal.
        foreach ($DB->request(['SELECT' => ['id', 'content_html'], 'FROM' => 'glpi_notificationtemplatetranslations', 'WHERE' => ['content_html' => ['LIKE', '%&lt;%']]]) as $row) {
            $DB->update('glpi_notificationtemplatetranslations', ['content_html' => html_entity_decode((string) $row['content_html'], ENT_QUOTES | ENT_HTML5, 'UTF-8')], ['id' => (int) $row['id']]);
        }
        // Usuarios que entram pela Microsoft tem o e-mail so no login: copia
        // para o cadastro de e-mails (sem isso o GLPI nao tem para onde enviar).
        $DB->doQuery("INSERT INTO glpi_useremails (users_id, is_default, is_dynamic, email)
            SELECT u.id, 1, 0, u.name FROM glpi_users u
            WHERE u.name LIKE '%_@_%._%' AND u.is_deleted = 0
              AND NOT EXISTS (SELECT 1 FROM glpi_useremails e WHERE e.users_id = u.id)");
        Config::setConfigurationValues(Settings::CONTEXT, [self::VERSION_KEY => self::VERSION]);
    }

    /** @var int[] e-mails colocados na fila nesta requisicao */
    private static array $pending = [];

    /**
     * Gancho item_add de QueuedNotification: envia na hora (ao fim da
     * requisicao, depois de responder ao navegador) em vez de esperar a
     * acao automatica. Se falhar, o e-mail continua na fila para a acao.
     */
    /**
     * Gancho pre_item_add de QueuedNotification: tira o prefixo do GLPI
     * ("[GLPI #0000012] ") e deixa "[Chamado 0000012]" como "[Chamado #12]".
     */
    public static function beforeQueued(QueuedNotification $item): void
    {
        if (!is_array($item->input) || !isset($item->input['name'])) {
            return;
        }
        // Importacao em massa (planilha de melhorias): nenhum e-mail sai.
        if (ImprovementImport::$running) {
            $item->input = false;
            return;
        }
        // "Nova resposta" so quando quem respondeu foi o T.I. (interface de
        // administracao). Resposta do proprio usuario no Self-Service nao gera e-mail.
        if (($item->input['itemtype'] ?? '') === 'Ticket' && ($item->input['event'] ?? '') === 'add_followup'
            && Session::getCurrentInterface() !== 'central') {
            $item->input = false;
            return;
        }
        // Nomes dos usuarios sem o " - Ativa Locação" (ex.: "Diego Pessoa - Ativa Locação").
        foreach (['name', 'body_html', 'body_text', 'recipientname'] as $field) {
            if (isset($item->input[$field]) && is_string($item->input[$field])) {
                $item->input[$field] = preg_replace('/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca(ç|&ccedil;|&#231;)(ã|&atilde;|&#227;)o/iu', '', $item->input[$field]);
            }
        }
        // Rodape fixo do GLPI ("Automaticamente gerado por GLPI"): remove.
        foreach (['body_html' => '/<br>\s*(Automatically generated by|Automaticamente gerado por|Gerado automaticamente por)[^<]*/iu', 'body_text' => '/\n(Automatically generated by|Automaticamente gerado por|Gerado automaticamente por)[^\n]*/iu'] as $field => $re) {
            if (isset($item->input[$field]) && is_string($item->input[$field])) {
                $item->input[$field] = preg_replace($re, '', $item->input[$field]);
            }
        }
        $name = preg_replace('/^\[[^\]]*#\d+\]\s*/u', '', (string) $item->input['name']);
        $item->input['name'] = preg_replace_callback('/\[Chamado #?0*(\d+)\]/u', static fn (array $m): string => '[Chamado #' . $m[1] . ']', $name);
        if (($item->input['itemtype'] ?? '') === 'Ticket' && Improvements::isImprovement((int) ($item->input['items_id'] ?? 0))) {
            foreach (['name', 'body_html', 'body_text'] as $field) {
                if (isset($item->input[$field]) && is_string($item->input[$field])) {
                    $item->input[$field] = self::improvementWords($item->input[$field]);
                }
            }
        }
    }

    /** Frases dos modelos (ticketTemplates) trocadas de chamado para melhoria; o texto do usuario nao muda. */
    private static function improvementWords(string $text): string
    {
        // "[Chamado 0000012]" no assunto e no <title>
        $text = (string) preg_replace('/\[Chamado #?0*(\d+)\]/u', '[Melhoria #$1]', $text);
        $text = (string) preg_replace('/Seu chamado( ?#\d+ \(.*?\))? foi aberto e a equipe/su', 'Sua melhoria$1 foi registrada e a equipe', $text);
        $text = (string) preg_replace('/Seu chamado #(\d+) \((.*?)\) foi encerrado em/su', 'Sua melhoria #$1 ($2) foi encerrada em', $text);
        return strtr($text, [
            '] Chamado solucionado'                => '] Melhoria entregue',
            '] Chamado encerrado'                  => '] Melhoria encerrada',
            '>Recebemos seu chamado<'              => '>Recebemos sua melhoria<',
            '>O T.I. respondeu seu chamado<'       => '>O T.I. respondeu sua melhoria<',
            '>Seu chamado foi solucionado<'        => '>Sua melhoria foi entregue<',
            '>Seu chamado foi encerrado<'          => '>Sua melhoria foi encerrada<',
            '>Seu chamado foi encerrado.<'         => '>Sua melhoria foi encerrada.<',
            'O T.I. finalizou seu chamado '        => 'O T.I. finalizou sua melhoria ',
            'ou enviar algo, acesse o chamado.'    => 'ou enviar algo, acesse a melhoria.',
            'Acesse o chamado para <b>aprovar'     => 'Acesse a melhoria para <b>aprovar',
            '>Responder no chamado<'               => '>Responder na melhoria<',
            '>Acompanhar chamado<'                 => '>Acompanhar melhoria<',
            '>Ver chamado<'                        => '>Ver melhoria<',
            '>Chamado<'                            => '>Melhoria<',
        ]);
    }

    /**
     * Virou melhoria logo ao abrir: o e-mail "Recebemos" ja estava na fila (so sai
     * no fim da requisicao) com a palavra e o numero de chamado. Acerta os dois.
     */
    public static function queuedAsImprovement(int $ticketId, int $oldNumber): void
    {
        global $DB;
        $new = Improvements::number($ticketId);
        foreach ($DB->request(['SELECT' => ['id', 'name', 'body_html', 'body_text'], 'FROM' => 'glpi_queuednotifications',
            'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticketId, 'event' => 'new', 'sent_time' => null, 'is_deleted' => 0]]) as $r) {
            $set = [];
            foreach (['name', 'body_html', 'body_text'] as $field) {
                $v = self::improvementWords((string) $r[$field]);
                if ($oldNumber > 0 && $new > 0) {
                    // Numero do chamado nos lugares do modelo: "[Melhoria #12]", "#12 — assunto", "#12 (assunto)"
                    $v = (string) preg_replace('/(\[Melhoria |Sua melhoria |>)#' . $oldNumber . '(?=\]| \(| —| &mdash;)/u', '${1}#' . $new, $v);
                }
                $set[$field] = $v;
            }
            $DB->update('glpi_queuednotifications', $set, ['id' => (int) $r['id']]);
        }
    }

    public static function onQueued(QueuedNotification $item): void
    {
        if (($item->fields['mode'] ?? '') !== 'mailing') {
            return;
        }
        if (self::$pending === []) {
            register_shutdown_function([self::class, 'flush']);
        }
        self::$pending[] = (int) $item->getID();
    }

    public static function flush(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $queue = new QueuedNotification();
        foreach (array_unique(self::$pending) as $id) {
            try {
                if ($queue->getFromDB($id) && strtotime((string) $queue->fields['send_time']) <= time()) {
                    $queue->sendById($id);
                }
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', "Falha ao enviar e-mail $id na hora: " . $e->getMessage() . "\n");
            }
        }
        self::$pending = [];
    }

    /**
     * E-mail da pessoa: o do cadastro ou, sem ele, o login quando e um e-mail (quem
     * entra pela Microsoft e nunca abriu o Super-Admin fica sem e-mail no cadastro).
     * Vazio = nao da para enviar (sem e-mail ou usuario desativado).
     */
    public static function emailOf(int $userId): string
    {
        $user = new User();
        if ($userId <= 0 || !$user->getFromDB($userId) || empty($user->fields['is_active']) || !empty($user->fields['is_deleted'])) {
            return '';
        }
        $email = trim((string) UserEmail::getDefaultForUser($userId));
        if ($email === '' && filter_var((string) $user->fields['name'], FILTER_VALIDATE_EMAIL)) {
            $email = (string) $user->fields['name'];
        }
        return $email;
    }

    /** Usuario logado sem e-mail cadastrado: usa o login quando ele e um e-mail. */
    private static function ensureOwnEmail(): void
    {
        $userId = (int) Session::getLoginUserID();
        $login = (string) ($_SESSION['glpiname'] ?? '');
        if ($userId <= 0 || !empty($_SESSION['ativa_email_ok']) || !filter_var($login, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $_SESSION['ativa_email_ok'] = 1;
        if (UserEmail::getDefaultForUser($userId) === '') {
            (new UserEmail())->add(['users_id' => $userId, 'is_default' => 1, 'email' => $login]);
        }
    }

    /** Gancho item_add de ProjectTeam: avisa por e-mail quem entrou na equipe. */
    public static function onTeamAdd(ProjectTeam $team): void
    {
        global $CFG_GLPI;
        try {
            if (empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing'])) {
                return;
            }
            $project = new Project();
            if (!$project->getFromDB((int) $team->fields['projects_id'])) {
                return;
            }
            $users = [];
            if ($team->fields['itemtype'] === 'User') {
                $users[] = (int) $team->fields['items_id'];
            } elseif ($team->fields['itemtype'] === 'Group') {
                foreach (Group_User::getGroupUsers((int) $team->fields['items_id']) as $u) {
                    $users[] = (int) $u['id'];
                }
            }
            foreach (array_unique($users) as $userId) {
                if ($userId > 0 && $userId !== Session::getLoginUserID()) {
                    self::queueTeamMail($project, $userId);
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha no e-mail de equipe do projeto: ' . $e->getMessage() . "\n");
        }
    }

    private static function queueTeamMail(Project $project, int $userId): void
    {
        global $CFG_GLPI;
        $email = UserEmail::getDefaultForUser($userId);
        $user = new User();
        if ($email === '' || !$user->getFromDB($userId) || empty($user->fields['is_active'])) {
            return;
        }
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $name = $user->getFriendlyName();
        $manager = (int) $project->fields['users_id'] > 0 ? getUserName((int) $project->fields['users_id']) : '';
        $date = static fn ($d): string => $d ? \Html::convDate(substr((string) $d, 0, 10)) : '—';
        $url = $CFG_GLPI['url_base'] . '/index.php?redirect=' . rawurlencode('Project_' . $project->getID());
        $intro = $manager !== '' ? '<b>' . $e($manager) . '</b> adicionou você à equipe do projeto.' : 'Você foi adicionado à equipe do projeto.';

        $html = self::layout(
            'Você faz parte de um novo projeto',
            $e($project->fields['name']),
            '<p>Olá, ' . $e($name) . '.</p><p>' . $intro . '</p>'
                . self::table(['Projeto' => $e($project->fields['name']), 'Gestor' => $e($manager ?: '—'), 'Previsão' => $date($project->fields['plan_start_date']) . ' → ' . $date($project->fields['plan_end_date'])]) . NewTicketMail::descBox(NewTicketMail::descText((string) ($project->fields['content'] ?? ''), 800)),
            'Abrir projeto',
            $e($url),
            'Equipe de T.I. — Ativa Locação.'
        );
        $text = "Olá, $name.\n\nVocê foi adicionado à equipe do projeto \"{$project->fields['name']}\"" . ($manager !== '' ? " por $manager" : '') . ".\n\nAbrir: $url";

        self::queueProjectMail($project, $email, $name, 'Você foi adicionado ao projeto ' . $project->fields['name'], $html, $text, 'ativa_team_add');
    }

    /**
     * Aprovacao de tarefa: 'request' (para o gestor), 'approved' e 'rejected'
     * (para quem encerrou a tarefa).
     */
    public static function taskNotice(Project $project, \ProjectTask $task, int $userId, string $kind, string $actor, string $reason = ''): void
    {
        global $CFG_GLPI;
        try {
            if (empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing'])) {
                return;
            }
            $email = UserEmail::getDefaultForUser($userId);
            $user = new User();
            if ($email === '' || !$user->getFromDB($userId) || empty($user->fields['is_active'])) {
                return;
            }
            $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            $name = TaskApproval::userName($userId) ?: $user->getFriendlyName();
            $taskName = (string) $task->fields['name'];
            $projectName = (string) $project->fields['name'];
            $url = $CFG_GLPI['url_base'] . '/index.php?redirect=' . rawurlencode('Project_' . $project->getID());
            $rows = ['Projeto' => $e($projectName), 'Tarefa' => $e($taskName)];
            switch ($kind) {
                case 'request':
                    $subject = 'Aprovação pendente: ' . $taskName;
                    $title = 'Tarefa aguardando sua aprovação';
                    $intro = '<b>' . $e($actor) . '</b> encerrou uma tarefa do projeto e ela precisa da sua aprovação para ficar concluída.';
                    $text = "Olá, $name.\n\n$actor encerrou a tarefa \"$taskName\" do projeto \"$projectName\". Ela fica aguardando a sua aprovação.\n\nAbrir: $url";
                    $rows['Encerrada por'] = $e($actor);
                    $button = 'Aprovar ou reprovar';
                    break;
                case 'approved':
                    $subject = 'Tarefa aprovada: ' . $taskName;
                    $title = 'Sua tarefa foi aprovada';
                    $intro = '<b>' . $e($actor) . '</b> aprovou a tarefa. Ela está concluída.';
                    $text = "Olá, $name.\n\n$actor aprovou a tarefa \"$taskName\" do projeto \"$projectName\".\n\nAbrir: $url";
                    $button = 'Abrir projeto';
                    break;
                default:
                    $subject = 'Tarefa reprovada: ' . $taskName;
                    $title = 'Sua tarefa foi reprovada';
                    $intro = '<b>' . $e($actor) . '</b> reprovou a tarefa. Ela voltou para "Em andamento".';
                    $rows['Motivo'] = $e($reason);
                    $text = "Olá, $name.\n\n$actor reprovou a tarefa \"$taskName\" do projeto \"$projectName\".\nMotivo: $reason\n\nAbrir: $url";
                    $button = 'Abrir projeto';
            }
            $html = self::layout($title, $e($taskName), '<p>Olá, ' . $e($name) . '.</p><p>' . $intro . '</p>' . self::table($rows), $button, $e($url), 'Equipe de T.I. — Ativa Locação.');
            self::queueProjectMail($project, $email, $name, $subject, $html, $text, 'ativa_task_' . $kind);
        } catch (\Throwable $ex) {
            Toolbox::logInFile('ativacentral', 'Falha no e-mail de aprovacao de tarefa: ' . $ex->getMessage() . "\n");
        }
    }

    /**
     * Aviso generico de projeto para uma pessoa (aceite do solicitante,
     * encerramento). $intro e $rows ja vem em HTML escapado.
     */
    public static function projectNotice(Project $project, int $userId, string $subject, string $title, string $intro, array $rows, string $button, string $url, string $event): void
    {
        global $CFG_GLPI;
        if (empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing'])) {
            return;
        }
        $email = self::emailOf($userId);
        $user = new User();
        if ($email === '' || !$user->getFromDB($userId)) {
            return;
        }
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $name = TaskApproval::userName($userId) ?: $user->getFriendlyName();
        $html = self::layout($e($title), $e($project->fields['name']), '<p>Olá, ' . $e($name) . '.</p><p>' . $intro . '</p>' . ($rows !== [] ? self::table($rows) : ''), $e($button), $e($url), 'Equipe de T.I. — Ativa Locação.');
        $text = "Olá, $name.\n\n" . trim(html_entity_decode(strip_tags(str_replace('<br>', "\n", $intro)), ENT_QUOTES, 'UTF-8'))
            . ($rows !== [] ? "\n\n" . implode("\n", array_map(static fn ($k, $v) => $k . ': ' . html_entity_decode(strip_tags((string) $v), ENT_QUOTES, 'UTF-8'), array_keys($rows), $rows)) : '')
            . "\n\n$button: $url";
        self::queueProjectMail($project, $email, $name, $subject, $html, $text, $event);
    }

    private static function queueProjectMail(Project $project, string $email, string $name, string $subject, string $html, string $text, string $event): void
    {
        $target = new NotificationTargetProject((int) $project->fields['entities_id'], 'update', $project);
        $sender = $target->getSender();
        $reply = $target->getReplyTo();
        $queue = new QueuedNotification();
        $queue->add([
            'itemtype'                 => 'Project',
            'items_id'                 => $project->getID(),
            'notificationtemplates_id' => 0,
            'entities_id'              => (int) $project->fields['entities_id'],
            'sender'                   => $sender['email'] ?? '',
            'sendername'               => $sender['name'] ?? '',
            'recipient'                => $email,
            'recipientname'            => $name,
            'replyto'                  => $reply['email'] ?? '',
            'replytoname'              => $reply['name'] ?? '',
            'name'                     => $subject,
            'body_html'                => $html,
            'body_text'                => $text,
            'mode'                     => 'mailing',
            'event'                    => $event,
            'headers'                  => [],
        ]);
    }
}
