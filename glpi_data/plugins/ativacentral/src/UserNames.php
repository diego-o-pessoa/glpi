<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;
use Toolbox;

/**
 * Listas de usuarios nativas do GLPI (select2): so aparecem as pessoas
 * "Nome - Ativa Locação" e o sufixo sai do nome ("Diego Pessoa").
 * Usuarios: resposta do ajax/getDropdownUsers.php. Atores do chamado:
 * gancho filter_actors.
 */
final class UserNames
{
    private const SUFFIX = '/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu';

    /** Palavras que aparecem junto do nome nas planilhas e nao sao nome. */
    private const NOISE = ['pediu', 'solicitou', 'solicitado', 'pessoal', 'particular', 'empresa', 'reserva', 'backup', 'antigo', 'novo', 'uso', 'para', 'por'];

    public static function isCompany(string $text): bool
    {
        return preg_match(self::SUFFIX, $text) === 1;
    }

    public static function clean(string $text): string
    {
        $clean = trim((string) preg_replace(self::SUFFIX, '', $text));
        return $clean !== '' ? $clean : $text;
    }

    /**
     * Acha a pessoa pelo nome escrito de qualquer jeito (planilhas, importacoes):
     * "MARIANA NUNES (PESSOAL)" -> Mariana Nunes; "LUIZ CHAVES PEDIU (LONDRINA)"
     * -> Luiz Chaves; "MARIANA" -> a unica Mariana. Tira o que esta entre
     * parenteses e recados, e, se nao achar, vai tirando a ultima palavra (ate
     * nome + sobrenome quando havia sobrenome). Mais de uma
     * pessoa no mesmo passo = nao escolhe (nomes em $many).
     *
     * @param array<int, string> $people id => nome
     * @param list<string>|null $many
     */
    public static function find(string $name, array $people, ?array &$many = null): int
    {
        $many = [];
        $words = self::words((string) preg_replace('/[\(\[\{].*?([\)\]\}]|$)/u', ' ', $name));
        // Recados junto do nome ("PEDIU", "PESSOAL") nao fazem parte dele
        $words = array_values(array_diff($words, self::NOISE));
        if ($words === []) {
            return 0;
        }
        $index = [];
        foreach ($people as $id => $full) {
            $index[(int) $id] = self::words(self::clean((string) $full));
        }
        // Nome inteiro igual primeiro
        $hits = array_keys(array_filter($index, static fn (array $w): bool => $w === $words));
        if (count($hits) === 1) {
            return $hits[0];
        }
        // Com sobrenome, nunca cai so para o primeiro nome (Mariana Souza != a unica Mariana)
        for ($n = count($words); $n >= min(2, count($words)); $n--) {
            $want = array_slice($words, 0, $n);
            $hits = [];
            foreach ($index as $id => $w) {
                // Todas as palavras, na ordem, e a primeira tem que ser o primeiro nome
                if ($w !== [] && $w[0] === $want[0] && self::inOrder($want, $w)) {
                    $hits[] = $id;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
            if (count($hits) > 1) {
                $many = array_map(static fn (int $id): string => self::clean((string) $people[$id]), $hits);
                return 0;
            }
        }
        return 0;
    }

    /** @return list<string> palavras sem acento, minusculas */
    private static function words(string $text): array
    {
        $text = ImprovementImport::norm($text);
        return array_values(array_filter(preg_split('/[^a-z0-9]+/u', $text) ?: [], static fn (string $w): bool => $w !== ''));
    }

    /** @param list<string> $want @param list<string> $have */
    private static function inOrder(array $want, array $have): bool
    {
        $i = 0;
        foreach ($have as $w) {
            if ($i < count($want) && $w === $want[$i]) {
                $i++;
            }
        }
        return $i === count($want);
    }

    /** Registra o filtro da resposta do ajax (uma vez por requisicao). */
    public static function listen(): void
    {
        global $kernel;
        static $done = false;
        if ($done || !($kernel instanceof \Glpi\Kernel\Kernel)) {
            return;
        }
        $done = true;
        try {
            $kernel->getContainer()->get('event_dispatcher')->addListener(KernelEvents::RESPONSE, [self::class, 'onResponse']);
        } catch (Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Nomes de usuarios: ' . $e->getMessage() . "\n");
        }
    }

    public static function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $path = $event->getRequest()->getPathInfo();
        if (!str_ends_with($path, '/ajax/getDropdownUsers.php')) {
            return;
        }
        try {
            $response = $event->getResponse();
            $data = json_decode((string) $response->getContent(), true);
            if (!is_array($data) || !is_array($data['results'] ?? null)) {
                return;
            }
            $keep = (int) $event->getRequest()->request->get('value', 0);
            $out = [];
            foreach ($data['results'] as $row) {
                $id = $row['id'] ?? 0;
                $text = (string) ($row['text'] ?? '');
                // Vazio ("-----", "Todos") e extras do formulario ficam
                if (!is_numeric($id) || (int) $id <= 0) {
                    $out[] = $row;
                    continue;
                }
                if (!self::isCompany($text) && (int) $id !== $keep) {
                    continue;
                }
                $row['text'] = self::clean($text);
                if (isset($row['title'])) {
                    $row['title'] = $row['text'];
                }
                $out[] = $row;
            }
            $data['results'] = $out;
            $data['count'] = count($out);
            $response->setContent((string) json_encode($data));
        } catch (Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Nomes de usuarios: ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Gancho filter_actors (requerente/observador/atribuido do chamado).
     *
     * @param array{actors?: array, params?: array} $data
     */
    public static function filterActors(array $data): array
    {
        $actors = [];
        foreach ($data['actors'] ?? [] as $row) {
            if (($row['itemtype'] ?? '') === 'User') {
                $text = (string) ($row['text'] ?? '');
                if (!self::isCompany($text)) {
                    continue;
                }
                $row['text'] = self::clean($text);
                $row['title'] = $row['text'];
            }
            $actors[] = $row;
        }
        $data['actors'] = $actors;
        return $data;
    }
}
