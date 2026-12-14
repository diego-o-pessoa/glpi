<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use Throwable;

/**
 * Desligados do Protheus com a situacao da conta Microsoft de cada um, para o
 * T.I. saber quem ainda ocupa licenca. A conta e achada, nesta ordem: pedido de
 * conta (matricula + filial), Cofre > Usuarios da Ativa (matricula + nome), e-mail
 * padrao primeiro.ultimo@dominio, nome completo e primeiro + ultimo nome.
 */
final class Dismissed
{
    /** licenca => [rotulo, classe] */
    public const LICENSE = [
        'licensed' => ['Com licença', 'is-bad'],
        'free'     => ['Sem licença', 'is-ok'],
        'none'     => ['Sem conta', 'is-off'],
        'unknown'  => ['Não consultado', 'is-off'],
    ];

    /** Como a conta foi achada => texto curto */
    private const HOW = [
        'request' => 'pelo pedido de conta',
        'vault'   => 'pela matrícula no Cofre',
        'upn'     => 'pelo e-mail padrão',
        'name'    => 'pelo nome completo',
        'short'   => 'pelo primeiro e último nome',
    ];

    /**
     * @return array{rows: list<array<string, mixed>>, protheus_error: string, graph_error: string}
     */
    public static function data(): array
    {
        $res = ['rows' => [], 'protheus_error' => '', 'graph_error' => ''];
        try {
            $people = Protheus::dismissed();
        } catch (Throwable $e) {
            $res['protheus_error'] = $e->getMessage();
            return $res;
        }

        $users = [];
        $skuNames = [];
        $skuFree = [];
        try {
            $users = Graph::allUsers();
            $skuNames = Graph::skuNames();
            $skuFree = Graph::skuFree();
        } catch (Throwable $e) {
            $res['graph_error'] = $e->getMessage();
        }
        $graphOk = $res['graph_error'] === '';

        // Indices das contas
        $byUpn = [];
        $byFull = [];
        $byShort = [];
        foreach ($users as $i => $u) {
            foreach ([$u['upn'], $u['mail']] as $addr) {
                if ($addr !== '') {
                    $byUpn[$addr] = $i;
                }
            }
            $full = self::key($u['name']);
            if ($full !== '') {
                $byFull[$full][] = $i;
                $byShort[self::shortKey($u['name'])][] = $i;
            }
        }
        $fromRequests = self::requestUpns();
        $fromVault = self::vaultLogins();

        // Colaboradores ativos: e-mail padrao e nome deles nao podem ser atribuidos a um desligado
        $activeUpn = $activeFull = $activeShort = [];
        try {
            foreach (Protheus::activeNames() as $n) {
                $activeUpn[Names::upn(Names::login($n))] = true;
                $activeFull[self::key($n)] = true;
                $activeShort[self::shortKey($n)] = true;
            }
        } catch (Throwable) {
            // sem a lista de ativos: a comparacao pelo nome fica sem essa trava
        }
        $noAccountRoles = UsersConfig::noAccountRoles();

        $seen = [];
        foreach ($people as $p) {
            // Mesma pessoa desligada mais de uma vez: fica a demissao mais recente
            $dedupe = $p['cpf'] !== '' ? 'cpf:' . $p['cpf'] : 'mat:' . $p['branch_code'] . '/' . $p['registration'];
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;
            // Promovido/transferido/readmitido: tem outro registro ativo, nao e desligado
            if ($p['active_elsewhere']) {
                continue;
            }
            $roleKey = (string) preg_replace('/\s+/', ' ', strtolower(Names::ascii($p['role'])));
            $noAccount = false;
            foreach ($noAccountRoles as $r) {
                if ($r !== '' && str_contains($roleKey, $r)) {
                    $noAccount = true;
                    break;
                }
            }
            // Conta achada so pelo e-mail padrao ou nome: nao vale se for de um ativo
            // com o mesmo nome, ou se foi criada depois do desligamento
            $weakOk = static function (array $u) use ($p, $activeUpn, $activeFull, $activeShort, &$conflict): bool {
                if ($p['dismissal'] !== '' && $u['created'] !== '' && $u['created'] > $p['dismissal']) {
                    $conflict[] = $u['upn'] . ' (criada depois do desligamento)';
                    return false;
                }
                if (isset($activeUpn[$u['upn']]) || isset($activeFull[self::key($u['name'])]) || isset($activeShort[self::shortKey($u['name'])])) {
                    $conflict[] = $u['upn'] . ' (de um colaborador ativo com nome parecido)';
                    return false;
                }
                return true;
            };
            $conflict = [];

            $match = null;
            $how = '';
            $ambiguous = [];
            if ($graphOk) {
                $candidates = [
                    'request' => $fromRequests[$p['branch_code'] . '/' . $p['registration']] ?? '',
                    'vault'   => self::vaultFor($fromVault, $p),
                    'upn'     => $noAccount ? '' : Names::upn(Names::login($p['name'])),
                ];
                foreach ($candidates as $k => $addr) {
                    if ($addr !== '' && isset($byUpn[mb_strtolower($addr)])) {
                        $u = $users[$byUpn[mb_strtolower($addr)]];
                        if ($k === 'upn' && !$weakOk($u)) {
                            continue;
                        }
                        $match = $u;
                        $how = $k;
                        break;
                    }
                }
                if ($match === null && !$noAccount) {
                    foreach (['name' => $byFull[self::key($p['name'])] ?? [], 'short' => $byShort[self::shortKey($p['name'])] ?? []] as $k => $list) {
                        if (count($list) === 1) {
                            if (!$weakOk($users[$list[0]])) {
                                continue;
                            }
                            $match = $users[$list[0]];
                            $how = $k;
                            break;
                        }
                        if (count($list) > 1 && $ambiguous === []) {
                            $ambiguous = array_map(static fn ($i) => $users[$i]['upn'], $list);
                        }
                    }
                }
            }

            // Licencas gratuitas (Power Automate Free etc.) nao contam como "com licenca"
            $skus = $match['skus'] ?? [];
            $paid = array_values(array_filter($skus, static fn ($s) => !isset($skuFree[$s])));
            $licenses = array_map(static fn ($s) => $skuNames[$s] ?? $s, $skus);
            $lic = !$graphOk ? 'unknown' : ($match === null ? 'none' : ($paid !== [] ? 'licensed' : 'free'));
            [$licLabel, $licClass] = self::LICENSE[$lic];
            if ($lic === 'free' && $skus !== []) {
                $licLabel = 'Só gratuitas';
            }
            $branch = UsersConfig::branchFromProtheus($p['branch_code']);
            $local = Signature::BRANCHES[$branch][0] ?? '';
            $res['rows'][] = $p + [
                'branch_label'  => $local !== '' && $branch !== '9' ? $local : $p['branch_code'],
                'admission_br'  => self::br($p['admission']),
                'dismissal_br'  => self::br($p['dismissal']),
                'days'          => $p['dismissal'] !== '' ? (int) floor((time() - strtotime($p['dismissal'])) / 86400) : null,
                'lic'           => $lic,
                'lic_label'     => $licLabel,
                'lic_class'     => $licClass,
                'licenses'      => $licenses,
                'upn'           => $match['upn'] ?? '',
                'account_name'  => $match !== null ? trim((string) preg_replace('/\s+-\s+.*$/u', '', $match['name'])) : '',
                'enabled'       => (bool) ($match['enabled'] ?? false),
                'how'           => self::HOW[$how] ?? '',
                'by_name'       => in_array($how, ['name', 'short'], true),
                'ambiguous'     => $match === null ? $ambiguous : [],
                'doubt'         => $match === null ? array_values(array_unique($conflict)) : [],
                'year'          => substr($p['dismissal'], 0, 4),
                'q'             => mb_strtolower(Names::ascii($p['name'] . ' ' . $p['registration'] . ' ' . ($match['upn'] ?? '') . ' ' . $p['role'] . ' ' . $p['sector'])),
            ];
        }
        return $res;
    }

