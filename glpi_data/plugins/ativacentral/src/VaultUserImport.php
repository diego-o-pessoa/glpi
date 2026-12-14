<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use GLPIKey;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;

/**
 * Importar a planilha de usuarios na aba Usuarios da Ativa do cofre.
 *
 * Le todas as abas com a coluna Nome. Aba "todos": Nome, Protheus, VPN,
 * Senha VPN, MS 365, Senha MS365 (Matricula, Google e Skype ficam de fora).
 * Aba "Usuarios": Admissao, Demissao, Matricula, Filial, Nome, Protheus, VPN,
 * Senha VPN, MS365, Senha MS365 (IP da VPN fica de fora). A aba vai para o
 * campo Aba do usuario. Demissao: a data do Protheus (matricula + filial),
 * senao a da planilha.
 *
 * Fluxo igual ao VaultImport: enviar -> conferir (nada gravado, linhas
 * criptografadas na sessao) -> importar (senhas criptografadas no cofre).
 * Ja existente (mesma aba e mesmo e-mail, matricula ou nome) atualiza so o
 * que veio preenchido.
 */
final class VaultUserImport
{
    private const SESSION_KEY = 'ac_vault_user_import';

    private const HEADERS = [
        'nome' => 'name', 'nome completo' => 'name', 'colaborador' => 'name',
        'matricula' => 'ref',
        'filial' => 'branch',
        'admissao' => 'admission', 'data admissao' => 'admission', 'data de admissao' => 'admission',
        'demissao' => 'dismissal', 'data demissao' => 'dismissal', 'data de demissao' => 'dismissal',
        'protheus' => 'protheus_user', 'usuario protheus' => 'protheus_user',
        'vpn' => 'vpn_user', 'usuario vpn' => 'vpn_user',
        'senha vpn' => 'vpn_password',
        'ms 365' => 'username', 'ms365' => 'username', 'm365' => 'username', 'microsoft 365' => 'username', 'office 365' => 'username', 'e-mail' => 'username', 'email' => 'username',
        'senha ms365' => 'password', 'senha ms 365' => 'password', 'senha m365' => 'password', 'senha microsoft 365' => 'password', 'senha e-mail' => 'password', 'senha email' => 'password',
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
        return preg_match('/^[-–—\s]+$/u', $s) === 1 ? '' : $s;
    }

