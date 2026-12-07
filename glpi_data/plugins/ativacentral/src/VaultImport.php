<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use GLPIKey;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;

/**
 * Importar planilha no Cofre de acessos (modelo Nome, Tipo, Acesso, Usuario,
 * Senha, Observacao; tambem aceita a planilha antiga: Aparelho, IP/Link,
 * Porta, Cloud, Usuario/Senha VPN).
 *
 * Fluxo: enviar -> conferir (nada gravado) -> importar. Entre a conferencia e
 * a importacao as linhas ficam na sessao CRIPTOGRAFADAS (GLPIKey); ao importar,
 * senha e observacoes vao para o cofre pelo Vault::save (criptografadas).
 * Acesso que ja existe (mesmo nome e usuario) e atualizado so com o que veio
 * preenchido.
 */
final class VaultImport
{
    private const SESSION_KEY = 'ac_vault_import';

    private const HEADERS = [
        'nome' => 'name', 'aparelho' => 'name', 'dispositivo' => 'name', 'equipamento' => 'name', 'sistema' => 'name', 'acesso nome' => 'name', 'descricao' => 'name',
        'tipo' => 'category', 'categoria' => 'category',
        'acesso' => 'url', 'ip/link' => 'url', 'ip / link' => 'url', 'ip' => 'url', 'link' => 'url', 'endereco' => 'url', 'url' => 'url', 'host' => 'url',
        'porta' => 'port',
        'usuario' => 'username', 'login' => 'username', 'user' => 'username',
        'senha' => 'password', 'password' => 'password',
        'observacao' => 'notes', 'observacoes' => 'notes', 'obs' => 'notes', 'obs.' => 'notes',
        'filial' => 'branch', 'unidade' => 'branch', 'local' => 'branch', 'localizacao' => 'branch', 'cidade' => 'branch',
        'cloud' => 'cloud',
        'usuario vpn' => 'vpn_user', 'senha vpn' => 'vpn_password',
    ];

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function text(mixed $v): string
    {
        if ($v === null || is_bool($v)) {
            return '';
        }
        $s = trim((string) $v);
        // "---" da planilha antiga = vazio
        return preg_match('/^[-–—\s]+$/u', $s) === 1 ? '' : $s;
    }

