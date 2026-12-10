<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Glpi\Cache\CacheManager;
use Toolbox;
use Session;

/**
 * Status dos chamados da Ativa:
 * - motivos de pendencia "Aguardando usuario/aprovacao/terceiro";
 * - nomes dos status no Super-Admin via traducao local do GLPI
 *   (GLPI_LOCAL_I18N_DIR/core_ativa/pt_BR.php), sem alterar o nucleo.
 */
final class Statuses
{
    private const VERSION_KEY = 'statuses_version';
    private const VERSION = '4';

    public const REASONS = ['Aguardando usuário', 'Aguardando aprovação', 'Aguardando terceiro'];

    /** @return array<string, string> */
    private static function labels(): array
    {
        return [
            "status\004New"                   => 'Backlog',
            "status\004Processing (assigned)" => 'Backlog',
            "status\004Processing (planned)"  => 'Em execução',
            'Pending'                         => 'Aguardando',
            "status\004Solved"                => 'Concluído',
            "status\004Closed"                => 'Concluído (fechado)',
            // Prioridades: so 4 nomes (Baixa, Normal, Alta, Urgente).
            "priority\004Very low"            => 'Baixa',
            "priority\004Low"                 => 'Baixa',
            "priority\004Medium"              => 'Normal',
            "priority\004High"                => 'Alta',
            "priority\004Very high"           => 'Urgente',
            "priority\004Major"               => 'Urgente',
        ];
    }

    /** Tipos de chamado da Ativa: chave => [nome, tipo do GLPI (1 incidente, 2 requisicao)]. */
    public const KINDS = [
        'incident'    => ['Incidente', 1],
        'service'     => ['Serviço', 2],
        'improvement' => ['Melhoria', 2],
        'project'     => ['Projeto', 2],
    ];

    public static function saveKind(int $ticketId, string $kind): void
    {
        global $DB;
        if ($ticketId <= 0 || !isset(self::KINDS[$kind]) || !$DB->tableExists('glpi_plugin_ativacentral_ticketkinds')) {
            return;
        }
        $DB->updateOrInsert('glpi_plugin_ativacentral_ticketkinds', ['kind' => $kind], ['tickets_id' => $ticketId]);
        // Melhoria: pede a aprovacao do gestor.
        Improvements::onKind($ticketId, $kind);
        // Melhoria fica sem SLA; os outros tipos calculam (abertura).
        Sla::sync($ticketId);
    }

