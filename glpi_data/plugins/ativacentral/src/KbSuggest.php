<?php

namespace GlpiPlugin\Ativacentral;

use KnowbaseItem;
use Toolbox;

/**
 * Sugestao de artigos da base de conhecimento enquanto o usuario abre o
 * chamado no Self-Service ("Isso resolve?"). Usa a visibilidade nativa do
 * GLPI (no Self-Service = FAQ que a pessoa pode ver) e ordena pelas
 * palavras do texto que aparecem no titulo (vale mais) e na resposta.
 */
class KbSuggest
{
    private const STOP = ['para', 'com', 'que', 'nao', 'uma', 'por', 'dos', 'das', 'est', 'esta', 'esse', 'essa', 'isso', 'meu', 'minha', 'como',
        'mais', 'mas', 'sem', 'ele', 'ela', 'tem', 'ter', 'foi', 'ser', 'sao', 'aos', 'nos', 'nas', 'pra', 'pro', 'quando', 'onde', 'qual', 'quero',
        'preciso', 'gostaria', 'favor', 'bom', 'dia', 'boa', 'tarde', 'noite', 'obrigado', 'obrigada', 'pois', 'tambem', 'ainda', 'todo', 'toda'];

    /** @return list<array{id:int,title:string,snippet:string,answer:string,url:string}> */
    public static function search(string $text, int $limit = 4): array
    {
        global $DB;
        $words = self::words($text);
        if ($words === []) {
            return [];
        }
        try {
            $criteria = KnowbaseItem::getVisibilityCriteria();
            $or = [];
            foreach ($words as $w) {
                $or[] = ['glpi_knowbaseitems.name' => ['LIKE', '%' . $w . '%']];
                $or[] = ['glpi_knowbaseitems.answer' => ['LIKE', '%' . $w . '%']];
            }
            $criteria['SELECT'] = ['glpi_knowbaseitems.id', 'glpi_knowbaseitems.name', 'glpi_knowbaseitems.answer'];
            $criteria['DISTINCT'] = true;
            $criteria['FROM'] = 'glpi_knowbaseitems';
            $criteria['WHERE'] = [$criteria['WHERE'] ?? [], ['OR' => $or]];
            $criteria['LIMIT'] = 60;
            $found = [];
            foreach ($DB->request($criteria) as $r) {
                $title = self::fold((string) $r['name']);
                $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], ["\n<br", "</p>\n", "</li>\n"], (string) $r['answer'])), ENT_QUOTES, 'UTF-8')));
                $body = self::fold($plain);
                $score = 0;
                $hits = 0;
                foreach ($words as $w) {
                    $inTitle = str_contains($title, $w);
                    $inBody = str_contains($body, $w);
                    $score += ($inTitle ? 3 : 0) + ($inBody ? 1 : 0);
                    $hits += ($inTitle || $inBody) ? 1 : 0;
                }
                // Precisa bater no titulo ou em pelo menos 2 palavras para nao sugerir qualquer coisa
                if ($score < 3 && $hits < 2) {
                    continue;
                }
                $found[] = [
                    'score'   => $score,
                    'id'      => (int) $r['id'],
                    'title'   => (string) $r['name'],
                    'snippet' => mb_strimwidth($plain, 0, 180, '…'),
                    'answer'  => mb_strimwidth($plain, 0, 1500, '…'),
                    'url'     => KnowbaseItem::getFormURLWithID((int) $r['id']),
                ];
            }
            usort($found, static fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']);
            return array_map(static function ($f) {
                unset($f['score']);
                return $f;
            }, array_slice($found, 0, $limit));
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Sugestao da base de conhecimento: ' . $e->getMessage() . "\n");
            return [];
        }
    }

    /** Palavras relevantes do texto (sem acento, 3+ letras, sem as comuns), ate 8. */
    private static function words(string $text): array
    {
        $text = self::fold(strip_tags($text));
        preg_match_all('/[a-z0-9]{3,}/', $text, $m);
        $out = [];
        foreach ($m[0] as $w) {
            if (!in_array($w, self::STOP, true) && !ctype_digit($w)) {
                $out[$w] = true;
            }
            if (count($out) >= 8) {
                break;
            }
        }
        return array_keys($out);
    }

    private static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        return $t !== false ? $t : $s;
    }
}