    /** Nome sem acento, minusculo, sem " - Ativa Locacao" e sem preposicoes. */
    private static function key(string $name): string
    {
        $name = (string) preg_replace('/\s+-\s+.*$/u', '', $name);
        $words = preg_split('/\s+/', strtolower(Names::ascii(trim($name)))) ?: [];
        $words = array_filter($words, static fn ($w) => $w !== '' && !in_array($w, ['da', 'de', 'do', 'das', 'dos', 'e'], true));
        return implode(' ', array_map(static fn ($w) => (string) preg_replace('/[^a-z0-9]/', '', $w), $words));
    }

    private static function shortKey(string $name): string
    {
        $w = explode(' ', self::key($name));
        return count($w) > 1 ? $w[0] . ' ' . $w[count($w) - 1] : ($w[0] ?? '');
    }

    /** Contas criadas pelos pedidos: "filial/matricula" => e-mail. @return array<string, string> */
    private static function requestUpns(): array
    {
        global $DB;
        $out = [];
        if (!Requests::ensureTable()) {
            return $out;
        }
        foreach ($DB->request(['SELECT' => ['registration', 'branch_code', 'upn'], 'FROM' => Requests::TABLE, 'WHERE' => ['status' => 'created', 'NOT' => ['registration' => '']]]) as $r) {
            $out[trim((string) $r['branch_code']) . '/' . trim((string) $r['registration'])] = (string) $r['upn'];
        }
        return $out;
    }

