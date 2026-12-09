<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Certificate;
use CertificateType;
use GLPIKey;
use Manufacturer;
use Toolbox;

/**
 * Cadastro dos certificados: so os cadastrados aqui sao puxados das maquinas
 * pelo agente (Certificates::syncFromInventory). O cadastro guarda o arquivo
 * do certificado (.pfx/.cer) e usuario/senha, tudo criptografado com a chave
 * do GLPI (GLPIKey); o arquivo fica fora da pasta de documentos.
 */
class CertRegistry
{
    public const MAX_FILE = 2 * 1024 * 1024;
    public const EXTENSIONS = ['pfx', 'p12', 'cer', 'crt', 'pem', 'der'];

    /** Colunas do cadastro na tabela de extras (criadas na hora). */
    public static function ensureColumns(): void
    {
        global $DB;
        static $done = false;
        if ($done || !$DB->tableExists(Certificates::INFO)) {
            return;
        }
        $done = true;
        $t = Certificates::INFO;
        try {
            if (!$DB->fieldExists($t, 'registered')) {
                $DB->doQuery("ALTER TABLE `$t` ADD `registered` tinyint NOT NULL DEFAULT '0', ADD `username` varchar(255) NOT NULL DEFAULT '',
                    ADD `password_enc` text, ADD `file_name` varchar(255) NOT NULL DEFAULT '', ADD `file_size` int unsigned NOT NULL DEFAULT '0'");
                // Os que ja estavam na lista (achados antes do cadastro) ficam como cadastrados.
                $DB->doQuery("UPDATE `$t` SET `registered` = 1");
            }
            if (!$DB->fieldExists($t, 'branch')) {
                $DB->doQuery("ALTER TABLE `$t` ADD `branch` varchar(100) NOT NULL DEFAULT ''");
            }
            // A lista mostra so o que foi cadastrado pelo botao Cadastrar certificado (tem o
            // arquivo .pfx/.cer). Os achados nas maquinas antes do cadastro saem uma vez.
            if (!\Config::getConfigurationValues('plugin:ativacentral', ['cert_registered_only_v1'])) {
                $DB->doQuery("UPDATE `$t` SET `registered` = 0 WHERE `file_name` = ''");
                \Config::setConfigurationValues('plugin:ativacentral', ['cert_registered_only_v1' => '1']);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Colunas do cadastro de certificados: ' . $e->getMessage() . "\n");
        }
    }

    private static function hex(string $value): string
    {
        return ltrim(strtoupper((string) preg_replace('/[^A-Fa-f0-9]/', '', $value)), '0');
    }

    /**
     * Certificado cadastrado que corresponde ao achado na maquina: pela
     * impressao digital, pelo numero de serie ou, se o cadastro nao tem
     * nenhum dos dois, pelo nome (emitido para). 0 = nao cadastrado.
     */
    public static function match(string $thumb, array $cert): int
    {
        global $DB;
        static $registered = null;
        self::ensureColumns();
        if ($registered === null) {
            $registered = [];
            foreach ($DB->request([
                'SELECT'     => ['c.id', 'c.name', 'c.serial', 'i.thumbprint'],
                'FROM'       => Certificates::INFO . ' AS i',
                'INNER JOIN' => ['glpi_certificates AS c' => ['ON' => ['i' => 'certificates_id', 'c' => 'id']]],
                'WHERE'      => ['i.registered' => 1, 'c.is_deleted' => 0],
            ]) as $r) {
                $registered[] = [
                    'id'     => (int) $r['id'],
                    'thumb'  => str_starts_with((string) $r['thumbprint'], 'MANUAL-') ? '' : strtoupper((string) $r['thumbprint']),
                    'serial' => self::hex((string) $r['serial']),
                    'name'   => mb_strtolower(trim((string) $r['name'])),
                ];
            }
        }
        $serial = self::hex((string) ($cert['serial'] ?? ''));
        $name = mb_strtolower(trim((string) ($cert['subject'] ?? '')));
        foreach ($registered as $r) {
            if ($r['thumb'] !== '' && $r['thumb'] === $thumb) {
                return $r['id'];
            }
        }
        foreach ($registered as $r) {
            if ($r['serial'] !== '' && $serial !== '' && $r['serial'] === $serial) {
                return $r['id'];
            }
        }
        foreach ($registered as $r) {
            if ($r['thumb'] === '' && $r['serial'] === '' && $name !== '' && $r['name'] === $name) {
                return $r['id'];
            }
        }
        return 0;
    }

    /**
     * Le os dados publicos do arquivo enviado (.pfx com a senha, ou .cer/.pem).
     *
     * @return array<string, string>|null
     */
    public static function parseFile(string $content, string $password): ?array
    {
        if (!function_exists('openssl_x509_parse')) {
            return null;
        }
        $pem = null;
        $certs = [];
        if (@openssl_pkcs12_read($content, $certs, $password) && !empty($certs['cert'])) {
            $pem = (string) $certs['cert'];
        } elseif (($legacy = self::legacyPfx($content, $password)) !== null) {
            $pem = $legacy;
        } elseif (str_contains($content, '-----BEGIN CERTIFICATE-----')) {
            $pem = $content;
        } elseif ($content !== '' && $content[0] === "\x30") {
            $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($content), 64, "\n") . "-----END CERTIFICATE-----\n";
        }
        if ($pem === null) {
            return null;
        }
        $x = @openssl_x509_read($pem);
        $info = $x ? @openssl_x509_parse($x) : false;
        if (!$x || !is_array($info)) {
            return null;
        }
        $pick = static fn ($n): string => is_array($n) ? (string) reset($n) : (string) $n;
        return [
            'subject'    => $pick($info['subject']['CN'] ?? $info['subject']['O'] ?? ''),
            'issuer'     => $pick($info['issuer']['CN'] ?? $info['issuer']['O'] ?? ''),
            'serial'     => strtoupper((string) ($info['serialNumberHex'] ?? '')),
            'valid_from' => isset($info['validFrom_time_t']) ? date('Y-m-d', (int) $info['validFrom_time_t']) : '',
            'valid_to'   => isset($info['validTo_time_t']) ? date('Y-m-d', (int) $info['validTo_time_t']) : '',
            'thumbprint' => strtoupper((string) openssl_x509_fingerprint($x, 'sha1')),
        ];
    }

    /**
     * .pfx antigo (RC2/3DES, comum nos e-CNPJ A1) que o OpenSSL 3 do PHP nao abre:
     * tenta pelo comando openssl com -legacy. A senha vai por variavel de ambiente.
     */
    private static function legacyPfx(string $content, string $password): ?string
    {
        if ($content === '' || $content[0] !== "\x30" || !function_exists('proc_open')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'acpfx');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $content);
            foreach ([['-legacy'], []] as $extra) {
                $cmd = array_merge(['openssl', 'pkcs12'], $extra, ['-in', $tmp, '-nokeys', '-clcerts', '-passin', 'env:AC_PFX_PASS']);
                $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['AC_PFX_PASS' => $password, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
                if (!is_resource($proc)) {
                    return null;
                }
                $out = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($proc) === 0 && preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $out, $m) === 1) {
                    return $m[0] . "\n";
                }
            }
        } finally {
            @unlink($tmp);
        }
        return null;
    }

    /** Tem o arquivo do certificado (.pfx/.cer) cadastrado no GLPI? */
    public static function hasFile(int $certId, string $fileName): bool
    {
        return $fileName !== '' && is_file(self::path($certId));
    }

    private static function dir(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/ativacentral/certs';
    }

    private static function path(int $certId): string
    {
        return self::dir() . '/' . $certId . '.enc';
    }

    /** Arquivo enviado no formulario (campo "cert_file") ou null; erros viram excecao. */
    public static function upload(array $files): ?array
    {
        $f = $files['cert_file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new \InvalidArgumentException('Não foi possível receber o arquivo do certificado.');
        }
        $name = basename((string) $f['name']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Arquivo do certificado deve ser .pfx, .p12, .cer, .crt ou .pem.');
        }
        if ((int) $f['size'] <= 0 || (int) $f['size'] > self::MAX_FILE) {
            throw new \InvalidArgumentException('Arquivo do certificado muito grande (máximo 2 MB).');
        }
        return ['name' => $name, 'content' => (string) file_get_contents((string) $f['tmp_name'])];
    }

    /** Grava usuario, senha (vazia = mantem) e arquivo, criptografados. */
    /** Filial do certificado: uma das filiais do Cofre ou vazio (Grupo Ativa = todas). */
    public static function saveBranch(int $certId, string $branch): void
    {
        global $DB;
        self::ensureColumns();
        $branch = trim($branch);
        if ($branch !== '' && !in_array($branch, \GlpiPlugin\Ativacentral\Vault::branchOptions(), true)) {
            $branch = '';
        }
        $DB->update(Certificates::INFO, ['branch' => $branch], ['certificates_id' => $certId]);
    }

    public static function saveSecrets(int $certId, string $username, string $password, ?array $file): void
    {
        global $DB;
        $key = new GLPIKey();
        $fields = ['username' => mb_substr(trim($username), 0, 255), 'registered' => 1];
        if ($password !== '') {
            $fields['password_enc'] = $key->encrypt($password);
        }
        if ($file !== null) {
            if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0770, true) && !is_dir(self::dir())) {
                throw new \InvalidArgumentException('Não foi possível criar a pasta dos certificados.');
            }
            if (@file_put_contents(self::path($certId), $key->encrypt(base64_encode($file['content']))) === false) {
                throw new \InvalidArgumentException('Não foi possível gravar o arquivo do certificado.');
            }
            $fields['file_name'] = mb_substr((string) $file['name'], 0, 255);
            $fields['file_size'] = strlen((string) $file['content']);
        }
        $DB->update(Certificates::INFO, $fields, ['certificates_id' => $certId]);
    }

    public static function password(int $certId): string
    {
        $info = Certificates::info($certId);
        $enc = (string) ($info['password_enc'] ?? '');
        return $enc !== '' ? (string) (new GLPIKey())->decrypt($enc) : '';
    }

    /** @return array{name: string, content: string}|null */
    public static function file(int $certId): ?array
    {
        $info = Certificates::info($certId);
        if ((string) ($info['file_name'] ?? '') === '' || !is_file(self::path($certId))) {
            return null;
        }
        $content = base64_decode((string) (new GLPIKey())->decrypt((string) file_get_contents(self::path($certId))), true);
        return $content === false ? null : ['name' => (string) $info['file_name'], 'content' => $content];
    }

    /**
     * Cadastro novo. Com arquivo, completa o que faltar com os dados lidos dele.
     *
     * @throws \InvalidArgumentException
     */
    public static function register(array $post, array $files): int
    {
        global $DB;
        Certificates::ensureTables();
        self::ensureColumns();
        $file = self::upload($files);
        if ($file === null) {
            throw new \InvalidArgumentException('Anexe o arquivo do certificado.');
        }
        $password = (string) ($post['cert_password'] ?? '');
        $parsed = self::parseFile($file['content'], $password);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Não consegui abrir o certificado: confira a senha e o arquivo.');
        }
        $val = static fn (string $k, string $p = ''): string => trim((string) ($post[$k] ?? '')) !== '' ? trim((string) $post[$k]) : ($parsed[$p !== '' ? $p : $k] ?? '');
        $name = $val('name', 'subject');
        if ($name === '') {
            throw new \InvalidArgumentException('O certificado não tem nome (emitido para).');
        }
        $issuer = $val('issuer');
        $type = trim((string) ($post['type'] ?? '')) ?: Certificates::guessType(['subject' => $name, 'issuer' => $issuer, 'has_key' => $file !== null && str_ends_with(strtolower($file['name']), 'x')]);
        $validFrom = $val('valid_from');
        $validTo = $val('valid_to');
        $serial = $val('serial');
        $thumb = strtoupper((string) preg_replace('/[^A-Fa-f0-9]/', '', $val('thumbprint')));

        // Ja existe com a mesma impressao digital (achado antes): so marca como cadastrado.
        $existing = $thumb !== '' ? $DB->request(['FROM' => Certificates::INFO, 'WHERE' => ['thumbprint' => $thumb], 'LIMIT' => 1])->current() : null;
        $native = new Certificate();
        $fields = [
            'name'                => mb_substr($name, 0, 255),
            'serial'              => mb_substr($serial, 0, 255),
            'manufacturers_id'    => self::dropdown(Manufacturer::class, $issuer),
            'certificatetypes_id' => self::dropdown(CertificateType::class, $type),
            'date_expiration'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', $validTo) === 1 ? $validTo : null,
            'comment'             => (string) ($post['comment'] ?? ''),
        ];
        if ($existing && $native->getFromDB((int) $existing['certificates_id']) && !$native->fields['is_deleted']) {
            $certId = (int) $existing['certificates_id'];
            $native->update(['id' => $certId] + $fields);
        } else {
            $certId = (int) $native->add($fields + ['entities_id' => (int) ($_SESSION['glpiactive_entity'] ?? 0), 'is_recursive' => 1]);
            if ($certId <= 0) {
                throw new \InvalidArgumentException('Não foi possível cadastrar o certificado.');
            }
            if ($existing) {
                $DB->delete(Certificates::INFO, ['thumbprint' => $thumb]);
            }
            $DB->insert(Certificates::INFO, ['certificates_id' => $certId, 'thumbprint' => $thumb !== '' ? $thumb : 'MANUAL-' . $certId]);
        }
        $DB->update(Certificates::INFO, [
            'issuer'     => mb_substr($issuer, 0, 255),
            'valid_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) === 1 ? $validFrom . ' 00:00:00' : null,
            'valid_to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $validTo) === 1 ? $validTo . ' 23:59:59' : null,
            'has_key'    => $file !== null && preg_match('/\.(pfx|p12)$/i', $file['name']) === 1 ? 1 : 0,
            'edited'     => 1,
        ], ['certificates_id' => $certId]);
        self::saveSecrets($certId, (string) ($post['cert_username'] ?? ''), $password, $file);
        self::saveBranch($certId, (string) ($post['branch'] ?? ''));
        return $certId;
    }

    private static function dropdown(string $class, string $name): int
    {
        return Certificates::dropdownId($class, $name);
    }
}