    /**
     * Le a planilha enviada e guarda as linhas (criptografadas) na sessao.
     *
     * @param array<string, mixed> $file item de $_FILES
     * @throws \InvalidArgumentException
     */
    public static function upload(array $file): void
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw new \InvalidArgumentException('Escolha a planilha para importar.');
        }
        $name = (string) ($file['name'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new \InvalidArgumentException('Envie uma planilha .xlsx, .xls ou .csv.');
        }
        $path = (string) $file['tmp_name'];
        try {
            $items = self::readItems($path, $ext);
        } finally {
            @unlink($path);
        }
        $_SESSION[self::SESSION_KEY] = (string) (new GLPIKey())->encrypt((string) json_encode(['file' => $name, 'items' => $items]));
    }

    /**
     * Linhas da planilha ja no formato do cofre.
     *
     * @return list<array<string, mixed>>
     * @throws \InvalidArgumentException
     */
    private static function readItems(string $path, string $ext): array
    {
        try {
            if ($ext === 'csv') {
                $reader = new Csv();
                $first = strtok((string) file_get_contents($path, false, null, 0, 4096), "\n") ?: '';
                $reader->setDelimiter(substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
                $reader->setInputEncoding(mb_check_encoding((string) file_get_contents($path), 'UTF-8') ? 'UTF-8' : 'Windows-1252');
                $book = $reader->load($path);
            } else {
                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
                $book = $reader->load($path);
            }
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Não foi possível ler a planilha: ' . $e->getMessage());
        }

        $rows = [];
        foreach ($book->getAllSheets() as $sheet) {
            $data = $sheet->toArray(null, true, false, false);
            // Cabecalho: a linha (das 20 primeiras) com Nome e mais colunas reconhecidas
            $best = -1;
            $map = [];
            foreach (array_slice($data, 0, 20, true) as $i => $row) {
                $m = [];
                foreach ((array) $row as $c => $label) {
                    $key = is_string($label) ? (self::HEADERS[self::norm($label)] ?? null) : null;
                    if ($key !== null && !in_array($key, $m, true)) {
                        $m[$c] = $key;
                    }
                }
                if (in_array('name', $m, true) && count($m) >= 2 && count($m) > count($map)) {
                    $best = (int) $i;
                    $map = $m;
                }
            }
            if ($best < 0) {
                continue;
            }
            foreach (array_slice($data, $best + 1, null, true) as $i => $row) {
                $r = ['line' => (int) $i + 1];
                foreach ($map as $c => $key) {
                    $r[$key] = self::text($row[$c] ?? null);
                }
                $rows[] = $r;
            }
            break;
        }
        if ($rows === []) {
            throw new \InvalidArgumentException('Não achei o cabeçalho. A planilha precisa de uma linha com os nomes das colunas (Nome, Tipo, Acesso, Usuário, Senha, Observação).');
        }

        $items = [];
        foreach ($rows as $r) {
            $it = self::normalize($r);
            if ($it !== null) {
                $items[] = $it;
            }
        }
        if ($items === []) {
            throw new \InvalidArgumentException('A planilha não tem nenhuma linha com Nome preenchido.');
        }
        return $items;
    }

    /**
     * Uma linha da planilha no formato do cofre (ou null para pular).
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>|null
     */
    private static function normalize(array $r): ?array
    {
        $name = (string) ($r['name'] ?? '');
        if ($name === '') {
            return null;
        }
        $notes = (string) ($r['notes'] ?? '');
        // Linha de exemplo do modelo
        if (str_starts_with(self::norm($notes), 'exemplo')) {
            return null;
        }
        $url = (string) ($r['url'] ?? '');
        $user = (string) ($r['username'] ?? '');
        $extra = [];
        $port = (string) ($r['port'] ?? '');
        if ($port !== '') {
            // Porta da pagina web vai no link; a do app/cliente (DVR) vai na observacao
            if (preg_match('#^https?://#i', $url) === 1 && preg_match('#^https?://[^/]+:\d+#i', $url) !== 1) {
                $url = rtrim($url, '/') . ':' . $port;
            } else {
                $extra[] = 'Porta ' . $port . '.';
            }
        }
        if (preg_match('/^anydesk\s*:?\s*(\S+)$/iu', $user, $m) === 1) {
            $extra[] = 'AnyDesk: ' . $m[1];
            $user = '';
        }
        foreach (['cloud' => 'Cloud', 'vpn_user' => 'Usuário VPN', 'vpn_password' => 'Senha VPN'] as $k => $label) {
            if ((string) ($r[$k] ?? '') !== '') {
                $extra[] = $label . ': ' . $r[$k];
            }
        }
        if ($extra !== []) {
            $notes = trim($notes . ($notes !== '' ? "\n" : '') . implode("\n", $extra));
        }
        if (preg_match('#^https?://[^/]+/$#i', $url) === 1) {
            $url = rtrim($url, '/');
        }
        return [
            'line'     => (int) $r['line'],
            'name'     => mb_substr($name, 0, 255),
            'category' => mb_substr((string) ($r['category'] ?? ''), 0, 100),
            'branch'   => mb_substr((string) ($r['branch'] ?? ''), 0, 100),
            'url'      => mb_substr($url, 0, 500),
            'username' => mb_substr($user, 0, 255),
            'password' => (string) ($r['password'] ?? ''),
            'notes'    => mb_substr($notes, 0, 5000),
        ];
    }

    /** @return array{file: string, items: list<array<string, mixed>>}|null */
    private static function stored(): ?array
    {
        $enc = (string) ($_SESSION[self::SESSION_KEY] ?? '');
        if ($enc === '') {
            return null;
        }
        try {
            $data = json_decode((string) (new GLPIKey())->decrypt($enc), true);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($data) && isset($data['items']) ? $data : null;
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /** Acessos ja no cofre por nome+usuario. @return array<string, int> */
    private static function existing(): array
    {
        global $DB;
        $out = [];
        if (!Vault::ensureTables()) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name', 'username'], 'FROM' => Vault::TABLE]) as $r) {
            $out[self::norm((string) $r['name']) . '|' . self::norm((string) $r['username'])] = (int) $r['id'];
        }
        return $out;
    }

    /**
     * Conferencia (sem senha): o que vai acontecer com cada linha.
     *
     * @return array<string, mixed>|null
     */
    public static function preview(): ?array
    {
        $data = self::stored();
        if ($data === null) {
            return null;
        }
        $existing = self::existing();
        $seen = [];
        $rows = [];
        $counts = ['new' => 0, 'update' => 0, 'skip' => 0];
        foreach ($data['items'] as $it) {
            $key = self::norm((string) $it['name']) . '|' . self::norm((string) $it['username']);
            if (isset($seen[$key])) {
                $action = 'skip';
                $why = 'Repetido na planilha (linha ' . $seen[$key] . ').';
            } else {
                $seen[$key] = (int) $it['line'];
                $action = isset($existing[$key]) ? 'update' : 'new';
                $why = $action === 'update' ? 'Já está no cofre: atualiza só o que veio preenchido.' : '';
            }
            $counts[$action]++;
            $rows[] = [
                'line'         => (int) $it['line'],
                'name'         => (string) $it['name'],
                'category'     => (string) $it['category'],
                'branch'       => (string) ($it['branch'] ?? ''),
                'url'          => (string) $it['url'],
                'username'     => (string) $it['username'],
                'has_password' => (string) $it['password'] !== '',
                'has_notes'    => (string) $it['notes'] !== '',
                'action'       => $action,
                'why'          => $why,
            ];
        }
        return ['file' => (string) $data['file'], 'rows' => $rows, 'counts' => $counts];
    }

    /**
     * Grava no cofre o que foi conferido.
     *
     * @return array{new: int, update: int, skip: int, no_password: int}
     * @throws \InvalidArgumentException
     */
    public static function run(): array
    {
        global $DB;
        $data = self::stored();
        if ($data === null) {
            throw new \InvalidArgumentException('Envie a planilha de novo: a conferência expirou.');
        }
        $existing = self::existing();
        $seen = [];
        $res = ['new' => 0, 'update' => 0, 'skip' => 0, 'no_password' => 0];
        foreach ($data['items'] as $it) {
            $key = self::norm((string) $it['name']) . '|' . self::norm((string) $it['username']);
            if (isset($seen[$key])) {
                $res['skip']++;
                continue;
            }
            $seen[$key] = true;
            if ((string) $it['password'] === '') {
                $res['no_password']++;
            }
            if (isset($existing[$key])) {
                // Atualiza so o que veio preenchido; o resto fica como esta
                $cur = $DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['id' => $existing[$key]]])->current() ?: [];
                $input = [
                    'id'       => $existing[$key],
                    'name'     => (string) $it['name'],
                    'category' => (string) $it['category'] !== '' ? $it['category'] : (string) ($cur['category'] ?? ''),
                    'branch'   => (string) ($it['branch'] ?? '') !== '' ? $it['branch'] : (string) ($cur['branch'] ?? ''),
                    'url'      => (string) $it['url'] !== '' ? $it['url'] : (string) ($cur['url'] ?? ''),
                    'username' => (string) $it['username'] !== '' ? $it['username'] : (string) ($cur['username'] ?? ''),
                    'password' => (string) $it['password'],
                    'notes'    => (string) $it['notes'],
                    'notes_loaded' => (string) $it['notes'] !== '' ? '1' : '0',
                ];
                Vault::save($input);
                $res['update']++;
            } else {
                Vault::save([
                    'name' => $it['name'], 'category' => $it['category'], 'branch' => $it['branch'] ?? '', 'url' => $it['url'],
                    'username' => $it['username'], 'password' => $it['password'], 'notes' => $it['notes'],
                ]);
                $res['new']++;
            }
        }
        self::clear();
        return $res;
    }
}