    /** Grava um evento do chamado (aparece na conversa do atendente e do usuario). */
    public static function logEvent(int $ticketId, string $text): void
    {
        global $DB;
        if ($ticketId <= 0 || !$DB->tableExists('glpi_plugin_ativacentral_ticketevents')) {
            return;
        }
        $DB->insert('glpi_plugin_ativacentral_ticketevents', [
            'tickets_id' => $ticketId,
            'users_id'   => (int) Session::getLoginUserID(),
            'text'       => mb_substr($text, 0, 255),
            'date'       => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<array{id:int,users_id:int,text:string,date:string}> */
    public static function events(int $ticketId): array
    {
        global $DB;
        if (!$DB->tableExists('glpi_plugin_ativacentral_ticketevents')) {
            return [];
        }
        return iterator_to_array($DB->request(['FROM' => 'glpi_plugin_ativacentral_ticketevents', 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => 'id']), false);
    }

    /** Status do chamado (em que pe esta o trabalho): chave => [nome, cor]. */
    public const STATUS = [
        'backlog'          => ['Backlog', 'gray'],
        'running'          => ['Em execução', 'cyan'],
        'waiting_user'     => ['Aguardando usuário', 'orange'],
        'waiting_third'    => ['Aguardando terceiro', 'pink'],
        'waiting_approval' => ['Aguardando aprovação', 'purple'],
        // Finalizado pelo T.I.: o solicitante confere, da a nota e aprova a entrega
        'waiting_accept'   => ['Aguardando aceite', 'blue'],
        'done'             => ['Concluído', 'green'],
        'cancelled'        => ['Cancelado', 'red'],
    ];

    /** Situacao (quem esta com o chamado), automatica: chave => [nome, cor]. */
    public const SITUATIONS = [
        'waiting_tech' => ['Aguardando atendente', 'gray'],
        'in_progress'  => ['Em atendimento', 'blue'],
        'finished'     => ['Finalizado', 'green'],
    ];

    private const CLOSED_TABLE = 'glpi_plugin_ativacentral_ticketclosed';

    /**
     * Status a partir do status do GLPI e do motivo de pendencia:
     * 1/2 Backlog, 3 Em execucao, 4 Aguardando (pelo motivo),
     * 5/6 Concluido (atendente) ou Cancelado (usuario encerrou).
     */
    public static function status(int $status, string $reason = '', bool $cancelled = false): string
    {
        switch ($status) {
            case 1:
            case 2:
                return 'backlog';
            case 3:
                return 'running';
            case 4:
                $r = mb_strtolower($reason);
                return str_contains($r, 'aprova') ? 'waiting_approval' : (str_contains($r, 'terceiro') ? 'waiting_third' : 'waiting_user');
            case 5:
                // Solucionado: espera o aceite do solicitante (nao confundir com a aprovacao do gestor)
                return $cancelled ? 'cancelled' : 'waiting_accept';
            default:
                return $cancelled ? 'cancelled' : 'done';
        }
    }

    /** Situacao: finalizado, com atendente ou aguardando atendente. */
    public static function situation(int $status, bool $hasTech): string
    {
        if ($status >= 6) {
            return 'finished';
        }
        return $hasTech ? 'in_progress' : 'waiting_tech';
    }

    private static function ensureClosedTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok === null) {
            try {
                // So cria se faltar: o CREATE a cada pagina enchia o log de avisos
                if ($DB->tableExists(self::CLOSED_TABLE)) {
                    // Motivo do cancelamento (melhoria cancelada): coluna criada na hora
                    if (!$DB->fieldExists(self::CLOSED_TABLE, 'reason')) {
                        $DB->doQuery("ALTER TABLE `" . self::CLOSED_TABLE . "` ADD `reason` text NULL");
                    }
                    return $ok = true;
                }
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::CLOSED_TABLE . "` (
                    `tickets_id` int unsigned NOT NULL,
                    `kind` varchar(16) NOT NULL DEFAULT 'cancelled',
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `date` timestamp NULL DEFAULT NULL,
                    `reason` text NULL,
                    PRIMARY KEY (`tickets_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $ok = true;
            } catch (\Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** O usuario encerrou: fica "Cancelado". */
    public static function markCancelled(int $ticketId, string $reason = ''): void
    {
        global $DB;
        if ($ticketId > 0 && self::ensureClosedTable()) {
            $DB->updateOrInsert(self::CLOSED_TABLE, ['kind' => 'cancelled', 'users_id' => (int) Session::getLoginUserID(), 'date' => date('Y-m-d H:i:s'), 'reason' => $reason !== '' ? mb_substr($reason, 0, 2000) : null], ['tickets_id' => $ticketId]);
        }
    }

    /**
     * Quem cancelou, quando e o motivo.
     *
     * @param list<int> $ids
     * @return array<int, array{users_id: int, date: string, reason: string}>
     */
    public static function cancelInfo(array $ids): array
    {
        global $DB;
        $out = [];
        if ($ids === [] || !self::ensureClosedTable()) {
            return $out;
        }
        foreach ($DB->request(['FROM' => self::CLOSED_TABLE, 'WHERE' => ['tickets_id' => $ids, 'kind' => 'cancelled']]) as $r) {
            $out[(int) $r['tickets_id']] = ['users_id' => (int) $r['users_id'], 'date' => (string) ($r['date'] ?? ''), 'reason' => (string) ($r['reason'] ?? '')];
        }
        return $out;
    }

    /** O atendente encerrou ou o chamado foi reaberto: tira o "Cancelado". */
    public static function clearCancelled(int $ticketId): void
    {
        global $DB;
        if ($ticketId > 0 && self::ensureClosedTable()) {
            $DB->delete(self::CLOSED_TABLE, ['tickets_id' => $ticketId]);
        }
    }

    /**
     * Chamados cancelados entre os ids.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public static function cancelled(array $ids): array
    {
        global $DB;
        $out = [];
        if ($ids === [] || !self::ensureClosedTable()) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => self::CLOSED_TABLE, 'WHERE' => ['tickets_id' => $ids, 'kind' => 'cancelled']]) as $r) {
            $out[(int) $r['tickets_id']] = true;
        }
        return $out;
    }

    public static function isCancelled(int $ticketId): bool
    {
        return isset(self::cancelled([$ticketId])[$ticketId]);
    }

    public static function ensure(): void
    {
        global $DB;
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::VERSION_KEY]);
        $file = GLPI_LOCAL_I18N_DIR . '/core_ativa/pt_BR.php';
        if (($config[self::VERSION_KEY] ?? '') === self::VERSION) {
            return;
        }

        // Tipo do chamado da Ativa (Incidente, Servico, Melhoria, Projeto).
        $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_ativacentral_ticketkinds` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL,
            `kind` varchar(20) NOT NULL DEFAULT 'incident',
            PRIMARY KEY (`id`),
            UNIQUE KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Eventos visiveis ao usuario (status definido, atendente entrou).
        $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_ativacentral_ticketevents` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `text` varchar(255) NOT NULL DEFAULT '',
            `date` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        foreach (self::REASONS as $i => $name) {
            $exists = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_pendingreasons', 'WHERE' => ['name' => $name]])->current();
            if (!$exists) {
                $DB->insert('glpi_pendingreasons', [
                    'name'          => $name,
                    'entities_id'   => 0,
                    'is_recursive'  => 1,
                    'is_default'    => $i === 0 ? 1 : 0,
                ]);
            }
        }

        $content = "<?php\n\nreturn " . var_export(self::labels(), true) . ";\n";
        if (!is_file($file) || @file_get_contents($file) !== $content) {
            $ok = (is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true)) && @file_put_contents($file, $content) !== false;
            if (!$ok) {
                // Sem permissao de escrita: registra e nao tenta de novo a cada pagina
                // (antes isso repetia consultas e limpava o cache de traducoes sempre).
                Toolbox::logInFile('ativacentral', 'Nao foi possivel gravar ' . $file . "\n");
                Config::setConfigurationValues(Settings::CONTEXT, [self::VERSION_KEY => self::VERSION]);
                return;
            }
            // As traducoes desta requisicao ja foram carregadas (e voltariam
            // ao cache): limpa agora e mais uma vez na proxima requisicao.
            (new CacheManager())->getTranslationsCacheInstance()->clear();
            return;
        }
        (new CacheManager())->getTranslationsCacheInstance()->clear();
        Config::setConfigurationValues(Settings::CONTEXT, [self::VERSION_KEY => self::VERSION]);
    }
}
