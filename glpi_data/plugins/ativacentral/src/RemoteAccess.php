<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use GlpiPlugin\Ativaremote\ClientRepository;
use GlpiPlugin\Ativaremote\ProtectionPolicy;
use GlpiPlugin\Ativaremote\TiPasswordGate;
use Plugin;
use Session;
use Ticket;

/**
 * Acesso remoto direto do chamado (site e Ativa Atendimento): acha o
 * computador de quem abriu, pede o acesso e, quando a pessoa aceita, entrega o
 * link que abre o RustDesk. As regras sao as do painel do Ativa Remote
 * (permissao, senha do T.I. nos protegidos, registro no log).
 */
final class RemoteAccess
{
    public static function available(): bool
    {
        return Plugin::isPluginActive('ativaremote') && (bool) Session::haveRight('plugin_ativaremote', UPDATE);
    }

    /**
     * Resposta das duas portas (front/remote.php e desk.api.php).
     *
     * @param array<string, mixed>|null $post null = so consulta
     * @param array<string, mixed>      $get
     * @return array<string, mixed>
     */
    public static function api(?array $post, array $get): array
    {
        if (!self::available()) {
            return ['ok' => false, 'error' => 'Seu perfil não tem permissão para usar o acesso remoto.'];
        }
        try {
            if ($post !== null) {
                $id = (int) ($post['client'] ?? 0);
                return ['ok' => true, 'remote' => match ((string) ($post['do'] ?? '')) {
                    'request' => self::request($id, (string) ($post['ti_password'] ?? '')),
                    'connect' => self::connect($id, (string) ($post['ti_password'] ?? '')),
                    'close'   => self::close($id),
                    default   => throw new \InvalidArgumentException('Ação inválida.'),
                }];
            }
            if ((int) ($get['client'] ?? 0) > 0) {
                return ['ok' => true, 'remote' => self::state(self::client((int) $get['client']))];
            }
            $ticket = new Ticket();
            if (!$ticket->getFromDB((int) ($get['id'] ?? 0)) || !$ticket->canViewItem()) {
                throw new \InvalidArgumentException('Chamado não encontrado.');
            }
            return ['ok' => true, 'remote' => self::forTicket($ticket)];
        } catch (\RuntimeException $e) {
            // Senha do T.I. errada ou travada: a janela continua pedindo
            return ['ok' => false, 'error' => $e->getMessage(), 'password_required' => in_array((int) $e->getCode(), [401, 403, 429], true)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::accent($e->getMessage())];
        }
    }

