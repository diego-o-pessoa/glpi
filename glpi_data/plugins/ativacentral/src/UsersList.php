<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use User;

/**
 * Usuarios e equipes > lista de usuarios no estilo do Ativa Central
 * (front/users.php): cabe na tela, nome limpo, contato, setor e local,
 * perfis, ultimo acesso e situacao. Cada linha abre a tela nova do usuario.
 */
final class UsersList
{
    public static function url(): string
    {
        return Shell::url('/front/users.php');
    }

    public static function canView(): bool
    {
        return (bool) User::canView();
    }

    /**
     * Grava o ultimo acesso de quem esta usando o GLPI (no maximo a cada 5 min
     * por sessao). O login pelo SSO (SAML) nao preenche last_login sozinho.
     */
    public static function touch(): void
    {
        global $DB;
        try {
            $uid = (int) (Session::getLoginUserID() ?: 0);
            if ($uid <= 0 || (int) ($_SESSION['ac_last_touch'] ?? 0) > time() - 300) {
                return;
            }
            $_SESSION['ac_last_touch'] = time();
            $DB->update('glpi_users', ['last_login' => date('Y-m-d H:i:s')], ['id' => $uid]);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Ultimo acesso: ' . $e->getMessage() . "\n");
        }
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        global $DB;

        // So quem tem autorizacao nas entidades ativas (como a lista do GLPI);
        // sem autorizacao nenhuma aparece para quem enxerga a entidade raiz
        $entities = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []));
        $profiles = [];
        foreach ($DB->request([
            'SELECT'    => ['pu.users_id', 'pu.entities_id', 'p.name'],
            'FROM'      => 'glpi_profiles_users AS pu',
            'INNER JOIN' => ['glpi_profiles AS p' => ['ON' => ['pu' => 'profiles_id', 'p' => 'id']]],
        ]) as $r) {
            $uid = (int) $r['users_id'];
            $profiles[$uid]['all'] = true;
            if (in_array((int) $r['entities_id'], $entities, true)) {
                $profiles[$uid]['names'][(string) $r['name']] = true;
            }
        }
        $seeOrphans = in_array(0, $entities, true);

        $groups = [];
        foreach ($DB->request([
            'SELECT'     => ['gu.users_id', 'g.name', 'g.completename'],
            'FROM'       => 'glpi_groups_users AS gu',
            'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]],
            'ORDER'      => 'g.completename',
        ]) as $r) {
            $groups[(int) $r['users_id']][] = (string) $r['name'];
        }

        $emails = [];
        foreach ($DB->request(['SELECT' => ['users_id', 'email', 'is_default'], 'FROM' => 'glpi_useremails', 'ORDER' => ['is_default DESC', 'id ASC']]) as $r) {
            $emails[(int) $r['users_id']] ??= (string) $r['email'];
        }

        $list = [];
        $kpi = ['total' => 0, 'active' => 0, 'inactive' => 0, 'noprofile' => 0, 'idle' => 0];
        $idleLimit = strtotime('-90 days');
        foreach ($DB->request([
            'SELECT'    => ['u.id', 'u.name', 'u.firstname', 'u.realname', 'u.phone', 'u.mobile', 'u.is_active',
                'u.last_login', 'u.authtype', 'u.registration_number', 'l.completename AS location', 't.name AS title'],
            'FROM'      => 'glpi_users AS u',
            'LEFT JOIN' => [
                'glpi_locations AS l'  => ['ON' => ['u' => 'locations_id', 'l' => 'id']],
                'glpi_usertitles AS t' => ['ON' => ['u' => 'usertitles_id', 't' => 'id']],
            ],
            'WHERE'     => ['u.is_deleted' => 0],
        ]) as $r) {
            $id = (int) $r['id'];
            $prof = $profiles[$id] ?? [];
            if (empty($prof['names']) && (!empty($prof['all']) || !$seeOrphans)) {
                continue;
            }
            $login = (string) $r['name'];
            $name = UserNames::clean(trim((string) $r['firstname'] . ' ' . (string) $r['realname']));
            if ($name === '') {
                $name = $login;
            }
            $loc = (string) $r['location'];
            $last = (string) ($r['last_login'] ?? '');
            $active = (int) $r['is_active'] === 1;
            $idle = $active && ($last === '' || strtotime($last) < $idleLimit);
            $profNames = array_keys($prof['names'] ?? []);
            sort($profNames, SORT_NATURAL | SORT_FLAG_CASE);
            $item = [
                'id'        => $id,
                'name'      => $name,
                'login'     => $login,
                'initials'  => self::initials($name),
                'title'     => (string) $r['title'],
                'email'     => $emails[$id] ?? '',
                'phone'     => trim((string) $r['mobile']) !== '' ? (string) $r['mobile'] : (string) $r['phone'],
                'groups'    => implode(', ', $groups[$id] ?? []),
                'location'  => $loc !== '' ? trim((string) preg_replace('/^.*>\s*/', '', $loc)) : '',
                'location_full' => str_replace(' > ', ' › ', $loc),
                'profiles'  => $profNames,
                'active'    => $active,
                'idle'      => $idle,
                'last'      => $last !== '' ? date('d/m/Y H:i', strtotime($last)) : '',
                'last_sort' => $last !== '' ? date('YmdHi', strtotime($last)) : '0',
                'last_ago'  => $last !== '' ? self::ago(strtotime($last)) : 'Nunca entrou',
                'url'       => UserPage::url($id),
            ];
            $list[] = $item;
            $kpi['total']++;
            $kpi[$active ? 'active' : 'inactive']++;
            $kpi['noprofile'] += $profNames === [] ? 1 : 0;
            $kpi['idle'] += $idle ? 1 : 0;
        }
        usort($list, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $count = static function (callable $keys) use ($list): array {
            $out = [];
            foreach ($list as $u) {
                foreach ($keys($u) as $k) {
                    if ($k !== '') {
                        $out[$k] = ($out[$k] ?? 0) + 1;
                    }
                }
            }
            uksort($out, 'strnatcasecmp');
            return $out;
        };
        return [
            'users'     => $list,
            'kpis'      => $kpi,
            'profiles'  => $count(static fn ($u) => $u['profiles']),
            'groups'    => $count(static fn ($u) => $u['groups'] !== '' ? explode(', ', $u['groups']) : []),
            'locations' => Branch::sortedKeys($count(static fn ($u) => [$u['location']])),
            'new_url'   => User::canCreate() ? Shell::glpiUrl('/front/user.form.php') : '',
            'css_url'   => Shell::assetUrl('css/app.css'),
        ];
    }

    private static function ago(int $ts): string
    {
        $days = (int) floor((strtotime('today') - strtotime(date('Y-m-d', $ts))) / 86400);
        return match (true) {
            $days <= 0  => 'Hoje',
            $days === 1 => 'Ontem',
            $days < 30  => 'Há ' . $days . ' dias',
            $days < 365 => 'Há ' . (int) floor($days / 30) . ((int) floor($days / 30) === 1 ? ' mês' : ' meses'),
            default     => 'Há mais de 1 ano',
        };
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
        return mb_strtoupper($first . $last);
    }
}
