<?php

namespace GlpiPlugin\Ativacentral;

use Session;
use Toolbox;

/**
 * Escala do plantao de sabado (agenda do T.I.): quem fica em cada sabado.
 * Mostrada no Diario do plantao; o gestor do T.I. (ShiftLog::canApprove)
 * monta a escala, quem entra recebe aviso no sino e, na sexta, um lembrete
 * (pela acao automatica ShiftLog).
 */
final class ShiftSchedule
{
    public const TABLE = 'glpi_plugin_ativacentral_shiftschedule';

    private const WEEKS = 10;

    public static function canEdit(): bool
    {
        return ShiftLog::canApprove();
    }

    /** Pessoas do T.I. que podem entrar na escala: setor das melhorias + gestores. @return array<int, string> */
    public static function team(): array
    {
        // So o setor do T.I., sem os gestores (quem monta a escala)
        $ids = array_diff(array_unique(Managers::improvementTeam()), Managers::improvementApprovers());
        // Sem id invalido (0) e sem o robo Jarbas
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        $out = [];
        foreach ($ids as $id) {
            if ((int) $id <= 0 || (int) $id === $jarbas || countElementsInTable('glpi_users', ['id' => (int) $id, 'name' => 'jarbas']) > 0) {
                continue;
            }
            $out[(int) $id] = self::name((int) $id);
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** Proximos sabados (o de hoje inclusive) com quem esta na escala. */
    public static function upcoming(): array
    {
        $t = strtotime('today');
        $first = (int) date('w', $t) === 6 ? $t : strtotime('next saturday', $t);
        $start = strtotime(ShiftLog::startDay());
        if ($start > $first) {
            $first = (int) date('w', $start) === 6 ? $start : strtotime('next saturday', $start);
        }
        $days = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $days[] = date('Y-m-d', strtotime('+' . ($i * 7) . ' days', $first));
        }
        $people = self::people($days);
        $me = (int) Session::getLoginUserID();
        $out = [];
        foreach ($days as $i => $d) {
            $p = $people[$d] ?? [];
            $out[] = [
                'day'    => $d,
                'label'  => date('d/m', strtotime($d)),
                'when'   => $i === 0 ? ((int) date('w') === 6 ? 'Hoje' : 'Este sábado') : ($i === 1 ? 'Próximo' : 'Em ' . ($i) . ' semanas'),
                'people' => $p,
                'mine'   => isset($p[$me]),
            ];
        }
        return $out;
    }

    /** @param list<string> $days @return array<string, array<int, string>> dia => [id => nome] */
    public static function people(array $days): array
    {
        global $DB;
        if ($days === [] || !self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['day' => $days], 'ORDER' => 'id']) as $r) {
            $out[(string) $r['day']][(int) $r['users_id']] = self::name((int) $r['users_id']);
        }
        return $out;
    }

    public static function add(string $day, int $userId): void
    {
        global $DB;
        self::check($day);
        if (!isset(self::team()[$userId])) {
            throw new \InvalidArgumentException('Escolha uma pessoa do T.I.');
        }
        if (!self::ensureTable() || countElementsInTable(self::TABLE, ['day' => $day, 'users_id' => $userId]) > 0) {
            return;
        }
        $DB->insert(self::TABLE, ['day' => $day, 'users_id' => $userId, 'created_by' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s')]);
        if ($userId !== (int) Session::getLoginUserID()) {
            NotificationsMenu::pushFeed($userId, 'shift', 'Você está na escala do plantão de sábado, ' . date('d/m', strtotime($day)), 'Escala montada por ' . self::name((int) Session::getLoginUserID()), ShiftLog::url());
        }
    }

    public static function remove(string $day, int $userId): void
    {
        global $DB;
        self::check($day);
        if (self::ensureTable()) {
            $DB->delete(self::TABLE, ['day' => $day, 'users_id' => $userId]);
        }
    }

    /** Preenche os sabados vazios em rodizio, continuando de quem ficou por ultimo. @return int sabados preenchidos */
    public static function rotate(): int
    {
        global $DB;
        $team = array_keys(self::team());
        if ($team === [] || !self::ensureTable()) {
            return 0;
        }
        // Quem ficou por ultimo: continua a partir da pessoa seguinte
        $last = $DB->request(['SELECT' => 'users_id', 'FROM' => self::TABLE, 'ORDER' => ['day DESC', 'id DESC'], 'LIMIT' => 1])->current();
        $pos = $last ? array_search((int) $last['users_id'], $team, true) : false;
        $pos = $pos === false ? -1 : $pos;
        $done = 0;
        foreach (self::upcoming() as $d) {
            if ($d['people'] !== []) {
                continue;
            }
            $pos = ($pos + 1) % count($team);
            self::add($d['day'], $team[$pos]);
            $done++;
        }
        return $done;
    }

    /** Lembrete na sexta para quem esta na escala de amanha (1x por sabado). */
    public static function remind(): int
    {
        if ((int) date('w') !== 5 || (int) date('G') < 9) {
            return 0;
        }
        $day = date('Y-m-d', strtotime('tomorrow'));
        $key = 'shift_remind_' . $day;
        if (!empty(\Config::getConfigurationValues('plugin:ativacentral', [$key])[$key])) {
            return 0;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [$key => '1']);
        $people = self::people([$day])[$day] ?? [];
        foreach ($people as $id => $n) {
            $others = array_diff_key($people, [$id => true]);
            NotificationsMenu::pushFeed((int) $id, 'shift', 'Amanhã (sábado, ' . date('d/m', strtotime($day)) . ') é o seu plantão', $others !== [] ? 'Junto com ' . implode(', ', $others) : 'Bom plantão!', ShiftLog::url());
        }
        return count($people);
    }

    private static function check(string $day): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || (int) date('w', strtotime($day)) !== 6) {
            throw new \InvalidArgumentException('Escolha um sábado.');
        }
        if ($day < date('Y-m-d')) {
            throw new \InvalidArgumentException('Esse sábado já passou.');
        }
    }

    private static function name(int $id): string
    {
        $n = UserNames::clean((string) getUserName($id));
        return $n !== '' ? $n : 'Usuário #' . $id;
    }

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `day` date NOT NULL,
                    `users_id` int unsigned NOT NULL,
                    `created_by` int unsigned NOT NULL DEFAULT 0,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `day_user` (`day`, `users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Escala do plantao: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }
}
