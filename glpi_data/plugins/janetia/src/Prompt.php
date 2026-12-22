<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use Session;

/**
 * Prompt de sistema da Janet: instrucoes fixas (resources/janet.md) + quem
 * pergunta, data/hora e o que ela ja sabe (memorias pessoais e gerais).
 */
final class Prompt
{
    private const WEEKDAYS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

    /**
     * @param array{profile?:string, admin?:bool, agents?:bool}|null $as perfil/direitos de quem
     *        pergunta quando a pergunta nao vem da sessao dela (resumo automatico)
     */
    public static function system(int $me, ?array $as = null): string
    {
        $base = (string) @file_get_contents(PLUGIN_JANETIA_DIR . '/resources/janet.md');
        $agents = $as['agents'] ?? JanetConfig::subagents();
        return $base
            . ($agents ? "\n\n" . Agents::guide() : '')
            . "\n\n" . self::context($me, $as) . "\n\n" . self::profile($me) . self::memories($me);
    }

    /** Jeito de escrever e assuntos que a pessoa mais pergunta (aprendidos sozinhos). */
    private static function profile(int $me): string
    {
        $p = Profile::get($me);
        if ($p['style'] === '' && $p['topics'] === []) {
            return '';
        }
        $out = "# Como esta pessoa costuma conversar (aprendido)\n";
        if ($p['style'] !== '') {
            $out .= '- Jeito de escrever e de gostar das respostas: ' . $p['style'] . "\n";
        }
        if ($p['topics'] !== []) {
            $out .= '- Assuntos que mais pergunta: ' . implode(', ', array_slice(array_keys($p['topics']), 0, 8)) . "\n";
        }
        return $out . "- Adapte o tom e o formato a isso, sem comentar que aprendeu.\n\n";
    }

    private static function context(int $me, ?array $as = null): string
    {
        global $DB;
        $user = new \User();
        $user->getFromDB($me);
        $name = Tools::personName($me);
        $groups = [];
        foreach ($DB->request(['SELECT' => ['g.completename'], 'FROM' => 'glpi_groups_users AS gu', 'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['g' => 'id', 'gu' => 'groups_id']]], 'WHERE' => ['gu.users_id' => $me]]) as $r) {
            $groups[] = (string) $r['completename'];
        }
        $title = (int) ($user->fields['usertitles_id'] ?? 0) > 0 ? \Dropdown::getDropdownName('glpi_usertitles', (int) $user->fields['usertitles_id']) : '';
        $location = (int) ($user->fields['locations_id'] ?? 0) > 0 ? \Dropdown::getDropdownName('glpi_locations', (int) $user->fields['locations_id']) : '';
        $isTI = class_exists(\GlpiPlugin\Ativacentral\Vault::class) && \GlpiPlugin\Ativacentral\Vault::isTI($me);
        $manager = class_exists(\GlpiPlugin\Ativacentral\Managers::class) && in_array($me, array_map('intval', \GlpiPlugin\Ativacentral\Managers::improvementApprovers()), true);
        $hour = (int) date('G');
        $lines = [
            '# Agora',
            '- Data e hora: ' . self::WEEKDAYS[(int) date('w')] . ', ' . date('d/m/Y H:i') . ' (' . ($hour < 12 ? 'manhã' : ($hour < 18 ? 'tarde' : 'noite')) . ')',
            '',
            '# Quem está falando com você',
            '- Nome: ' . $name . ' (login ' . ($user->fields['name'] ?? '') . ')',
        ];
        if ($title !== '') {
            $lines[] = '- Cargo: ' . $title;
        }
        if ($groups !== []) {
            $lines[] = '- Setores (grupos): ' . implode(', ', $groups);
        }
        if ($location !== '') {
            $lines[] = '- Local: ' . $location;
        }
        $lines[] = '- Perfil no GLPI: ' . (string) ($as['profile'] ?? ($_SESSION['glpiactiveprofile']['name'] ?? ''));
        $lines[] = '- Papel: ' . ($manager ? 'gestor do T.I. (aprova melhorias)' : ($isTI ? 'equipe do T.I.' : 'usuário'));
        if ($as['admin'] ?? (bool) Session::haveRight('config', UPDATE)) {
            $lines[] = '- É administrador do GLPI: pode usar consultar_banco/tabelas_banco para o que as outras ferramentas não cobrem.';
        }
        $lines[] = '- Quando a pessoa disser "eu", "meu", "meus chamados", use "eu" nos filtros das ferramentas.';
        return implode("\n", $lines);
    }

    private static function memories(int $me): string
    {
        $all = Memory::listFor($me, 400);
        $mine = array_values(array_filter($all, static fn ($m) => $m['escopo'] === 'pessoal'));
        $general = array_values(array_filter($all, static fn ($m) => $m['escopo'] === 'geral'));
        $fmt = static function (array $list, int $max): string {
            if ($list === []) {
                return '(nada ainda)';
            }
            $out = [];
            foreach (array_slice($list, 0, $max) as $m) {
                $out[] = '- [' . $m['id'] . '] (' . $m['tipo'] . ') ' . $m['texto'];
            }
            if (count($list) > $max) {
                $out[] = '- … e mais ' . (count($list) - $max) . ' (use memoria_buscar)';
            }
            return implode("\n", $out);
        };
        return "# O que você já sabe sobre esta pessoa\n" . $fmt($mine, 80)
            . "\n\n# Conhecimento geral que você aprendeu\n" . $fmt($general, 80);
    }
}
