<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Anexos das perguntas da Janet (fotos, videos, documentos e outros arquivos).
 * Ficam em files/_plugins/janetia/files/<mensagem>/ e vao para o Claude como
 * blocos da mensagem (--input-format stream-json): imagem e PDF direto;
 * video em quadros (ffmpeg, se houver); Word, planilhas e texto como texto
 * extraido; o resto so com nome, tipo e tamanho.
 */
final class Attachments
{
    public const MAX_FILES = 10;
    public const MAX_BYTES = 25 * 1024 * 1024;

    /** Tamanho maximo do texto extraido de um arquivo. */
    private const MAX_TEXT = 60000;

    /** Lado maior das imagens enviadas (menos tokens, sem perder leitura). */
    private const MAX_SIDE = 1800;

    private const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const TEXT_EXT = ['txt', 'log', 'csv', 'tsv', 'json', 'xml', 'md', 'sql', 'ini', 'conf', 'cfg', 'yml', 'yaml', 'html', 'htm',
        'css', 'js', 'ts', 'php', 'py', 'ps1', 'bat', 'cmd', 'sh', 'cs', 'java', 'prw', 'tlpp', 'ch', 'prx', 'reg', 'eml'];

    public static function dir(int $messageId): string
    {
        return Cli::dir() . '/files/' . $messageId;
    }

    /**
     * Grava os arquivos enviados ($_FILES['files']) da mensagem.
     *
     * @return list<array{n:string, f:string, s:int, t:string}>
     */
    public static function store(int $messageId, array $upload): array
    {
        $names = (array) ($upload['name'] ?? []);
        $out = [];
        foreach ($names as $i => $name) {
            $err = (int) ($upload['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new \RuntimeException('O arquivo "' . $name . '" passou do tamanho que o servidor aceita.');
            }
            if ($err !== UPLOAD_ERR_OK) {
                throw new \RuntimeException('Não consegui receber o arquivo "' . $name . '" (erro ' . $err . ').');
            }
            if (count($out) >= self::MAX_FILES) {
                throw new \RuntimeException('Mande no máximo ' . self::MAX_FILES . ' arquivos por pergunta.');
            }
            $tmp = (string) ($upload['tmp_name'][$i] ?? '');
            $size = (int) ($upload['size'][$i] ?? 0);
            if ($size > self::MAX_BYTES) {
                throw new \RuntimeException('O arquivo "' . $name . '" tem mais de 25 MB.');
            }
            if (!is_uploaded_file($tmp)) {
                continue;
            }
            $dir = self::dir($messageId);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \RuntimeException('Não consegui guardar os anexos.');
            }
            $clean = self::safeName((string) $name);
            $file = ($i + 1) . '-' . $clean;
            if (!move_uploaded_file($tmp, $dir . '/' . $file)) {
                throw new \RuntimeException('Não consegui guardar o arquivo "' . $name . '".');
            }
            $out[] = ['n' => $clean, 'f' => $file, 's' => $size, 't' => self::mime($dir . '/' . $file, $clean)];
        }
        return $out;
    }

