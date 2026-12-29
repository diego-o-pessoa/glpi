<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use GLPIKey;
use Session;

/**
 * Arquivos da VPN de cada usuario do Cofre (.ovpn, certificados, pastas inteiras).
 * Levam a chave de acesso da pessoa: ficam criptografados com GLPIKey fora do Git,
 * so saem com o cofre aberto e cada download fica no historico.
 * O dono vem do nome do arquivo ou da pasta: "...-atv.nome.sobrenome-config".
 */
final class VaultVpn
{
    public const TABLE = 'glpi_plugin_ativacentral_vaultvpn';

    private const MAX_SIZE = 20 * 1024 * 1024;

    public static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok === null) {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `vault_id` int unsigned NOT NULL DEFAULT 0,
                    `path` varchar(500) NOT NULL DEFAULT '',
                    `size` int unsigned NOT NULL DEFAULT 0,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `date` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `vault_id` (`vault_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            $ok = true;
        }
        return $ok;
    }

    public static function url(): string
    {
        return Shell::url('/front/vault.vpn.php');
    }

    private static function dir(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/ativacentral/vpn';
    }

    private static function file(int $id): string
    {
        return self::dir() . '/' . $id . '.enc';
    }

    /** Quantos arquivos cada pessoa tem. @return array<int, int> */
    public static function counts(): array
    {
        global $DB;
        self::ensureTable();
        $out = [];
        foreach ($DB->request(['SELECT' => ['vault_id', 'COUNT' => 'id AS n'], 'FROM' => self::TABLE, 'GROUPBY' => 'vault_id']) as $r) {
            $out[(int) $r['vault_id']] = (int) $r['n'];
        }
        return $out;
    }

    /** @return list<array{id: int, path: string, size: string, date: string, by: string}> */
    public static function files(int $vaultId): array
    {
        $out = [];
        foreach (self::rows($vaultId) as $r) {
            $out[] = [
                'id'   => (int) $r['id'],
                'path' => (string) $r['path'],
                'size' => (int) $r['size'] >= 1048576 ? number_format($r['size'] / 1048576, 1, ',', '.') . ' MB' : max(1, (int) round($r['size'] / 1024)) . ' KB',
                'date' => !empty($r['date']) ? date('d/m/Y', strtotime((string) $r['date'])) : '',
                'by'   => (int) $r['users_id'] > 0 ? TaskApproval::userName((int) $r['users_id']) : '',
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(int $vaultId): array
    {
        global $DB;
        self::ensureTable();
        return array_values(iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['vault_id' => $vaultId], 'ORDER' => ['path']])));
    }

    private static function norm(string $s): string
    {
        static $tr = null;
        $tr ??= \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');
        return mb_strtolower(trim((string) ($tr?->transliterate($s) ?: $s)));
    }

    /** So letras e numeros: "jose.souza", "jose_souza" e "josesouza" sao o mesmo login. */
    private static function key(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', self::norm($s));
    }

    /**
     * Logins possiveis no nome, do mais completo para o mais curto:
     * "X-atv.ana.lima-config.ovpn" = ana.lima-config, ana.lima. So corta no traco:
     * cortar no ponto daria o arquivo de "ana.lima.souza" para "ana.lima".
     *
     * @return list<string>
     */
    public static function logins(string $name): array
    {
        if (preg_match('/(?:^|[^a-z0-9])atv[._-]([a-z0-9][a-z0-9._-]*)/', self::norm($name), $m) !== 1) {
            return [];
        }
        $t = preg_replace('/\.(?:ovpn|conf|cfg|zip|rar|7z|tar|tgz|gz|crt|cer|key|pem|p12|pfx|csr|txt|exe)(?=\.|$)/', '', $m[1]);
        $t = rtrim((string) $t, '._-');
        $out = [];
        while ($t !== '') {
            $out[] = $t;
            $p = strrpos($t, '-');
            if ($p === false) {
                break;
            }
            $t = rtrim(substr($t, 0, $p), '._-');
        }
        return $out;
    }

    /**
     * De quem e cada arquivo/pasta.
     *
     * @param list<string> $names
     * @return list<array{name: string, id: int, person: string, why: string, has: bool}>
     */
    public static function match(array $names): array
    {
        global $DB;
        $rows = $have = [];
        Vault::ensureTables();
        self::ensureTable();
        foreach ($DB->request(['SELECT' => ['id', 'name', 'vpn_user', 'username', 'sheet', 'dismissal'], 'FROM' => Vault::TABLE, 'WHERE' => ['kind' => 'user']]) as $r) {
            $rows[(int) $r['id']] = [
                'name'  => (string) $r['name'],
                'words' => preg_split('/[^a-z0-9]+/', self::norm((string) $r['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                'vpn'   => self::key((string) preg_replace('/^atv[._-]?/', '', self::norm((string) $r['vpn_user']))),
                'mail'  => str_contains((string) $r['username'], '@') ? self::key((string) strstr((string) $r['username'], '@', true)) : '',
                // Repetido no cofre: ativo, depois aba Usuarios, depois o mais novo
                'rank'  => [empty($r['dismissal']) ? 1 : 0, self::norm((string) $r['sheet']) === 'usuarios' ? 1 : 0, (int) $r['id']],
            ];
        }
        foreach ($DB->request(['SELECT' => ['vault_id', 'path'], 'FROM' => self::TABLE]) as $r) {
            $have[$r['vault_id'] . '|' . self::norm(explode('/', (string) $r['path'])[0])] = true;
        }
        $byName = static fn (array $parts): array => count($parts) < 2 ? [] : array_keys(array_filter($rows, static fn (array $r): bool => ($r['words'][0] ?? '') === $parts[0] && array_diff($parts, $r['words']) === []));
        $out = [];
        foreach ($names as $name) {
            $name = (string) $name;
            $logins = self::logins($name);
            $id = 0;
            $why = $logins === [] ? 'Sem atv.nome.sobrenome no nome' : 'Ninguém no cofre com atv.' . (string) (array_values(array_filter(array_reverse($logins), static fn ($l) => str_contains($l, '.')))[0] ?? $logins[0]);
            // VPN do cofre, depois o e-mail, por ultimo o nome da pessoa (esses dois pedem conferencia)
            foreach (['vpn' => '', 'mail' => 'Achado pelo e-mail, confira', 'name' => 'Achado pelo nome, confira'] as $by => $note) {
                foreach ($logins as $l) {
                    $parts = preg_split('/[._]+/', $l, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $key = self::key($l);
                    $ids = $by === 'name' ? $byName($parts) : array_keys(array_filter($rows, static fn (array $r): bool => $r[$by] !== '' && $r[$by] === $key));
                    if ($ids === []) {
                        continue;
                    }
                    $same = count(array_unique(array_map(static fn ($i) => implode(' ', $rows[$i]['words']), $ids))) === 1;
                    if ($same) {
                        usort($ids, static fn ($a, $b) => $rows[$b]['rank'] <=> $rows[$a]['rank']);
                        $id = $ids[0];
                        $why = $note;
                        // VPN de uma pessoa no cadastro de outra: nunca passa calado
                        if ($by === 'vpn' && count($parts) > 1 && array_intersect($parts, $rows[$id]['words']) === []) {
                            $why = 'O nome não bate: no Cofre, a VPN atv.' . $l . ' está no cadastro de ' . $rows[$id]['name'];
                            $owner = $byName($parts);
                            if ($owner !== []) {
                                $why .= ', mas existe ' . $rows[$owner[0]]['name'];
                                $id = 0; // escolhe na tela
                            }
                        }
                    } else {
                        $why = 'Mais de uma pessoa com atv.' . $l;
                    }
                    break 2;
                }
            }
            $out[] = ['name' => $name, 'id' => $id, 'person' => $rows[$id]['name'] ?? '', 'why' => $why, 'has' => $id > 0 && (isset($have[$id . '|' . self::norm($name)]) || isset($have[$id . '|' . preg_replace('/\.zip$/', '', self::norm($name))]))];
        }
        return $out;
    }

    /** Caminho sem nada que saia da pasta (../, C:\, controles). */
    private static function cleanPath(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $p) {
            $p = trim((string) preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/u', '', $p));
            if ($p !== '' && trim($p, '.') !== '') {
                $parts[] = $p;
            }
        }
        $clean = implode('/', array_slice($parts, -6));
        if ($clean === '' || mb_strlen($clean) > 500) {
            throw new \InvalidArgumentException('Nome de arquivo inválido.');
        }
        return $clean;
    }

    /** @return array<string, mixed> */
    private static function person(int $vaultId): array
    {
        global $DB;
        $r = $DB->request(['SELECT' => ['id', 'name', 'vpn_user'], 'FROM' => Vault::TABLE, 'WHERE' => ['id' => $vaultId, 'kind' => 'user']])->current();
        if (!is_array($r)) {
            throw new \InvalidArgumentException('Pessoa não encontrada no cofre.');
        }
        return $r;
    }

    /**
     * Guarda os arquivos enviados; mesmo nome na mesma pessoa e trocado pelo novo.
     *
     * @param array<string, mixed> $files $_FILES['files']
     * @param list<string> $paths caminho de cada um (com a pasta)
     * @return array{saved: int, errors: list<string>}
     */
    public static function upload(int $vaultId, array $files, array $paths): array
    {
        global $DB;
        self::ensureTable();
        $person = self::person($vaultId);
        if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0770, true) && !is_dir(self::dir())) {
            throw new \InvalidArgumentException('Não foi possível criar a pasta dos arquivos no servidor.');
        }
        $saved = 0;
        $errors = [];
        foreach ((array) ($files['tmp_name'] ?? []) as $i => $tmp) {
            $label = (string) ($paths[$i] ?? $files['name'][$i] ?? '');
            $err = (int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_INI_SIZE || (int) ($files['size'][$i] ?? 0) > self::MAX_SIZE) {
                $errors[] = $label . ': arquivo muito grande';
                continue;
            }
            if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $tmp)) {
                $errors[] = $label . ': não chegou inteiro';
                continue;
            }
            try {
                $path = self::cleanPath($label);
            } catch (\InvalidArgumentException $e) {
                $errors[] = $label . ': nome inválido';
                continue;
            }
            $content = (string) file_get_contents((string) $tmp);
            $fields = ['size' => strlen($content), 'users_id' => (int) Session::getLoginUserID(), 'date' => date('Y-m-d H:i:s')];
            $old = $DB->request(['SELECT' => 'id', 'FROM' => self::TABLE, 'WHERE' => ['vault_id' => $vaultId, 'path' => $path], 'LIMIT' => 1])->current();
            $id = (int) ($old['id'] ?? 0);
            if ($id <= 0) {
                $DB->insert(self::TABLE, ['vault_id' => $vaultId, 'path' => $path] + $fields);
                $id = (int) $DB->insertId();
            }
            // Grava ao lado e troca: falha no meio nao estraga o arquivo que ja existia
            $part = self::file($id) . '.new';
            $enc = (string) (new GLPIKey())->encrypt(base64_encode($content));
            if (@file_put_contents($part, $enc) !== strlen($enc) || !@rename($part, self::file($id))) {
                @unlink($part);
                if ($old === null || $old === false) {
                    $DB->delete(self::TABLE, ['id' => $id]);
                }
                $errors[] = $label . ': não foi possível gravar no servidor';
                continue;
            }
            $DB->update(self::TABLE, $fields, ['id' => $id]);
            // A pasta agora chega em .zip: troca os arquivos dela guardados soltos antes
            if (!str_contains($path, '/') && preg_match('/^(.+)\.zip$/i', $path, $m) === 1) {
                foreach (self::rows($vaultId) as $r) {
                    if (str_starts_with((string) $r['path'], $m[1] . '/')) {
                        $DB->delete(self::TABLE, ['id' => (int) $r['id']]);
                        @unlink(self::file((int) $r['id']));
                    }
                }
            }
            $saved++;
        }
        if ($saved > 0) {
            Vault::log($vaultId, 'vpnf_add', (string) $person['name']);
        }
        return ['saved' => $saved, 'errors' => $errors];
    }

    /** @param array<string, mixed> $row */
    private static function content(array $row): string
    {
        $enc = @file_get_contents(self::file((int) $row['id']));
        $raw = $enc !== false ? base64_decode((string) (new GLPIKey())->decrypt($enc), true) : false;
        if ($raw === false || strlen($raw) !== (int) $row['size']) {
            throw new \InvalidArgumentException('O arquivo "' . $row['path'] . '" não está mais no servidor. Anexe de novo.');
        }
        return $raw;
    }

    /**
     * Um arquivo solto vai como esta; pasta ou varios vao num .zip.
     *
     * @return array{name: string, content: string}
     */
    public static function download(int $vaultId, int $fileId = 0): array
    {
        $person = self::person($vaultId);
        $rows = self::rows($vaultId);
        if ($fileId > 0) {
            $rows = array_values(array_filter($rows, static fn ($r) => (int) $r['id'] === $fileId));
        }
        if ($rows === []) {
            throw new \InvalidArgumentException('Arquivo não encontrado.');
        }
        if (count($rows) === 1 && ($fileId > 0 || !str_contains((string) $rows[0]['path'], '/'))) {
            $res = ['name' => basename((string) $rows[0]['path']), 'content' => self::content($rows[0])];
        } else {
            $tmp = (string) tempnam(GLPI_TMP_DIR, 'vpn');
            try {
                $zip = new \ZipArchive();
                if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                    throw new \InvalidArgumentException('Não foi possível montar o .zip.');
                }
                foreach ($rows as $r) {
                    $zip->addFromString((string) $r['path'], self::content($r));
                }
                $zip->close();
                $content = (string) file_get_contents($tmp);
            } finally {
                // Tem a chave da pessoa sem criptografia: nao fica no disco
                @unlink($tmp);
            }
            $tops = array_unique(array_map(static fn ($r) => explode('/', (string) $r['path'])[0], $rows));
            $base = count($tops) === 1 ? $tops[0] : ((string) $person['vpn_user'] ?: 'VPN ' . $person['name']);
            $res = ['name' => $base . '.zip', 'content' => $content];
        }
        Vault::log($vaultId, 'vpnf_get', (string) $person['name']);
        return $res;
    }

    public static function remove(int $vaultId, int $fileId): void
    {
        global $DB;
        $person = self::person($vaultId);
        foreach (self::rows($vaultId) as $r) {
            if ((int) $r['id'] === $fileId) {
                $DB->delete(self::TABLE, ['id' => $fileId]);
                @unlink(self::file($fileId));
                Vault::log($vaultId, 'vpnf_del', (string) $person['name']);
                return;
            }
        }
        throw new \InvalidArgumentException('Arquivo não encontrado.');
    }

    /** Pessoa excluida do cofre: os arquivos dela saem junto. */
    public static function purge(int $vaultId): void
    {
        global $DB;
        foreach (self::rows($vaultId) as $r) {
            $DB->delete(self::TABLE, ['id' => (int) $r['id']]);
            @unlink(self::file((int) $r['id']));
        }
    }

    /** Registros repetidos juntados: os arquivos vao para o que fica (nome igual ganha um numero). */
    public static function move(int $from, int $to): void
    {
        global $DB;
        $used = array_column(self::rows($to), 'path');
        foreach (self::rows($from) as $r) {
            $path = (string) $r['path'];
            for ($n = 2; in_array($path, $used, true); $n++) {
                $path = '(' . $n . ') ' . $r['path'];
            }
            $used[] = $path;
            $DB->update(self::TABLE, ['vault_id' => $to, 'path' => $path], ['id' => (int) $r['id']]);
        }
    }
}
