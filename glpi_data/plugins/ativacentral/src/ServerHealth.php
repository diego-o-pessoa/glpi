<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use CronTask;
use Toolbox;

/**
 * Alerta do servidor por e-mail: CPU, memoria e disco.
 *
 * Acao automatica do GLPI (a cada 10 min). Le /proc do conteiner, que mostra
 * os numeros da maquina, e o disco onde esta o GLPI (/opt/glpi). Manda um
 * e-mail ao passar do limite, um lembrete a cada 6 h enquanto continuar e um
 * aviso quando voltar ao normal. CPU so alerta se ficar alta em 2 medicoes
 * seguidas (pico rapido nao conta).
 */
final class ServerHealth
{
    private const STATE_KEY = 'health_state';
    private const CRON_KEY = 'health_cron';
    private const REMIND_SECONDS = 6 * 3600;

    public const LABELS = ['cpu' => 'Processador (CPU)', 'mem' => 'Memória', 'disk' => 'Disco'];

    /** Registra a acao automatica uma unica vez. */
    public static function ensureCron(): void
    {
        $config = Config::getConfigurationValues(Settings::CONTEXT, [self::CRON_KEY]);
        if (!empty($config[self::CRON_KEY])) {
            return;
        }
        try {
            CronTask::register(self::class, 'ServerHealth', 10 * MINUTE_TIMESTAMP, [
                'state'   => CronTask::STATE_WAITING,
                'comment' => 'Ativa Central - alerta por e-mail de CPU, memória e disco do servidor',
            ]);
            Config::setConfigurationValues(Settings::CONTEXT, [self::CRON_KEY => '1']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao registrar o alerta do servidor: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'ServerHealth'
            ? ['description' => 'Ativa Central: alerta por e-mail quando CPU, memória ou disco do servidor passam do limite']
            : [];
    }

    /** 1 = enviou e-mail, 0 = nada a avisar. */
    public static function cronServerHealth(CronTask $task): int
    {
        $settings = Settings::all();
        $emails = self::emails((string) $settings['alert_emails']);
        $now = self::measure();
        $limits = ['cpu' => (int) $settings['alert_cpu'], 'mem' => (int) $settings['alert_mem'], 'disk' => (int) $settings['alert_disk']];
        $state = json_decode((string) (Config::getConfigurationValues(Settings::CONTEXT, [self::STATE_KEY])[self::STATE_KEY] ?? ''), true);
        $state = is_array($state) ? $state : [];
        $time = time();
        if ($emails === []) {
            // Sem destinatario: so guarda a ultima medicao (nao "gasta" o alerta).
            $state['last'] = $now + ['at' => $time];
            Config::setConfigurationValues(Settings::CONTEXT, [self::STATE_KEY => json_encode($state)]);
            return 0;
        }
        $sent = 0;
        $alerts = [];
        $recovered = [];

        foreach ($limits as $key => $limit) {
            $value = $now[$key];
            $s = $state[$key] ?? ['over' => 0, 'alerting' => false, 'last_sent' => 0];
            if ($value === null) {
                continue;
            }
            $over = $value >= $limit;
            $s['over'] = $over ? (int) $s['over'] + 1 : 0;
            // CPU: 2 medicoes seguidas; memoria e disco: na hora.
            $confirmed = $over && $s['over'] >= ($key === 'cpu' ? 2 : 1);
            if ($confirmed && (!$s['alerting'] || $time - (int) $s['last_sent'] >= self::REMIND_SECONDS)) {
                $alerts[$key] = ['value' => $value, 'limit' => $limit, 'reminder' => (bool) $s['alerting']];
                $s['alerting'] = true;
                $s['last_sent'] = $time;
            } elseif (!$over && $s['alerting']) {
                $recovered[$key] = ['value' => $value, 'limit' => $limit];
                $s['alerting'] = false;
            }
            $state[$key] = $s;
        }
        $state['last'] = $now + ['at' => $time];
        Config::setConfigurationValues(Settings::CONTEXT, [self::STATE_KEY => json_encode($state)]);

        if ($emails !== [] && ($alerts !== [] || $recovered !== [])) {
            self::send($emails, $now, $alerts, $recovered);
            $sent = 1;
            $task->log(($alerts ? 'Alerta: ' . implode(', ', array_keys($alerts)) . '. ' : '') . ($recovered ? 'Normalizado: ' . implode(', ', array_keys($recovered)) . '.' : ''));
        }
        return $sent;
    }

    /** Valores atuais em % (null = nao deu para medir). */
    public static function measure(): array
    {
        $cpu = null;
        $load = @file_get_contents('/proc/loadavg');
        $cores = (int) preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo'));
        if ($load !== false && $cores > 0) {
            $parts = explode(' ', trim($load));
            $cpu = (int) round(100 * (float) ($parts[1] ?? 0) / $cores); // media de 5 min
        }
        $mem = null;
        $info = (string) @file_get_contents('/proc/meminfo');
        if (preg_match('/^MemTotal:\s+(\d+)/m', $info, $t) && preg_match('/^MemAvailable:\s+(\d+)/m', $info, $a) && (int) $t[1] > 0) {
            $mem = (int) round(100 * (1 - (int) $a[1] / (int) $t[1]));
        }
        $disk = null;
        $total = @disk_total_space(GLPI_ROOT);
        $free = @disk_free_space(GLPI_ROOT);
        if ($total && $free !== false) {
            $disk = (int) round(100 * (1 - $free / $total));
        }
        return ['cpu' => $cpu, 'mem' => $mem, 'disk' => $disk, 'cores' => $cores,
            'mem_total' => isset($t[1]) ? (int) round((int) $t[1] / 1048576 * 10) / 10 : null,
            'disk_free' => $free !== false && $free !== null ? (int) round($free / 1073741824) : null];
    }

    /** Situacao atual para as telas (sino e configuracao). */
    public static function status(): array
    {
        $settings = Settings::all();
        $state = json_decode((string) (Config::getConfigurationValues(Settings::CONTEXT, [self::STATE_KEY])[self::STATE_KEY] ?? ''), true);
        $state = is_array($state) ? $state : [];
        $alerting = [];
        foreach (array_keys(self::LABELS) as $key) {
            if (!empty($state[$key]['alerting'])) {
                $alerting[] = $key;
            }
        }
        return ['now' => self::measure(), 'alerting' => $alerting, 'limits' => ['cpu' => (int) $settings['alert_cpu'], 'mem' => (int) $settings['alert_mem'], 'disk' => (int) $settings['alert_disk']]];
    }

    /** Envio de teste a partir da configuracao. */
    public static function sendTest(): int
    {
        $emails = self::emails((string) Settings::all()['alert_emails']);
        if ($emails === []) {
            return 0;
        }
        self::send($emails, self::measure(), [], [], true);
        return count($emails);
    }

    /** @return list<string> */
    public static function emails(string $value): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $value) ?: [] as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[] = strtolower($email);
            }
        }
        return array_values(array_unique($out));
    }

    private static function send(array $emails, array $now, array $alerts, array $recovered, bool $test = false): void
    {
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = [];
        foreach (self::LABELS as $key => $label) {
            $value = $now[$key];
            $tag = isset($alerts[$key]) ? ' <b style="color:#b91c1c">acima do limite</b>' : (isset($recovered[$key]) ? ' <b style="color:#047857">normalizado</b>' : '');
            $rows[$label] = ($value === null ? '—' : $value . '%') . $tag;
        }
        if ($now['mem_total']) {
            $rows['Memória total'] = $e($now['mem_total']) . ' GB';
        }
        if ($now['disk_free'] !== null) {
            $rows['Disco livre'] = $e($now['disk_free']) . ' GB';
        }
        $names = array_map(static fn (string $k): string => self::LABELS[$k], array_keys($alerts));
        if ($test) {
            $subject = 'Teste: alerta do servidor do GLPI';
            $title = 'Teste do alerta do servidor';
            $intro = 'Este é um e-mail de teste. Assim ficam os avisos quando CPU, memória ou disco passarem do limite.';
        } elseif ($alerts !== []) {
            $reminder = array_filter(array_column($alerts, 'reminder')) !== [] && count(array_filter(array_column($alerts, 'reminder'))) === count($alerts);
            $subject = ($reminder ? 'Continua: ' : 'Alerta: ') . implode(', ', $names) . ' do servidor do GLPI acima do limite';
            $title = $reminder ? 'O servidor continua acima do limite' : 'Servidor do GLPI acima do limite';
            $parts = [];
            foreach ($alerts as $key => $a) {
                $parts[] = self::LABELS[$key] . ' em <b>' . $a['value'] . '%</b> (limite ' . $a['limit'] . '%)';
            }
            $intro = implode('<br>', $parts) . '<br><br>Se continuar, o GLPI pode ficar lento ou travar. Confira no servidor (<code>htop</code>, <code>docker stats</code>, <code>df -h</code>).';
        } else {
            $subject = 'Normalizado: ' . implode(', ', array_map(static fn (string $k): string => self::LABELS[$k], array_keys($recovered))) . ' do servidor do GLPI';
            $title = 'Servidor do GLPI voltou ao normal';
            $intro = 'Os valores abaixo voltaram para dentro do limite.';
        }
        $html = Mail::layoutPublic($title, 'Servidor do GLPI · ' . date('d/m/Y H:i'), '<p>' . $intro . '</p>' . Mail::tablePublic($rows), 'Abrir o GLPI', $e(rtrim((string) ($GLOBALS['CFG_GLPI']['url_base'] ?? ''), '/')), 'Aviso automático da Central Ativa T.I. Destinatários e limites em Configurar > Plugins > Ativa Central.');
        $text = strip_tags(str_replace('<br>', "\n", $intro)) . "\n\n" . implode("\n", array_map(static fn ($k, $v) => $k . ': ' . strip_tags($v), array_keys($rows), $rows));
        foreach ($emails as $email) {
            Mail::queueSystemMail($email, $subject, $html, $text, 'ativa_server_health');
        }
    }
}