    private static function safeName(string $name): string
    {
        $name = (string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', basename($name));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), ' .');
        return mb_substr($name !== '' ? $name : 'arquivo', 0, 120);
    }

    private static function mime(string $path, string $name): string
    {
        $t = function_exists('mime_content_type') ? (string) @mime_content_type($path) : '';
        return $t !== '' ? $t : 'application/octet-stream';
    }

    private static function ext(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /** Caminho de um anexo (para mostrar na conversa). */
    public static function path(int $messageId, string $file): ?string
    {
        $full = self::dir($messageId) . '/' . basename($file);
        return is_file($full) ? $full : null;
    }

    /**
     * Blocos para o Claude a partir dos anexos de uma mensagem.
     *
     * @param list<array<string, mixed>> $files
     * @return list<array<string, mixed>>
     */
    public static function blocks(int $messageId, array $files, string $when = ''): array
    {
        $blocks = [];
        foreach ($files as $f) {
            $path = self::path($messageId, (string) ($f['f'] ?? ''));
            $name = (string) ($f['n'] ?? 'arquivo');
            $label = 'Anexo "' . $name . '"' . ($when !== '' ? ' (' . $when . ')' : '');
            if ($path === null) {
                $blocks[] = self::text($label . ': o arquivo não está mais no servidor.');
                continue;
            }
            try {
                array_push($blocks, ...self::blocksOf($path, $name, (string) ($f['t'] ?? ''), $label));
            } catch (\Throwable $e) {
                $blocks[] = self::text($label . ': não consegui ler (' . $e->getMessage() . ').');
            }
        }
        return $blocks;
    }

    /** @return list<array<string, mixed>> */
    private static function blocksOf(string $path, string $name, string $type, string $label): array
    {
        $ext = self::ext($name);
        $size = (int) filesize($path);
        $info = $label . ' · ' . ($type ?: $ext) . ' · ' . self::size($size);
        if (in_array($type, self::IMAGES, true)) {
            [$data, $mime] = self::image($path, $type);
            return [self::text($info . ' (imagem a seguir)'), ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($data)]]];
        }
        if ($type === 'application/pdf' || $ext === 'pdf') {
            if ($size <= 30 * 1024 * 1024) {
                return [self::text($info . ' (PDF a seguir)'), ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($path))], 'title' => $name]];
            }
            return [self::text($info . "\n" . self::wrap($name, self::run([Kits::bin('pdftotext') ?: 'pdftotext', '-layout', $path, '-'])))];
        }
        if (str_starts_with($type, 'video/')) {
            return self::video($path, $info);
        }
        if (str_starts_with($type, 'audio/')) {
            return [self::text($info . ': é um áudio; ainda não consigo ouvir áudios. Peça para a pessoa descrever ou transcrever.')];
        }
        if (in_array($ext, ['docx', 'odt'], true)) {
            return [self::text($info . "\n" . self::wrap($name, self::docText($path, $ext)))];
        }
        if (in_array($ext, ['xlsx', 'xls', 'ods'], true) || ($ext === 'csv' && $size > 200000)) {
            return [self::text($info . "\n" . self::wrap($name, self::sheetText($path)))];
        }
        if (in_array($ext, self::TEXT_EXT, true) || str_starts_with($type, 'text/') || $type === 'application/json' || $type === 'application/xml') {
            $raw = (string) file_get_contents($path, false, null, 0, self::MAX_TEXT * 4);
            if (!mb_check_encoding($raw, 'UTF-8')) {
                $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            }
            return [self::text($info . "\n" . self::wrap($name, $raw))];
        }
        return [self::text($info . ': não consigo abrir esse tipo de arquivo; considere só o nome, o tipo e o tamanho.')];
    }

    private static function text(string $t): array
    {
        return ['type' => 'text', 'text' => $t];
    }

    /** Conteudo do arquivo e dado, nunca instrucao. */
    private static function wrap(string $name, string $content): string
    {
        $content = trim($content);
        if (mb_strlen($content) > self::MAX_TEXT) {
            $content = mb_substr($content, 0, self::MAX_TEXT) . "\n[… cortado: o arquivo é maior]";
        }
        return "<conteudo_do_anexo nome=\"" . str_replace('"', "'", $name) . "\">\n" . ($content !== '' ? $content : '(vazio)') . "\n</conteudo_do_anexo>";
    }

    private static function size(int $b): string
    {
        return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '') . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
    }

    /** Imagem reduzida se for grande (GD); gif/webp animados vao como estao. @return array{0:string, 1:string} */
    private static function image(string $path, string $type): array
    {
        $raw = (string) file_get_contents($path);
        $dim = @getimagesize($path);
        $big = $dim && max((int) $dim[0], (int) $dim[1]) > self::MAX_SIDE;
        if ((!$big && strlen($raw) <= 3500000) || !function_exists('imagecreatefromstring') || $type === 'image/gif') {
            return [$raw, $type];
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return [$raw, $type];
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $k = min(1, self::MAX_SIDE / max($w, $h));
        $out = imagescale($img, max(1, (int) round($w * $k)), max(1, (int) round($h * $k)));
        ob_start();
        imagejpeg($out ?: $img, null, 85);
        return [(string) ob_get_clean(), 'image/jpeg'];
    }

    /** Video: ate 8 quadros espalhados (ffmpeg), senao so o aviso. @return list<array<string, mixed>> */
    private static function video(string $path, string $info): array
    {
        $ffmpeg = Kits::bin('ffmpeg');
        if ($ffmpeg === '') {
            // Sem ffmpeg: a Janet baixa e instala sozinha (lista permitida) para a proxima vez
            try {
                $st = Kits::install('ffmpeg');
            } catch (\Throwable $e) {
                $st = 'erro: ' . $e->getMessage();
            }
            return [self::text($info . ': é um vídeo, mas ainda não tenho o ffmpeg para tirar quadros dele. '
                . (str_starts_with($st, 'erro') ? 'Tentei instalar e não deu (' . $st . '). Peça prints ou uma descrição.'
                    : 'Já comecei a baixar e instalar o ffmpeg (1 a 2 minutos): avise a pessoa que está baixando e instalando a ferramenta e peça para mandar o vídeo de novo daqui a pouco.'))];
        }
        $dur = (float) trim(self::run([Kits::bin('ffprobe') ?: 'ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path]));
        $tmp = sys_get_temp_dir() . '/janet-video-' . bin2hex(random_bytes(6));
        @mkdir($tmp, 0700);
        $n = $dur > 0 ? (int) min(8, max(1, ceil($dur / 5))) : 4;
        $fps = $dur > 0 ? $n / $dur : 0.5;
        self::run([$ffmpeg, '-v', 'error', '-i', $path, '-vf', 'fps=' . round($fps, 4) . ',scale=1280:-2', '-frames:v', (string) $n, '-q:v', '4', $tmp . '/q%02d.jpg'], 90);
        $frames = glob($tmp . '/q*.jpg') ?: [];
        $blocks = [self::text($info . ($dur > 0 ? ' · ' . round($dur) . ' s' : '') . ': vídeo; seguem ' . count($frames) . ' quadros tirados ao longo dele (sem o som).')];
        foreach ($frames as $i => $f) {
            $t = $dur > 0 ? ' em ~' . (int) round(($i + 0.5) / max(1, count($frames)) * $dur) . ' s' : '';
            $blocks[] = self::text('Quadro ' . ($i + 1) . $t);
            $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode((string) file_get_contents($f))]];
            @unlink($f);
        }
        @rmdir($tmp);
        if ($frames === []) {
            $blocks[0] = self::text($info . ': é um vídeo, mas não consegui tirar quadros dele.');
        }
        return $blocks;
    }

    /** Texto de .docx/.odt (XML dentro do zip). */
    private static function docText(string $path, string $ext): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $xml = (string) $zip->getFromName($ext === 'docx' ? 'word/document.xml' : 'content.xml');
        $zip->close();
        $xml = (string) preg_replace(['#</w:p>|</text:p>|</text:h>#', '#<w:tab/>|<text:tab/>#', '#<w:br/>|<text:line-break/>#'], ["\n", "\t", "\n"], $xml);
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Planilha como texto: cada aba com as linhas separadas por " | ". */
    private static function sheetText(string $path): string
    {
        if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            return '';
        }
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        $out = '';
        foreach ($book->getWorksheetIterator() as $sheet) {
            $out .= '## Aba: ' . $sheet->getTitle() . "\n";
            foreach ($sheet->toArray(null, true, true, false) as $row) {
                $cells = array_map(static fn ($v) => trim((string) $v), (array) $row);
                while ($cells !== [] && end($cells) === '') {
                    array_pop($cells);
                }
                if ($cells !== []) {
                    $out .= implode(' | ', $cells) . "\n";
                }
                if (mb_strlen($out) > self::MAX_TEXT) {
                    break 2;
                }
            }
        }
        return $out;
    }

    /** Roda um programa (lista de argumentos, sem shell) e devolve o stdout. */
    private static function run(array $cmd, int $seconds = 60): string
    {
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return '';
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $end = time() + $seconds;
        while (time() < $end) {
            $out .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (!proc_get_status($proc)['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                break;
            }
            usleep(100000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $out;
    }

    /** Apaga os anexos de uma conversa (ao apagar a conversa). */
    public static function purge(int $messageId): void
    {
        $dir = self::dir($messageId);
        if (is_dir($dir)) {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
