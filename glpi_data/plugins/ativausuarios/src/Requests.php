<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use GlpiPlugin\Ativacentral\Managers;
use GlpiPlugin\Ativacentral\NotificationsMenu;
use GlpiPlugin\Ativacentral\TicketCategories;
use GlpiPlugin\Ativacentral\TicketNumbers;
use GlpiPlugin\Ativacentral\TicketView;
use GlpiPlugin\Ativacentral\Vault;
use GlpiPlugin\Ativacentral\VaultLock;
use RuntimeException;
use Session;
use Throwable;
use Toolbox;

/**
 * Pedidos de conta Microsoft 365. O onboarding abre o pedido (aguardando o T.I.);
 * o T.I. aprova e cria (ou edita antes): confere a licenca, cria a conta, atribui
 * a licenca, guarda a senha no Cofre (Usuarios da Ativa), escreve na planilha do
 * SharePoint, gera a assinatura e anexa no chamado do onboarding.
 */
final class Requests
{
    public const TABLE = 'glpi_plugin_ativausuarios_requests';

    /** Aba do Cofre > Usuarios da Ativa em que entram as contas criadas aqui */
    private const VAULT_SHEET = 'Usuários';

    public const STATUS = [
        'pending' => ['Aguardando o T.I.', 'is-wait'],
        'failed'  => ['Falhou', 'is-bad'],
        'created' => ['Criada', 'is-ok'],
        'refused' => ['Recusada', 'is-off'],
    ];

