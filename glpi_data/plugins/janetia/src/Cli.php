<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * CLI do Claude (Claude Code) instalada dentro do container do GLPI, como o
 * usuario do servidor web, com HOME em files/_plugins/janetia/home: nada sai
 * da pasta persistente, nao precisa reiniciar nem reinstalar o container.
 */
final class Cli
{
    public const INSTALL_URL = 'https://claude.ai/install.sh';

    /** Pasta do plugin em files/_plugins (fora do Git e do site). */
    public static function dir(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/janetia';
    }

    /** HOME da CLI: binario em .local, credenciais e sessoes em .claude. */
    public static function home(): string
    {
        return self::dir() . '/home';
    }

    /** Atalho criado pelo instalador (aponta para a versao em .local/share/claude/versions). */
    public static function link(): string
    {
        return self::home() . '/.local/bin/claude';
    }

    /**
     * Programa da CLI: o atalho do instalador; se o PHP nao enxergar o atalho,
     * a versao mais nova na pasta de versoes.
     */
    public static function bin(): string
    {
        static $bin = null;
        if ($bin !== null) {
            return $bin;
        }
        self::fixPermissions();
        $link = self::link();
        if (@is_file($link)) {
            return $bin = $link;
        }
        $versions = @glob(self::home() . '/.local/share/claude/versions/*') ?: [];
        $versions = array_values(array_filter($versions, static fn ($f) => @is_file($f)));
        usort($versions, static fn ($a, $b) => version_compare(basename($a), basename($b)));
        return $bin = $versions !== [] ? (string) end($versions) : $link;
    }

    public static function logFile(): string
    {
        return self::dir() . '/install.log';
    }

    private static function pidFile(): string
    {
        return self::dir() . '/install.pid';
    }

    /**
     * O instalador roda com a umask do Apache (027) e o programa pode ficar sem
     * permissao de execucao (-rw-r-----): o dono e o proprio usuario do PHP, entao
     * da para corrigir aqui.
     */
    private static function fixPermissions(): void
    {
        foreach (@glob(self::home() . '/.local/share/claude/versions/*') ?: [] as $f) {
            if (@is_file($f) && !@is_executable($f)) {
                @chmod($f, 0750);
                clearstatcache(true, $f);
            }
        }
    }

    public static function installed(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $bin = self::bin();
        if (@is_file($bin) && @is_executable($bin)) {
            return $ok = true;
        }
        // O PHP do servidor web pode nao enxergar o arquivo (open_basedir, permissao
        // do atalho): confere pelo sistema, como o terminal faria
        return $ok = self::shellTest($bin) || self::shellTest(self::link());
    }

