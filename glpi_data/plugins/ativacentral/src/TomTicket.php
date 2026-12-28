<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use GLPIKey;
use Session;
use Throwable;
use Toolbox;

/**
 * Conexao com a API do TomTicket (v2.0): token criptografado, departamentos do
 * T.I. escolhidos na tela e as consultas usadas na importacao dos chamados
 * (TomTicketImport). So leitura: nada e alterado no TomTicket.
 * A API aceita 3 consultas por segundo; a espera fica em call().
 */
final class TomTicket
{
    public const TABLE = 'glpi_plugin_ativacentral_tomticket';
    private const CONTEXT = 'plugin:ativacentral';
    private const BASE = 'https://api.tomticket.com/v2.0/';

    /** Situacoes em aberto (4 = cancelada e 5 = finalizada ficam de fora). */
    public const OPEN = [0, 1, 2, 3, 6, 7, 8, 9, 10, 11];
    public const SITUATIONS = [
        0 => 'Aguardando atendente', 1 => 'Não iniciado', 2 => 'Aguardando resposta do cliente', 3 => 'Respondido pelo cliente',
        4 => 'Cancelado', 5 => 'Finalizado', 6 => 'Atendente modificado', 7 => 'Enviado para a equipe de apoio',
        8 => 'Aguardando aprovação do gerente', 9 => 'Aguardando aprovação de cancelamento', 10 => 'Aguardando aprovação do cliente',
        11 => 'Aguardando avaliação do gerente',
    ];

    private static float $last = 0.0;

    /** Importar: so o T.I. */
    public static function canUse(): bool
    {
        return Vault::isTI() || self::canConfigure();
    }

