<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Mede o tempo das requisicoes: as que passam de LIMIT segundos vao para
 * files/_log/ativacentral-slow.log com a pagina, a pessoa e as marcas do
 * caminho (ex.: gravar a resposta, ganchos), para achar o que demora.
 */
final class Perf
{
    private const LIMIT = 1.5;

    /** @var array<int, array{0: string, 1: float}> */
    private static array $marks = [];

    private static bool $on = false;

    public static function register(): void
    {
        if (self::$on || PHP_SAPI === 'cli') {
            return;
        }
        self::$on = true;
        register_shutdown_function([self::class, 'flush']);
    }

    public static function mark(string $label): void
    {
        if (self::$on && count(self::$marks) < 40) {
            self::$marks[] = [$label, microtime(true)];
        }
    }

    public static function flush(): void
    {
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $total = microtime(true) - $start;
        if ($total < self::LIMIT || !defined('GLPI_LOG_DIR')) {
            return;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        // Sem valores da consulta (podem ter dados); so os nomes e a acao
        $path = strtok($uri, '?') ?: $uri;
        $keys = [];
        foreach ($_GET as $k => $v) {
            $keys[] = in_array($k, ['a', 'action', 's', 'tab', 'id'], true) && is_scalar($v) ? $k . '=' . mb_substr((string) $v, 0, 20) : (string) $k;
        }
        $post = '';
        foreach (['ticket_action', 'task_action', 'approval_action', 'tab_action'] as $k) {
            if (isset($_POST[$k]) && is_scalar($_POST[$k])) {
                $post .= ' ' . $k . '=' . mb_substr((string) $_POST[$k], 0, 30);
            }
        }
        $marks = [];
        foreach (self::$marks as [$label, $t]) {
            $marks[] = $label . '@' . (int) round(($t - $start) * 1000);
        }
        $line = sprintf(
            "%s %5dms %s %s%s%s user=%d mem=%dMB%s\n",
            date('Y-m-d H:i:s'),
            (int) round($total * 1000),
            (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            $path,
            $keys !== [] ? '?' . implode('&', $keys) : '',
            $post,
            (int) ($_SESSION['glpiID'] ?? 0),
            (int) round(memory_get_peak_usage(true) / 1048576),
            $marks !== [] ? ' | ' . implode(' ', $marks) : ''
        );
        @file_put_contents(GLPI_LOG_DIR . '/ativacentral-slow.log', $line, FILE_APPEND | LOCK_EX);
    }
}
