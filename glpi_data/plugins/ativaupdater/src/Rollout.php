<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativaupdater;

use Symfony\Component\HttpFoundation\Request;

/**
 * Liberacao gradual de uma versao publicada.
 *
 * Versao nova entra "em teste" (rollout_all = 0): so o computador em que o T.I.
 * clicar em Verificar/Reinstalar (pilot_release_id) recebe a versao nova no
 * /latest; os outros continuam recebendo a ultima versao liberada para todos.
 * "Verificar agora" (todos) libera a versao para todos (rollout_all = 1).
 */
final class Rollout
{
    public const RELEASES = 'glpi_plugin_ativaupdater_releases';
    public const CLIENTS = 'glpi_plugin_ativaupdater_clients';
    /** Janela em que um "checking" do computador identifica quem pede o /latest sem cabecalho. */
    private const CHECK_WINDOW_SECONDS = 180;

    private static bool $ready = false;

    /** Colunas criadas na hora (versoes publicadas antes ficam liberadas para todos). */
    public static function ensure(): void
    {
        global $DB;
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        if ($DB->tableExists(self::RELEASES) && !$DB->fieldExists(self::RELEASES, 'rollout_all')) {
            $DB->doQuery('ALTER TABLE `' . self::RELEASES . '` ADD `rollout_all` TINYINT NOT NULL DEFAULT 1');
        }
        if ($DB->tableExists(self::CLIENTS) && !$DB->fieldExists(self::CLIENTS, 'pilot_release_id')) {
            $DB->doQuery('ALTER TABLE `' . self::CLIENTS . '` ADD `pilot_release_id` INT UNSIGNED NOT NULL DEFAULT 0');
        }
    }

    public static function isLimited(?array $release): bool
    {
        return $release !== null && (int) ($release['rollout_all'] ?? 1) === 0;
    }

    public static function active(): ?array
    {
        global $DB;
        self::ensure();
        $row = $DB->request(['FROM' => self::RELEASES, 'WHERE' => ['active' => 1], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    /** Ultima versao liberada para todos (a que os computadores fora do teste recebem). */
    public static function approved(): ?array
    {
        global $DB;
        self::ensure();
        $row = $DB->request([
            'FROM'  => self::RELEASES,
            'WHERE' => ['rollout_all' => 1],
            'ORDER' => ['id DESC'],
            'LIMIT' => 1,
        ])->current();
        return is_array($row) ? $row : null;
    }

    /**
     * Versao que este computador deve receber, e se e a de teste.
     *
     * @return array{0: ?array, 1: bool} [release, fallback]
     */
    public static function releaseFor(Request $request): array
    {
        $active = self::active();
        if (!self::isLimited($active)) {
            return [$active, false];
        }
        $client = self::clientFor($request);
        if ($client !== null && (int) ($client['pilot_release_id'] ?? 0) === (int) $active['id']) {
            return [$active, false];
        }
        $approved = self::approved();
        // Nunca houve versao liberada para todos: segue a ativa (primeira publicacao).
        return $approved === null ? [$active, false] : [$approved, true];
    }

    /**
     * Computador que fez a consulta: pelo cabecalho X-Ativa-Machine (servico 1.7.27+)
     * ou, nos servicos antigos, pelo IP de quem acabou de informar "checking"
     * (so se for um unico computador; com varios no mesmo IP, nenhum).
     */
    public static function clientFor(Request $request): ?array
    {
        global $DB;
        self::ensure();
        if (!$DB->tableExists(self::CLIENTS)) {
            return null;
        }
        $guid = strtolower(trim((string) $request->headers->get('X-Ativa-Machine', '')));
        if ($guid !== '' && preg_match('/^[a-f0-9-]{32,64}$/', $guid)) {
            $row = $DB->request(['FROM' => self::CLIENTS, 'WHERE' => ['machine_guid' => $guid], 'LIMIT' => 1])->current();
            return is_array($row) ? $row : null;
        }
        $ip = (string) ((class_exists(\GlpiPlugin\Ativawallpaper\ClientIp::class)
            ? \GlpiPlugin\Ativawallpaper\ClientIp::of($request) : $request->getClientIp()) ?? '');
        if ($ip === '') {
            return null;
        }
        $since = date('Y-m-d H:i:s', strtotime(ServerClock::now()) - self::CHECK_WINDOW_SECONDS);
        $rows = iterator_to_array($DB->request([
            'FROM'  => self::CLIENTS,
            'WHERE' => ['last_ip' => $ip, 'status' => 'checking', ['last_check' => ['>=', $since]]],
            'LIMIT' => 2,
        ]), false);
        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Verificar/Reinstalar num computador: ele passa a receber a versao em teste. */
    public static function allowPilot(int $clientId): void
    {
        global $DB;
        $active = self::active();
        if ($clientId > 0 && self::isLimited($active)) {
            $DB->update(self::CLIENTS, ['pilot_release_id' => (int) $active['id']], ['id' => $clientId]);
        }
    }

    /** Verificar agora (todos): a versao ativa vale para todos. */
    public static function releaseAll(): bool
    {
        global $DB;
        $active = self::active();
        if (!self::isLimited($active)) {
            return false;
        }
        $DB->update(self::RELEASES, ['rollout_all' => 1], ['id' => (int) $active['id']]);
        return true;
    }
}