    /** Token e departamentos: quem altera a configuracao do GLPI. */
    public static function canConfigure(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    // ------------------------------------------------------------------
    // Configuracao
    // ------------------------------------------------------------------

    private static function conf(string $key): string
    {
        return (string) (Config::getConfigurationValues(self::CONTEXT, [$key])[$key] ?? '');
    }

    private static function token(): string
    {
        $enc = self::conf('tomticket_token');
        try {
            return $enc === '' ? '' : (string) (new GLPIKey())->decrypt($enc);
        } catch (Throwable) {
            return '';
        }
    }

    public static function hasToken(): bool
    {
        return self::token() !== '';
    }

    /** Guarda o token depois de testar. @return list<array{id:string,name:string}> departamentos */
    public static function saveToken(string $token): array
    {
        $token = trim((string) preg_replace('/^\s*Bearer\s+/i', '', $token));
        if ($token === '' || preg_match('/\s/', $token) === 1) {
            throw new \InvalidArgumentException('Cole o token da API do TomTicket.');
        }
        $departments = self::departments($token);
        Config::setConfigurationValues(self::CONTEXT, ['tomticket_token' => (new GLPIKey())->encrypt($token)]);
        return $departments;
    }

    /** @return array<string, string> departamentos do T.I. escolhidos: id => nome */
    public static function chosen(): array
    {
        $list = json_decode(self::conf('tomticket_departments'), true);
        return is_array($list) ? array_map('strval', $list) : [];
    }

    /** @param list<string> $ids */
    public static function saveChosen(array $ids): void
    {
        $out = [];
        foreach (self::departments() as $d) {
            if (in_array($d['id'], $ids, true)) {
                $out[$d['id']] = $d['name'];
            }
        }
        if ($out === []) {
            throw new \InvalidArgumentException('Escolha pelo menos um departamento do T.I.');
        }
        Config::setConfigurationValues(self::CONTEXT, ['tomticket_departments' => json_encode($out, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string, int> categoria do TomTicket => subcategoria do GLPI, aprendida nas importacoes */
    public static function categoryMap(): array
    {
        $map = json_decode(self::conf('tomticket_catmap'), true);
        return is_array($map) ? array_map('intval', $map) : [];
    }

    public static function learnCategory(string $ttCategory, int $categoryId): void
    {
        $map = self::categoryMap();
        if ($ttCategory !== '' && $categoryId > 0 && ($map[$ttCategory] ?? 0) !== $categoryId) {
            $map[$ttCategory] = $categoryId;
            Config::setConfigurationValues(self::CONTEXT, ['tomticket_catmap' => json_encode($map)]);
        }
    }

    /** @return array<string, int> solicitante no TomTicket (e-mail ou nome) => usuario escolhido no GLPI */
    public static function peopleMap(): array
    {
        $map = json_decode(self::conf('tomticket_people'), true);
        return is_array($map) ? array_map('intval', $map) : [];
    }

    public static function learnPerson(string $key, int $userId): void
    {
        $map = self::peopleMap();
        if ($key !== '' && $userId > 0 && ($map[$key] ?? 0) !== $userId) {
            $map[$key] = $userId;
            Config::setConfigurationValues(self::CONTEXT, ['tomticket_people' => json_encode($map)]);
        }
    }

    // ------------------------------------------------------------------
    // Consultas
    // ------------------------------------------------------------------

    /** @return list<array{id:string,name:string}> */
    public static function departments(?string $token = null): array
    {
        $out = [];
        foreach ((array) (self::call('department/list', ['show_nested_items' => 0], $token)['data'] ?? []) as $d) {
            if (is_array($d) && !empty($d['id'])) {
                $out[] = ['id' => (string) $d['id'], 'name' => trim((string) ($d['name'] ?? '')) ?: 'Sem nome'];
            }
        }
        return $out;
    }

    /** Chamados em aberto dos departamentos escolhidos, do mais antigo para o mais novo. @return list<array<string, mixed>> */
    public static function openTickets(): array
    {
        $out = [];
        foreach (array_keys(self::chosen()) as $dep) {
            for ($page = 1; $page > 0 && $page <= 60;) {
                $r = self::call('ticket/list', [
                    'department_id' => (string) $dep, 'situation' => implode(',', self::OPEN),
                    'page' => $page, 'order' => 'ASC', 'column' => 'protocol', 'truncate_body' => 1,
                ]);
                foreach ((array) ($r['data'] ?? []) as $t) {
                    // Confere de novo aqui: so em aberto e so do T.I.
                    if (is_array($t) && !empty($t['id']) && self::wanted($t, (string) $dep)) {
                        $out[(string) $t['id']] = $t;
                    }
                }
                $next = (int) ($r['next_page'] ?? 0);
                $page = $next > $page ? $next : 0;
            }
        }
        uasort($out, static fn (array $a, array $b): int => (int) ($a['protocol'] ?? 0) <=> (int) ($b['protocol'] ?? 0));
        return array_values($out);
    }

    /** Chamado inteiro (conversa e anexos); recusa o que nao e do T.I. @return array<string, mixed> */
    public static function ticket(string $id): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
            throw new \InvalidArgumentException('Chamado do TomTicket inválido.');
        }
        $t = self::call('ticket/detail', ['ticket_id' => $id])['data'] ?? null;
        if (is_array($t) && isset($t[0]) && is_array($t[0])) {
            $t = $t[0];
        }
        if (!is_array($t) || empty($t['id'])) {
            throw new \InvalidArgumentException('O TomTicket não devolveu este chamado.');
        }
        if (!self::wanted($t, '')) {
            throw new \InvalidArgumentException('Este chamado já foi encerrado no TomTicket ou não é do T.I.');
        }
        return $t;
    }

    /** @param array<string, mixed> $t */
    private static function wanted(array $t, string $askedDepartment): bool
    {
        $dep = (string) ($t['department']['id'] ?? $askedDepartment);
        return isset(self::chosen()[$dep]) && in_array((int) ($t['situation']['id'] ?? 0), self::OPEN, true);
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     * @throws \InvalidArgumentException com o motivo para mostrar na tela
     */
    private static function call(string $path, array $query, ?string $token = null): array
    {
        $token ??= self::token();
        if ($token === '') {
            throw new \InvalidArgumentException('Informe o token da API do TomTicket.');
        }
        for ($try = 1; ; $try++) {
            $wait = 0.36 - (microtime(true) - self::$last);
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
            self::$last = microtime(true);
            try {
                $res = Toolbox::getGuzzleClient(['timeout' => 40, 'connect_timeout' => 10])->request('GET', self::base() . $path, [
                    'query' => $query, 'http_errors' => false,
                    'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
                ]);
            } catch (Throwable $e) {
                Toolbox::logInFile('ativacentral', 'TomTicket ' . $path . ': ' . $e->getMessage() . "\n");
                throw new \InvalidArgumentException('O servidor não conseguiu falar com o TomTicket (api.tomticket.com). Confira a internet do servidor e tente de novo.');
            }
            $code = $res->getStatusCode();
            if (($code === 429 || $code >= 500) && $try < 4) {
                usleep(1100000 * $try);
                continue;
            }
            $body = json_decode((string) $res->getBody(), true);
            $said = is_array($body) && is_string($body['message'] ?? null) ? trim($body['message']) : '';
            if ($code === 401 || $code === 403) {
                throw new \InvalidArgumentException('O TomTicket recusou o token' . ($said !== '' ? ': ' . $said : '. Confira se ele foi copiado inteiro e se tem permissão de leitura.'));
            }
            if ($code === 429) {
                throw new \InvalidArgumentException('O TomTicket pediu para esperar (limite de consultas). Tente de novo em um minuto.');
            }
            if ($code >= 400 || !is_array($body) || !empty($body['error'])) {
                Toolbox::logInFile('ativacentral', 'TomTicket ' . $path . ' HTTP ' . $code . ': ' . $said . "\n");
                throw new \InvalidArgumentException('O TomTicket respondeu com erro' . ($said !== '' ? ': ' . $said : ' (HTTP ' . $code . ').'));
            }
            return $body;
        }
    }

    /** Endereco da API; ATIVA_TOMTICKET_BASE so existe no ambiente de testes. */
    private static function base(): string
    {
        return (string) (getenv('ATIVA_TOMTICKET_BASE') ?: self::BASE);
    }

    /**
     * Baixa um anexo para a pasta temporaria do GLPI. O token so vai para
     * enderecos do proprio TomTicket.
     */
    public static function download(string $url, string $target): void
    {
        $test = getenv('ATIVA_TOMTICKET_BASE') ?: '';
        $isTest = $test !== '' && parse_url($url, PHP_URL_HOST) === parse_url($test, PHP_URL_HOST);
        if (!$isTest && (!str_starts_with(strtolower($url), 'https://') || !Toolbox::isUrlSafe($url))) {
            throw new \RuntimeException('endereço não aceito');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $own = $isTest || $host === 'tomticket.com' || str_ends_with($host, '.tomticket.com');
        $res = Toolbox::getGuzzleClient(['timeout' => 90, 'connect_timeout' => 10])->request('GET', $url, [
            'http_errors' => false, 'sink' => $target,
            'headers' => $own ? ['Authorization' => 'Bearer ' . self::token()] : [],
        ]);
        clearstatcache(true, $target);
        if ($res->getStatusCode() !== 200 || (int) @filesize($target) === 0) {
            throw new \RuntimeException('HTTP ' . $res->getStatusCode());
        }
        // Pagina de login no lugar do arquivo
        if (str_contains(strtolower($res->getHeaderLine('Content-Type')), 'text/html') && preg_match('/\.html?$/i', $target) !== 1) {
            throw new \RuntimeException('o TomTicket devolveu uma página no lugar do arquivo');
        }
    }

    // ------------------------------------------------------------------
    // Ligacao chamado do GLPI x protocolo do TomTicket
    // ------------------------------------------------------------------

    public static function ensureTable(): void
    {
        global $DB;
        static $ok = false;
        if ($ok) {
            return;
        }
        if ($DB->tableExists(self::TABLE)) {
            // numbered: 0 = importado e ainda fora da ordem dos numeros, 1 = na ordem, 2 = importado antes de existir a ordem
            if (!$DB->fieldExists(self::TABLE, 'numbered')) {
                $DB->doQuery('ALTER TABLE `' . self::TABLE . '` ADD `numbered` tinyint NOT NULL DEFAULT 0');
                $DB->doQuery('UPDATE `' . self::TABLE . '` SET `numbered` = 2 WHERE `tickets_id` > 0');
            }
            $ok = true;
            return;
        }
        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tt_id` varchar(64) NOT NULL,
            `protocol` int unsigned NOT NULL DEFAULT 0,
            `tickets_id` int unsigned NOT NULL DEFAULT 0,
            `situation` varchar(100) NOT NULL DEFAULT \'\',
            `status` varchar(150) NOT NULL DEFAULT \'\',
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `date` timestamp NULL DEFAULT NULL,
            `numbered` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `tt_id` (`tt_id`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC');
        $ok = true;
    }

    /** @param list<int> $ids @return array<int, int> chamado do GLPI => protocolo do TomTicket */
    public static function protocols(array $ids): array
    {
        global $DB;
        if ($ids === [] || !$DB->tableExists(self::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['tickets_id', 'protocol'], 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']] = (int) $r['protocol'];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function linkOf(int $ticketId): ?array
    {
        global $DB;
        if ($ticketId <= 0 || !$DB->tableExists(self::TABLE)) {
            return null;
        }
        return $DB->request(['FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ticketId], 'LIMIT' => 1])->current() ?: null;
    }

    public static function url(): string
    {
        return Shell::url('/front/tomticket.import.php');
    }
}