    /**
     * Cofre > Usuarios da Ativa: matricula (sem zeros a esquerda) => contas com filial e nome.
     * @return array<string, list<array{login: string, branch: string, name: string}>>
     */
    private static function vaultLogins(): array
    {
        global $DB;
        $out = [];
        $table = 'glpi_plugin_ativacentral_vault';
        try {
            if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'kind')) {
                return $out;
            }
            $hasBranch = $DB->fieldExists($table, 'branch');
            $fields = $hasBranch ? ['ref', 'username', 'name', 'branch'] : ['ref', 'username', 'name'];
            foreach ($DB->request(['SELECT' => $fields, 'FROM' => $table, 'WHERE' => ['kind' => 'user', 'NOT' => ['ref' => '']]]) as $r) {
                if (str_contains((string) $r['username'], '@')) {
                    $out[ltrim(trim((string) $r['ref']), '0')][] = [
                        'login'  => (string) $r['username'],
                        'branch' => (string) preg_replace('/\D/', '', (string) ($r['branch'] ?? '')),
                        'name'   => (string) $r['name'],
                    ];
                }
            }
        } catch (Throwable) {
            // sem cofre
        }
        return $out;
    }

    /**
     * Conta do Cofre pela matricula: a matricula se repete entre filiais e pode ser
     * reaproveitada, entao so vale com o mesmo nome (e a mesma filial, se o Cofre tiver).
     * @param array<string, list<array{login: string, branch: string, name: string}>> $vault
     * @param array<string, mixed> $p
     */
    private static function vaultFor(array $vault, array $p): string
    {
        $list = $vault[ltrim(trim((string) $p['registration']), '0')] ?? [];
        $fil = (string) preg_replace('/\D/', '', (string) $p['branch_code']);
        $full = self::key((string) $p['name']);
        $short = self::shortKey((string) $p['name']);
        $found = [];
        foreach ($list as $v) {
            $sameBranch = $fil !== '' && $v['branch'] !== '' && (str_ends_with($fil, $v['branch']) || str_ends_with($v['branch'], $fil) || ltrim($fil, '0') === ltrim($v['branch'], '0'));
            $sameName = $v['name'] !== '' && (self::key($v['name']) === $full || self::shortKey($v['name']) === $short);
            // filial diferente no Cofre: e outra pessoa com a mesma matricula
            if ($v['branch'] !== '' && $fil !== '' && !$sameBranch) {
                continue;
            }
            // matricula pode ser reaproveitada depois do desligamento: o nome tem que bater
            if ($sameName) {
                $found[mb_strtolower($v['login'])] = $v['login'];
            }
        }
        return count($found) === 1 ? (string) reset($found) : '';
    }

    private static function br(string $date): string
    {
        return $date !== '' ? date('d/m/Y', strtotime($date)) : '';
    }
}