    /** Data da planilha (numero do Excel, dd/mm/aaaa ou aaaa-mm-dd) em aaaa-mm-dd. */
    private static function date(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if (is_numeric($v) && (float) $v > 1000 && (float) $v < 80000) {
            try {
                return XlsDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
            } catch (\Throwable $e) {
                return '';
            }
        }
        $s = trim((string) $v);
        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})#', $s, $m) === 1) {
            $y = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
            return checkdate((int) $m[2], (int) $m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : '';
        }
        return '';
    }

    /**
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
            $items = self::readItems($path, $ext, pathinfo($name, PATHINFO_FILENAME));
        } finally {
            @unlink($path);
        }
        $_SESSION[self::SESSION_KEY] = (string) (new GLPIKey())->encrypt((string) json_encode(['file' => $name, 'items' => $items]));
    }

    /**
     * @return list<array<string, mixed>>
     * @throws \InvalidArgumentException
     */
    private static function readItems(string $path, string $ext, string $fileName): array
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

        $items = [];
        foreach ($book->getAllSheets() as $sheet) {
            // CSV nao tem abas: usa o nome do arquivo
            $tab = $ext === 'csv' ? $fileName : trim($sheet->getTitle());
            $isTodos = self::norm($tab) === 'todos';
            $data = $sheet->toArray(null, true, false, false);
            $best = -1;
            $map = [];
            foreach (array_slice($data, 0, 20, true) as $i => $row) {
                $m = [];
                foreach ((array) $row as $c => $label) {
                    $key = is_string($label) ? (self::HEADERS[self::norm($label)] ?? null) : null;
                    // Aba "todos": a matricula vem vazia e nao entra
                    if ($key === 'ref' && $isTodos) {
                        $key = null;
                    }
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
                $r = [];
                foreach ($map as $c => $key) {
                    $v = $row[$c] ?? null;
                    $r[$key] = in_array($key, ['admission', 'dismissal'], true) ? self::date($v) : self::text($v);
                }
                if ((string) ($r['name'] ?? '') === '') {
                    continue;
                }
                $items[] = [
                    'sheet'         => mb_substr($tab, 0, 60),
                    'line'          => (int) $i + 1,
                    'name'          => mb_substr((string) $r['name'], 0, 255),
                    'ref'           => mb_substr((string) ($r['ref'] ?? ''), 0, 255),
                    'branch'        => mb_substr((string) ($r['branch'] ?? ''), 0, 100),
                    'admission'     => (string) ($r['admission'] ?? ''),
                    'dismissal'     => (string) ($r['dismissal'] ?? ''),
                    'protheus_user' => mb_substr((string) ($r['protheus_user'] ?? ''), 0, 255),
                    'vpn_user'      => mb_substr((string) ($r['vpn_user'] ?? ''), 0, 255),
                    'vpn_password'  => (string) ($r['vpn_password'] ?? ''),
                    'username'      => mb_substr((string) ($r['username'] ?? ''), 0, 255),
                    'password'      => (string) ($r['password'] ?? ''),
                ];
            }
        }
        if ($items === []) {
            throw new \InvalidArgumentException('Não achei nenhuma aba com a coluna Nome e as colunas dos usuários (Protheus, VPN, MS365...).');
        }
        return self::withProtheusDismissal($items);
    }

    /**
     * Demissao pelo Protheus (Ativa Usuarios configurado): matricula + filial.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function withProtheusDismissal(array $items): array
    {
        $p = '\\GlpiPlugin\\Ativausuarios\\Protheus';
        $c = '\\GlpiPlugin\\Ativausuarios\\UsersConfig';
        if (!class_exists($p) || !class_exists($c) || !$c::protheusConfigured() || !$p::driverReady()) {
            return $items;
        }
        try {
            $byMat = [];
            foreach ($p::dismissed() as $d) {
                if ($d['dismissal'] !== '') {
                    $byMat[ltrim($d['registration'], '0')][] = $d;
                }
            }
        } catch (\Throwable $e) {
            return $items;
        }
        foreach ($items as &$it) {
            $mat = ltrim((string) $it['ref'], '0');
            if ($mat === '' || !isset($byMat[$mat])) {
                continue;
            }
            $cands = $byMat[$mat];
            $fil = preg_replace('/\D/', '', (string) $it['branch']);
            if ($fil !== '' && count($cands) > 1) {
                $cands = array_values(array_filter($cands, static fn ($d) => str_starts_with($d['branch_code'], $fil) || str_starts_with($fil, $d['branch_code'])));
            }
            if (count($cands) === 1) {
                $it['dismissal'] = $cands[0]['dismissal'];
                $it['from_protheus'] = true;
            }
        }
        unset($it);
        return $items;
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

    /**
     * Usuarios ja no cofre, por chave de busca.
     *
     * @return array<string, int>
     */
    private static function existing(): array
    {
        global $DB;
        $out = [];
        if (!Vault::ensureTables()) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name', 'username', 'ref', 'sheet'], 'FROM' => Vault::TABLE, 'WHERE' => ['kind' => 'user'], 'ORDER' => 'id']) as $r) {
            $sheet = self::norm((string) $r['sheet']);
            foreach (self::keys($sheet, (string) $r['username'], (string) $r['ref'], (string) $r['name'], true) as $k) {
                $out[$k] ??= (int) $r['id'];
            }
        }
        return $out;
    }

    /** Chaves de um usuario: e-mail, matricula e nome dentro da aba. @return list<string> */
    private static function keys(string $sheet, string $login, string $ref, string $name, bool $withName = false): array
    {
        $k = [];
        if (trim($login) !== '') {
            $k[] = $sheet . '|u|' . self::norm($login);
        }
        if (trim($ref) !== '') {
            $k[] = $sheet . '|r|' . ltrim(self::norm($ref), '0') . '|' . self::norm($name);
        }
        // Nome so quando nao ha e-mail nem matricula (dois homonimos com e-mails diferentes sao pessoas diferentes)
        if ($k === [] || $withName) {
            $k[] = $sheet . '|n|' . self::norm($name);
        }
        return $k;
    }

    /**
     * Para cada linha: novo, atualiza (id) ou ignorado (repetido).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private static function plan(array $items): array
    {
        $existing = self::existing();
        $seen = [];
        $used = [];
        $out = [];
        foreach ($items as $it) {
            $sheet = self::norm((string) $it['sheet']);
            $keys = self::keys($sheet, (string) $it['username'], (string) $it['ref'], (string) $it['name']);
            $dup = null;
            foreach ($keys as $k) {
                if (isset($seen[$k])) {
                    $dup = $seen[$k];
                    break;
                }
            }
            if ($dup !== null) {
                $out[] = ['skip', 0, 'Repetido na aba (linha ' . $dup . ').'];
                continue;
            }
            foreach ($keys as $k) {
                $seen[$k] = (int) $it['line'];
            }
            $id = 0;
            // Para achar no cofre tambem vale o nome (registro antigo sem e-mail/matricula)
            $find = trim((string) $it['username']) === '' ? array_unique(array_merge($keys, [$sheet . '|n|' . self::norm((string) $it['name'])])) : $keys;
            foreach ($find as $k) {
                if (isset($existing[$k])) {
                    $id = $existing[$k];
                    break;
                }
            }
            // Conta criada pelo Ativa Usuarios (sem aba) com o mesmo e-mail: passa a ser desta aba
            if ($id === 0 && trim((string) $it['username']) !== '') {
                $id = $existing['|u|' . self::norm((string) $it['username'])] ?? 0;
            }
            // O mesmo registro do cofre nao recebe duas linhas (mesma pessoa nas duas abas)
            if ($id > 0 && isset($used[$id])) {
                $id = 0;
            }
            if ($id > 0) {
                $used[$id] = true;
            }
            $out[] = $id > 0 ? ['update', $id, 'Já está no cofre: atualiza só o que veio preenchido.'] : ['new', 0, ''];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function preview(): ?array
    {
        $data = self::stored();
        if ($data === null) {
            return null;
        }
        $plan = self::plan($data['items']);
        $rows = [];
        $counts = ['new' => 0, 'update' => 0, 'skip' => 0];
        $sheets = [];
        foreach ($data['items'] as $i => $it) {
            [$action, , $why] = $plan[$i];
            $counts[$action]++;
            $sheets[(string) $it['sheet']] = ($sheets[(string) $it['sheet']] ?? 0) + 1;
            $rows[] = [
                'sheet'         => (string) $it['sheet'],
                'line'          => (int) $it['line'],
                'name'          => (string) $it['name'],
                'ref'           => (string) $it['ref'],
                'branch'        => (string) $it['branch'],
                'admission'     => $it['admission'] !== '' ? date('d/m/Y', strtotime((string) $it['admission'])) : '',
                'dismissal'     => $it['dismissal'] !== '' ? date('d/m/Y', strtotime((string) $it['dismissal'])) : '',
                'from_protheus' => !empty($it['from_protheus']),
                'protheus_user' => (string) $it['protheus_user'],
                'vpn_user'      => (string) $it['vpn_user'],
                'has_vpn'       => (string) $it['vpn_password'] !== '',
                'username'      => (string) $it['username'],
                'has_password'  => (string) $it['password'] !== '',
                'action'        => $action,
                'why'           => $why,
            ];
        }
        return ['file' => (string) $data['file'], 'rows' => $rows, 'counts' => $counts, 'sheets' => $sheets];
    }

    /**
     * @return array{new: int, update: int, skip: int}
     * @throws \InvalidArgumentException
     */
    public static function run(): array
    {
        global $DB;
        $data = self::stored();
        if ($data === null) {
            throw new \InvalidArgumentException('Envie a planilha de novo: a conferência expirou.');
        }
        $plan = self::plan($data['items']);
        $res = ['new' => 0, 'update' => 0, 'skip' => 0];
        foreach ($data['items'] as $i => $it) {
            [$action, $id] = $plan[$i];
            if ($action === 'skip') {
                $res['skip']++;
                continue;
            }
            $input = ['kind' => 'user', 'sheet' => (string) $it['sheet'], 'name' => (string) $it['name']];
            if ($action === 'update') {
                // So o que veio preenchido; senha vazia mantem a atual
                $cur = $DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['id' => $id]])->current() ?: [];
                $keep = static fn (string $k): string => (string) $it[$k] !== '' ? (string) $it[$k] : (string) ($cur[$k] ?? '');
                $input += [
                    'id' => $id, 'category' => (string) ($cur['category'] ?? ''), 'url' => (string) ($cur['url'] ?? ''),
                    'username' => $keep('username'), 'ref' => $keep('ref'), 'branch' => $keep('branch'),
                    'admission' => $keep('admission'), 'dismissal' => $keep('dismissal'),
                    'protheus_user' => $keep('protheus_user'), 'vpn_user' => $keep('vpn_user'),
                    'password' => (string) $it['password'], 'vpn_password' => (string) $it['vpn_password'],
                    'notes_loaded' => '0',
                ];
                Vault::save($input);
                $res['update']++;
                continue;
            }
            Vault::save($input + [
                'category' => (string) $it['username'] !== '' ? 'Microsoft 365' : '',
                'username' => $it['username'], 'ref' => $it['ref'], 'branch' => $it['branch'],
                'admission' => $it['admission'], 'dismissal' => $it['dismissal'],
                'protheus_user' => $it['protheus_user'], 'vpn_user' => $it['vpn_user'],
                'password' => $it['password'], 'vpn_password' => $it['vpn_password'],
            ]);
            $res['new']++;
        }
        self::clear();
        return $res;
    }
}
