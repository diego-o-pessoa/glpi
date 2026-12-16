<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

/**
 * Diagnostico da assinatura de e-mail automatica: em quais computadores o
 * Workspace conseguiria gravar a assinatura no Outlook em silencio.
 *
 * Usa o bloco "m365" do inventario do Ativa Workspace (1.8.31+): maquina no
 * Entra ID, conta da empresa registrada no Windows ("Acessar trabalho ou
 * escola") por pessoa com sessao aberta, e-mails de trabalho do Office/OneDrive
 * e quantas contas o gerenciador de contas do Windows (WAM) guarda.
 */
final class SignatureReady
{
    private const INVENTORY = 'glpi_plugin_ativaworkspace_inventory';

    public const LABELS = [
        'ready' => ['Pronta', 'A conta da empresa está registrada no Windows: vai funcionar em silêncio.'],
        'maybe' => ['A testar', 'Conta da empresa só dentro dos aplicativos (Teams/OneDrive/Office). Pode funcionar; o teste real é na primeira aplicação.'],
        'no'    => ['Não pronta', 'Nenhuma conta da empresa no Windows. Precisa registrar a conta uma vez.'],
        'old'   => ['Sem dados', 'Workspace antigo (antes da 1.8.31) ou ainda sem inventário novo.'],
        'none'  => ['Sem ninguém logado', 'Ninguém com sessão aberta na última leitura.'],
    ];

    /**
     * Situacao de um inventario. Pura (testavel).
     *
     * @return array{state: string, emails: list<string>, accounts: list<string>, detail: string}
     */
    public static function evaluate(?array $m365, string $domain): array
    {
        $out = ['state' => 'old', 'emails' => [], 'accounts' => [], 'detail' => ''];
        if (!is_array($m365) || !array_key_exists('users', $m365)) {
            return $out;
        }
        $domain = strtolower(ltrim($domain, '@'));
        $ours = static fn (string $e): bool => $e !== '' && ($domain === '' || str_ends_with(strtolower($e), '@' . $domain));
        $users = is_array($m365['users']) ? $m365['users'] : [];
        $machine = !empty($m365['machine_joined']);
        $best = $users === [] ? ($machine ? 'ready' : 'none') : 'no';
        $rank = ['no' => 0, 'maybe' => 1, 'ready' => 2];
        foreach ($users as $u) {
            $out['accounts'][] = (string) ($u['account'] ?? '');
            $joined = array_values(array_filter(array_map(static fn ($w) => (string) ($w['email'] ?? ''), (array) ($u['workplace'] ?? [])), $ours));
            $apps = array_values(array_filter(array_map('strval', (array) ($u['emails'] ?? [])), $ours));
            $out['emails'] = array_merge($out['emails'], $joined, $apps);
            $state = ($machine || $joined !== []) ? 'ready' : (($apps !== [] || (int) ($u['wam'] ?? 0) > 0) ? 'maybe' : 'no');
            if ($rank[$state] > $rank[$best] || $best === 'none') {
                $best = $state;
            }
        }
        $out['emails'] = array_values(array_unique(array_map('strtolower', $out['emails'])));
        $out['state'] = $best;
        $out['detail'] = $machine ? 'Computador no Entra ID' : '';
        return $out;
    }

