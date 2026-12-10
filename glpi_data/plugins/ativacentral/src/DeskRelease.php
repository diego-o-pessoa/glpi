<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Session;

/**
 * Atualizacao automatica do programa Ativa Atendimento: o T.I. publica o
 * instalador (AtivaAtendimento-Setup-x.y.z.exe) em front/desk.release.php e
 * cada programa consulta ?a=update ao abrir e a cada 2 horas; versao nova =
 * baixa por ?a=update_get, confere o SHA-256 e instala sozinho, em silencio.
 */
final class DeskRelease
{
    private const KEY = 'desk_release';
    private const KEEP = 3;

    public static function dir(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/ativacentral/desk';
    }

    /** Versao publicada: version, file, size, sha256, date, by, notes (vazio sem publicacao). */
    public static function current(): array
    {
        $raw = (string) (Config::getConfigurationValues('plugin:ativacentral', [self::KEY])[self::KEY] ?? '');
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['file']) || !is_file(self::dir() . '/' . basename((string) $data['file']))) {
            return [];
        }
        return $data;
    }

    /** Publica o instalador enviado. Devolve a mensagem ou lanca InvalidArgumentException. */
    public static function publish(array $upload, string $notes): string
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
            throw new \InvalidArgumentException('Escolha o arquivo do instalador.');
        }
        $name = basename((string) $upload['name']);
        if (!preg_match('/^AtivaAtendimento-Setup-(\d+\.\d+\.\d+)\.exe$/i', $name, $m)) {
            throw new \InvalidArgumentException('Envie o arquivo AtivaAtendimento-Setup-<versão>.exe gerado pelo Criar-Instalador.cmd.');
        }
        $version = $m[1];
        $cur = self::current();
        if ($cur !== [] && version_compare($version, (string) $cur['version'], '<')) {
            throw new \InvalidArgumentException('A versão ' . $version . ' é mais antiga que a publicada (' . $cur['version'] . ').');
        }
        // Executavel do Windows: comeca com "MZ"
        $head = (string) file_get_contents((string) $upload['tmp_name'], false, null, 0, 2);
        if ($head !== 'MZ') {
            throw new \InvalidArgumentException('O arquivo não é um instalador do Windows.');
        }
        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \InvalidArgumentException('Não foi possível criar a pasta ' . $dir . '.');
        }
        $file = 'AtivaAtendimento-Setup-' . $version . '.exe';
        if (!move_uploaded_file((string) $upload['tmp_name'], $dir . '/' . $file)) {
            throw new \InvalidArgumentException('Não foi possível gravar o arquivo no servidor.');
        }
        $data = [
            'version' => $version,
            'file'    => $file,
            'size'    => (int) filesize($dir . '/' . $file),
            'sha256'  => (string) hash_file('sha256', $dir . '/' . $file),
            'date'    => date('Y-m-d H:i:s'),
            'by'      => TaskApproval::userName((int) Session::getLoginUserID()),
            'notes'   => mb_substr(trim(strip_tags($notes)), 0, 2000),
        ];
        Config::setConfigurationValues('plugin:ativacentral', [self::KEY => json_encode($data, JSON_UNESCAPED_UNICODE)]);
        // Guarda so as ultimas versoes
        $all = glob($dir . '/AtivaAtendimento-Setup-*.exe') ?: [];
        usort($all, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($all, self::KEEP) as $old) {
            if (basename($old) !== $file) {
                @unlink($old);
            }
        }
        return 'Versão ' . $version . ' publicada. Os programas abertos se atualizam em até 2 horas; os outros ao abrir.';
    }

    /** Dados para o programa (sem o caminho no servidor). */
    public static function info(): array
    {
        $c = self::current();
        return $c === [] ? ['version' => ''] : ['version' => $c['version'], 'size' => $c['size'], 'sha256' => $c['sha256'], 'notes' => $c['notes'] ?? '', 'date' => $c['date']];
    }

    /** Envia o instalador publicado. */
    public static function send(): bool
    {
        $c = self::current();
        if ($c === []) {
            return false;
        }
        $path = self::dir() . '/' . basename((string) $c['file']);
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Cache-Control: no-store');
        readfile($path);
        return true;
    }
}
