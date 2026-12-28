<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;

/**
 * Computadores com o programa Ativa Atendimento (aba Ativa Atendimento do Ativa
 * Updater): cada programa manda o cabecalho X-Ativa-Desk (computador|usuario do
 * Windows|versao) em toda chamada da API; o botao "Verificar agora" marca
 * check_request e o programa, na proxima consulta de avisos (a cada ~12 s),
 * recebe update_now e procura a versao publicada na hora.
 */
final class DeskClients
{
    public const TABLE = 'glpi_plugin_ativacentral_deskclients';

    public static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `machine` varchar(100) NOT NULL DEFAULT '',
                    `winuser` varchar(100) NOT NULL DEFAULT '',
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `version` varchar(20) NOT NULL DEFAULT '',
                    `ip` varchar(64) NOT NULL DEFAULT '',
                    `last_seen` timestamp NULL DEFAULT NULL,
                    `check_request` timestamp NULL DEFAULT NULL,
                    `check_taken` timestamp NULL DEFAULT NULL,
                    `state` varchar(30) NOT NULL DEFAULT '',
                    `state_note` varchar(255) NOT NULL DEFAULT '',
                    `state_at` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `machine_user` (`machine`, `winuser`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            }
            $ok = true;
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'DeskClients: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }

    /** [computador, usuario do Windows, versao] do cabecalho do programa (vazio se nao veio). */
    public static function header(): array
    {
        $raw = (string) ($_SERVER['HTTP_X_ATIVA_DESK'] ?? '');
        $p = array_map(static fn ($v) => mb_substr(trim(strip_tags(rawurldecode((string) $v))), 0, 100), explode('|', $raw));
        if (($p[0] ?? '') === '') {
            return [];
        }
        return [$p[0], $p[1] ?? '', preg_match('/^\d+(\.\d+){1,3}$/', $p[2] ?? '') ? $p[2] : ''];
    }

    /** O programa que chamou ja esta nesta versao? (sem cabecalho = versao antiga) */
    public static function atLeast(string $version): bool
    {
        return version_compare(self::header()[2] ?? '', $version, '>=');
    }

    /** Registra que o programa esta aberto (no maximo 1x por minuto por sessao). */
    public static function touch(): void
    {
        global $DB;
        $h = self::header();
        if ($h === [] || !self::ensureTable()) {
            return;
        }
        $key = 'ativacentral_deskclient_' . md5(implode('|', $h));
        if (($_SESSION[$key] ?? 0) > time() - 60) {
            return;
        }
        $_SESSION[$key] = time();
        [$machine, $winuser, $version] = $h;
        $fields = ['users_id' => (int) Session::getLoginUserID(), 'version' => $version, 'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64), 'last_seen' => date('Y-m-d H:i:s')];
        $row = $DB->request(['SELECT' => ['id', 'version', 'state'], 'FROM' => self::TABLE, 'WHERE' => ['machine' => $machine, 'winuser' => $winuser], 'LIMIT' => 1])->current();
        if ($row) {
            // Abriu com versao nova: a atualizacao terminou
            if ($row['state'] === 'installing' && $row['version'] !== $version) {
                $fields += ['state' => 'updated', 'state_note' => 'Atualizado de ' . $row['version'] . ' para ' . $version, 'state_at' => date('Y-m-d H:i:s')];
            }
            $DB->update(self::TABLE, $fields, ['id' => (int) $row['id']]);
        } else {
            $DB->insert(self::TABLE, $fields + ['machine' => $machine, 'winuser' => $winuser]);
        }
    }

    /** O programa avisa o que fez com a verificacao (uptodate, installing, failed). */
    public static function report(string $state, string $note): void
    {
        global $DB;
        $h = self::header();
        if ($h === [] || !self::ensureTable() || !in_array($state, ['uptodate', 'installing', 'failed'], true)) {
            return;
        }
        $DB->update(self::TABLE, ['state' => $state, 'state_note' => mb_substr($note, 0, 255), 'state_at' => date('Y-m-d H:i:s')], ['machine' => $h[0], 'winuser' => $h[1]]);
    }

    /** Pedido "Verificar agora" deste computador: devolve true uma vez e marca como recebido. */
    public static function takeRequest(): bool
    {
        global $DB;
        $h = self::header();
        if ($h === [] || !self::ensureTable()) {
            return false;
        }
        $row = $DB->request(['SELECT' => ['id', 'check_request', 'check_taken'], 'FROM' => self::TABLE, 'WHERE' => ['machine' => $h[0], 'winuser' => $h[1]], 'LIMIT' => 1])->current();
        if (!$row || empty($row['check_request']) || (!empty($row['check_taken']) && $row['check_taken'] >= $row['check_request'])) {
            return false;
        }
        $DB->update(self::TABLE, ['check_taken' => date('Y-m-d H:i:s'), 'state' => 'checking', 'state_at' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
        return true;
    }

    /** Marca "Verificar agora" (um computador ou todos com id 0). */
    public static function request(int $id): int
    {
        global $DB;
        if (!self::ensureTable()) {
            return 0;
        }
        $DB->update(self::TABLE, ['check_request' => date('Y-m-d H:i:s'), 'state' => 'requested', 'state_note' => '', 'state_at' => date('Y-m-d H:i:s')], $id > 0 ? ['id' => $id] : ['id' => ['>', 0]]);
        return (int) $DB->affectedRows();
    }

    public static function remove(int $id): void
    {
        global $DB;
        if (self::ensureTable()) {
            $DB->delete(self::TABLE, ['id' => $id]);
        }
    }

    /** Lista para a tela, mais recentes primeiro. */
    public static function all(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => 'last_seen DESC']) as $r) {
            $r['user'] = (int) $r['users_id'] > 0 ? TaskApproval::userName((int) $r['users_id']) : '';
            $r['online'] = !empty($r['last_seen']) && strtotime((string) $r['last_seen']) > time() - 180;
            $out[] = $r;
        }
        return $out;
    }
}
