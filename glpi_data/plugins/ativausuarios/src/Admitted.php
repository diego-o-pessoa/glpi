<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use Throwable;

/**
 * Admitidos do Protheus (ativos admitidos no periodo) com a situacao da conta
 * Microsoft de cada um, para o T.I. saber quem ainda precisa de conta. A conta
 * e achada como nos Desligados: pedido de conta (matricula + filial), Cofre
 * (matricula + nome), e-mail padrao, nome completo e primeiro + ultimo nome.
 */
final class Admitted
{
    /** periodos que a tela oferece (dias) */
    public const PERIODS = [30 => '30 dias', 60 => '60 dias', 90 => '90 dias', 180 => '6 meses', 365 => '1 ano', 0 => 'Todos'];

    /** situacao => [rotulo, classe] */
    public const STATE = [
        'ok'      => ['Com conta', 'is-ok'],
        'nolic'   => ['Conta sem licença', 'is-wait'],
        'pending' => ['Pedido aberto', 'is-wait'],
        'none'    => ['Sem conta', 'is-bad'],
        'skip'    => ['Não precisa', 'is-off'],
        'unknown' => ['Não consultado', 'is-off'],
    ];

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
    public static function data(int $days = 90): array
    {
        $res = ['rows' => [], 'protheus_error' => '', 'graph_error' => ''];
        try {
            $people = Protheus::admitted($days);
        } catch (Throwable $e) {
            $res['protheus_error'] = $e->getMessage();
            return $res;
        }

        $users = $skuNames = $skuFree = [];
        try {
            $users = Graph::allUsers();
            $skuNames = Graph::skuNames();
            $skuFree = Graph::skuFree();
        } catch (Throwable $e) {
            $res['graph_error'] = $e->getMessage();
        }
        $graphOk = $res['graph_error'] === '';

        $byUpn = $byFull = $byShort = [];
        foreach ($users as $i => $u) {
            foreach ([$u['upn'], $u['mail']] as $addr) {
                if ($addr !== '') {
                    $byUpn[$addr] = $i;
                }
            }
            $full = Dismissed::key($u['name']);
            if ($full !== '') {
                $byFull[$full][] = $i;
                $byShort[Dismissed::shortKey($u['name'])][] = $i;
            }
        }
        $fromRequests = Dismissed::requestUpns();
        $fromVault = Dismissed::vaultLogins();
        $openRequests = self::openRequests();
        $noAccountRoles = UsersConfig::noAccountRoles();

        $seen = [];
        foreach ($people as $p) {
            $dedupe = $p['cpf'] !== '' ? 'cpf:' . $p['cpf'] : 'mat:' . $p['branch_code'] . '/' . $p['registration'];
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;
            $roleKey = (string) preg_replace('/\s+/', ' ', strtolower(Names::ascii($p['role'])));
            $noAccount = false;
            foreach ($noAccountRoles as $r) {
                if ($r !== '' && str_contains($roleKey, $r)) {
                    $noAccount = true;
                    break;
                }
            }

            $match = null;
            $how = '';
            $ambiguous = [];
            if ($graphOk) {
                $candidates = [
                    'request' => $fromRequests[$p['branch_code'] . '/' . $p['registration']] ?? '',
                    'vault'   => Dismissed::vaultFor($fromVault, $p),
                    'upn'     => $noAccount ? '' : Names::upn(Names::login($p['name'])),
                ];
                foreach ($candidates as $k => $addr) {
                    if ($addr !== '' && isset($byUpn[mb_strtolower($addr)])) {
                        $match = $users[$byUpn[mb_strtolower($addr)]];
                        $how = $k;
                        break;
                    }
                }
                if ($match === null && !$noAccount) {
                    foreach (['name' => $byFull[Dismissed::key($p['name'])] ?? [], 'short' => $byShort[Dismissed::shortKey($p['name'])] ?? []] as $k => $list) {
                        if (count($list) === 1) {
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

            // Conta achada so pelo e-mail padrao/nome e criada bem antes da admissao:
            // pode ser de um homonimo (ou de quem foi readmitido), pede conferencia
            $weak = in_array($how, ['upn', 'name', 'short'], true);
            $old = $weak && $match !== null && $p['admission'] !== '' && $match['created'] !== ''
                && $match['created'] < date('Y-m-d', strtotime($p['admission'] . ' -30 days'));

            $request = $openRequests[$p['branch_code'] . '/' . $p['registration']] ?? null;
            $skus = $match['skus'] ?? [];
            $paid = array_values(array_filter($skus, static fn ($s) => !isset($skuFree[$s])));
            if (!$graphOk) {
                $state = 'unknown';
            } elseif ($match !== null) {
                $state = $paid !== [] ? 'ok' : 'nolic';
            } elseif ($request !== null) {
                $state = 'pending';
            } else {
                $state = $noAccount ? 'skip' : 'none';
            }
            [$label, $class] = self::STATE[$state];
            if ($state === 'pending') {
                $label = Requests::STATUS[$request['status']][0] ?? $label;
            }
            $branch = UsersConfig::branchFromProtheus($p['branch_code']);
            $local = Signature::BRANCHES[$branch][0] ?? '';
            $res['rows'][] = $p + [
                'branch_label' => $local !== '' && $branch !== '9' ? $local : $p['branch_code'],
                'admission_br' => Dismissed::br($p['admission']),
                'days'         => $p['admission'] !== '' ? (int) floor((time() - strtotime($p['admission'])) / 86400) : null,
                'state'        => $state,
                'state_label'  => $label,
                'state_class'  => $class,
                'licenses'     => array_map(static fn ($s) => $skuNames[$s] ?? $s, $skus),
                'upn'          => $match['upn'] ?? '',
                'enabled'      => (bool) ($match['enabled'] ?? false),
                'created_br'   => Dismissed::br((string) ($match['created'] ?? '')),
                'how'          => self::HOW[$how] ?? '',
                'check'        => in_array($how, ['name', 'short'], true) || $old,
                'old'          => $old,
                'ambiguous'    => $match === null ? $ambiguous : [],
                'request_id'   => (int) ($request['id'] ?? 0),
                'no_account'   => $noAccount,
                'q'            => mb_strtolower(Names::ascii($p['name'] . ' ' . $p['registration'] . ' ' . ($match['upn'] ?? '') . ' ' . $p['role'] . ' ' . $p['sector'])),
            ];
        }
        return $res;
    }

    /** Pedidos de conta ainda abertos (aguardando ou falhou): "filial/matricula" => [id, status]. @return array<string, array{id: int, status: string}> */
    private static function openRequests(): array
    {
        global $DB;
        $out = [];
        if (!Requests::ensureTable()) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT' => ['id', 'registration', 'branch_code', 'status'],
            'FROM'   => Requests::TABLE,
            'WHERE'  => ['status' => ['pending', 'failed'], 'NOT' => ['registration' => '']],
            'ORDER'  => 'id DESC',
        ]) as $r) {
            $k = trim((string) $r['branch_code']) . '/' . trim((string) $r['registration']);
            $out[$k] ??= ['id' => (int) $r['id'], 'status' => (string) $r['status']];
        }
        return $out;
    }
}
