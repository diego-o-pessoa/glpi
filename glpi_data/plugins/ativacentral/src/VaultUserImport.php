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
            [$items, $recovered] = self::readItems($path, $ext, pathinfo($name, PATHINFO_FILENAME));
        } finally {
            @unlink($path);
        }
        [$items, $dups] = self::dedupe($items);
        $items = self::withProtheusDismissal($items);
        [$items, $recReport] = self::distributeRecovered($items, $recovered);
        $_SESSION[self::SESSION_KEY] = (string) (new GLPIKey())->encrypt((string) json_encode([
            'file' => $name, 'items' => $items, 'dups' => $dups, 'recovered' => $recReport,
        ]));
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} usuarios e linhas da aba Recuperados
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
        $recovered = [];
        $seenTabs = [];
        foreach ($book->getAllSheets() as $sheet) {
            // CSV nao tem abas: usa o nome do arquivo
            $tab = $ext === 'csv' ? $fileName : trim($sheet->getTitle());
            $isTodos = self::norm($tab) === 'todos';
            $data = $sheet->toArray(null, true, false, false);
            if (str_starts_with(self::norm($tab), 'recuperad')) {
                $recovered = array_merge($recovered, self::readRecovered($data, $tab));
                continue;
            }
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
            // So nome + VPN + senha da VPN = aba dos recuperados (com outro nome)
            if ($best >= 0 && array_diff(array_values($map), ['name', 'vpn_user', 'vpn_password']) === []) {
                $best = -1;
            }
            if ($best < 0) {
                // Aba sem as colunas dos usuarios: pode ser a dos recuperados com
                // outro nome (ou CSV); vale se tiver a coluna com os usuarios atv.
                $rec = self::readRecovered($data, $tab, true);
                if ($rec !== []) {
                    $recovered = array_merge($recovered, $rec);
                } else {
                    $first = array_values(array_filter(array_map(static fn ($v) => self::text($v), (array) ($data[array_key_first($data) ?? 0] ?? []))));
                    $seenTabs[] = '"' . $tab . '"' . ($first !== [] ? ' (' . implode(', ', array_slice($first, 0, 6)) . ')' : ' (vazia)');
                }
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
        if ($items === [] && $recovered === []) {
            throw new \InvalidArgumentException('Não achei usuários na planilha. Precisa de uma aba com Nome e as colunas dos usuários (Protheus, VPN, MS365...) ou uma aba Recuperados com o usuário da VPN (atv.…) e a senha. Abas lidas: ' . implode('; ', $seenTabs) . '.');
        }
        return [$items, $recovered];
    }

    /**
     * Aba Recuperados: nome, usuario da VPN (atv....) e senha. Cabecalho pelo
     * nome: "senha" = senha, "usuario"/"vpn"/"login" = usuario, "nome" = nome;
     * sem cabecalho, colunas na ordem nome, usuario, senha.
     *
     * @param array<int, array<int|string, mixed>> $data
     * @return list<array{line: int, name: string, vpn_user: string, vpn_password: string}>
     */
    private static function readRecovered(array $data, string $tab, bool $strict = false): array
    {
        $map = [];
        $start = 0;
        foreach (array_slice($data, 0, 10, true) as $i => $row) {
            $m = [];
            foreach ((array) $row as $c => $label) {
                $h = is_string($label) ? self::norm($label) : '';
                if ($h === '') {
                    continue;
                }
                $key = str_contains($h, 'senha') ? 'vpn_password' : (preg_match('/usuario|vpn|login/', $h) === 1 ? 'vpn_user' : ($h === 'nome' || str_contains($h, 'nome') ? 'name' : null));
                if ($key !== null && !in_array($key, $m, true)) {
                    $m[$c] = $key;
                }
            }
            if (in_array('vpn_user', $m, true) && in_array('vpn_password', $m, true)) {
                $map = $m;
                $start = (int) $i + 1;
                break;
            }
        }
        // Sem cabecalho reconhecido: acha a coluna dos usuarios pelo conteudo
        // (a maioria comeca com "atv."); a senha e a coluna seguinte e o nome a
        // coluna antes com texto
        if ($map === [] || $strict) {
            $count = [];
            $filled = [];
            foreach ($data as $row) {
                foreach ((array) $row as $c => $v) {
                    $t = self::text($v);
                    if ($t === '') {
                        continue;
                    }
                    $filled[$c] = ($filled[$c] ?? 0) + 1;
                    if (preg_match('/^atv\.\S+$/i', $t) === 1) {
                        $count[$c] = ($count[$c] ?? 0) + 1;
                    }
                }
            }
            arsort($count);
            $userCol = array_key_first($count);
            if ($userCol === null || $count[$userCol] < 1 || ($strict && $count[$userCol] * 2 < ($filled[$userCol] ?? 0))) {
                return [];
            }
            if (!in_array('vpn_user', $map, true) || !in_array('vpn_password', $map, true)) {
                $cols = array_keys($filled);
                sort($cols);
                $pos = array_search($userCol, $cols, true);
                $map = [$userCol => 'vpn_user'];
                if (isset($cols[$pos + 1])) {
                    $map[$cols[$pos + 1]] = 'vpn_password';
                }
                if ($pos > 0) {
                    $map[$cols[$pos - 1]] = 'name';
                }
                $start = 0;
            }
        }
        $out = [];
        foreach (array_slice($data, $start, null, true) as $i => $row) {
            $r = ['name' => '', 'vpn_user' => '', 'vpn_password' => ''];
            foreach ($map as $c => $key) {
                $r[$key] = self::text($row[$c] ?? null);
            }
            if ($r['vpn_user'] === '' || $r['vpn_password'] === '') {
                continue;
            }
            // Linha de titulo quando a coluna foi achada pelo conteudo
            if (!str_contains($r['vpn_user'], '.') && preg_match('/^(usuario|login|vpn|user)/', self::norm($r['vpn_user'])) === 1) {
                continue;
            }
            $out[] = ['line' => (int) $i + 1, 'tab' => $tab] + $r;
        }
        return $out;
    }

    /** Nome para comparar: sem acento, sem " - Ativa Locacao", espacos unicos. */
    private static function personKey(string $name): string
    {
        $name = (string) preg_replace('/\s*[-–—]\s*ativa\s+loca[cç][aã]o\s*$/iu', '', $name);
        $n = self::norm($name);
        $n = strtr($n, ['è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', $n)) === '' ? '' : trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', $n)));
    }

    /** A linha $a e mais recente que $b? Data de admissao; sem data, a linha mais abaixo da mesma aba; entre abas sem data, a que nao e "todos". */
    private static function newer(array $a, array $b): bool
    {
        $da = (string) $a['admission'];
        $db = (string) $b['admission'];
        if ($da !== '' && $db !== '' && $da !== $db) {
            return $da > $db;
        }
        if (($da !== '') !== ($db !== '')) {
            return $da !== '';
        }
        if ($a['sheet'] === $b['sheet']) {
            return (int) $a['line'] > (int) $b['line'];
        }
        return self::norm((string) $b['sheet']) === 'todos';
    }

    /**
     * Uma linha por pessoa (mesmo nome, e-mail do MS 365 ou usuario da VPN, em
     * qualquer aba): fica a mais recente.
     *
     * @param list<array<string, mixed>> $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function dedupe(array $items): array
    {
        $parent = array_keys($items);
        $find = static function (int $i) use (&$parent, &$find): int {
            return $parent[$i] === $i ? $i : ($parent[$i] = $find($parent[$i]));
        };
        $owner = [];
        foreach ($items as $i => $it) {
            $keys = [];
            if (($n = self::personKey((string) $it['name'])) !== '') {
                $keys[] = 'n|' . $n;
            }
            if (trim((string) $it['username']) !== '') {
                $keys[] = 'u|' . mb_strtolower(trim((string) $it['username']));
            }
            if (trim((string) $it['vpn_user']) !== '') {
                $keys[] = 'v|' . mb_strtolower(trim((string) $it['vpn_user']));
            }
            foreach ($keys as $k) {
                if (isset($owner[$k])) {
                    $parent[$find($i)] = $find($owner[$k]);
                } else {
                    $owner[$k] = $i;
                }
            }
        }
        $best = [];
        foreach ($items as $i => $it) {
            $g = $find($i);
            if (!isset($best[$g]) || self::newer($it, $items[$best[$g]])) {
                $best[$g] = $i;
            }
        }
        $keep = array_flip($best);
        $kept = [];
        $dups = [];
        foreach ($items as $i => $it) {
            if (isset($keep[$i])) {
                $kept[] = $it;
                continue;
            }
            $w = $items[$best[$find($i)]];
            $dups[] = [
                'sheet' => (string) $it['sheet'], 'line' => (int) $it['line'], 'name' => (string) $it['name'],
                'kept'  => $w['sheet'] . ', linha ' . $w['line'] . ($w['admission'] !== '' ? ' (admissão ' . date('d/m/Y', strtotime((string) $w['admission'])) . ')' : ''),
            ];
        }
        return [$kept, $dups];
    }

    /**
     * Aba Recuperados: cada VPN vai para quem esta sem VPN. Casa pelo e-mail
     * (atv. + inicio do e-mail do MS 365), senao pelo nome; primeiro nas linhas
     * da planilha, depois nos usuarios ja no cofre sem VPN (entram so com a VPN).
     *
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $recovered
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function distributeRecovered(array $items, array $recovered): array
    {
        global $DB;
        if ($recovered === []) {
            return [$items, []];
        }
        $local = static fn (string $mail): string => mb_strtolower(trim(explode('@', $mail)[0]));
        $vpnLocal = static fn (string $vpn): string => (string) preg_replace('/^atv\./', '', mb_strtolower(trim($vpn)));
        $used = [];
        foreach ($items as $it) {
            if (trim((string) $it['vpn_user']) !== '') {
                $used[mb_strtolower(trim((string) $it['vpn_user']))] = true;
            }
        }
        // Usuarios ja no cofre sem VPN (fora da planilha)
        $vault = [];
        if (Vault::ensureTables()) {
            // Repetidos no cofre contam como uma pessoa so (o registro que vai ficar);
            // se alguma copia ja tem VPN, a pessoa ja tem VPN
            $skip = [];
            foreach (self::duplicates() as $g) {
                foreach ($g['others'] as $o) {
                    $skip[$o] = true;
                }
                foreach ($g['rows'] as $gr) {
                    if (trim((string) ($gr['vpn_user'] ?? '')) !== '') {
                        $skip[$g['keep']] = true;
                    }
                }
            }
            foreach ($DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['kind' => 'user']]) as $r) {
                if (isset($skip[(int) $r['id']])) {
                    if (trim((string) ($r['vpn_user'] ?? '')) !== '') {
                        $used[mb_strtolower(trim((string) $r['vpn_user']))] = true;
                    }
                    continue;
                }
                if (trim((string) ($r['vpn_user'] ?? '')) !== '') {
                    $used[mb_strtolower(trim((string) $r['vpn_user']))] = true;
                } else {
                    $vault[] = $r;
                }
            }
        }
        $report = [];
        foreach ($recovered as $rec) {
            $user = trim((string) $rec['vpn_user']);
            $base = ['line' => (int) $rec['line'], 'name' => (string) $rec['name'], 'vpn_user' => $user];
            if (isset($used[mb_strtolower($user)])) {
                $report[] = $base + ['to' => '', 'why' => 'Esse usuário de VPN já está com alguém.'];
                continue;
            }
            $match = static function (array $cands, callable $getMail, callable $getName, callable $free) use ($rec, $local, $vpnLocal): array {
                $byMail = [];
                $byName = [];
                $key = self::personKey((string) $rec['name']);
                foreach ($cands as $i => $c) {
                    if (!$free($c)) {
                        continue;
                    }
                    if (($m = (string) $getMail($c)) !== '' && $local($m) === $vpnLocal((string) $rec['vpn_user'])) {
                        $byMail[] = $i;
                    }
                    if ($key !== '' && self::personKey((string) $getName($c)) === $key) {
                        $byName[] = $i;
                    }
                }
                return count($byMail) === 1 ? [$byMail[0], 'e-mail'] : (count($byName) === 1 ? [$byName[0], 'nome'] : [null, count($byMail) + count($byName) > 1 ? 'mais de um' : '']);
            };
            [$i, $how] = $match(
                $items,
                static fn ($c) => (string) $c['username'],
                static fn ($c) => (string) $c['name'],
                static fn ($c) => trim((string) $c['vpn_user']) === ''
            );
            if ($i !== null) {
                $items[$i]['vpn_user'] = $user;
                $items[$i]['vpn_password'] = (string) $rec['vpn_password'];
                $items[$i]['vpn_from'] = 'Recuperados, linha ' . $rec['line'];
                $used[mb_strtolower($user)] = true;
                $report[] = $base + ['to' => $items[$i]['name'] . ' (' . $items[$i]['sheet'] . ')', 'why' => 'Pelo ' . $how . '.'];
                continue;
            }
            $ambiguous = $how === 'mais de um';
            [$j, $how2] = $match(
                $vault,
                static fn ($c) => (string) $c['username'],
                static fn ($c) => (string) $c['name'],
                static fn ($c) => trim((string) ($c['vpn_user'] ?? '')) === ''
            );
            if ($j !== null && !$ambiguous) {
                $v = $vault[$j];
                $vault[$j]['vpn_user'] = $user;
                $items[] = [
                    'sheet' => (string) ($v['sheet'] ?? ''), 'line' => 0, 'name' => (string) $v['name'], 'ref' => (string) $v['ref'],
                    'branch' => '', 'admission' => '', 'dismissal' => '', 'protheus_user' => '', 'username' => (string) $v['username'],
                    'password' => '', 'vpn_user' => $user, 'vpn_password' => (string) $rec['vpn_password'],
                    'vpn_from' => 'Recuperados, linha ' . $rec['line'], 'only_vpn' => true, 'vault_id' => (int) $v['id'],
                ];
                $used[mb_strtolower($user)] = true;
                $report[] = $base + ['to' => $v['name'] . ' (já no cofre)', 'why' => 'Pelo ' . $how2 . '.'];
                continue;
            }
            $report[] = $base + ['to' => '', 'why' => ($ambiguous || $how2 === 'mais de um') ? 'Mais de uma pessoa sem VPN bate com esse nome/e-mail.' : 'Ninguém sem VPN com esse nome ou e-mail.'];
        }
        return [$items, $report];
    }

    /**
     * Matricula, filial, admissao e demissao pelo registro mais recente da pessoa no Protheus (Ativa Usuarios configurado).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function withProtheusDismissal(array $items): array
    {
        $idx = self::protheusIndex();
        if ($idx === null) {
            return $items;
        }
        foreach ($items as &$it) {
            $rec = self::protheusLatest($idx, (string) $it['ref'], (string) $it['branch'], (string) $it['name']);
            if ($rec === null) {
                continue;
            }
            // Registro mais recente da pessoa (promovido/transferido ganha outra matricula)
            $it['ref'] = $rec['registration'];
            $it['branch'] = $rec['branch_code'];
            if ($rec['admission'] !== '') {
                $it['admission'] = $rec['admission'];
            }
            $it['dismissal'] = $rec['dismissal'];
            $it['from_protheus'] = true;
        }
        unset($it);
        return $items;
    }

    /**
     * Registros do Protheus indexados por matricula (sem zeros a esquerda) e CPF;
     * null sem Protheus configurado ou fora do ar.
     *
     * @return array{rows: list<array<string, mixed>>, mat: array<string, list<int>>, cpf: array<string, list<int>>}|null
     */
    private static function protheusIndex(): ?array
    {
        $p = '\\GlpiPlugin\\Ativausuarios\\Protheus';
        $c = '\\GlpiPlugin\\Ativausuarios\\UsersConfig';
        if (!class_exists($p) || !class_exists($c) || !$c::protheusConfigured() || !$p::driverReady() || !method_exists($p, 'people')) {
            return null;
        }
        try {
            $rows = $p::people();
        } catch (\Throwable $e) {
            return null;
        }
        $idx = ['rows' => $rows, 'mat' => [], 'cpf' => []];
        foreach ($rows as $i => $r) {
            $idx['mat'][ltrim((string) $r['registration'], '0')][] = $i;
            if ((string) $r['cpf'] !== '') {
                $idx['cpf'][(string) $r['cpf']][] = $i;
            }
        }
        return $idx;
    }

    /**
     * Registro mais recente da pessoa no Protheus: acha o registro pela matricula
     * (filial e primeiro nome desempatam; matricula se repete entre filiais e e
     * reaproveitada) e segue o CPF ate o ultimo registro. Se ha registro ativo,
     * vale o ativo mais recente (sem demissao): promovido/transferido nao e desligado.
     *
     * @return array<string, mixed>|null
     */
    private static function protheusLatest(array $idx, string $ref, string $branch, string $name): ?array
    {
        $mat = ltrim(trim($ref), '0');
        if ($mat === '' || !isset($idx['mat'][$mat])) {
            return null;
        }
        $cands = array_map(static fn ($i) => $idx['rows'][$i], $idx['mat'][$mat]);
        $fil = (string) preg_replace('/\D/', '', $branch);
        if ($fil !== '' && count($cands) > 1) {
            $cands = array_values(array_filter($cands, static fn ($d) => str_starts_with((string) $d['branch_code'], $fil) || str_starts_with($fil, (string) $d['branch_code'])));
        }
        // mesmo primeiro nome: evita pegar outra pessoa com a matricula reaproveitada
        $first = explode(' ', self::personKey($name))[0] ?? '';
        if ($first !== '') {
            $cands = array_values(array_filter($cands, static fn ($d) => (explode(' ', self::personKey((string) $d['name']))[0] ?? '') === $first));
        }
        if (count($cands) !== 1) {
            return null;
        }
        $rec = $cands[0];
        $all = (string) $rec['cpf'] !== '' ? array_map(static fn ($i) => $idx['rows'][$i], $idx['cpf'][(string) $rec['cpf']] ?? []) : [$rec];
        $active = array_values(array_filter($all, static fn ($d) => !empty($d['active'])));
        $pool = $active !== [] ? $active : $all;
        usort($pool, static fn ($a, $b) => $active !== []
            ? strcmp((string) $b['admission'], (string) $a['admission'])
            : (strcmp((string) $b['dismissal'], (string) $a['dismissal']) ?: strcmp((string) $b['admission'], (string) $a['admission'])));
        return $pool[0] ?? $rec;
    }

    /**
     * Acerta os usuarios ja no cofre pelo Protheus: matricula, filial e admissao do
     * registro mais recente e demissao so se a pessoa nao tem registro ativo
     * (promovido aparecia como desligado). Devolve quantos mudaram, ou -1 sem Protheus.
     */
    public static function syncProtheus(): int
    {
        global $DB;
        $idx = self::protheusIndex();
        if ($idx === null || !Vault::ensureTables()) {
            return -1;
        }
        $n = 0;
        foreach ($DB->request(['SELECT' => ['id', 'name', 'ref', 'branch', 'admission', 'dismissal'], 'FROM' => Vault::TABLE, 'WHERE' => ['kind' => 'user', 'NOT' => ['ref' => '']]]) as $r) {
            $rec = self::protheusLatest($idx, (string) $r['ref'], (string) $r['branch'], (string) $r['name']);
            if ($rec === null) {
                continue;
            }
            $upd = [];
            if ((string) $r['ref'] !== (string) $rec['registration']) {
                $upd['ref'] = (string) $rec['registration'];
            }
            if ((string) $r['branch'] !== (string) $rec['branch_code']) {
                $upd['branch'] = (string) $rec['branch_code'];
            }
            if ((string) $rec['admission'] !== '' && (string) $r['admission'] !== (string) $rec['admission']) {
                $upd['admission'] = (string) $rec['admission'];
            }
            $dem = (string) $rec['dismissal'] !== '' ? (string) $rec['dismissal'] : null;
            if ((string) ($r['dismissal'] ?? '') !== (string) $dem) {
                $upd['dismissal'] = $dem;
            }
            if ($upd !== []) {
                $DB->update(Vault::TABLE, $upd, ['id' => (int) $r['id']]);
                $n++;
            }
        }
        return $n;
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
            // Uma pessoa so no cofre, em qualquer aba
            $sheet = '';
            foreach (self::keys($sheet, (string) $r['username'], (string) $r['ref'], (string) $r['name'], true) as $k) {
                $out[$k] ??= (int) $r['id'];
            }
        }
        return $out;
    }

    /**
     * Usuarios repetidos no cofre (mesma pessoa em mais de um registro): por
     * e-mail, VPN ou nome (nome so quando nao ha dois e-mails diferentes).
     * Fica o mais recente: admissao maior, depois aba que nao e "todos", depois o mais novo.
     *
     * @return list<array{keep: int, others: list<int>, rows: list<array<string, mixed>>}>
     */
    public static function duplicates(): array
    {
        global $DB;
        if (!Vault::ensureTables()) {
            return [];
        }
        $rows = [];
        foreach ($DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['kind' => 'user'], 'ORDER' => 'id']) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $parent = array_combine(array_keys($rows), array_keys($rows)) ?: [];
        $find = static function (int $i) use (&$parent, &$find): int {
            return $parent[$i] === $i ? $i : ($parent[$i] = $find($parent[$i]));
        };
        $union = static function (array $ids) use (&$parent, $find): void {
            for ($k = 1; $k < count($ids); $k++) {
                $parent[$find($ids[$k])] = $find($ids[0]);
            }
        };
        $byMail = [];
        $byVpn = [];
        $byName = [];
        foreach ($rows as $id => $r) {
            if (($m = mb_strtolower(trim((string) $r['username']))) !== '') {
                $byMail[$m][] = $id;
            }
            if (($v = mb_strtolower(trim((string) ($r['vpn_user'] ?? '')))) !== '') {
                $byVpn[$v][] = $id;
            }
            if (($n = self::personKey((string) $r['name'])) !== '') {
                $byName[$n][] = $id;
            }
        }
        foreach ($byMail as $ids) {
            $union($ids);
        }
        foreach ($byVpn as $ids) {
            $union($ids);
        }
        foreach ($byName as $ids) {
            $mails = array_unique(array_filter(array_map(static fn ($id) => mb_strtolower(trim((string) $rows[$id]['username'])), $ids)));
            if (count($mails) <= 1) {
                $union($ids);
            }
        }
        $groups = [];
        foreach ($rows as $id => $r) {
            $groups[$find($id)][] = $id;
        }
        $rank = static fn (array $r): string => ((string) ($r['admission'] ?? '') ?: '0000-00-00')
            . '|' . (self::norm((string) ($r['sheet'] ?? '')) === 'todos' || (string) ($r['sheet'] ?? '') === '' ? '1' : '2')
            . '|' . str_pad((string) $r['id'], 10, '0', STR_PAD_LEFT);
        $out = [];
        foreach ($groups as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            usort($ids, static fn ($a, $b) => strcmp($rank($rows[$b]), $rank($rows[$a])));
            $out[] = ['keep' => $ids[0], 'others' => array_slice($ids, 1), 'rows' => array_map(static fn ($id) => $rows[$id], $ids)];
        }
        return $out;
    }

    /**
     * Junta os repetidos: o registro que fica recebe o que falta nele (matricula,
     * datas, Protheus, VPN com a senha, MS 365 com a senha, observacoes) e os
     * outros saem do cofre. Nada se perde.
     */
    public static function mergeDuplicates(): int
    {
        global $DB;
        $n = 0;
        foreach (self::duplicates() as $g) {
            $rows = $g['rows'];
            $keep = $rows[0];
            $set = [];
            $empty = static fn ($v): bool => $v === null || trim((string) $v) === '';
            foreach (array_slice($rows, 1) as $o) {
                foreach (['ref', 'branch', 'admission', 'dismissal', 'protheus_user', 'category', 'url', 'notes'] as $f) {
                    if ($empty($set[$f] ?? $keep[$f] ?? null) && !$empty($o[$f] ?? null)) {
                        $set[$f] = $o[$f];
                    }
                }
                // Usuario e senha andam juntos
                foreach ([['vpn_user', 'vpn_password'], ['username', 'password']] as [$u, $pw]) {
                    if ($empty($set[$u] ?? $keep[$u] ?? null) && !$empty($o[$u] ?? null)) {
                        $set[$u] = $o[$u];
                        $set[$pw] = $o[$pw];
                    } elseif ($empty($set[$pw] ?? $keep[$pw] ?? null) && !$empty($o[$pw] ?? null)
                        && mb_strtolower(trim((string) ($set[$u] ?? $keep[$u] ?? ''))) === mb_strtolower(trim((string) $o[$u]))) {
                        $set[$pw] = $o[$pw];
                    }
                }
            }
            if ($set !== []) {
                $set['date_mod'] = date('Y-m-d H:i:s');
                $set['users_id_mod'] = (int) \Session::getLoginUserID();
                $DB->update(Vault::TABLE, $set, ['id' => (int) $keep['id']]);
                Vault::log((int) $keep['id'], 'update', (string) $keep['name']);
            }
            foreach ($g['others'] as $id) {
                VaultVpn::move((int) $id, (int) $keep['id']);
                $DB->delete(Vault::TABLE, ['id' => $id]);
                Vault::log($id, 'delete', (string) $keep['name'] . ' (repetido, juntado)');
                $n++;
            }
        }
        return $n;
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
            $sheet = '';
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
            $id = (int) ($it['vault_id'] ?? 0);
            // Para achar no cofre tambem vale o nome (registro antigo sem e-mail/matricula)
            $find = trim((string) $it['username']) === '' ? array_unique(array_merge($keys, [$sheet . '|n|' . self::norm((string) $it['name'])])) : $keys;
            foreach ($id > 0 ? [] : $find as $k) {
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
            $out[] = $id > 0 ? ['update', $id, 'Já está no cofre: atualiza só o que veio preenchido.', []] : ['new', 0, '', []];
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
        $counts = ['new' => 0, 'update' => 0, 'skip' => 0, 'remove' => array_sum(array_map(static fn ($g) => count($g['others']), self::duplicates()))];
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
                'vpn_from'      => (string) ($it['vpn_from'] ?? ''),
                'only_vpn'      => !empty($it['only_vpn']),
                'username'      => (string) $it['username'],
                'has_password'  => (string) $it['password'] !== '',
                'action'        => $action,
                'why'           => $why,
            ];
        }
        $rec = (array) ($data['recovered'] ?? []);
        return [
            'file' => (string) $data['file'], 'rows' => $rows, 'counts' => $counts, 'sheets' => $sheets,
            'dups' => (array) ($data['dups'] ?? []),
            'recovered' => $rec,
            'rec_ok' => count(array_filter($rec, static fn ($r) => $r['to'] !== '')),
        ];
    }

    /**
     * @return array{new: int, update: int, skip: int, removed: int}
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
        $res = ['new' => 0, 'update' => 0, 'skip' => 0, 'removed' => 0];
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
        // Mesma pessoa em mais de um registro do cofre: junta no mais recente
        $res['removed'] = self::mergeDuplicates();
        // Demissao/matricula pelo registro mais recente do Protheus (promovido nao e desligado)
        $res['synced'] = max(0, self::syncProtheus());
        self::clear();
        return $res;
    }
}
