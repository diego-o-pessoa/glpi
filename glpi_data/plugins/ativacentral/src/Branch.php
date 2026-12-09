<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Entity;
use Location;

/**
 * "Filial" de um chamado, para a coluna da lista de chamados.
 *
 * 1. Entidade do chamado, se nao for a raiz ("Ativa Locacao - Matriz" -> "Matriz").
 * 2. Localizacao do chamado.
 * 3. Localizacao do solicitante ("Matriz - 001001" -> "Matriz").
 * 4. Senao, vazio (a tela mostra um traco).
 */
final class Branch
{
    /** Ordem das filiais em todas as listas (combos, filtros, blocos). */
    public const ORDER = ['Matriz', 'Cuiabá', 'Uberlândia', 'Limeira', 'Campo Grande', 'Araçatuba', 'Londrina', 'Ribeirão Preto'];

    /**
     * Posicao da filial que aparece no texto ("Ativa Locação - Limeira",
     * "Grupo Ativa > Ativa Locacao - Cuiaba > Sala"): 0 a 7; sem filial = 100.
     * Com mais de uma no caminho vale a mais funda (a ultima).
     */
    public static function rank(string $text): int
    {
        static $cache = [];
        if (isset($cache[$text])) {
            return $cache[$text];
        }
        $n = ' ' . self::fold($text) . ' ';
        $best = 100;
        $pos = -1;
        foreach (self::ORDER as $i => $name) {
            if (preg_match_all('/[^a-z0-9]' . preg_quote(self::fold($name), '/') . '[^a-z0-9]/', $n, $m, PREG_OFFSET_CAPTURE) > 0) {
                $at = (int) end($m[0])[1];
                if ($at > $pos) {
                    $pos = $at;
                    $best = $i;
                }
            }
        }
        return $cache[$text] = $best;
    }

    /** Compara dois nomes: filial na ordem de ORDER, depois o nome. */
    public static function compare(string $a, string $b): int
    {
        return self::rank($a) <=> self::rank($b) ?: strnatcasecmp($a, $b);
    }

    /** Ordena pelos valores (mantem as chaves; lista continua lista). */
    public static function sorted(array $list): array
    {
        $isList = array_is_list($list);
        uasort($list, static fn ($a, $b): int => self::compare((string) $a, (string) $b));
        return $isList ? array_values($list) : $list;
    }

    /** Ordena pelas chaves. */
    public static function sortedKeys(array $map): array
    {
        uksort($map, static fn ($a, $b): int => self::compare((string) $a, (string) $b));
        return $map;
    }

    /** Minusculas sem acento. */
    private static function fold(string $text): string
    {
        $t = mb_strtolower($text);
        if (class_exists(\Normalizer::class)) {
            $t = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($t, \Normalizer::FORM_D));
        }
        return strtr($t, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    }

    /** @var array<int, string> */
    private static array $entities = [];

    /** @var array<int, string> */
    private static array $locations = [];

    public static function of(int $entityId, int $locationId, int $ticketId = 0): string
    {
        return self::entityBranch($entityId)
            ?: self::locationBranch($locationId)
            ?: self::locationBranch(self::requesterLocation($ticketId));
    }

    /**
     * Nome curto da filial: separa por " - ", descarta codigos numericos
     * ("001001") e o nome da empresa ("Ativa Locacao"); fica o ultimo que sobrar.
     */
    public static function shortName(string $name): string
    {
        $parts = array_values(array_filter(
            array_map('trim', explode(' - ', trim($name))),
            static fn(string $part): bool => $part !== '' && preg_match('/^[\d.\/-]+$/', $part) !== 1,
        ));
        if ($parts === []) {
            return trim($name);
        }
        $named = array_values(array_filter($parts, static fn(string $part): bool => preg_match('/^ativa\b/iu', $part) !== 1));
        return $named !== [] ? end($named) : end($parts);
    }

    private static function entityBranch(int $id): string
    {
        // A raiz ("Grupo Ativa") nao e filial.
        if ($id <= 0) {
            return '';
        }
        if (!array_key_exists($id, self::$entities)) {
            $entity = new Entity();
            self::$entities[$id] = $entity->getFromDB($id) && (int) $entity->fields['level'] > 1
                ? self::shortName((string) $entity->fields['name'])
                : '';
        }
        return self::$entities[$id];
    }

    private static function locationBranch(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        if (!array_key_exists($id, self::$locations)) {
            $location = new Location();
            self::$locations[$id] = $location->getFromDB($id) ? self::shortName((string) $location->fields['name']) : '';
        }
        return self::$locations[$id];
    }

    /** Localizacao do primeiro solicitante do chamado que tenha uma. */
    private static function requesterLocation(int $ticketId): int
    {
        global $DB;

        if ($ticketId <= 0) {
            return 0;
        }
        $row = $DB->request([
            'SELECT'     => ['glpi_users.locations_id'],
            'FROM'       => 'glpi_tickets_users',
            'INNER JOIN' => [
                'glpi_users' => ['ON' => ['glpi_tickets_users' => 'users_id', 'glpi_users' => 'id']],
            ],
            'WHERE'      => [
                'glpi_tickets_users.tickets_id' => $ticketId,
                'glpi_tickets_users.type'       => CommonITILActor::REQUESTER,
                'glpi_users.locations_id'       => ['>', 0],
            ],
            'ORDER'      => 'glpi_tickets_users.id',
            'LIMIT'      => 1,
        ])->current();

        return (int) ($row['locations_id'] ?? 0);
    }
}