    /** @return array{rows: list<array<string, mixed>>, counts: array<string, int>} */
    public static function data(): array
    {
        global $DB;

        $counts = array_fill_keys(array_keys(self::LABELS), 0);
        $rows = [];
        if (!$DB->tableExists(self::INVENTORY)) {
            return ['rows' => [], 'counts' => $counts];
        }
        $domain = UsersConfig::domain();
        $iterator = $DB->request([
            'SELECT'    => [self::INVENTORY . '.computers_id', self::INVENTORY . '.hostname', self::INVENTORY . '.agent_version', self::INVENTORY . '.reported_at', self::INVENTORY . '.data', 'glpi_computers.name AS computer_name'],
            'FROM'      => self::INVENTORY,
            'LEFT JOIN' => ['glpi_computers' => ['ON' => [self::INVENTORY => 'computers_id', 'glpi_computers' => 'id']]],
            'WHERE'     => ['glpi_computers.is_deleted' => 0],
        ]);
        foreach ($iterator as $r) {
            $data = json_decode((string) ($r['data'] ?? ''), true);
            $ev = self::evaluate(is_array($data) && is_array($data['m365'] ?? null) ? $data['m365'] : null, $domain);
            $id = (int) $r['computers_id'];
            $name = (string) ($r['computer_name'] ?: $r['hostname']);
            $person = '';
            $personId = 0;
            if (class_exists(\GlpiPlugin\Ativacentral\ComputersList::class)) {
                try {
                    $found = \GlpiPlugin\Ativacentral\ComputersList::personFor($id, $name);
                    $person = (string) ($found['name'] ?? '');
                    $personId = (int) ($found['user_id'] ?? 0);
                } catch (\Throwable $e) {
                    $person = '';
                }
            }
            $counts[$ev['state']]++;
            $probe = is_array($data) && is_array($data['sigprobe'] ?? null) ? $data['sigprobe'] : [];
            // a gravacao da Ativa Assinatura manda os detalhes junto com o resultado: vale o mais novo
            if (class_exists(\GlpiPlugin\Ativaassinatura\Jobs::class)) {
                $applied = \GlpiPlugin\Ativaassinatura\Jobs::lastDetails($id);
                if ($applied !== [] && (int) ($applied['at'] ?? 0) >= (int) ($probe['at'] ?? 0)) {
                    $probe = $applied + ['mode' => 'apply'];
                }
            }
            $rows[] = [
                'id'       => $id,
                'name'     => $name,
                'person'   => $person,
                'user_id'  => $personId,
                'accounts' => implode(', ', array_filter(array_map(static fn (string $a): string => substr($a, (int) strrpos('\\' . $a, '\\')), $ev['accounts']))),
                'emails'   => implode(', ', $ev['emails']),
                'state'    => $ev['state'],
                'label'    => self::LABELS[$ev['state']][0],
                'why'      => trim(self::LABELS[$ev['state']][1] . ($ev['detail'] !== '' ? ' (' . $ev['detail'] . ')' : '')),
                'version'  => (string) $r['agent_version'],
                'seen'     => $r['reported_at'] ? date('d/m/Y H:i', strtotime((string) $r['reported_at'])) : '—',
                'q'        => mb_strtolower($name . ' ' . $person . ' ' . implode(' ', $ev['emails'])),
                'email'    => (string) ($ev['emails'][0] ?? ''),
                'test'     => self::lastTest($id),
                'probe'    => $probe,
                'probe_json' => $probe !== [] ? (string) json_encode($probe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            ];
        }
        $order = ['no' => 0, 'maybe' => 1, 'ready' => 2, 'none' => 3, 'old' => 4];
        usort($rows, static fn (array $a, array $b): int => [$order[$a['state']], $a['name']] <=> [$order[$b['state']], $b['name']]);
        return ['rows' => $rows, 'counts' => $counts];
    }

    public const PROBE = 'signature_probe';

    /** Ultimo teste pedido para o computador (acao do Workspace). */
    public static function lastTest(int $computersId): ?array
    {
        global $DB;
        $table = 'glpi_plugin_ativaworkspace_machineactions';
        if (!$DB->tableExists($table)) {
            return null;
        }
        $row = $DB->request([
            'SELECT' => ['status', 'message', 'requested_at', 'date_mod'],
            'FROM'   => $table,
            'WHERE'  => ['computers_id' => $computersId, 'action' => self::PROBE],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($row)) {
            return null;
        }
        return [
            'status'  => (string) $row['status'],
            'message' => (string) $row['message'],
            'when'    => date('d/m/Y H:i', strtotime((string) ($row['date_mod'] ?: $row['requested_at']))),
        ];
    }

    /**
     * Pede o teste (so leitura) ao Workspace do computador: token do app da
     * empresa sem janela e leitura das assinaturas. Nada e gravado.
     * $mode 'browser' = abre o Outlook web num Edge escondido com perfil vazio
     * e ve se entra sem pedir senha (login unico pela conta do Windows).
     */
    public static function queueTest(int $computersId, string $email, string $mode = ''): int
    {
        if (!class_exists(\GlpiPlugin\Ativaworkspace\MachineAction::class)) {
            throw new \RuntimeException('Ativa Workspace não está instalado.');
        }
        [$tenant, $client] = UsersConfig::graphApp();
        if ($tenant === '' || $client === '') {
            throw new \RuntimeException('Configure o app da Microsoft em Ativa Usuários › Configurações.');
        }
        $email = strtolower(trim($email));
        return \GlpiPlugin\Ativaworkspace\MachineAction::queueSystem($computersId, self::PROBE, $tenant . '|' . $client . '|' . $email
            . ($mode === 'browser' ? '|browser' : ''));
    }
}
