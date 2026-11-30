<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Listas de pessoas (projetos/tarefas): so quem tem " - Ativa Locação" no
 * nome (some "glpi", contas tecnicas, logins soltos). O sufixo some na tela
 * pelo shell.js. Uso: User::dropdown([... 'used' => PeoplePicker::hidden()]).
 */
final class PeoplePicker
{
    /**
     * Usuarios que ficam de fora da lista.
     *
     * @param list<int> $keep ids que precisam continuar (ja escolhidos)
     * @return list<int>
     */
    public static function hidden(array $keep = []): array
    {
        global $DB;
        static $hidden = null;
        if ($hidden === null) {
            $hidden = [];
            foreach ($DB->request(['SELECT' => ['id', 'realname', 'firstname'], 'FROM' => 'glpi_users']) as $u) {
                if (stripos((string) $u['realname'] . ' ' . (string) $u['firstname'], 'Ativa Loca') === false) {
                    $hidden[] = (int) $u['id'];
                }
            }
        }
        return array_values(array_diff($hidden, array_map('intval', $keep)));
    }
}
