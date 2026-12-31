<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Tabelas da Janet IA (criadas na instalacao e na hora, se faltarem).
 * conversations/messages = conversas; jobs = perguntas rodando na CLI;
 * memories = o que ela aprendeu (users_id 0 = conhecimento geral);
 * toolcalls = registro das ferramentas usadas em cada pergunta.
 */
final class Schema
{
    public const CONVERSATIONS = 'glpi_plugin_janetia_conversations';
    public const MESSAGES = 'glpi_plugin_janetia_messages';
    public const JOBS = 'glpi_plugin_janetia_jobs';
    public const MEMORIES = 'glpi_plugin_janetia_memories';
    public const TOOLCALLS = 'glpi_plugin_janetia_toolcalls';
    public const PROFILES = 'glpi_plugin_janetia_profiles';
    public const ACTIONS = 'glpi_plugin_janetia_actions';
    public const DIGESTS = 'glpi_plugin_janetia_digests';

    public const ARTICLES = 'glpi_plugin_janetia_articles';
    public const TRIAGE = 'glpi_plugin_janetia_triage';
    public const REPORTS = 'glpi_plugin_janetia_reports';
    public const RECURRENCES = 'glpi_plugin_janetia_recurrences';

    private static bool $done = false;

    public static function ensure(): void
    {
        global $DB;
        if (self::$done) {
            return;
        }
        self::$done = true;
        $tail = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC';
        $tables = [
            self::CONVERSATIONS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `title` varchar(255) NOT NULL DEFAULT '',
                `is_pinned` tinyint NOT NULL DEFAULT 0,
                `cost` decimal(12,6) NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`, `date_mod`)",
            self::MESSAGES => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `conversations_id` int unsigned NOT NULL DEFAULT 0,
                `role` varchar(16) NOT NULL DEFAULT 'user',
                `content` mediumtext,
                `meta` mediumtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `conversations_id` (`conversations_id`)",
            self::JOBS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `profiles_id` int unsigned NOT NULL DEFAULT 0,
                `conversations_id` int unsigned NOT NULL DEFAULT 0,
                `messages_id` int unsigned NOT NULL DEFAULT 0,
                `token` char(64) NOT NULL DEFAULT '',
                `status` varchar(16) NOT NULL DEFAULT 'running',
                `pid` int unsigned NOT NULL DEFAULT 0,
                `model` varchar(64) NOT NULL DEFAULT '',
                `effort` varchar(16) NOT NULL DEFAULT '',
                `error` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_end` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `token` (`token`),
                KEY `users_id` (`users_id`, `status`)",
            self::MEMORIES => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `kind` varchar(32) NOT NULL DEFAULT 'fato',
                `content` text,
                `norm` varchar(500) NOT NULL DEFAULT '',
                `messages_id` int unsigned NOT NULL DEFAULT 0,
                `created_by` int unsigned NOT NULL DEFAULT 0,
                `uses` int unsigned NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                `last_used` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`, `is_active`)",
            self::TOOLCALLS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `jobs_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `tool` varchar(64) NOT NULL DEFAULT '',
                `args` text,
                `ok` tinyint NOT NULL DEFAULT 1,
                `seconds` decimal(8,2) NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `jobs_id` (`jobs_id`)",
            // Perfil aprendido de cada pessoa: jeito de escrever, assuntos e sugestoes
            self::PROFILES => "`users_id` int unsigned NOT NULL,
                `style` text,
                `topics` text,
                `suggestions` text,
                `questions` int unsigned NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`users_id`)",
            // Acoes propostas pela Janet e o que a pessoa decidiu (registro de tudo)
            self::ACTIONS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `jobs_id` int unsigned NOT NULL DEFAULT 0,
                `conversations_id` int unsigned NOT NULL DEFAULT 0,
                `messages_id` int unsigned NOT NULL DEFAULT 0,
                `type` varchar(32) NOT NULL DEFAULT '',
                `title` varchar(255) NOT NULL DEFAULT '',
                `params` text,
                `preview` text,
                `status` varchar(16) NOT NULL DEFAULT 'pending',
                `result` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_done` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `jobs_id` (`jobs_id`),
                KEY `messages_id` (`messages_id`)",
            // Resumos da manha e do fim do dia (um por pessoa, dia e tipo)
            self::DIGESTS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `day` date NOT NULL,
                `kind` varchar(16) NOT NULL DEFAULT '',
                `conversations_id` int unsigned NOT NULL DEFAULT 0,
                `jobs_id` int unsigned NOT NULL DEFAULT 0,
                `status` varchar(16) NOT NULL DEFAULT 'running',
                `error` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_sent` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `one` (`users_id`, `day`, `kind`),
                KEY `status` (`status`)",
            // Chamados finalizados que podem virar artigo (um por chamado)
            self::TRIAGE => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `tickets_id` int unsigned NOT NULL DEFAULT 0,
                `status` varchar(16) NOT NULL DEFAULT 'queued',
                `tries` int NOT NULL DEFAULT 0,
                `data` text,
                `feedback` varchar(8) NOT NULL DEFAULT '',
                `cost` decimal(12,6) NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`),
                KEY `status` (`status`)",
            // Status Report: respostas, numeros do momento e o texto da IA
            self::REPORTS => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `title` varchar(255) NOT NULL DEFAULT '',
                `params` text,
                `data` mediumtext,
                `ai_status` varchar(16) NOT NULL DEFAULT 'off',
                `ai_text` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`)",
            // Chamados recorrentes dos Indicadores de T.I. (um resultado por mes)
            self::RECURRENCES => "`month` char(7) NOT NULL,
                `status` varchar(16) NOT NULL DEFAULT 'running',
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `data` mediumtext,
                `error` varchar(255) NOT NULL DEFAULT '',
                `date_start` timestamp NULL DEFAULT NULL,
                `date_done` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`month`)",
            self::ARTICLES => "`id` int unsigned NOT NULL AUTO_INCREMENT,
                `tickets_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `status` varchar(16) NOT NULL DEFAULT 'queued',
                `conversations_id` int unsigned NOT NULL DEFAULT 0,
                `jobs_id` int unsigned NOT NULL DEFAULT 0,
                `note` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`),
                KEY `status` (`status`)",
        ];
        foreach ($tables as $name => $cols) {
            if (!$DB->tableExists($name)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . $name . '` (' . $cols . $tail);
            }
        }
        // Gasto de cada pergunta (resposta + aprendizado), para o limite por dia
        if (!$DB->fieldExists(self::JOBS, 'cost', false)) {
            $DB->doQuery('ALTER TABLE `' . self::JOBS . '` ADD `cost` decimal(12,6) NOT NULL DEFAULT 0');
        }
        // Tipo do job: '' = pergunta da pessoa, digest = resumo automatico, article = artigo do chamado
        if (!$DB->fieldExists(self::JOBS, 'kind', false)) {
            $DB->doQuery("ALTER TABLE `" . self::JOBS . "` ADD `kind` varchar(16) NOT NULL DEFAULT ''");
        }
    }
}
