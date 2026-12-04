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

    public static function isCompany(string $text): bool
    {
        return preg_match(self::SUFFIX, $text) === 1;
    }

    public static function clean(string $text): string
    {
        $clean = trim((string) preg_replace(self::SUFFIX, '', $text));
        return $clean !== '' ? $clean : $text;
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