    private static function shellTest(string $file): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $proc = @proc_open(['test', '-x', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($proc) === 0;
    }

    /**
     * O que o PHP enxerga da instalacao (aparece na tela quando a CLI nao e achada).
     *
     * @return array<string, string>
     */
    public static function diagnosis(): array
    {
        $link = self::link();
        $versions = @glob(self::home() . '/.local/share/claude/versions/*') ?: [];
        $shell = '';
        if (function_exists('proc_open')) {
            $proc = @proc_open('ls -la ' . escapeshellarg(dirname($link)) . ' ' . escapeshellarg(self::home() . '/.local/share/claude/versions') . ' 2>&1', [1 => ['pipe', 'w']], $pipes);
            if (is_resource($proc)) {
                $shell = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                proc_close($proc);
            }
        }
        $yes = static fn (bool $b) => $b ? 'sim' : 'não';
        return [
            'Usuário do PHP' => self::systemUser(),
            'Pasta da CLI existe' => $yes(@is_dir(self::home())),
            'Atalho' => $link,
            'Atalho existe (link)' => $yes(@is_link($link)),
            'Destino do atalho' => (string) @readlink($link),
            'PHP enxerga o arquivo' => $yes(@is_file($link)),
            'PHP pode executar' => $yes(@is_executable($link)),
            'Versões na pasta (PHP)' => implode(', ', array_map('basename', $versions)) ?: 'nenhuma',
            'Programa usado' => self::bin(),
            'open_basedir' => (string) ini_get('open_basedir') ?: '(sem restrição)',
            'Sistema (ls)' => $shell,
        ];
    }

    /** Usuario do sistema que roda o PHP (dono da instalacao). */
    public static function systemUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid(posix_geteuid());
            if (is_array($pw) && ($pw['name'] ?? '') !== '') {
                return (string) $pw['name'];
            }
        }
        return 'www-data';
    }

    /** Instalacao rodando agora (processo vivo e sem a linha final no log). */
    public static function installing(): bool
    {
        $pid = (int) @file_get_contents(self::pidFile());
        if ($pid <= 0 || !is_dir('/proc/' . $pid)) {
            return false;
        }
        return !str_contains(self::logTail(4000), '__FIM__');
    }

    /** Fim do log da instalacao, sem cores do terminal. */
    public static function logTail(int $bytes = 6000): string
    {
        $file = self::logFile();
        if (!is_file($file)) {
            return '';
        }
        $size = (int) filesize($file);
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return '';
        }
        if ($size > $bytes) {
            fseek($fh, $size - $bytes);
        }
        $text = (string) stream_get_contents($fh);
        fclose($fh);
        $text = (string) preg_replace('/\x1B\[[0-9;?]*[A-Za-z]/', '', $text);
        return str_replace("\r", "\n", $text);
    }

    /** Resultado da ultima instalacao: null = nenhuma/rodando, 0 = ok, outro = erro. */
    public static function lastExit(): ?int
    {
        if (preg_match('/__FIM__ (\d+)/', self::logTail(4000), $m)) {
            return (int) $m[1];
        }
        return null;
    }

    /**
     * Instala ou atualiza a CLI em segundo plano pelo instalador oficial
     * (claude.ai/install.sh), com HOME na pasta do plugin. O andamento vai
     * para install.log e a tela acompanha sem recarregar.
     */
    public static function startInstall(): void
    {
        if (self::installing()) {
            return;
        }
        if (!is_dir(self::home()) && !@mkdir(self::home(), 0700, true) && !is_dir(self::home())) {
            throw new \RuntimeException('Não consegui criar a pasta ' . self::home() . '.');
        }
        $inner = 'set -e; cd "$HOME"; echo "Baixando o instalador de ' . self::INSTALL_URL . '..."; '
            . 'curl -fsSL ' . escapeshellarg(self::INSTALL_URL) . ' -o "$JN_DIR/install.sh"; '
            . 'umask 022; bash "$JN_DIR/install.sh"; rm -f "$JN_DIR/install.sh"; '
            . 'chmod u+x "$HOME"/.local/share/claude/versions/* 2>/dev/null || true; '
            . 'echo; echo "Versao instalada:"; "$HOME/.local/bin/claude" --version';
        $script = '(' . $inner . '); echo "__FIM__ $?"';
        $cmd = 'nohup bash -c ' . escapeshellarg($script) . ' > ' . escapeshellarg(self::logFile())
            . ' 2>&1 < /dev/null & echo $!';
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::home(), self::env(false) + ['JN_DIR' => self::dir()]);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Não consegui iniciar a instalação (proc_open).');
        }
        $pid = (int) trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if ($pid <= 0) {
            throw new \RuntimeException('Não consegui iniciar a instalação.');
        }
        file_put_contents(self::pidFile(), (string) $pid);
    }

    /**
     * Variaveis de ambiente da CLI. Com $auth, entra o token ou a chave da
     * conta conectada (so aqui, nunca em arquivo).
     *
     * @return array<string, string>
     */
    public static function env(bool $auth = true): array
    {
        $env = [
            'HOME'  => self::home(),
            'PATH'  => self::home() . '/.local/bin:' . (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
            'LANG'  => 'C.UTF-8',
            'TERM'  => 'dumb',
            // Atualizar so pelo botao da tela
            'DISABLE_AUTOUPDATER' => '1',
            'CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1',
        ];
        foreach (['HTTPS_PROXY', 'HTTP_PROXY', 'NO_PROXY', 'https_proxy', 'http_proxy', 'no_proxy'] as $k) {
            $v = getenv($k);
            if (is_string($v) && $v !== '') {
                $env[$k] = $v;
            }
        }
        if ($auth) {
            $mode = JanetConfig::get('auth_mode');
            if ($mode === 'token' && ($t = JanetConfig::get('oauth_token')) !== '') {
                $env['CLAUDE_CODE_OAUTH_TOKEN'] = $t;
            } elseif ($mode === 'apikey' && ($k = JanetConfig::get('api_key')) !== '') {
                $env['ANTHROPIC_API_KEY'] = $k;
            }
        }
        return $env;
    }

    /**
     * Roda a CLI com os argumentos (sem shell) e espera ate $timeout segundos.
     *
     * @param list<string> $args
     * @return array{code:int, out:string, err:string, timeout:bool}
     */
    public static function run(array $args, int $timeout = 60, string $stdin = ''): array
    {
        if (!self::installed()) {
            return ['code' => 127, 'out' => '', 'err' => 'A CLI do Claude não está instalada.', 'timeout' => false];
        }
        $proc = @proc_open(array_merge([self::bin()], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::home(), self::env());
        if (!is_resource($proc)) {
            return ['code' => 126, 'out' => '', 'err' => 'Não consegui rodar a CLI (proc_open).', 'timeout' => false];
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $end = microtime(true) + $timeout;
        $timedOut = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $w = null;
            $e = null;
            $left = $end - microtime(true);
            if ($left <= 0) {
                $timedOut = true;
                break;
            }
            if (@stream_select($read, $w, $e, (int) $left, 200000) === false) {
                break;
            }
            foreach ($read as $r) {
                $chunk = (string) fread($r, 65536);
                if ($r === $pipes[1]) {
                    $out .= $chunk;
                } else {
                    $err .= $chunk;
                }
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }
        if ($timedOut) {
            proc_terminate($proc, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return ['code' => $timedOut ? 124 : $code, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
    }

    public static function version(): string
    {
        if (!self::installed()) {
            return '';
        }
        $r = self::run(['--version'], 20);
        return trim(strtok($r['out'], "\n") ?: '');
    }

    /**
     * Situacao da conta pelo "claude auth status" (JSON).
     *
     * @return array{ok:bool, data:array<string, mixed>, raw:string}
     */
    public static function authStatus(): array
    {
        $r = self::run(['auth', 'status'], 30);
        $raw = trim($r['out'] !== '' ? $r['out'] : $r['err']);
        $data = json_decode($r['out'], true);
        return ['ok' => $r['code'] === 0, 'data' => is_array($data) ? $data : [], 'raw' => $raw];
    }

    /**
     * Pergunta ao Claude sem ferramentas (so texto), com o modelo e o esforco
     * escolhidos. Base para a Janet usar depois.
     *
     * @return array{ok:bool, text:string, error:string, model:string, effort:string, seconds:float, cost:?float, raw:array<string, mixed>}
     */
    public static function ask(string $prompt, ?string $model = null, ?string $effort = null, int $timeout = 180): array
    {
        $model ??= JanetConfig::model();
        $effort ??= JanetConfig::effort();
        $args = ['-p', '--output-format', 'json', '--model', $model, '--tools', '', '--max-turns', '1', '--no-session-persistence'];
        if (!in_array($model, JanetConfig::NO_EFFORT, true)) {
            $args[] = '--effort';
            $args[] = $effort;
        }
        $start = microtime(true);
        // Pergunta pelo stdin: nao aparece na lista de processos
        $r = self::run($args, $timeout, $prompt);
        $secs = round(microtime(true) - $start, 1);
        $json = json_decode(trim($r['out']), true);
        $json = is_array($json) ? $json : [];
        $text = (string) ($json['result'] ?? '');
        $isError = (bool) ($json['is_error'] ?? ($r['code'] !== 0));
        $error = '';
        if ($r['timeout']) {
            $error = 'A CLI não respondeu em ' . $timeout . ' s.';
        } elseif ($isError || $r['code'] !== 0) {
            $error = trim($text !== '' ? $text : ($r['err'] !== '' ? $r['err'] : $r['out']));
            $error = $error !== '' ? $error : 'A CLI terminou com o código ' . $r['code'] . '.';
        }
        return [
            'ok'      => $error === '',
            'text'    => $error === '' ? $text : '',
            'error'   => mb_substr($error, 0, 2000),
            'model'   => $model,
            'effort'  => in_array($model, JanetConfig::NO_EFFORT, true) ? '' : $effort,
            'seconds' => $secs,
            'cost'    => isset($json['total_cost_usd']) ? (float) $json['total_cost_usd'] : null,
            'raw'     => $json,
        ];
    }

    /** Comando para rodar a CLI no terminal do servidor, dentro do container. */
    public static function terminalCommand(string $sub): string
    {
        return 'docker exec -it -u ' . self::systemUser() . ' -e HOME=' . escapeshellarg(self::home())
            . ' glpi_web ' . escapeshellarg(self::bin()) . ' ' . $sub;
    }
}