    public static function ensureTable(): bool
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            return true;
        }
        $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL DEFAULT 0,
            `source` varchar(20) NOT NULL DEFAULT 'manual',
            `status` varchar(20) NOT NULL DEFAULT 'pending',
            `name` varchar(255) NOT NULL DEFAULT '',
            `registration` varchar(20) NOT NULL DEFAULT '',
            `branch_code` varchar(20) NOT NULL DEFAULT '',
            `branch` varchar(4) NOT NULL DEFAULT '1',
            `unit` varchar(255) NOT NULL DEFAULT '',
            `sector` varchar(255) NOT NULL DEFAULT '',
            `role` varchar(255) NOT NULL DEFAULT '',
            `admission` date DEFAULT NULL,
            `upn` varchar(255) NOT NULL DEFAULT '',
            `phone` varchar(50) NOT NULL DEFAULT '',
            `ramal` varchar(50) NOT NULL DEFAULT '',
            `sku_part` varchar(100) NOT NULL DEFAULT '',
            `graph_id` varchar(64) NOT NULL DEFAULT '',
            `vault_id` int unsigned NOT NULL DEFAULT 0,
            `sheet_row` int unsigned NOT NULL DEFAULT 0,
            `steps` text,
            `error` text,
            `reason` text,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `users_id_done` int unsigned NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_done` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `status` (`status`),
            KEY `tickets_id` (`tickets_id`),
            KEY `upn` (`upn`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        return $DB->tableExists(self::TABLE);
    }

    public static function active(): bool
    {
        return \Plugin::isPluginActive('ativausuarios');
    }

    /** @return array<string, mixed>|null */
    public static function get(int $id): ?array
    {
        global $DB;
        if ($id <= 0 || !self::ensureTable()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => ['id DESC'], 'LIMIT' => 500]) as $r) {
            $out[] = self::view($r);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function view(array $r): array
    {
        [$label, $class] = self::STATUS[(string) $r['status']] ?? [(string) $r['status'], ''];
        return $r + [
            'status_label' => $label,
            'status_class' => $class,
            'created'      => !empty($r['date_creation']) ? date('d/m/Y H:i', strtotime((string) $r['date_creation'])) : '',
            'done'         => !empty($r['date_done']) ? date('d/m/Y H:i', strtotime((string) $r['date_done'])) : '',
            'admission_br' => !empty($r['admission']) ? date('d/m/Y', strtotime((string) $r['admission'])) : '',
            'by'           => (int) $r['users_id'] > 0 ? self::userName((int) $r['users_id']) : '',
            'done_by'      => (int) $r['users_id_done'] > 0 ? self::userName((int) $r['users_id_done']) : '',
            'local'        => Signature::BRANCHES[(string) $r['branch']][0] ?? '',
            'step_list'    => json_decode((string) ($r['steps'] ?? ''), true) ?: [],
            'ticket_no'    => (int) $r['tickets_id'] > 0 ? TicketNumbers::of((int) $r['tickets_id']) : 0,
            'ticket_url'   => (int) $r['tickets_id'] > 0 ? self::ticketUrl((int) $r['tickets_id']) : '',
            'q'            => mb_strtolower(Names::ascii($r['name'] . ' ' . $r['upn'] . ' ' . $r['registration'] . ' ' . $r['unit'] . ' ' . $r['sector'] . ' ' . $r['role'])),
        ];
    }

    public static function waiting(): int
    {
        global $DB;
        if (!self::ensureTable()) {
            return 0;
        }
        return (int) ($DB->request(['COUNT' => 'c', 'FROM' => self::TABLE, 'WHERE' => ['status' => ['pending', 'failed']]])->current()['c'] ?? 0);
    }

    private static function userName(int $id): string
    {
        if (class_exists(\GlpiPlugin\Ativacentral\TaskApproval::class)) {
            return \GlpiPlugin\Ativacentral\TaskApproval::userName($id);
        }
        return (string) getUserName($id);
    }

    private static function ticketUrl(int $id): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/front/ticket.form.php?id=' . $id;
    }

    /** E-mail livre: primeiro.ultimo, depois primeiro.meio.ultimo, depois com numero. */
    public static function suggestUpn(string $name, int $ignoreId = 0): string
    {
        global $DB;
        $parts = array_values(array_filter(explode(' ', Names::title($name)), static fn ($w) => $w !== '' && !in_array(mb_strtolower($w), ['da', 'de', 'do', 'das', 'dos', 'e'], true)));
        $cands = [Names::login($name)];
        if (count($parts) > 2) {
            $cands[] = Names::clean($parts[0] . '.' . $parts[1] . '.' . $parts[count($parts) - 1]);
            $cands[] = Names::clean($parts[0] . '.' . $parts[count($parts) - 2]);
        }
        $base = $cands[0];
        for ($i = 2; $i <= 9; $i++) {
            $cands[] = $base . $i;
        }
        foreach ($cands as $local) {
            if ($local === '') {
                continue;
            }
            $upn = Names::upn($local);
            $where = ['upn' => $upn, ['NOT' => ['status' => 'refused']]];
            if ($ignoreId > 0) {
                $where[] = ['NOT' => ['id' => $ignoreId]];
            }
            $used = self::ensureTable() && $DB->request(['COUNT' => 'c', 'FROM' => self::TABLE, 'WHERE' => $where])->current()['c'] > 0;
            if (!$used && Vault::userByLogin($upn) === 0) {
                return $upn;
            }
        }
        return Names::upn($base);
    }

    /**
     * Chamado de onboarding aberto: cria o pedido da conta (se o DP pediu e-mail/365)
     * e avisa o T.I. Nunca derruba a abertura do chamado.
     *
     * @param array<string, mixed> $p dados do formulario do onboarding
     */
    public static function fromOnboarding(int $ticketId, array $p, string $unit, string $sector, int $uid): int
    {
        try {
            $yes = static fn (string $k): bool => ($p[$k] ?? '') === 'yes';
            if (!$yes('copy_profile') && !$yes('email') && !$yes('m365')) {
                return 0;
            }
            $name = Names::title(trim((string) ($p['name'] ?? '')));
            $reg = trim((string) ($p['registration'] ?? ''));
            $start = trim((string) ($p['start_date'] ?? ''));
            $role = trim((string) ($p['role'] ?? ''));
            $id = self::prepare($ticketId, $name, $reg, $start, $role, $unit, $sector, $uid);
            $req = self::get($id);
            $lic = Graph::configured() ? Graph::mainLicense() : ['ok' => false, 'available' => 0];
            $licText = $lic['ok'] ? ($lic['available'] > 0 ? $lic['available'] . ' licença(s) disponível(is)' : 'sem licença disponível no momento') : 'licenças não consultadas';
            self::followup($ticketId, 'Conta Microsoft 365 sugerida: ' . (string) ($req['upn'] ?? '') . ' (' . $licText . '). Aguardando o T.I. aprovar e criar.', true);
            self::notifyTI('Conta Microsoft 365 para aprovar: ' . $name, 'Onboarding #' . TicketNumbers::of($ticketId) . ' · ' . (string) ($req['upn'] ?? '') . ' · ' . $licText, UsersConfig::url('account.php?id=' . $id));
            return $id;
        } catch (Throwable $e) {
            Toolbox::logInFile('ativausuarios', 'Pedido do onboarding #' . $ticketId . ': ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    /** Pedido aguardando, com cargo e filial do Protheus quando a matricula ja existe. */
    private static function prepare(int $ticketId, string $name, string $reg, string $start, string $role, string $unit, string $sector, int $uid): int
    {
        $branchCode = '';
        // Cargo e filial do Protheus quando a matricula ja existe (nao trava se falhar)
        if ($reg !== '' && UsersConfig::protheusConfigured() && Protheus::driverReady()) {
            try {
                $found = Protheus::find($reg);
                if (count($found) === 1) {
                    $branchCode = $found[0]['branch_code'];
                    if ($found[0]['role'] !== '') {
                        $role = $found[0]['role'];
                    }
                }
            } catch (Throwable $e) {
                Toolbox::logInFile('ativausuarios', 'Protheus no onboarding #' . $ticketId . ': ' . $e->getMessage() . "\n");
            }
        }
        $branch = UsersConfig::branchFromProtheus($branchCode);
        if ($branch === '') {
            $branch = Signature::branchFor($unit);
        }
        return self::insert([
            'tickets_id'   => $ticketId,
            'source'       => 'onboarding',
            'name'         => $name,
            'registration' => $reg,
            'branch_code'  => $branchCode,
            'branch'       => $branch,
            'unit'         => $unit,
            'sector'       => $sector,
            'role'         => $role,
            'admission'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) ? $start : null,
            'upn'          => $name !== '' ? self::suggestUpn($name) : '',
            'users_id'     => $uid,
        ]);
    }

    /** Pedido do chamado: o mais novo que nao foi recusado, senao o recusado. @return array<string, mixed>|null */
    public static function forTicket(int $ticketId): ?array
    {
        global $DB;
        if ($ticketId <= 0 || !self::ensureTable()) {
            return null;
        }
        $refused = null;
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => ['id DESC']]) as $r) {
            if ($r['status'] !== 'refused') {
                return $r;
            }
            $refused ??= $r;
        }
        return $refused;
    }

    private static function isOnboarding(\Ticket $ticket): bool
    {
        $cat = TicketCategories::idOf('Administrativo', 'Onboarding de Colaborador');
        return $cat > 0 && (int) $ticket->fields['itilcategories_id'] === $cat;
    }

    /**
     * Botao do acesso Microsoft na tela do chamado (GLPI e Ativa Atendimento);
     * null = nao e onboarding ou a pessoa nao e do T.I.
     *
     * @return array{label: string, status: string, url: string}|null
     */
    public static function ticketButton(\Ticket $ticket): ?array
    {
        if (!self::active() || !UsersConfig::canUse()) {
            return null;
        }
        $id = (int) $ticket->getID();
        $r = self::forTicket($id);
        if ($r === null && !self::isOnboarding($ticket)) {
            return null;
        }
        $status = (string) ($r['status'] ?? '');
        return [
            'label'  => $status === 'created' ? 'Acesso Microsoft criado' : 'Criar acesso Microsoft',
            'status' => $status,
            'url'    => UsersConfig::url('account.php?ticket=' . $id),
        ];
    }

    /**
     * Pedido do chamado de onboarding para abrir na tela. Sem pedido (o DP nao marcou
     * e-mail/365 ou ele foi excluido) cria um com os dados escritos no chamado.
     */
    public static function openForTicket(\Ticket $ticket): int
    {
        $id = (int) $ticket->getID();
        $r = self::forTicket($id);
        if ($r !== null) {
            return (int) $r['id'];
        }
        if (!self::isOnboarding($ticket)) {
            throw new RuntimeException('Este chamado não é de onboarding de colaborador.');
        }
        $v = self::ticketFields((string) $ticket->fields['content']);
        $start = preg_match('~(\d{2})/(\d{2})/(\d{4})~', $v['data de inicio'] ?? '', $m) === 1 ? "$m[3]-$m[2]-$m[1]" : '';
        return self::prepare($id, Names::title($v['nome completo'] ?? ''), $v['matricula'] ?? '', $start, $v['cargo'] ?? '', trim($v['unidade'] ?? '', ' —'), $v['setor'] ?? '', (int) Session::getLoginUserID());
    }

    /** Tabelas "pergunta | resposta" do chamado do Onboarding. @return array<string, string> */
    private static function ticketFields(string $html): array
    {
        $out = [];
        preg_match_all('~<tr\b[^>]*>\s*<td\b[^>]*>(.*?)</td>\s*<td\b[^>]*>(.*?)</td>~is', $html, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $k, $val]) {
            $clean = static fn (string $s): string => trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $out[mb_strtolower(Names::ascii($clean($k)))] ??= $clean($val);
        }
        return $out;
    }

    /** Usuario do Protheus e da VPN: o mesmo primeiro.ultimo da conta. @return array{protheus: string, vpn: string} */
    public static function logins(string $upn): array
    {
        $local = explode('@', $upn)[0];
        return ['protheus' => $local, 'vpn' => $local !== '' ? 'atv.' . $local : ''];
    }

    /** Dados para a janela do Ativa Atendimento (nunca a senha). @return array<string, mixed> */
    public static function deskData(int $id): array
    {
        $r = self::get($id);
        if ($r === null) {
            throw new RuntimeException('Pedido não encontrado.');
        }
        $v = self::view($r);
        $lic = Graph::configured() ? Graph::mainLicense() : ['ok' => false, 'error' => 'Microsoft Graph não configurado (Contas Microsoft > Configurações).'];
        $branches = [];
        foreach (Signature::BRANCHES as $k => $b) {
            if ((string) $k !== '9') {
                $branches[] = ['key' => (string) $k, 'label' => (string) $b[0]];
            }
        }
        $s = static fn (string $k): string => (string) ($v[$k] ?? '');
        return [
            'id'           => $id,
            'status'       => $s('status'),
            'status_label' => $s('status_label'),
            'name'         => $s('name'),
            'login'        => explode('@', $s('upn'))[0],
            'domain'       => UsersConfig::domain(),
            'registration' => $s('registration'),
            'admission'    => $s('admission_br'),
            'role'         => $s('role'),
            'branch'       => $s('branch'),
            'phone'        => $s('phone'),
            'ramal'        => $s('ramal'),
            'unit'         => $s('unit'),
            'sector'       => $s('sector'),
            'error'        => $s('error'),
            'reason'       => $s('reason'),
            'done'         => trim($s('done') . ($s('done_by') !== '' ? ' · ' . $s('done_by') : '')),
            'license_ok'   => $lic['ok'] && $lic['available'] > 0,
            'license'      => $lic['ok'] ? $lic['available'] . ' disponível(is) · ' . $lic['part'] : (string) $lic['error'],
            'branches'     => $branches,
            'steps'        => array_map(static fn ($st) => ['label' => (string) $st['label'], 'ok' => !empty($st['ok']), 'info' => (string) ($st['info'] ?? '')], array_values($v['step_list'])),
            'vault_url'    => Vault::usersUrl(),
            'web_url'      => UsersConfig::url('account.php?id=' . $id),
        ];
    }

    /**
     * Contas criadas antes sem aba, usuario do Protheus e VPN: completa 1x o que
     * esta vazio e tira o link do portal da Microsoft (marcador vault_accounts_v1).
     */
    public static function fixVaultOnce(): void
    {
        global $DB;
        if ((string) (\Config::getConfigurationValues('plugin:ativausuarios', ['vault_accounts_v1'])['vault_accounts_v1'] ?? '') === '1' || !self::ensureTable()) {
            return;
        }
        \Config::setConfigurationValues('plugin:ativausuarios', ['vault_accounts_v1' => '1']);
        // date_mod fica como estava: nao foi uma edicao de alguem
        $DB->update(Vault::TABLE, ['url' => ''], ['kind' => 'user', 'url' => ['https://portal.office.com', 'https://portal.office.com/']]);
        foreach ($DB->request(['SELECT' => ['upn'], 'FROM' => self::TABLE, 'WHERE' => ['status' => 'created']]) as $r) {
            $vid = Vault::userByLogin((string) $r['upn']);
            $row = $vid > 0 ? $DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['id' => $vid]])->current() : null;
            if (!$row) {
                continue;
            }
            $logins = self::logins((string) $r['upn']);
            $upd = array_filter(
                ['sheet' => self::VAULT_SHEET, 'protheus_user' => $logins['protheus'], 'vpn_user' => $logins['vpn']],
                static fn (string $k): bool => trim((string) ($row[$k] ?? '')) === '',
                ARRAY_FILTER_USE_KEY
            );
            if ($upd !== []) {
                $DB->update(Vault::TABLE, $upd, ['id' => $vid]);
            }
        }
    }

    /** @param array<string, mixed> $f */
    private static function insert(array $f): int
    {
        global $DB;
        if (!self::ensureTable()) {
            throw new RuntimeException('Não foi possível preparar a tabela de pedidos.');
        }
        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, $f + ['status' => 'pending', 'date_creation' => $now, 'date_mod' => $now]);
        return (int) $DB->insertId();
    }

    /** Pedido feito na tela (sem onboarding). */
    public static function createManual(array $in): int
    {
        $f = self::fields($in, 0);
        $f['source'] = 'manual';
        $f['users_id'] = (int) Session::getLoginUserID();
        return self::insert($f);
    }

    /** Campos editaveis do formulario. @return array<string, mixed> */
    private static function fields(array $in, int $id): array
    {
        $t = static fn (string $k, int $max): string => mb_substr(trim(strip_tags((string) ($in[$k] ?? ''))), 0, $max);
        $name = Names::title($t('name', 255));
        if ($name === '' || !str_contains($name, ' ')) {
            throw new RuntimeException('Informe o nome completo (nome e sobrenome).');
        }
        $upn = Names::upn($t('upn', 255));
        if ($upn === '') {
            $upn = self::suggestUpn($name, $id);
        }
        // Ativa Atendimento manda dd/mm/aaaa
        $adm = (string) preg_replace('~^(\d{2})/(\d{2})/(\d{4})$~', '$3-$2-$1', $t('admission', 10));
        $branch = (string) ($in['branch'] ?? '1');
        return [
            'name'         => $name,
            'registration' => $t('registration', 20),
            'branch_code'  => $t('branch_code', 20),
            'branch'       => isset(Signature::BRANCHES[$branch]) && $branch !== '9' ? $branch : '1',
            'role'         => $t('role', 255),
            'admission'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $adm) ? $adm : null,
            'upn'          => $upn,
            'phone'        => $t('phone', 50),
            'ramal'        => $t('ramal', 50),
            'date_mod'     => date('Y-m-d H:i:s'),
        ];
    }

    public static function update(int $id, array $in): void
    {
        global $DB;
        $r = self::get($id);
        if ($r === null) {
            throw new RuntimeException('Pedido não encontrado.');
        }
        if ($r['status'] === 'created') {
            throw new RuntimeException('A conta já foi criada; para mudar a assinatura use Assinaturas.');
        }
        $f = self::fields($in, $id);
        // A janela do Ativa Atendimento nao manda a filial do Protheus: mantem a do pedido
        if (!array_key_exists('branch_code', $in)) {
            unset($f['branch_code']);
        }
        $DB->update(self::TABLE, $f + ($r['status'] === 'refused' ? ['status' => 'pending'] : []), ['id' => $id]);
    }

    /**
     * Tira o pedido da lista. Conta ja criada nao e mexida (continua na Microsoft,
     * no Cofre e nas assinaturas): so o registro do pedido sai.
     */
    public static function delete(int $id): void
    {
        global $DB;
        if (self::get($id) === null) {
            throw new RuntimeException('Pedido não encontrado.');
        }
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    public static function refuse(int $id, string $reason): void
    {
        global $DB;
        $r = self::get($id);
        if ($r === null || $r['status'] === 'created') {
            throw new RuntimeException('Pedido não encontrado ou já criado.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('Informe o motivo.');
        }
        $DB->update(self::TABLE, [
            'status'        => 'refused',
            'reason'        => mb_substr($reason, 0, 2000),
            'users_id_done' => (int) Session::getLoginUserID(),
            'date_done'     => date('Y-m-d H:i:s'),
            'date_mod'      => date('Y-m-d H:i:s'),
        ], ['id' => $id]);
        self::followup((int) $r['tickets_id'], 'Conta Microsoft 365 não criada: ' . $reason, true);
    }

    /**
     * Aprovar e criar. Partes que falham depois da conta criada (planilha, assinatura)
     * ficam registradas nas etapas, mas a conta fica como criada.
     *
     * @return array{upn: string, warnings: list<string>}
     */
    public static function approveAndCreate(int $id): array
    {
        global $DB;
        // Dois cliques (ou navegador e programa ao mesmo tempo) nao criam duas vezes
        if (!$DB->getLock('ativausuarios_req_' . $id)) {
            throw new RuntimeException('Esta conta já está sendo criada. Aguarde alguns segundos.');
        }
        try {
            return self::createNow($id);
        } finally {
            $DB->releaseLock('ativausuarios_req_' . $id);
        }
    }

    /** @return array{upn: string, warnings: list<string>} */
    private static function createNow(int $id): array
    {
        global $DB;
        $r = self::get($id);
        if ($r === null) {
            throw new RuntimeException('Pedido não encontrado.');
        }
        if (!in_array($r['status'], ['pending', 'failed'], true)) {
            throw new RuntimeException('Este pedido não está aguardando criação.');
        }
        $upn = (string) $r['upn'];
        if ($upn === '' || filter_var($upn, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('E-mail da conta inválido.');
        }
        $me = (int) Session::getLoginUserID();
        $steps = [];
        $step = static function (string $label, bool $ok, string $info = '') use (&$steps): void {
            $steps[] = ['label' => $label, 'ok' => $ok, 'info' => $info];
        };
        $save = static function (array $f) use ($DB, $id, &$steps): void {
            $DB->update(self::TABLE, $f + ['steps' => json_encode($steps, JSON_UNESCAPED_UNICODE), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        };

        try {
            // 1. Licenca
            $lic = Graph::mainLicense();
            if (!$lic['ok']) {
                throw new RuntimeException($lic['error'] !== '' ? $lic['error'] : 'Não foi possível consultar as licenças.');
            }
            if ($lic['available'] <= 0) {
                throw new RuntimeException('Sem licença ' . $lic['part'] . ' disponível (' . $lic['total'] . ' em uso). Compre ou libere uma licença e tente de novo.');
            }
            $step('Licença disponível', true, $lic['part'] . ': ' . $lic['available'] . ' livre(s)');
            // 2. Conta
            if (Graph::findUser($upn) !== null) {
                throw new RuntimeException('Já existe uma conta ' . $upn . ' na Microsoft. Edite o e-mail e tente de novo.');
            }
            [$first, $last] = Names::firstLast((string) $r['name']);
            $password = Names::password();
            // 3. Senha no Cofre antes de criar a conta: nunca fica conta sem a senha guardada
            $existed = Vault::userByLogin($upn);
            $old = $existed > 0 ? ($DB->request(['FROM' => Vault::TABLE, 'WHERE' => ['id' => $existed]])->current() ?: []) : [];
            $keep = static fn (string $k, string $new): string => trim((string) ($old[$k] ?? '')) !== '' ? (string) $old[$k] : $new;
            $logins = self::logins($upn);
            $vaultId = Vault::save([
                'id'       => $existed,
                'kind'     => 'user',
                'name'     => (string) $r['name'],
                'category' => 'Microsoft 365',
                'url'      => '',
                'sheet'    => $keep('sheet', self::VAULT_SHEET),
                'admission' => $keep('admission', (string) ($r['admission'] ?? '')),
                'protheus_user' => $keep('protheus_user', $logins['protheus']),
                'vpn_user' => $keep('vpn_user', $logins['vpn']),
                'username' => $upn,
                'password' => $password,
                'ref'      => (string) $r['registration'],
                'branch'   => (string) $r['unit'],
                'notes'    => 'Conta criada pelo GLPI' . ((int) $r['tickets_id'] > 0 ? ' (onboarding #' . TicketNumbers::of((int) $r['tickets_id']) . ')' : '') . ' em ' . date('d/m/Y H:i') . '.',
                'notes_loaded' => '1',
            ]);
            $step('Guardado no Cofre', true, 'Protheus ' . $logins['protheus'] . ' · VPN ' . $logins['vpn']);
            try {
                $graphId = Graph::createUser(Names::displayName((string) $r['name']), $first, $last, $upn, $password, (string) $r['role']);
            } catch (Throwable $e) {
                // Conta nao criada: tira a senha que acabou de entrar no cofre
                if ($existed === 0) {
                    $DB->delete(Vault::TABLE, ['id' => $vaultId, 'kind' => 'user']);
                }
                throw $e;
            }
            $step('Conta criada', true, $upn);
        } catch (Throwable $e) {
            $step('Criar conta', false, $e->getMessage());
            $save(['status' => 'failed', 'error' => $e->getMessage()]);
            throw new RuntimeException($e->getMessage());
        }

        $warnings = [];
        // 4. Licenca na conta (a Microsoft as vezes demora a enxergar a conta nova)
        $licensed = false;
        for ($i = 0; $i < 3 && !$licensed; $i++) {
            try {
                if ($i > 0) {
                    sleep(3);
                }
                Graph::assignLicense($graphId, $lic['sku_id']);
                $licensed = true;
                $step('Licença atribuída', true, $lic['part']);
            } catch (Throwable $e) {
                if ($i === 2) {
                    $warnings[] = 'Licença: ' . $e->getMessage();
                    $step('Licença atribuída', false, $e->getMessage());
                }
            }
        }
        // 5. Planilha do SharePoint, com a senha (pedido do T.I.)
        $sheetRow = 0;
        if (UsersConfig::sheetConfigured()) {
            try {
                $sheet = self::toSheet($r, $password);
                $sheetRow = $sheet['row'];
                Vault::log($vaultId, 'sheet', (string) $r['name']);
                $step('Planilha do SharePoint', true, $sheet['info']);
            } catch (Throwable $e) {
                $warnings[] = 'Planilha: ' . $e->getMessage();
                $step('Planilha do SharePoint', false, $e->getMessage());
            }
        }
        // 6. Assinatura
        try {
            $sigId = Signature::save([
                'name'   => trim($first . ' ' . $last),
                'role'   => (string) $r['role'],
                'branch' => (string) $r['branch'],
                'email'  => $upn,
                'phone'  => (string) $r['phone'],
                'ramal'  => (string) $r['ramal'],
            ], $id);
            if ((int) $r['tickets_id'] > 0) {
                self::attachSignature((int) $r['tickets_id'], (array) Signature::get($sigId));
            }
            $step('Assinatura de e-mail', true);
        } catch (Throwable $e) {
            $warnings[] = 'Assinatura: ' . $e->getMessage();
            $step('Assinatura de e-mail', false, $e->getMessage());
        }

        // 7. Chamado: resposta ao solicitante e status Em execucao
        if ((int) $r['tickets_id'] > 0) {
            $error = self::answerTicket((int) $r['tickets_id'], (string) $r['name'], $upn);
            $step('Resposta no chamado', $error === '', $error !== '' ? $error : 'Em execução');
            if ($error !== '') {
                $warnings[] = 'Resposta no chamado: ' . $error;
            }
        }

        $save([
            'status'        => 'created',
            'graph_id'      => $graphId,
            'vault_id'      => $vaultId,
            'sheet_row'     => $sheetRow,
            'error'         => $warnings !== [] ? implode("\n", $warnings) : null,
            'users_id_done' => $me,
            'date_done'     => date('Y-m-d H:i:s'),
        ]);
        self::followup((int) $r['tickets_id'], 'Conta Microsoft 365 criada: ' . $upn . ($licensed ? ' com licença ' . $lic['part'] : ' (licença ainda não atribuída)') . '. A senha está no Cofre de acessos > Usuários da Ativa. Assinatura de e-mail anexada.', true);
        self::notifyTI('Conta Microsoft 365 criada: ' . $r['name'], $upn . ' · por ' . self::userName($me), UsersConfig::url('account.php?id=' . $id), $me);
        return ['upn' => $upn, 'warnings' => $warnings];
    }

    /** @param array<string, mixed> $r pedido @return array{row: int, info: string} */
    private static function toSheet(array $r, string $password): array
    {
        $logins = self::logins((string) $r['upn']);
        $res = Graph::saveSheetRow([
            'name'         => (string) $r['name'],
            'upn'          => (string) $r['upn'],
            'password'     => $password,
            'protheus'     => $logins['protheus'],
            'vpn'          => $logins['vpn'],
            'registration' => (string) $r['registration'],
            'branch_code'  => (string) $r['branch_code'],
            'admission'    => !empty($r['admission']) ? date('d/m/Y', strtotime((string) $r['admission'])) : '',
        ]);
        return ['row' => $res['row'], 'info' => 'linha ' . $res['row'] . ($res['missing'] !== [] ? ' · sem coluna para: ' . implode(', ', $res['missing']) : '')];
    }

    /** Conta ja criada: completa na planilha o que ficou vazio (senha vem do Cofre). */
    public static function completeSheet(int $id): string
    {
        global $DB;
        $r = self::get($id);
        if ($r === null || $r['status'] !== 'created') {
            throw new RuntimeException('Só dá para completar a planilha depois da conta criada.');
        }
        // A senha sai do cofre: vale a mesma tranca dele
        if (!VaultLock::isUnlocked()) {
            throw new RuntimeException('Abra o Cofre de acessos com a senha e clique de novo em Completar na planilha.');
        }
        $vid = Vault::userByLogin((string) $r['upn']);
        $password = $vid > 0 ? (string) Vault::reveal($vid, 'sheet')['password'] : '';
        $sheet = self::toSheet($r, $password);
        $DB->update(self::TABLE, ['sheet_row' => $sheet['row'], 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        return 'Planilha completada: ' . $sheet['info'] . ($password === '' ? ' · a senha não está no Cofre' : '') . '.';
    }

    private static function attachSignature(int $ticketId, array $sig): void
    {
        $file = Signature::fileName($sig);
        $tmp = uniqid('assinatura_') . '_' . $file;
        file_put_contents(GLPI_TMP_DIR . '/' . $tmp, Signature::render($sig));
        $entity = 0;
        $ticket = new \Ticket();
        if ($ticket->getFromDB($ticketId)) {
            $entity = (int) $ticket->fields['entities_id'];
        }
        $docId = (int) (new \Document())->add(['name' => 'Assinatura - ' . $file, 'entities_id' => $entity, '_filename' => [$tmp]]);
        if ($docId > 0) {
            (new \Document_Item())->add([
                'documents_id' => $docId,
                'itemtype'     => 'Ticket',
                'items_id'     => $ticketId,
                'users_id'     => (int) Session::getLoginUserID(),
                'entities_id'  => $entity,
            ]);
        }
    }

    /**
     * Conta criada: responde ao solicitante em nome de quem criou (conta como 1a
     * resposta do SLA) e poe o chamado Em execucao, pelas mesmas regras da tela do
     * chamado. A conta ja existe, entao um erro aqui so vira aviso.
     */
    private static function answerTicket(int $ticketId, string $name, string $upn): string
    {
        $ticket = new \Ticket();
        if (!$ticket->getFromDB($ticketId)) {
            return 'chamado não encontrado.';
        }
        if ((int) $ticket->fields['status'] >= \Ticket::SOLVED) {
            return 'o chamado já foi finalizado, então nada foi enviado.';
        }
        $h = static fn (string $t): string => htmlspecialchars($t, ENT_NOQUOTES, 'UTF-8');
        $errors = [];
        foreach ([
            ['ticket_action' => 'reply', 'content' => '<p>Olá! A conta Microsoft de <strong>' . $h($name) . '</strong> foi criada: ' . $h($upn) . '.</p>'
                . '<p>O próximo passo é configurar a conta na máquina. Avisaremos por aqui quando estiver tudo pronto.</p>'],
            ['ticket_action' => 'status', 'status' => 'running'],
        ] as $post) {
            try {
                TicketView::handle($ticket, $post);
                $ticket->getFromDB($ticketId);
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                Toolbox::logInFile('ativausuarios', 'Resposta da conta criada #' . $ticketId . ': ' . $e->getMessage() . "\n");
            }
        }
        return implode(' ', $errors);
    }

    private static function followup(int $ticketId, string $text, bool $private): void
    {
        if ($ticketId <= 0) {
            return;
        }
        try {
            (new \ITILFollowup())->add([
                'itemtype'      => 'Ticket',
                'items_id'      => $ticketId,
                'content'       => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
                'is_private'    => $private ? 1 : 0,
                '_disablenotif' => true,
            ]);
        } catch (Throwable $e) {
            Toolbox::logInFile('ativausuarios', 'Acompanhamento #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
    }

    /** Sino (e Windows) do T.I.: setor das melhorias e gestores dele. */
    private static function notifyTI(string $title, string $sub, string $url, int $except = 0): void
    {
        if (!class_exists(NotificationsMenu::class) || !class_exists(Managers::class)) {
            return;
        }
        $ids = array_unique(array_merge(Managers::improvementTeam(), Managers::improvementApprovers()));
        foreach ($ids as $uid) {
            if ((int) $uid !== $except) {
                NotificationsMenu::pushFeed((int) $uid, 'approval', $title, $sub, $url);
            }
        }
    }
}
