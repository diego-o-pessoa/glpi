<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativaassinatura;

use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\SignatureReady;
use GlpiPlugin\Ativausuarios\UsersConfig;

/**
 * Envios de assinatura: o RH aplica, o Ativa Workspace do computador da pessoa
 * grava no Outlook (acao "apply_signature") e o andamento vem da acao.
 *
 * Etapas da barra: 1 Assinatura gerada, 2 Aguardando o computador (acao na
 * fila), 3 Gravando no Outlook (agente pegou a acao), 4 Assinatura atualizada
 * (ou Falhou, com o motivo).
 */
final class Jobs
{
    public const TABLE = 'glpi_plugin_ativaassinatura_jobs';
    private const ACTIONS = 'glpi_plugin_ativaworkspace_machineactions';
    public const ACTION = 'apply_signature';
    /** Nome da assinatura no Outlook (substitui a de mesmo nome). */
    public const SIGNATURE_NAME = 'Ativa';
    public const STEPS = ['Assinatura gerada', 'Aguardando o computador', 'Gravando no Outlook', 'Assinatura atualizada'];

    public static function ensureTable(): bool
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            return true;
        }
        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $DB->doQuery("CREATE TABLE `" . self::TABLE . "` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `users_id` int {$sign} NOT NULL DEFAULT 0,
            `computers_id` int {$sign} NOT NULL DEFAULT 0,
            `email` varchar(255) NOT NULL DEFAULT '',
            `fields` text,
            `html` mediumtext,
            `action_id` int {$sign} NOT NULL DEFAULT 0,
            `status` varchar(16) NOT NULL DEFAULT 'queued',
            `message` varchar(255) NOT NULL DEFAULT '',
            `requested_by` int {$sign} NOT NULL DEFAULT 0,
            `notified` tinyint NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `users_id` (`users_id`),
            KEY `computers_id` (`computers_id`),
            KEY `action_id` (`action_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        return $DB->tableExists(self::TABLE);
    }

    /** Coluna dos detalhes da gravacao (criada na hora). */
    private static function ensureDetails(): bool
    {
        global $DB;
        if (!self::ensureTable()) {
            return false;
        }
        if (!$DB->fieldExists(self::TABLE, 'details')) {
            $DB->doQuery('ALTER TABLE `' . self::TABLE . '` ADD `details` mediumtext NULL');
        }
        return $DB->fieldExists(self::TABLE, 'details', false);
    }

    /**
     * Ultimos detalhes de gravacao do computador (para a tela Assinatura automatica).
     *
     * @return array<string, mixed>
     */
    public static function lastDetails(int $computersId): array
    {
        global $DB;
        if ($computersId <= 0 || !$DB->tableExists(self::TABLE) || !$DB->fieldExists(self::TABLE, 'details')) {
            return [];
        }
        $row = $DB->request([
            'SELECT' => ['details'], 'FROM' => self::TABLE,
            'WHERE'  => ['computers_id' => $computersId, 'NOT' => ['details' => null]],
            'ORDER'  => ['id DESC'], 'LIMIT' => 1,
        ])->current();
        $data = is_array($row) ? json_decode((string) $row['details'], true) : null;
        return is_array($data) ? $data : [];
    }

    /** O que falta para funcionar (mensagem para a tela) ou "" se esta tudo pronto. */
    public static function missing(): string
    {
        foreach (['ativausuarios' => 'Ativa Usuários', 'ativaworkspace' => 'Ativa Workspace'] as $key => $name) {
            if (!\Plugin::isPluginActive($key)) {
                return "O plugin {$name} precisa estar ativo.";
            }
        }
        if (!class_exists(SignatureReady::class) || !class_exists(\GlpiPlugin\Ativaworkspace\MachineAction::class)) {
            return 'Atualize o Ativa Usuários e o Ativa Workspace.';
        }
        [$tenant, $client] = UsersConfig::graphApp();
        if ($tenant === '' || $client === '') {
            return 'Falta configurar o app da Microsoft em Ativa Usuários › Configurações.';
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Lista: computadores que podem receber (diagnostico Pronta / A testar)
    // ------------------------------------------------------------------

    /** @return array{rows: list<array<string, mixed>>, hidden: int} */
    public static function people(): array
    {
        self::ensureTable();
        $data = SignatureReady::data();
        $last = self::lastByComputer();
        $rows = [];
        $hidden = 0;
        foreach ($data['rows'] as $r) {
            if (!in_array($r['state'], ['ready', 'maybe'], true)) {
                $hidden++;
                continue;
            }
            $job = $last[(int) $r['id']] ?? null;
            $rows[] = [
                'computers_id' => (int) $r['id'],
                'computer'     => (string) $r['name'],
                'user_id'      => (int) ($r['user_id'] ?? 0),
                'person'       => (string) ($r['person'] ?: '—'),
                'email'        => (string) $r['email'],
                'state'        => (string) $r['state'],
                'label'        => (string) $r['label'],
                'job'          => $job !== null ? self::view($job) : null,
                'q'            => (string) $r['q'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['person'], $b['person']));
        return ['rows' => $rows, 'hidden' => $hidden];
    }

    /** @return array<int, array<string, mixed>> ultimo envio de cada computador */
    private static function lastByComputer(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => ['id DESC'], 'LIMIT' => 2000]) as $row) {
            $out[(int) $row['computers_id']] ??= $row;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Assinatura da pessoa (ja preenchida)
    // ------------------------------------------------------------------

    /** Campos da assinatura: ultimo envio, senao a do Ativa Usuarios, senao o cadastro. */
    public static function defaults(int $userId, string $email): array
    {
        global $DB;
        $email = strtolower(trim($email));
        $job = $DB->request(['SELECT' => ['fields'], 'FROM' => self::TABLE, 'WHERE' => $userId > 0 ? ['users_id' => $userId] : ['email' => $email], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
        $fields = is_array($job) ? json_decode((string) $job['fields'], true) : null;
        if (is_array($fields) && ($fields['name'] ?? '') !== '') {
            return Signature::clean($fields);
        }
        if ($email !== '' && $DB->tableExists(Signature::TABLE)) {
            $sig = $DB->request(['FROM' => Signature::TABLE, 'WHERE' => ['email' => $email], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
            if (is_array($sig)) {
                return Signature::clean($sig);
            }
        }
        $user = new \User();
        if ($userId <= 0 || !$user->getFromDB($userId)) {
            return Signature::clean(['email' => $email]);
        }
        $name = trim((string) $user->fields['firstname'] . ' ' . (string) $user->fields['realname']);
        if (class_exists(\GlpiPlugin\Ativacentral\UserNames::class)) {
            $name = \GlpiPlugin\Ativacentral\UserNames::clean($name);
        }
        $title = (int) $user->fields['usertitles_id'] > 0 ? (string) \Dropdown::getDropdownName('glpi_usertitles', (int) $user->fields['usertitles_id']) : '';
        $location = (int) $user->fields['locations_id'] > 0 ? (string) \Dropdown::getDropdownName('glpi_locations', (int) $user->fields['locations_id']) : '';
        return Signature::clean([
            'name'   => $name,
            'role'   => $title,
            'branch' => $location !== '' ? Signature::branchFor($location) : '1',
            'email'  => $email !== '' ? $email : strtolower((string) \UserEmail::getDefaultForUser($userId)),
            'phone'  => (string) ($user->fields['mobile'] ?? ''),
        ]);
    }

    /** HTML da assinatura: a imagem (JPEG embutido) do mesmo desenho do Ativa Usuarios. */
    public static function html(array $fields): string
    {
        $png = Signature::render($fields);
        $img = @imagecreatefromstring($png);
        $data = $png;
        $mime = 'image/png';
        if ($img !== false) {
            ob_start();
            imagejpeg($img, null, 88);
            $data = (string) ob_get_clean();
            $mime = 'image/jpeg';
        }
        $alt = htmlspecialchars((string) ($fields['name'] ?? ''), ENT_QUOTES);
        return '<div><img src="data:' . $mime . ';base64,' . base64_encode($data) . '" alt="' . $alt . '" width="560" style="width:560px;max-width:100%;height:auto;border:0"></div>';
    }

    // ------------------------------------------------------------------
    // Aplicar
    // ------------------------------------------------------------------

    public static function apply(int $computersId, int $userId, array $input): int
    {
        global $DB;
        if (($msg = self::missing()) !== '') {
            throw new \RuntimeException($msg);
        }
        self::ensureTable();
        $fields = Signature::clean($input);
        if ($fields['name'] === '' || $fields['email'] === '') {
            throw new \RuntimeException('Nome e e-mail são obrigatórios.');
        }
        $person = self::people();
        $row = null;
        foreach ($person['rows'] as $r) {
            if ($r['computers_id'] === $computersId) {
                $row = $r;
            }
        }
        if ($row === null) {
            throw new \RuntimeException('Este computador não pode receber a assinatura agora.');
        }
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'users_id'      => $userId > 0 ? $userId : (int) $row['user_id'],
            'computers_id'  => $computersId,
            'email'         => $fields['email'],
            'fields'        => json_encode($fields, JSON_UNESCAPED_UNICODE),
            'html'          => self::html($fields),
            'status'        => 'queued',
            'requested_by'  => (int) \Session::getLoginUserID(),
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $jobId = (int) $DB->insertId();
        $actionId = \GlpiPlugin\Ativaworkspace\MachineAction::queueSignature($computersId, $jobId, $fields['name'], (int) \Session::getLoginUserID());
        $DB->update(self::TABLE, ['action_id' => $actionId], ['id' => $jobId]);
        return $jobId;
    }

    /** Workspace: o que gravar (so para a maquina da acao). */
    public static function payloadForAction(int $actionId, int $computersId): ?array
    {
        global $DB;
        $job = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['action_id' => $actionId, 'computers_id' => $computersId], 'LIMIT' => 1])->current();
        if (!is_array($job)) {
            return null;
        }
        [$tenant, $client] = UsersConfig::graphApp();
        return [
            'tenant'    => $tenant,
            'client_id' => $client,
            'email'     => (string) $job['email'],
            'name'      => self::SIGNATURE_NAME,
            'html'      => (string) $job['html'],
            'default'   => true,
        ];
    }

    /** Resultado do agente (chamado pelo MachineAction::report): avisa a pessoa. */
    public static function onReport(int $actionId, bool $ok, string $message, array $details = []): void
    {
        global $DB;
        $job = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['action_id' => $actionId], 'LIMIT' => 1])->current();
        if (!is_array($job)) {
            return;
        }
        $row = [
            'status'   => $ok ? 'done' : 'failed',
            'message'  => mb_substr($message, 0, 255),
            'date_mod' => date('Y-m-d H:i:s'),
        ];
        // Detalhes da gravacao chegam junto com o resultado (sem esperar o inventario)
        if ($details !== [] && self::ensureDetails()) {
            $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false && strlen($json) <= 65536) {
                $row['details'] = $json;
            }
        }
        $DB->update(self::TABLE, $row, ['id' => (int) $job['id']]);
        if ($ok && !(int) $job['notified']) {
            self::notifyDone($job);
            $DB->update(self::TABLE, ['notified' => 1], ['id' => (int) $job['id']]);
        }
    }

    /** Assinatura gravada: aviso no sino/Windows e e-mail, pedindo para sair e entrar no Outlook. */
    private static function notifyDone(array $job): void
    {
        $title = 'O RH atualizou a sua assinatura de e-mail';
        $tip = 'Para a nova assinatura aparecer, feche o Outlook e abra de novo (no navegador, saia e entre novamente no Outlook).';
        $userId = (int) $job['users_id'];
        if ($userId > 0 && class_exists(\GlpiPlugin\Ativacentral\NotificationsMenu::class)) {
            // vai para o sino e para a notificacao do Windows (Ativa Guardian)
            \GlpiPlugin\Ativacentral\NotificationsMenu::pushFeed($userId, 'signature', $title, $tip, '/plugins/painel/front/overview.php');
        }
        $email = trim((string) $job['email']);
        if ($email === '' && $userId > 0) {
            $email = (string) \UserEmail::getDefaultForUser($userId);
        }
        if ($email === '' || !class_exists(\GlpiPlugin\Ativacentral\Mail::class)) {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $content = '<p>A sua assinatura de e-mail foi atualizada pelo RH e já está no seu Outlook com o nome "'
            . $e(self::SIGNATURE_NAME) . '", marcada como padrão para novos e-mails e respostas.</p>'
            . '<p><strong>Para ela aparecer, saia e entre novamente no Outlook:</strong></p>'
            . '<ul style="margin:0;padding-left:20px"><li>Outlook do computador: feche o programa e abra de novo.</li>'
            . '<li>Outlook no navegador ou no aplicativo: feche e abra de novo (ou aperte F5).</li></ul>'
            . '<p>Se não aparecer, procure o T.I.</p>';
        $html = \GlpiPlugin\Ativacentral\Mail::layoutPublic($title, 'Saia e entre novamente no Outlook', $content,
            'Abrir o Outlook', 'https://outlook.office.com/mail/', 'Ativa Central · Assinaturas de e-mail');
        $text = $title . "\n\n" . $tip . "\nSe não aparecer, procure o T.I.";
        try {
            \GlpiPlugin\Ativacentral\Mail::queueSystemMail($email, $title, $html, $text, 'ativa_signature');
        } catch (\Throwable $ex) {
            // e-mail e so aviso: falha nao muda o resultado da gravacao
        }
    }

    // ------------------------------------------------------------------
    // Andamento (tela atualiza sozinha)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return is_array($row) ? self::view($row) : null;
    }

    /**
     * Situacao do envio a partir da acao do Workspace.
     *
     * @return array<string, mixed>
     */
    public static function view(array $job): array
    {
        global $DB;
        $status = (string) $job['status'];
        $message = (string) $job['message'];
        if (!in_array($status, ['done', 'failed'], true) && (int) $job['action_id'] > 0 && $DB->tableExists(self::ACTIONS)) {
            $action = $DB->request(['SELECT' => ['status', 'message'], 'FROM' => self::ACTIONS, 'WHERE' => ['id' => (int) $job['action_id']], 'LIMIT' => 1])->current();
            if (is_array($action)) {
                $status = match ((string) $action['status']) {
                    'running' => 'running',
                    'done'    => 'done',
                    'failed'  => 'failed',
                    default   => 'queued',
                };
                $message = (string) ($action['message'] ?: $message);
            }
        }
        $step = match ($status) {
            'queued'  => 2,
            'running' => 3,
            'done'    => 4,
            default   => 3,
        };
        $fields = json_decode((string) ($job['fields'] ?? ''), true);
        return [
            'id'      => (int) $job['id'],
            'status'  => $status,
            'step'    => $step,
            'final'   => in_array($status, ['done', 'failed'], true),
            'label'   => match ($status) {
                'queued'  => 'Aguardando o computador',
                'running' => 'Gravando no Outlook',
                'done'    => 'Assinatura atualizada',
                default   => 'Falhou',
            },
            'message' => $message,
            'name'    => is_array($fields) ? (string) ($fields['name'] ?? '') : '',
            'by'      => (int) $job['requested_by'] > 0 ? getUserName((int) $job['requested_by']) : '',
            'when'    => date('d/m/Y H:i', strtotime((string) ($job['date_mod'] ?: $job['date_creation']))),
            'since'   => date('d/m/Y H:i', strtotime((string) $job['date_creation'])),
        ];
    }

    /** Logs com os detalhes da gravacao: so o T.I. (ou quem administra o GLPI). */
    public static function isTI(): bool
    {
        if (\Session::haveRight('config', UPDATE)) {
            return true;
        }
        return class_exists(\GlpiPlugin\Ativacentral\Vault::class) && \GlpiPlugin\Ativacentral\Vault::isTI();
    }

    /**
     * Envios mais novos primeiro, com pessoa, computador, situacao e detalhes.
     *
     * @return list<array<string, mixed>>
     */
    public static function logs(int $jobId = 0, int $computersId = 0, int $limit = 200): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        self::ensureDetails();
        $where = [];
        if ($jobId > 0) {
            $where['id'] = $jobId;
        }
        if ($computersId > 0) {
            $where['computers_id'] = $computersId;
        }
        $out = [];
        $names = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'id DESC', 'LIMIT' => $limit]) as $row) {
            $view = self::view($row);
            $pc = (int) $row['computers_id'];
            if (!isset($names[$pc])) {
                $c = new \Computer();
                $names[$pc] = $pc > 0 && $c->getFromDB($pc) ? (string) $c->fields['name'] : '';
            }
            $out[] = $view + [
                'person'       => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : (string) $row['email'],
                'email'        => (string) $row['email'],
                'computer'     => $names[$pc],
                'computers_id' => $pc,
                'action_id'    => (int) $row['action_id'],
                'details'      => self::detailsText($row),
            ];
        }
        return $out;
    }

    /** Detalhes da gravacao em texto legivel (vazio sem detalhes). */
    private static function detailsText(array $job): string
    {
        $data = json_decode((string) ($job['details'] ?? ''), true);
        return is_array($data) && $data !== []
            ? (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '';
    }

    public static function url(string $page = 'signatures.php'): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/ativaassinatura/front/' . $page;
    }
}
