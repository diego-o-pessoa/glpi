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
