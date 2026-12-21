<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Ferramentas extras que a Janet baixa e instala sozinha quando precisa.
 * So as da lista abaixo (endereco fixo, nada vindo da conversa), sempre na
 * pasta dela (files/_plugins/janetia/tools/bin), como o usuario do Apache,
 * sem mexer no sistema do container. A instalacao roda em segundo plano.
 */
final class Kits
{
    /** Nome => [para que serve, enderecos por arquitetura, programas, tamanho]. */
    public const CATALOG = [
        'ffmpeg' => [
            'Tirar quadros de vídeos anexados para analisar',
            [
                'x86_64'  => 'https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz',
                'aarch64' => 'https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-arm64-static.tar.xz',
            ],
            ['ffmpeg', 'ffprobe'],
            '≈ 40 MB',
        ],
    ];

    public static function dir(): string
    {
        return Cli::dir() . '/tools';
    }

    /** Programa pronto para usar: o da pasta da Janet ou o do sistema ('' = nao tem). */
    public static function bin(string $program): string
    {
        $mine = self::dir() . '/bin/' . $program;
        if (is_file($mine) && is_executable($mine)) {
            return $mine;
        }
        foreach (['/usr/bin/', '/usr/local/bin/', '/bin/'] as $d) {
            if (is_executable($d . $program)) {
                return $d . $program;
            }
        }
        return '';
    }

    public static function installed(string $name): bool
    {
        foreach (self::CATALOG[$name][2] ?? [] as $program) {
            if (self::bin($program) === '') {
                return false;
            }
        }
        return isset(self::CATALOG[$name]);
    }

    public static function installing(string $name): bool
    {
        $pid = (int) @file_get_contents(self::dir() . '/' . $name . '.pid');
        return $pid > 0 && is_dir('/proc/' . $pid);
    }

    /** Ultimo resultado da instalacao (log). */
    public static function log(string $name): string
    {
        $log = (string) @file_get_contents(self::dir() . '/' . $name . '.log');
        return mb_substr($log, -1500);
    }

    /**
     * Baixa e instala em segundo plano (so da lista).
     *
     * @return string situacao para mostrar/dizer
     */
    public static function install(string $name): string
    {
        $kit = self::CATALOG[$name] ?? null;
        if ($kit === null) {
            throw new \InvalidArgumentException('Ferramenta fora da lista permitida. Disponíveis: ' . implode(', ', array_keys(self::CATALOG)) . '.');
        }
        if (self::installed($name)) {
            return 'já instalada';
        }
        if (self::installing($name)) {
            return 'instalando';
        }
        $arch = php_uname('m');
        $url = $kit[1][$arch] ?? '';
        if ($url === '') {
            throw new \RuntimeException('Não há versão de ' . $name . ' para este servidor (' . $arch . ').');
        }
        $dir = self::dir();
        if (!is_dir($dir . '/bin') && !@mkdir($dir . '/bin', 0750, true) && !is_dir($dir . '/bin')) {
            throw new \RuntimeException('Não consegui criar a pasta ' . $dir . '.');
        }
        $work = $dir . '/tmp-' . $name;
        $copy = '';
        foreach ($kit[2] as $program) {
            $copy .= 'f=$(find "$W/x" -type f -name ' . escapeshellarg($program) . ' | head -n 1); [ -n "$f" ] || { echo "nao achei ' . $program . ' no pacote"; exit 3; }; '
                . 'cp "$f" "$B/' . $program . '"; chmod 0750 "$B/' . $program . '"; ';
        }
        $script = 'set -u; W=' . escapeshellarg($work) . '; B=' . escapeshellarg($dir . '/bin') . '; rm -rf "$W"; mkdir -p "$W/x"; cd "$W"; '
            . 'echo "Baixando ' . $name . '…"; '
            . '(curl -fsSL --max-time 600 ' . escapeshellarg($url) . ' -o pkg || wget -q -T 600 -O pkg ' . escapeshellarg($url) . ') || { echo "falha ao baixar"; exit 2; }; '
            . 'echo "Extraindo…"; (tar -xJf pkg -C x 2>/dev/null || python3 -c "import tarfile; tarfile.open(\'pkg\').extractall(\'x\')") || { echo "falha ao extrair"; exit 4; }; '
            . $copy
            . 'cd "$B"; rm -rf "$W"; "$B/' . $kit[2][0] . '" -version 2>&1 | head -n 1; echo "Pronto."';
        $log = $dir . '/' . $name . '.log';
        $shell = 'nohup bash -c ' . escapeshellarg($script . '; echo "__FIM__ $?"') . ' > ' . escapeshellarg($log) . ' 2>&1 < /dev/null & echo $!';
        $proc = @proc_open($shell, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, Cli::env());
        if (!is_resource($proc)) {
            throw new \RuntimeException('Não consegui iniciar a instalação.');
        }
        $pid = (int) trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        file_put_contents($dir . '/' . $name . '.pid', (string) $pid);
        \Toolbox::logInFile('janetia', 'Instalando ferramenta ' . $name . ' de ' . $url . "\n");
        return 'instalando';
    }

    /** @return list<array<string, mixed>> */
    public static function status(): array
    {
        $out = [];
        foreach (self::CATALOG as $name => [$what, , $programs, $size]) {
            $out[] = [
                'nome' => $name, 'para_que' => $what, 'tamanho' => $size,
                'situacao' => self::installed($name) ? 'instalada' : (self::installing($name) ? 'instalando' : 'não instalada'),
                'onde' => self::bin($programs[0]),
                'log' => self::installed($name) ? '' : self::log($name),
            ];
        }
        return $out;
    }

    /** Ferramentas MCP: ver e instalar. @return array<string, array{0:string, 1:array<string, mixed>, 2:callable}> */
    public static function tools(): array
    {
        $names = array_keys(self::CATALOG);
        return [
            'ferramentas' => [
                'Lista as ferramentas extras que você pode instalar sozinha (e se já estão instaladas).',
                ['type' => 'object', 'properties' => new \stdClass()],
                static fn () => ['ferramentas' => self::status()],
            ],
            'ferramenta_instalar' => [
                'Baixa e instala uma ferramenta extra da lista permitida, quando você precisar dela (ex.: ffmpeg para analisar vídeos). A instalação roda em segundo plano (1 a 2 minutos). Avise a pessoa que está baixando e instalando a ferramenta e peça para tentar de novo em seguida.',
                ['type' => 'object', 'properties' => ['nome' => ['type' => 'string', 'enum' => $names], 'motivo' => ['type' => 'string', 'description' => 'Para que você precisa dela.']], 'required' => ['nome']],
                static fn (array $a) => ['ferramenta' => (string) ($a['nome'] ?? ''), 'situacao' => self::install((string) ($a['nome'] ?? ''))],
            ],
        ];
    }
}
