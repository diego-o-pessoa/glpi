<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use RuntimeException;
use Throwable;

/**
 * Microsoft Graph (app-only, client credentials) com o app proprio do Ativa
 * Usuarios (Configuracoes) ou, sem ele, o do Ativa Workspace.
 * Permissoes de aplicativo necessarias no Entra (com consentimento do admin):
 * User.ReadWrite.All (criar conta e licenca), Organization.Read.All (licencas)
 * e Sites.ReadWrite.All (planilha do SharePoint); Files.ReadWrite.All para o
 * backup do OneDrive (ler o OneDrive de quem saiu e gravar no de destino).
 */
final class Graph
{
    private const LOGIN = 'https://login.microsoftonline.com';
    private const API = 'https://graph.microsoft.com/v1.0';
    private const CACHE_KEY = 'ativausuarios_licenses_v2';

    private static ?string $token = null;

    /** Nomes comerciais das licencas mais comuns (skuPartNumber). */
    public const NAMES = [
        'O365_BUSINESS_ESSENTIALS' => 'Microsoft 365 Business Basic',
        'M365_BUSINESS_BASIC'      => 'Microsoft 365 Business Basic',
        'O365_BUSINESS_PREMIUM'    => 'Microsoft 365 Business Standard',
        'SPB'                      => 'Microsoft 365 Business Premium',
        'O365_BUSINESS'            => 'Microsoft 365 Apps for Business',
        'SPE_E3'                   => 'Microsoft 365 E3',
        'ENTERPRISEPACK'           => 'Office 365 E3',
        'EXCHANGESTANDARD'         => 'Exchange Online (Plano 1)',
        'POWER_BI_PRO'             => 'Power BI Pro',
        'POWER_BI_STANDARD'        => 'Power BI (gratuito)',
        'FLOW_FREE'                => 'Power Automate (gratuito)',
        'POWERAPPS_DEV'            => 'Power Apps (desenvolvedor)',
        'CCIBOTS_PRIVPREV_VIRAL'   => 'Copilot Studio (avaliação)',
        'WACONEDRIVEENTERPRISE'    => 'OneDrive for Business (Plano 2)',
        'WINDOWS_STORE'            => 'Microsoft Store for Business',
        'TEAMS_EXPLORATORY'        => 'Teams Exploratory',
        'Microsoft_Teams_Exploratory_Dept' => 'Teams Exploratory',
    ];

    /** Mesma licenca com nomes diferentes: o Business Basic aparece como O365_BUSINESS_ESSENTIALS. */
    private const ALIASES = [
        ['O365_BUSINESS_ESSENTIALS', 'M365_BUSINESS_BASIC'],
    ];

    /** @return list<string> SKUs principais (configurados) com os nomes equivalentes */
    private static function mainSkus(): array
    {
        $main = UsersConfig::skus();
        foreach (self::ALIASES as $group) {
            if (array_intersect($group, $main) !== []) {
                $main = array_merge($main, $group);
            }
        }
        return array_values(array_unique($main));
    }

    public static function skuName(string $part): string
    {
        return self::NAMES[$part] ?? self::NAMES[strtoupper($part)] ?? str_replace('_', ' ', $part);
    }

    public static function configured(): bool
    {
        return UsersConfig::graphApp()[3] !== '';
    }