    /** Computadores de quem abriu (primeiro) e os outros, para escolher. */
    private static function forTicket(Ticket $ticket): array
    {
        global $DB;
        $id = (int) $ticket->getID();
        $requester = 0;
        foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id, 'type' => 1, 'users_id' => ['>', 0]], 'ORDER' => 'id', 'LIMIT' => 1]) as $r) {
            $requester = (int) $r['users_id'];
        }
        $linked = [];
        foreach ($DB->request(['SELECT' => ['items_id'], 'FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $id, 'itemtype' => 'Computer']]) as $r) {
            $linked[(int) $r['items_id']] = true;
        }
        $clients = array_values(array_filter((new ClientRepository())->all(), static fn (array $c): bool => ($c['device_type'] ?? 'computer') !== 'mobile'));
        $pcs = [];
        foreach ($clients as $c) {
            if ((int) $c['computers_id'] > 0) {
                $pcs[(int) $c['computers_id']] = (string) $c['hostname'];
            }
        }
        $people = ComputersList::peopleFor($pcs);
        $owner = [];
        foreach ($pcs === [] ? [] : $DB->request(['SELECT' => ['id', 'users_id'], 'FROM' => 'glpi_computers', 'WHERE' => ['id' => array_keys($pcs)]]) as $r) {
            $owner[(int) $r['id']] = (int) $r['users_id'];
        }
        $protected = ProtectionPolicy::evaluate($clients);
        $mine = $others = [];
        foreach ($clients as $c) {
            $pc = (int) $c['computers_id'];
            // A VPN diz quem usa agora; sem ela vale o cadastro
            $uid = $people['users'][$pc] ?? ($owner[$pc] ?? 0);
            $isRequester = $requester > 0 && $uid === $requester;
            $row = [
                'id'        => (int) $c['id'],
                'host'      => (string) $c['hostname'],
                'person'    => (string) ($people['names'][$uid] ?? ''),
                'online'    => ClientRepository::isOnline($c) && !empty($c['rustdesk_id']),
                'protected' => isset($protected[(int) $c['id']]),
                'requester' => $isRequester,
                'linked'    => isset($linked[$pc]),
                'note'      => isset($linked[$pc]) ? 'Ligado ao chamado' : ($isRequester ? 'Computador de quem abriu' : ''),
            ];
            if ($isRequester || $row['linked']) {
                $mine[] = $row;
            } else {
                $others[] = $row;
            }
        }
        $sort = static fn (array $a, array $b): int => [$b['online'], $b['requester'], $b['linked'], $a['host']] <=> [$a['online'], $a['requester'], $a['linked'], $b['host']];
        usort($mine, $sort);
        usort($others, $sort);
        // Pede direto so quando nao ha duvida: um computador ligado e e de quem abriu
        $on = array_values(array_filter($mine, static fn (array $m): bool => $m['online']));
        return [
            'person' => (string) ($people['names'][$requester] ?? ''),
            'auto'   => count($on) === 1 && $on[0]['requester'] ? $on[0]['id'] : 0,
            'mine'   => $mine,
            'others' => $others,
        ];
    }

    private static function client(int $id): array
    {
        $c = (new ClientRepository())->current($id);
        if ($c === null) {
            throw new \InvalidArgumentException('Computador não encontrado.');
        }
        return $c;
    }

    private static function state(array $c): array
    {
        $by = (int) $c['requested_by'];
        $status = (string) $c['remote_access_status'];
        return [
            'client'  => (int) $c['id'],
            'host'    => (string) $c['hostname'],
            'status'  => $status,
            'seq'     => (int) $c['request_seq'],
            'mine_request' => $by === (int) Session::getLoginUserID(),
            'consent' => ClientRepository::requiresConsent($c),
            'message' => self::accent((string) $c['status_message']),
        ];
    }

    private static function request(int $id, string $tiPassword): array
    {
        $c = self::client($id);
        self::refuseIfBusy($c);
        $protected = ProtectionPolicy::isProtected($c);
        if ($protected && !(self::isOpen($c) && TiPasswordGate::isVerified($c))) {
            self::askTi($tiPassword, $c, 'solicitar acesso');
        }
        $c = (new ClientRepository())->requestAccess($id, (int) Session::getLoginUserID());
        // Dois tecnicos ao mesmo tempo: o pedido pode ter ficado com o outro
        self::refuseIfBusy($c);
        if ($protected) {
            TiPasswordGate::markVerified($c);
        }
        TiPasswordGate::log('Acesso solicitado pelo chamado', $c);
        return self::state($c);
    }

    /** Link do RustDesk com a senha da sessao: so para quem pediu, depois de liberado. */
    private static function connect(int $id, string $tiPassword): array
    {
        $c = self::client($id);
        self::refuseIfBusy($c);
        if (ProtectionPolicy::isProtected($c) && !TiPasswordGate::isVerified($c)) {
            self::askTi($tiPassword, $c, 'conectar');
            TiPasswordGate::markVerified($c);
        }
        $url = (new ClientRepository())->connectionFor($id)['connect_url'];
        TiPasswordGate::log('Conexao liberada pelo chamado', $c);
        return self::state($c) + ['connect_url' => $url];
    }

    private static function close(int $id): array
    {
        $c = self::client($id);
        self::refuseIfBusy($c);
        (new ClientRepository())->closeAccess($id);
        TiPasswordGate::log('Sessao encerrada pelo chamado', $c);
        return self::state(self::client($id));
    }

    private static function isOpen(array $c): bool
    {
        return in_array($c['remote_access_status'], [ClientRepository::STATUS_PENDING, ClientRepository::STATUS_ACCEPTED], true);
    }

    /** A pessoa autorizou um tecnico pelo nome: outro nao entra no lugar dele. */
    private static function refuseIfBusy(array $c): void
    {
        if (self::isOpen($c) && (int) $c['requested_by'] !== (int) Session::getLoginUserID()) {
            $who = (int) $c['requested_by'] > 0 ? TaskApproval::userName((int) $c['requested_by']) : 'Outro atendente';
            throw new \InvalidArgumentException($who . ' já está com o acesso remoto deste computador. Espere ele ser encerrado.');
        }
    }

    private static function askTi(string $password, array $c, string $purpose): void
    {
        if ($password === '') {
            throw new \RuntimeException('Este computador é protegido. Informe a senha do T.I.', 401);
        }
        TiPasswordGate::check($password, $c, $purpose);
    }

    /** As mensagens do agente do Windows vem sem acento. */
    private static function accent(string $s): string
    {
        return strtr($s, [
            ' a solicitacao' => ' à solicitação', 'usuario' => 'usuário', 'Usuario' => 'Usuário', 'autorizacao' => 'autorização', 'Nao ' => 'Não ', ' nao ' => ' não ',
            'possivel' => 'possível', 'solicitacao' => 'solicitação', 'sessao' => 'sessão', 'Sessao' => 'Sessão', ' sera ' => ' será ',
            'esta offline' => 'está desligado ou sem internet', 'ainda não esta' => 'ainda não está', 'ainda nao esta' => 'ainda não está',
            'indisponivel' => 'indisponível', ' apos ' => ' após ',
        ]);
    }
}
