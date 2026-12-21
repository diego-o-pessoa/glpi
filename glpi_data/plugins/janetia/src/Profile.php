<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Perfil que a Janet aprende de cada pessoa (preenchido pelo aprendizado
 * depois de cada resposta): jeito de escrever, assuntos que mais pergunta e
 * sugestoes de pergunta para a tela inicial.
 */
final class Profile
{
    /** @return array{style:string, topics:array<string,int>, suggestions:list<string>, questions:int} */
    public static function get(int $me): array
    {
        global $DB;
        Schema::ensure();
        $r = $DB->request(['FROM' => Schema::PROFILES, 'WHERE' => ['users_id' => $me], 'LIMIT' => 1])->current();
        $topics = $r ? (json_decode((string) $r['topics'], true) ?: []) : [];
        $sugg = $r ? (json_decode((string) $r['suggestions'], true) ?: []) : [];
        arsort($topics);
        return [
            'style'       => $r ? trim((string) $r['style']) : '',
            'topics'      => array_map('intval', $topics),
            'suggestions' => array_values(array_filter(array_map('strval', $sugg))),
            'questions'   => $r ? (int) $r['questions'] : 0,
        ];
    }

    /** Assuntos mais perguntados (para o prompt e a tela). @return list<string> */
    public static function topTopics(int $me, int $n = 6): array
    {
        return array_slice(array_keys(self::get($me)['topics']), 0, $n);
    }

    /**
     * Junta o que o aprendizado trouxe: estilo novo (se veio), +1 no assunto,
     * sugestoes novas (se vieram).
     *
     * @param list<string> $suggestions
     */
    public static function learn(int $me, string $style, string $topic, array $suggestions): void
    {
        global $DB;
        $p = self::get($me);
        $style = trim(mb_substr($style, 0, 600));
        if ($style !== '') {
            $p['style'] = $style;
        }
        $topic = trim(mb_strtolower(mb_substr($topic, 0, 60)));
        if ($topic !== '') {
            $p['topics'][$topic] = ($p['topics'][$topic] ?? 0) + 1;
            arsort($p['topics']);
            // Guarda so os 30 assuntos mais frequentes
            $p['topics'] = array_slice($p['topics'], 0, 30, true);
        }
        $clean = [];
        foreach ($suggestions as $s) {
            $s = trim(mb_substr((string) $s, 0, 140));
            if ($s !== '' && !in_array($s, $clean, true)) {
                $clean[] = $s;
            }
        }
        if (count($clean) >= 2) {
            $p['suggestions'] = array_slice($clean, 0, 6);
        }
        $row = [
            'style' => $p['style'], 'topics' => (string) json_encode($p['topics'], JSON_UNESCAPED_UNICODE),
            'suggestions' => (string) json_encode($p['suggestions'], JSON_UNESCAPED_UNICODE),
            'questions' => $p['questions'] + 1, 'date_mod' => date('Y-m-d H:i:s'),
        ];
        if ($DB->request(['COUNT' => 'n', 'FROM' => Schema::PROFILES, 'WHERE' => ['users_id' => $me]])->current()['n'] > 0) {
            $DB->update(Schema::PROFILES, $row, ['users_id' => $me]);
        } else {
            $DB->insert(Schema::PROFILES, ['users_id' => $me] + $row);
        }
    }

    /** Apaga o perfil aprendido (a pessoa pede no painel "O que eu sei"). */
    public static function reset(int $me): void
    {
        global $DB;
        Schema::ensure();
        $DB->delete(Schema::PROFILES, ['users_id' => $me]);
    }
}
