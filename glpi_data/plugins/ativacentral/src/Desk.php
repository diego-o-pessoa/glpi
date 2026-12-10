<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Dados da lista do programa Ativa Atendimento (Windows), servidos pela
 * API front/desk.api.php. Os dados vem de TicketsList.
 */
final class Desk
{
    /** Central e programa sao so do T.I.; quem administra o GLPI tambem entra. */
    public static function allowed(): bool
    {
        return Vault::isTI() || (bool) Session::haveRight('config', UPDATE);
    }

    /** Grupos do sino que nao sao de chamado, melhoria ou projeto: fora do programa. */
    private const NOTIF_SKIP_GROUPS = ['machines', 'shifts', 'certificates'];

    /** Quem usou o programa nos ultimos dias nao recebe aviso pelo agente (Guardian). */
    private const APP_DAYS = 30;

    /**
     * Avisos do programa: os mesmos do sino, so de chamados, melhorias e
     * projetos (sem alertas das maquinas, plantao e certificados).
     */
    public static function notices(): array
    {
        $data = NotificationsMenu::data('');
        $groups = [];
        foreach ($data['groups'] ?? [] as $g) {
            if (in_array((string) ($g['key'] ?? ''), self::NOTIF_SKIP_GROUPS, true)) {
                continue;
            }
            if (($g['key'] ?? '') === 'feed') {
                $g['items'] = array_values(array_filter($g['items'], static fn ($it) => self::isWorkNotice((string) ($it['url'] ?? ''))));
                if ($g['items'] === []) {
                    continue;
                }
                $g['count'] = count($g['items']);
            }
            $groups[] = $g;
        }
        $data['groups'] = $groups;
        return $data;
    }

    /** Aviso do feed que leva a chamado, melhoria ou projeto/tarefa. */
    private static function isWorkNotice(string $url): bool
    {
        return (bool) preg_match('~(ticket|improvement|project|task)[a-z_.]*\.php~i', $url)
            && !preg_match('~(shift|certificate)~i', $url);
    }

    /** Marca que a pessoa usa o programa (no maximo 1x por hora por sessao). */
    public static function touchApp(): void
    {
        $uid = (int) Session::getLoginUserID();
        if ($uid <= 0 || (($_SESSION['ac_desk_touch'] ?? 0) > time() - 3600)) {
            return;
        }
        $_SESSION['ac_desk_touch'] = time();
        try {
            \Config::setConfigurationValues('plugin:ativacentral', ['desk_app_' . $uid => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            // segue sem marcar
        }
    }

    /** A pessoa tem o programa (usou nos ultimos APP_DAYS dias)? */
    public static function usesApp(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $key = 'desk_app_' . $uid;
        $last = (string) (\Config::getConfigurationValues('plugin:ativacentral', [$key])[$key] ?? '');
        return $last !== '' && strtotime($last) >= strtotime('-' . self::APP_DAYS . ' days');
    }

    /**
     * O login pela Microsoft abre no perfil padrao da pessoa, que pode ser o
     * Self-Service. O programa precisa da interface central: troca para o
     * primeiro perfil central que a pessoa tiver (so nesta sessao do programa).
     */
    public static function useCentralProfile(): void
    {
        global $DB;
        if (Session::getCurrentInterface() === 'central') {
            return;
        }
        $ids = array_map('intval', array_keys($_SESSION['glpiprofiles'] ?? []));
        if ($ids === []) {
            return;
        }
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_profiles',
            'WHERE'  => ['id' => $ids, 'interface' => 'central'],
            'ORDER'  => 'id ASC',
            'LIMIT'  => 1,
        ])->current();
        if ($row) {
            Session::changeProfile((int) $row['id']);
        }
    }

    /**
     * Exclui de vez (sem lixeira) chamados/melhorias e os dados do Ativa Central
     * ligados a eles. Usado pela lista do GLPI e pelo programa.
     *
     * @param list<int> $ids
     * @return array{done: int, denied: int}
     */
    public static function purge(array $ids): array
    {
        global $DB;
        $done = 0;
        $denied = 0;
        foreach (array_values(array_unique(array_filter(array_map('intval', $ids)))) as $id) {
            $ticket = new Ticket();
            if (!$ticket->getFromDB($id) || !$ticket->canPurgeItem()) {
                $denied++;
                continue;
            }
            if ($ticket->delete(['id' => $id], true)) {
                $done++;
                foreach (['glpi_plugin_ativacentral_improvements', 'glpi_plugin_ativacentral_ticketkinds', 'glpi_plugin_ativacentral_ticketevents', 'glpi_plugin_ativacentral_slastate', 'glpi_plugin_ativacentral_ticketmodules', 'glpi_plugin_ativacentral_ticketclosed', 'glpi_plugin_ativacentral_openapprovals'] as $table) {
                    if ($DB->tableExists($table) && $DB->fieldExists($table, 'tickets_id')) {
                        $DB->delete($table, ['tickets_id' => $id]);
                    }
                }
            }
        }
        return ['done' => $done, 'denied' => $denied];
    }

    /** Linhas da lista (tambem usadas na atualizacao automatica). */
    public static function rows(): array
    {
        $data = TicketsList::data();
        $rows = [];
        foreach ($data['tickets'] as $t) {
            $rows[] = [
                'id'        => $t['id'],
                'name'      => $t['name'],
                'category'  => $t['category'],
                'cat'       => $t['cat_root'],
                'module'    => $t['module'],
                'prio'      => min(5, max(2, (int) $t['priority'])),
                'prio_label' => TicketForm::PRIORITIES[min(5, max(2, (int) $t['priority']))] ?? $t['priority_label'],
                'requester' => $t['requester'],
                'techs'     => $t['techs'],
                'mine'      => $t['mine'],
                'watching'  => $t['watching'],
                'open'      => $t['open'],
                'sit'       => $t['situation'],
                'sit_label' => $t['sit_label'],
                'sit_tone'  => $t['sit_tone'],
                'st'        => $t['st'],
                'st_label'  => $t['st_label'],
                'st_tone'   => $t['st_tone'],
                'sla'       => $t['sla'] === null ? null : ['label' => $t['sla']['label'], 'tone' => $t['sla']['tone']],
                'sla_key'   => $t['sla_key'],
                'date'      => $t['date'],
                'ts'        => $t['ts'],
                'age'       => $t['age'],
            ];
        }
        return $rows;
    }
}
