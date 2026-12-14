<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * Onboarding de Colaborador (card da Visao Geral do Self-Service): o DP
 * preenche um formulario e vira um chamado Administrativo > Onboarding de
 * Colaborador (Servico). Se precisa de computador/monitor e nao ha estoque
 * (itens com status "Em estoque" e sem usuario), abre outro chamado em
 * Administrativo > Compras, ligado ao do onboarding.
 */
final class Onboarding
{
    public const STOCK_STATE = 'Em estoque';
    public const MIN_DAYS = 3;
    public const BUY_DAYS = 30;
    public const PERIPHERALS = ['Mouse', 'Teclado', 'Headset', 'Webcam'];
    public const PHONE = ['chip_phone' => 'Sim, aparelho + chip', 'chip' => 'Só chip', 'no' => 'Não'];

    /** Dias uteis (seg a sex) entre hoje e a data de inicio, sem contar os dois. */
    public static function businessDaysUntil(string $date): int
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$start) {
            return 0;
        }
        $day = new \DateTimeImmutable('tomorrow');
        $n = 0;
        while ($day < $start && $n < 400) {
            if ((int) $day->format('N') <= 5) {
                $n++;
            }
            $day = $day->modify('+1 day');
        }
        return $n;
    }

    /** Setores (grupos) e unidades (localizacoes) do GLPI. */
    public static function options(): array
    {
        global $DB;
        $groups = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_groups', 'ORDER' => 'completename']) as $g) {
            $groups[(int) $g['id']] = (string) $g['completename'];
        }
        $locations = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_locations', 'ORDER' => 'completename']) as $l) {
            $locations[(int) $l['id']] = (string) $l['completename'];
        }
        return ['groups' => $groups, 'locations' => Branch::sorted($locations)];
    }

    /** Status de item "Em estoque" (cria na primeira vez, visivel para computador e monitor). */
    public static function stockStateId(): int
    {
        global $DB;
        $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_states', 'WHERE' => ['name' => self::STOCK_STATE], 'LIMIT' => 1])->current();
        if ($row) {
            return (int) $row['id'];
        }
        try {
            return (int) (new \State())->add([
                'name'                => self::STOCK_STATE,
                'entities_id'         => 0,
                'is_recursive'        => 1,
                'is_visible_computer' => 1,
                'is_visible_monitor'  => 1,
                'comment'             => 'Equipamento livre para novos colaboradores (Onboarding).',
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Status Em estoque: ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    /**
     * Quantos itens livres no estoque: notebook, desktop e monitor.
     *
     * @return array{notebook: int, desktop: int, monitor: int}
     */
    public static function stock(): array
    {
        global $DB;
        $out = ['notebook' => 0, 'desktop' => 0, 'monitor' => 0];
        $state = self::stockStateId();
        if ($state <= 0) {
            return $out;
        }
        $free = ['states_id' => $state, 'users_id' => 0, 'is_deleted' => 0, 'is_template' => 0];
        foreach ($DB->request([
            'SELECT'    => ['ct.name AS type'],
            'FROM'      => 'glpi_computers AS c',
            'LEFT JOIN' => ['glpi_computertypes AS ct' => ['ON' => ['ct' => 'id', 'c' => 'computertypes_id']]],
            'WHERE'     => ['c.states_id' => $state, 'c.users_id' => 0, 'c.is_deleted' => 0, 'c.is_template' => 0],
        ]) as $r) {
            $out[preg_match('/note|lap|port/i', (string) ($r['type'] ?? '')) ? 'notebook' : 'desktop']++;
        }
        $out['monitor'] = countElementsInTable('glpi_monitors', $free);
        return $out;
    }

    /**
     * Abre o chamado de onboarding (e o de Compras, se faltar equipamento).
     *
     * @return array{id: int, purchase: int, late: bool}
     * @throws \InvalidArgumentException campo obrigatorio faltando
     */
    /**
     * Licencas Microsoft 365 livres para o formulario do DP (Ativa Usuarios).
     * null = plugin desligado ou sem como consultar.
     *
     * @return array{available: int, total: int}|null
     */
    public static function m365Licenses(): ?array
    {
        if (!\Plugin::isPluginActive('ativausuarios') || !class_exists(\GlpiPlugin\Ativausuarios\Graph::class) || !\GlpiPlugin\Ativausuarios\Graph::configured()) {
            return null;
        }
        $m = \GlpiPlugin\Ativausuarios\Graph::mainLicense();
        return $m['ok'] ? ['available' => $m['available'], 'total' => $m['total']] : null;
    }

    public static function create(array $p, int $uid): array
    {
        $t = static fn (string $k): string => trim((string) ($p[$k] ?? ''));
        $yes = static fn (string $k): bool => ($p[$k] ?? '') === 'yes';
        $opts = self::options();

        $name = $t('name');
        $reg = $t('registration');
        $date = $t('start_date');
        $role = $t('role');
        $groupId = (int) ($p['group'] ?? 0);
        $locationId = (int) ($p['location'] ?? 0);
        $missing = [];
        foreach (['Nome completo' => $name, 'Matrícula' => $reg, 'Data de início' => $date, 'Cargo' => $role] as $label => $v) {
            if ($v === '') {
                $missing[] = $label;
            }
        }
        if (!isset($opts['groups'][$groupId])) {
            $missing[] = 'Setor';
        }
        if (!isset($opts['locations'][$locationId])) {
            $missing[] = 'Unidade';
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException('Preencha: ' . implode(', ', $missing) . '.');
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$start) {
            throw new \InvalidArgumentException('Data de início inválida.');
        }
        $sector = $opts['groups'][$groupId];
        $unit = $opts['locations'][$locationId] ?? '';
        $days = self::businessDaysUntil($date);

        // Acessos
        $copy = $yes('copy_profile');
        $access = [];
        if ($copy) {
            $access['Copiar perfil de acessos de'] = $t('copy_from') !== '' ? $t('copy_from') : '(não informado)';
        } else {
            $access['E-mail corporativo'] = $yes('email') ? 'Sim' : 'Não';
            $access['Microsoft 365 / Teams'] = $yes('m365') ? 'Sim' : 'Não';
            $access['Protheus'] = $yes('protheus') ? 'Sim' . self::detail(['Módulos' => $t('protheus_modules'), 'Filiais' => $t('protheus_branches')]) : 'Não';
            $access['CRM'] = $yes('crm') ? 'Sim' . self::detail(['Perfil' => $t('crm_profile')]) : 'Não';
            $access['Painéis de BI'] = $yes('bi') ? 'Sim' . self::detail(['Quais' => $t('bi_panels')]) : 'Não';
        }
        if ($t('other_systems') !== '') {
            $access['Outros sistemas'] = $t('other_systems');
        }

        // Equipamentos
        $stock = self::stock();
        $hasPc = ($p['has_pc'] ?? '') === 'yes';
        $pcType = ($p['pc_type'] ?? '') === 'desktop' ? 'desktop' : 'notebook';
        $buy = [];
        if (!$hasPc && $stock[$pcType] <= 0) {
            $buy[] = $pcType === 'desktop' ? 'Desktop' : 'Notebook';
        }
        // Ja tem computador: os perifericos vem com ele (bloqueados no formulario)
        $periph = $hasPc ? [] : array_values(array_intersect(self::PERIPHERALS, (array) ($p['peripherals'] ?? [])));
        $equip = [
            'Já tem computador disponível?' => $hasPc ? 'Sim' : 'Não, precisa de um',
        ];
        if (!$hasPc) {
            $equip['Tipo de computador'] = ($pcType === 'desktop' ? 'Desktop' : 'Notebook') . ($stock[$pcType] > 0 ? ' (há ' . $stock[$pcType] . ' em estoque)' : ' (sem estoque)');
        }
        if (!$hasPc) {
            $equip['Periféricos'] = $periph !== [] ? implode(', ', $periph) : 'Nenhum';
        }
        $equip['Celular corporativo'] = self::PHONE[(string) ($p['phone'] ?? 'no')] ?? 'Não';
        if ($t('printer') !== '') {
            $equip['Impressora a configurar'] = $t('printer');
        }
        if ($t('desk') !== '') {
            $equip['Estação de trabalho / mesa'] = $t('desk');
        }

        $subject = '[Onboarding] ' . $name . ' – início ' . $start->format('d/m/Y') . ' – ' . $sector;
        $person = [
            'Nome completo'  => $name,
            'Matrícula'      => $reg,
            'Data de início' => $start->format('d/m/Y') . ' (' . $days . ' dia' . ($days === 1 ? '' : 's') . ' úte' . ($days === 1 ? 'il' : 'is') . ')',
            'Cargo'          => $role,
            'Setor'          => $sector,
            'Unidade'        => $unit !== '' ? $unit : '—',
        ];
        $notes = [];
        if ($days < self::MIN_DAYS) {
            $notes[] = 'Pedido fora do prazo de ' . self::MIN_DAYS . ' dias úteis: será atendido conforme disponibilidade.';
        }
        if ($buy !== []) {
            $notes[] = 'Sem estoque de ' . implode(' e ', $buy) . ': aberto pedido de compra para o gestor do T.I.; prazo de ' . self::BUY_DAYS . ' dias úteis.';
        }
        $content = ($notes !== [] ? self::box($notes) : '')
            . self::table('Dados do colaborador', $person)
            . self::table('Acessos', $access)
            . self::table('Equipamentos', $equip)
            . ($t('notes') !== '' ? '<h3>Observações</h3><p>' . nl2br(self::e($t('notes'))) . '</p>' : '');

        $id = self::ticket($subject, $content, 'Administrativo', 'Onboarding de Colaborador', $uid, $locationId);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Não foi possível abrir o chamado. Tente de novo.');
        }
        $purchase = 0;
        if ($buy !== []) {
            $purchase = self::ticket(
                '[Compras] ' . implode(' + ', $buy) . ' para ' . $name . ' – início ' . $start->format('d/m/Y'),
                PurchaseRequest::summary($uid, implode(' e ', $buy), $name . ' no setor ' . $sector, 'é novo colaborador (onboarding #' . $id . ')')
                    . self::table('Itens', ['Comprar' => implode(', ', $buy), 'Data de início' => $start->format('d/m/Y'), 'Unidade' => $unit !== '' ? $unit : '—'])
                    . '<p>Prazo de ' . self::BUY_DAYS . ' dias úteis.</p>',
                'Administrativo',
                'Compras',
                $uid,
                $locationId
            );
            if ($purchase > 0) {
                PurchaseRequest::toManager($purchase, '[Compras] ' . implode(' + ', $buy) . ' para ' . $name);
                try {
                    (new \Ticket_Ticket())->add(['tickets_id_1' => $id, 'tickets_id_2' => $purchase, 'link' => \Ticket_Ticket::LINK_TO]);
                } catch (\Throwable $e) {
                    Toolbox::logInFile('ativacentral', 'Ligar chamado de Compras: ' . $e->getMessage() . "\n");
                }
            }
        }
        // Ativa Usuarios: pedido da conta Microsoft 365 para o T.I. aprovar e criar
        $account = 0;
        if (\Plugin::isPluginActive('ativausuarios') && class_exists(\GlpiPlugin\Ativausuarios\Requests::class)) {
            $account = \GlpiPlugin\Ativausuarios\Requests::fromOnboarding($id, $p, $unit, $sector, $uid);
        }
        return ['id' => $id, 'purchase' => $purchase, 'late' => $days < self::MIN_DAYS, 'account' => $account];
    }

    private static function ticket(string $name, string $content, string $cat, string $sub, int $uid, int $locationId): int
    {
        $catId = TicketCategories::idOf($cat, $sub);
        $input = [
            'name'                => mb_substr($name, 0, 250),
            'content'             => $content,
            'itilcategories_id'   => $catId,
            'priority'            => 3,
            'type'                => Ticket::DEMAND_TYPE,
            'users_id_recipient'  => $uid,
            '_users_id_requester' => $uid,
            'requesttypes_id'     => 1,
            'entities_id'         => (int) ($_SESSION['glpiactive_entity'] ?? 0),
        ];
        if ($locationId > 0) {
            $input['locations_id'] = $locationId;
        }
        try {
            $id = (int) (new Ticket())->add($input);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Chamado de onboarding: ' . $e->getMessage() . "\n");
            return 0;
        }
        if ($id > 0) {
            Statuses::saveKind($id, 'service');
        }
        return $id;
    }

    private static function detail(array $parts): string
    {
        $parts = array_filter($parts, static fn ($v): bool => $v !== '');
        if ($parts === []) {
            return '';
        }
        $out = [];
        foreach ($parts as $k => $v) {
            $out[] = $k . ': ' . $v;
        }
        return ' — ' . implode('; ', $out);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function box(array $lines): string
    {
        return '<p style="padding:8px 12px;border-radius:8px;background:#fff7e6;color:#7a4b00"><b>Atenção:</b> ' . implode('<br>', array_map([self::class, 'e'], $lines)) . '</p>';
    }

    private static function table(string $title, array $rows): string
    {
        $html = '<h3>' . self::e($title) . '</h3><table style="border-collapse:collapse;width:100%">';
        foreach ($rows as $k => $v) {
            $html .= '<tr><td style="padding:4px 10px;border:1px solid #e5e7eb;width:38%;color:#4b5563"><b>' . self::e((string) $k) . '</b></td>'
                . '<td style="padding:4px 10px;border:1px solid #e5e7eb">' . self::e((string) $v) . '</td></tr>';
        }
        return $html . '</table>';
    }
}