    private static function token(): string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        if (!self::configured()) {
            throw new RuntimeException('Microsoft Graph não configurado (Contas Microsoft > Configurações).');
        }
        [$tenant, $clientId, $secret] = UsersConfig::graphApp();
        $ch = curl_init(self::LOGIN . '/' . rawurlencode($tenant) . '/oauth2/v2.0/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => $clientId,
                'client_secret' => $secret,
                'scope'         => 'https://graph.microsoft.com/.default',
                'grant_type'    => 'client_credentials',
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Sem conexão com o login da Microsoft: ' . $error);
        }
        $data = json_decode((string) $raw, true);
        if ($status !== 200 || !isset($data['access_token'])) {
            $code = is_array($data) ? (string) ($data['error'] ?? '') : '';
            throw new RuntimeException('Não foi possível autenticar no Microsoft Graph' . ($code !== '' ? ' (' . mb_substr($code, 0, 60) . ')' : '') . '.');
        }
        return self::$token = (string) $data['access_token'];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function call(string $method, string $path, ?array $payload = null): array
    {
        $ch = curl_init(str_starts_with($path, 'https://') ? $path : self::API . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . self::token(),
                'Accept: application/json',
                'Content-Type: application/json',
            ],
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Sem conexão com o Microsoft Graph: ' . $error);
        }
        $data = json_decode((string) $raw, true);
        return [$status, is_array($data) ? $data : []];
    }

    /** Mensagem de erro do Graph, curta, para mostrar na tela. */
    private static function fail(string $what, int $status, array $body): RuntimeException
    {
        $msg = (string) ($body['error']['message'] ?? '');
        if ($status === 403) {
            $msg = 'sem permissão no Entra (confira as permissões do app e o consentimento do administrador)';
        }
        return new RuntimeException($what . ': ' . ($msg !== '' ? mb_substr($msg, 0, 300) : 'HTTP ' . $status));
    }

    /**
     * Licencas do tenant (subscribedSkus), guardadas 2 min no cache.
     *
     * @return list<array{sku_id: string, part: string, total: int, used: int, available: int, main: bool}>
     */
    public static function licenses(bool $fresh = false): array
    {
        global $GLPI_CACHE;
        if (!$fresh && isset($GLPI_CACHE)) {
            try {
                $cached = $GLPI_CACHE->get(self::CACHE_KEY);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // sem cache
            }
        }
        [$status, $body] = self::call('GET', '/subscribedSkus');
        if ($status !== 200) {
            throw self::fail('Licenças', $status, $body);
        }
        $main = self::mainSkus();
        $out = [];
        foreach ((array) ($body['value'] ?? []) as $sku) {
            $total = (int) ($sku['prepaidUnits']['enabled'] ?? 0);
            if ($total <= 0 || ($sku['capabilityStatus'] ?? 'Enabled') !== 'Enabled') {
                continue;
            }
            $part = (string) ($sku['skuPartNumber'] ?? '');
            $used = (int) ($sku['consumedUnits'] ?? 0);
            $out[] = [
                'sku_id'    => (string) ($sku['skuId'] ?? ''),
                'part'      => $part,
                'total'     => $total,
                'used'      => $used,
                'available' => max(0, $total - $used),
                'main'      => in_array(strtoupper($part), $main, true),
                'name'      => self::skuName($part),
                // Gratuitas/avaliacao (milhares de unidades): so poluem a tela
                'free'      => $total >= 10000 || preg_match('/FREE|VIRAL|TRIAL|_DEV$|STORE|EXPLORATORY|STANDARD$/', strtoupper($part)) === 1 && $part !== 'EXCHANGESTANDARD',
            ];
        }
        usort($out, static fn ($a, $b) => [$b['main'], $a['part']] <=> [$a['main'], $b['part']]);
        if (isset($GLPI_CACHE)) {
            try {
                $GLPI_CACHE->set(self::CACHE_KEY, $out, 120);
            } catch (Throwable) {
                // sem cache
            }
        }
        return $out;
    }

    public static function forgetLicenses(): void
    {
        global $GLPI_CACHE;
        try {
            $GLPI_CACHE?->delete(self::CACHE_KEY);
        } catch (Throwable) {
            // sem cache
        }
    }

    /**
     * Resumo das licencas principais (Business Basic) para telas e onboarding.
     * Nunca lanca: sem Graph/erro = 'ok' false.
     *
     * @return array{ok: bool, available: int, total: int, sku_id: string, part: string, error: string}
     */
    public static function mainLicense(): array
    {
        $res = ['ok' => false, 'available' => 0, 'total' => 0, 'used' => 0, 'sku_id' => '', 'part' => '', 'name' => '', 'error' => ''];
        try {
            foreach (self::licenses() as $l) {
                if (!$l['main']) {
                    continue;
                }
                if ($res['sku_id'] === '' || ($res['available'] <= 0 && $l['available'] > 0)) {
                    $res['sku_id'] = $l['sku_id'];
                    $res['part'] = $l['part'];
                    $res['name'] = $l['name'] ?? self::skuName($l['part']);
                }
                $res['used'] += $l['used'];
                $res['available'] += $l['available'];
                $res['total'] += $l['total'];
            }
            $res['ok'] = $res['sku_id'] !== '';
            if (!$res['ok']) {
                $res['error'] = 'Licença ' . implode(' / ', UsersConfig::skus()) . ' não encontrada no tenant (confira em Configurações › Licenças usadas).';
            }
        } catch (Throwable $e) {
            $res['error'] = $e->getMessage();
        }
        return $res;
    }

    /** @return array<string, mixed>|null */
    public static function findUser(string $upn): ?array
    {
        [$status, $body] = self::call('GET', '/users/' . rawurlencode($upn) . '?$select=id,displayName,userPrincipalName,accountEnabled');
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw self::fail('Consultar conta', $status, $body);
        }
        return $body;
    }

    /** Cria a conta e devolve o id. */
    public static function createUser(string $displayName, string $first, string $last, string $upn, string $password, string $jobTitle): string
    {
        $payload = [
            'accountEnabled'    => true,
            'displayName'       => $displayName,
            'mailNickname'      => explode('@', $upn)[0],
            'userPrincipalName' => $upn,
            'givenName'         => $first,
            'surname'           => $last,
            'usageLocation'     => 'BR',
            'passwordProfile'   => [
                'forceChangePasswordNextSignIn' => UsersConfig::get('force_change') === '1',
                'password'                      => $password,
            ],
        ];
        if ($jobTitle !== '') {
            $payload['jobTitle'] = mb_substr($jobTitle, 0, 128);
        }
        [$status, $body] = self::call('POST', '/users', $payload);
        if ($status !== 201 || empty($body['id'])) {
            throw self::fail('Criar conta', $status, $body);
        }
        return (string) $body['id'];
    }

    public static function assignLicense(string $userId, string $skuId): void
    {
        [$status, $body] = self::call('POST', '/users/' . rawurlencode($userId) . '/assignLicense', [
            'addLicenses'    => [['skuId' => $skuId, 'disabledPlans' => []]],
            'removeLicenses' => [],
        ]);
        self::forgetLicenses();
        if ($status !== 200) {
            throw self::fail('Atribuir licença', $status, $body);
        }
    }

    private static function sheetPath(): string
    {
        return '/sites/' . rawurlencode(UsersConfig::get('sp_site_id'))
            . '/drives/' . rawurlencode(UsersConfig::get('sp_drive_id'))
            . '/items/' . rawurlencode(UsersConfig::get('sp_item_id'))
            . '/workbook/worksheets/' . rawurlencode(UsersConfig::get('sp_sheet'));
    }

    /** Colunas da conta na planilha, para as mensagens */
    private const SHEET_LABELS = ['name' => 'Nome', 'protheus' => 'Protheus', 'vpn' => 'VPN', 'upn' => 'MS365', 'password' => 'Senha MS365'];

    /** Qual dado vai na coluna, pelo titulo dela ('' = nao mexer); $prev = coluna anterior (titulo so "Senha"). */
    private static function sheetColumn(string $title, string $prev): string
    {
        $t = trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(Names::ascii($title))));
        $ms = preg_match('/365|microsoft|office|e ?mail/', $t) === 1;
        if (str_contains($t, 'senha')) {
            return str_contains($t, 'vpn') ? 'vpn_password' : ($ms ? 'password' : ($t === 'senha' ? ['vpn' => 'vpn_password', 'upn' => 'password'][$prev] ?? '' : ''));
        }
        return match (true) {
            preg_match('/^ip\b/', $t) === 1   => '',
            str_contains($t, 'protheus')      => 'protheus',
            str_contains($t, 'vpn')           => 'vpn',
            $ms                               => 'upn',
            str_contains($t, 'matricula')     => 'registration',
            str_contains($t, 'filial')        => 'branch_code',
            str_contains($t, 'admissao')      => 'admission',
            preg_match('/^(nome|colaborador)\b/', $t) === 1 => 'name',
            default                           => '',
        };
    }

    /**
     * Le a aba e acha o cabecalho (primeira linha com a coluna Nome).
     *
     * @return array{rows: list<list<mixed>>, col0: int, row0: int, header: int, cols: array<string, int>}
     */
    private static function sheetRead(): array
    {
        if (!UsersConfig::sheetConfigured()) {
            throw new RuntimeException('Planilha do SharePoint não configurada.');
        }
        [$status, $body] = self::call('GET', self::sheetPath() . '/usedRange?$select=address,values');
        if ($status !== 200) {
            throw self::fail('Ler a planilha', $status, $body);
        }
        $rows = array_map(static fn ($r) => array_values((array) $r), array_values((array) ($body['values'] ?? [])));
        // A area usada pode nao comecar em A1 ("todos!B2:M90")
        $col0 = 0;
        $row0 = 1;
        if (preg_match('/(?:^|!)\$?([A-Z]+)\$?(\d+)/', (string) ($body['address'] ?? ''), $m) === 1) {
            foreach (str_split($m[1]) as $c) {
                $col0 = $col0 * 26 + ord($c) - 64;
            }
            $col0--;
            $row0 = (int) $m[2];
        }
        foreach (array_slice($rows, 0, 10) as $h => $row) {
            $cols = [];
            $prev = '';
            foreach ($row as $i => $cell) {
                $prev = self::sheetColumn((string) $cell, $prev);
                if ($prev !== '' && !isset($cols[$prev])) {
                    $cols[$prev] = $i;
                }
            }
            if (isset($cols['name']) && count($cols) > 1) {
                return ['rows' => $rows, 'col0' => $col0, 'row0' => $row0, 'header' => $h, 'cols' => $cols];
            }
        }
        throw new RuntimeException('Não achei o cabeçalho (coluna Nome) na aba "' . UsersConfig::get('sp_sheet') . '" da planilha.');
    }

    private static function letter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    /**
     * Conta na planilha: cada dado na coluna do titulo dele. Se a linha da conta ja
     * existe (mesmo e-mail) so completa o que esta vazio; senao, primeira linha vazia.
     * As outras colunas nao sao tocadas.
     *
     * @param array<string, string> $data name, upn, password, protheus, vpn, registration, branch_code, admission
     * @return array{row: int, missing: list<string>, filled: int} missing = colunas que a aba nao tem
     */
    public static function saveSheetRow(array $data): array
    {
        $s = self::sheetRead();
        $at = null;
        $empty = count($s['rows']);
        foreach ($s['rows'] as $i => $row) {
            if ($i <= $s['header']) {
                continue;
            }
            $cells = array_map(static fn ($c) => mb_strtolower(trim((string) $c)), $row);
            if (in_array(mb_strtolower($data['upn']), $cells, true)) {
                $at = $i;
                break;
            }
            if ($empty === count($s['rows']) && implode('', $cells) === '') {
                $empty = $i;
            }
        }
        $current = $at !== null ? $s['rows'][$at] : [];
        $at ??= $empty;
        $width = max(array_map('count', $s['rows']));
        // null = o Excel deixa a celula como esta
        $values = array_fill(0, $width, null);
        // Antes a VPN ia numa coluna fixa: tira o que ficou no lugar errado
        foreach ($current as $i => $cell) {
            if ($data['vpn'] !== '' && trim((string) $cell) === $data['vpn'] && $i !== ($s['cols']['vpn'] ?? -1)) {
                $values[$i] = '';
                $current[$i] = '';
            }
        }
        $filled = 0;
        foreach ($s['cols'] as $key => $i) {
            $v = (string) ($data[$key] ?? '');
            if ($v === '' || trim((string) ($current[$i] ?? '')) !== '') {
                continue;
            }
            // Apostrofo = texto: senha com = ou + nao vira formula e matricula nao perde os zeros
            $values[$i] = preg_match('/^(?:[=+\-@\']|0\d+$)/', $v) === 1 || $key === 'password' ? "'" . $v : $v;
            $filled++;
        }
        $n = $s['row0'] + $at;
        if (array_filter($values, static fn ($v) => $v !== null) !== []) {
            $range = self::letter($s['col0']) . $n . ':' . self::letter($s['col0'] + $width - 1) . $n;
            [$status, $body] = self::call('PATCH', self::sheetPath() . "/range(address='{$range}')", ['values' => [$values]]);
            if ($status !== 200) {
                throw self::fail('Gravar na planilha', $status, $body);
            }
        }
        return ['row' => $n, 'missing' => array_values(array_diff_key(self::SHEET_LABELS, $s['cols'])), 'filled' => $filled];
    }

    /**
     * Todas as contas do tenant com as licencas atribuidas (cache de 5 min).
     *
     * @return list<array{id: string, name: string, upn: string, mail: string, enabled: bool, created: string, skus: list<string>}>
     */
    public static function allUsers(bool $fresh = false): array
    {
        global $GLPI_CACHE;
        $key = 'ativausuarios_users_v2';
        if (!$fresh && isset($GLPI_CACHE)) {
            try {
                $cached = $GLPI_CACHE->get($key);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // sem cache
            }
        }
        $out = [];
        $url = '/users?$select=id,displayName,userPrincipalName,mail,accountEnabled,assignedLicenses,createdDateTime&$top=999';
        while ($url !== '') {
            [$status, $body] = self::call('GET', $url);
            if ($status !== 200) {
                throw self::fail('Listar as contas', $status, $body);
            }
            foreach ((array) ($body['value'] ?? []) as $u) {
                $out[] = [
                    'id'      => (string) ($u['id'] ?? ''),
                    'name'    => (string) ($u['displayName'] ?? ''),
                    'upn'     => mb_strtolower((string) ($u['userPrincipalName'] ?? '')),
                    'mail'    => mb_strtolower((string) ($u['mail'] ?? '')),
                    'enabled' => (bool) ($u['accountEnabled'] ?? false),
                    'created' => substr((string) ($u['createdDateTime'] ?? ''), 0, 10),
                    'skus'    => array_values(array_filter(array_map(static fn ($l) => (string) ($l['skuId'] ?? ''), (array) ($u['assignedLicenses'] ?? [])))),
                ];
            }
            $url = (string) ($body['@odata.nextLink'] ?? '');
        }
        if (isset($GLPI_CACHE)) {
            try {
                $GLPI_CACHE->set($key, $out, 300);
            } catch (Throwable) {
                // sem cache
            }
        }
        return $out;
    }

    public static function forgetUsers(): void
    {
        global $GLPI_CACHE;
        try {
            $GLPI_CACHE?->delete('ativausuarios_users_v2');
        } catch (Throwable) {
            // sem cache
        }
    }

    /** Nome comercial de cada licenca do tenant pelo skuId. @return array<string, string> */
    public static function skuNames(): array
    {
        $out = [];
        foreach (self::licenses() as $l) {
            $out[$l['sku_id']] = (string) ($l['name'] ?? self::skuName($l['part']));
        }
        return $out;
    }

    /** Licencas gratuitas/avaliacao do tenant (nao ocupam licenca paga). @return array<string, bool> */
    public static function skuFree(): array
    {
        $out = [];
        foreach (self::licenses() as $l) {
            if (!empty($l['free'])) {
                $out[$l['sku_id']] = true;
            }
        }
        return $out;
    }

    /**
     * Tira todas as licencas atribuidas direto a conta (as herdadas de grupo
     * so saem tirando a pessoa do grupo). Devolve os nomes das licencas tiradas.
     *
     * @return list<string>
     */
    public static function removeLicenses(string $upn): array
    {
        [$status, $body] = self::call('GET', '/users/' . rawurlencode($upn) . '?$select=id,licenseAssignmentStates');
        if ($status !== 200) {
            throw self::fail('Consultar a conta', $status, $body);
        }
        $direct = [];
        $group = 0;
        foreach ((array) ($body['licenseAssignmentStates'] ?? []) as $st) {
            $sku = (string) ($st['skuId'] ?? '');
            if ($sku === '') {
                continue;
            }
            if (!empty($st['assignedByGroup'])) {
                $group++;
            } else {
                $direct[$sku] = true;
            }
        }
        if ($direct === []) {
            throw new RuntimeException($group > 0
                ? 'As licenças dessa conta vêm de um grupo: tire a pessoa do grupo no Entra.'
                : 'A conta já está sem licença.');
        }
        [$status, $body] = self::call('POST', '/users/' . rawurlencode($upn) . '/assignLicense', [
            'addLicenses'    => [],
            'removeLicenses' => array_keys($direct),
        ]);
        self::forgetLicenses();
        self::forgetUsers();
        if ($status !== 200) {
            throw self::fail('Tirar a licença', $status, $body);
        }
        $names = self::skuNames();
        return array_map(static fn ($sku) => $names[$sku] ?? $sku, array_keys($direct));
    }

    /**
     * OneDrive de uma pessoa: id, espaco usado, nome.
     *
     * @return array{id: string, used: int, name: string, upn: string}
     */
    public static function drive(string $upn): array
    {
        $user = self::findUser($upn);
        if ($user === null) {
            throw new RuntimeException('Conta ' . $upn . ' não existe na Microsoft.');
        }
        [$status, $body] = self::call('GET', '/users/' . rawurlencode($upn) . '/drive?$select=id,quota');
        if ($status === 404) {
            throw new RuntimeException($upn . ' não tem OneDrive (sem licença com OneDrive ou nunca foi aberto).');
        }
        if ($status !== 200) {
            throw self::fail('OneDrive de ' . $upn, $status, $body);
        }
        return [
            'id'   => (string) ($body['id'] ?? ''),
            'used' => (int) ($body['quota']['used'] ?? 0),
            'name' => (string) ($user['displayName'] ?? $upn),
            'upn'  => (string) ($user['userPrincipalName'] ?? $upn),
        ];
    }

    /**
     * Itens de uma pasta do OneDrive (raiz por padrao), com todas as paginas.
     *
     * @return list<array{id: string, name: string, size: int, folder: bool}>
     */
    public static function driveChildren(string $driveId, string $itemId = 'root'): array
    {
        $out = [];
        $url = '/drives/' . rawurlencode($driveId) . ($itemId === 'root' ? '/root' : '/items/' . rawurlencode($itemId)) . '/children?$select=id,name,size,folder,file,package&$top=200';
        while ($url !== '') {
            [$status, $body] = self::call('GET', $url);
            if ($status !== 200) {
                throw self::fail('Listar o OneDrive', $status, $body);
            }
            foreach ((array) ($body['value'] ?? []) as $it) {
                $out[] = [
                    'id'     => (string) ($it['id'] ?? ''),
                    'name'   => (string) ($it['name'] ?? ''),
                    'size'   => (int) ($it['size'] ?? 0),
                    'folder' => isset($it['folder']),
                ];
            }
            $url = (string) ($body['@odata.nextLink'] ?? '');
        }
        return $out;
    }

    /** Cria a pasta (ou devolve a que ja existe com o mesmo nome) e devolve o id. */
    public static function ensureFolder(string $driveId, string $parentId, string $name): string
    {
        $base = '/drives/' . rawurlencode($driveId) . ($parentId === 'root' ? '/root' : '/items/' . rawurlencode($parentId));
        [$status, $body] = self::call('GET', $base . ':/' . rawurlencode($name) . ':?$select=id,folder');
        if ($status === 200 && isset($body['folder'])) {
            return (string) $body['id'];
        }
        [$status, $body] = self::call('POST', $base . '/children', [
            'name' => $name,
            'folder' => new \stdClass(),
            '@microsoft.graph.conflictBehavior' => 'rename',
        ]);
        if ($status !== 200 && $status !== 201) {
            throw self::fail('Criar a pasta ' . $name, $status, $body);
        }
        return (string) ($body['id'] ?? '');
    }

    /**
     * Copia um item (arquivo ou pasta inteira) para outra pasta, em outro OneDrive.
     * A copia roda na Microsoft; devolve o endereco para acompanhar o andamento.
     */
    public static function copyItem(string $srcDrive, string $itemId, string $destDrive, string $destFolder): string
    {
        $location = '';
        $ch = curl_init(self::API . '/drives/' . rawurlencode($srcDrive) . '/items/' . rawurlencode($itemId) . '/copy?@microsoft.graph.conflictBehavior=rename');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['parentReference' => ['driveId' => $destDrive, 'id' => $destFolder]]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . self::token(), 'Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Sem conexão com o Microsoft Graph: ' . $error);
        }
        if ($status !== 202 || $location === '') {
            $body = json_decode((string) $raw, true);
            throw self::fail('Copiar', $status, is_array($body) ? $body : []);
        }
        return $location;
    }

    /**
     * Andamento de uma copia (endereco devolvido por copyItem; nao leva o token).
     *
     * @return array{status: string, pct: float, error: string}
     *   status: running, done, failed, gone (endereco expirou)
     */
    public static function copyStatus(string $monitor): array
    {
        $ch = curl_init($monitor);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) {
            return ['status' => 'running', 'pct' => 0.0, 'error' => ''];
        }
        if ($status === 303) {
            return ['status' => 'done', 'pct' => 100.0, 'error' => ''];
        }
        if ($status === 404 || $status === 410) {
            return ['status' => 'gone', 'pct' => 0.0, 'error' => ''];
        }
        $body = json_decode((string) $raw, true);
        $body = is_array($body) ? $body : [];
        $st = strtolower((string) ($body['status'] ?? ''));
        $pct = (float) ($body['percentageComplete'] ?? 0);
        if ($st === 'completed') {
            return ['status' => 'done', 'pct' => 100.0, 'error' => ''];
        }
        if ($st === 'failed' || $st === 'deletefailed' || $st === 'cancelled') {
            $err = (string) ($body['error']['message'] ?? $body['error']['code'] ?? 'falhou na Microsoft');
            return ['status' => 'failed', 'pct' => $pct, 'error' => mb_substr($err, 0, 300)];
        }
        if ($status >= 400 && $status !== 429 && $status < 500) {
            return ['status' => 'failed', 'pct' => $pct, 'error' => 'HTTP ' . $status];
        }
        return ['status' => 'running', 'pct' => $pct, 'error' => ''];
    }

    /** Teste da tela de configuracao: licencas e planilha. */
    public static function test(): string
    {
        $parts = [];
        $lic = self::licenses(true);
        $parts[] = count($lic) . ' licença(s) no tenant';
        if (UsersConfig::sheetConfigured()) {
            $s = self::sheetRead();
            $found = [];
            foreach (array_intersect_key(self::SHEET_LABELS, $s['cols']) as $k => $label) {
                $found[] = $label . ' = ' . self::letter($s['col0'] + $s['cols'][$k]);
            }
            $missing = array_diff_key(self::SHEET_LABELS, $s['cols']);
            $parts[] = 'planilha ok (colunas ' . implode(', ', $found) . ($missing !== [] ? '; não achei: ' . implode(', ', $missing) : '') . ')';
        }
        return implode('; ', $parts) . '.';
    }
}
