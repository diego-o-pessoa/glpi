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

    /** Nome sem o sufixo " - Ativa Locação". */
    public static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca(ç|c)(ã|a)o\s*$/iu', '', $name));
    }

    /**
     * Lista de todas as pessoas " - Ativa Locação" (ativas), nome limpo e
     * com busca (select2 sem minimo de itens).
     *
     * @param list<int> $selected
     * @param list<int> $exclude
     */
    public static function select(string $name, array $selected = [], bool $multiple = false, array $exclude = [], string $placeholder = 'Escolha a pessoa', string $form = ''): string
    {
        global $DB;
        $selected = array_map('intval', $selected);
        $exclude = array_map('intval', $exclude);
        $people = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'realname', 'firstname'],
            'FROM'   => 'glpi_users',
            'WHERE'  => ['is_deleted' => 0, 'is_active' => 1],
        ]) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            if (stripos($full, 'Ativa Loca') === false) {
                continue;
            }
            $id = (int) $u['id'];
            if (in_array($id, $exclude, true) && !in_array($id, $selected, true)) {
                continue;
            }
            $people[$id] = self::cleanName($full);
        }
        natcasesort($people);
        $domId = 'acpp_' . mt_rand(100000, 999999);
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $html = '<select id="' . $domId . '" name="' . $h($name) . ($multiple ? '[]' : '') . '"' . ($multiple ? ' multiple' : '') . ($form !== '' ? ' form="' . $h($form) . '"' : '') . ' style="width:100%">';
        if (!$multiple) {
            $html .= '<option value="0">' . $h($placeholder) . '</option>';
        }
        foreach ($people as $id => $label) {
            $html .= '<option value="' . $id . '"' . (in_array($id, $selected, true) ? ' selected' : '') . '>' . $h($label) . '</option>';
        }
        $html .= '</select>';
        $html .= '<script>(function(){var go=function(){var $=window.jQuery;if(!$||!$.fn||!$.fn.select2){return;}'
            . '$("#' . $domId . '").select2({width:"100%",minimumResultsForSearch:0,placeholder:' . json_encode($placeholder) . ','
            . 'language:{noResults:function(){return "Ninguém encontrado";}}});};'
            . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",go);}else{go();}})();</script>';
        return $html;
    }
}
