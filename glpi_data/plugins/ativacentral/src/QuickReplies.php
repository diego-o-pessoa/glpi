<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * Respostas prontas do T.I.: textos com {variaveis} preenchidas com os dados
 * do chamado. Cadastro em Cadastros > Respostas prontas; usadas na tela do
 * chamado (botao ou "/" na resposta) e no Ativa Atendimento.
 */
class QuickReplies
{
    public const TABLE = 'glpi_plugin_ativacentral_quickreplies';

    /** Variavel => rotulo (botoes do cadastro). */
    public const VARS = [
        'nome'        => 'Primeiro nome de quem pediu',
        'solicitante' => 'Nome completo de quem pediu',
        'numero'      => 'Número do chamado',
        'assunto'     => 'Assunto',
        'atendente'   => 'Seu nome',
        'prazo'       => 'Prazo do SLA',
        'categoria'   => 'Subcategoria',
        'computador'  => 'Computador',
        'ramal'       => 'Telefone do T.I.',
        'link'        => 'Link do chamado no portal',
    ];

    /** Respostas iniciais (criadas 1x, da equipe). [titulo, categoria, subcategoria, texto] */
    private const SEED = [
        ['Vou acessar remotamente', '', '', "Olá, {nome}!\n\nVou acessar o seu computador pelo Ativa Remote para verificar. Quando aparecer o pedido na tela, clique em Aceitar.\n\n{atendente} · T.I."],
        ['Pedir print do erro', '', '', "Olá, {nome}!\n\nPode me mandar um print da tela com o erro? É só apertar Windows + Shift + S, selecionar a área e colar aqui na resposta (Ctrl + V).\n\nObrigado!"],
        ['Aguardando retorno do usuário', '', '', "Olá, {nome}!\n\nFicamos no aguardo do seu retorno no chamado {numero}. Se não precisar mais, é só avisar que finalizamos.\n\n{atendente} · T.I."],
        ['Resolvido: confirme a entrega', '', '', "Olá, {nome}!\n\nO chamado {numero} ({assunto}) foi resolvido. Você vai receber o pedido de aceite: dê a sua nota de 1 a 5, ela ajuda muito o T.I.\n\n{atendente} · T.I."],
        ['Reiniciar e testar de novo', 'Infraestrutura', 'Computador e Notebook', "Olá, {nome}!\n\nO seu computador ({computador}) está ligado há vários dias sem reiniciar, o que costuma deixar tudo lento.\n\nPor favor, salve o que estiver aberto, reinicie e me conte se melhorou. Fico de olho no chamado {numero}.\n\n{atendente} · T.I."],
        ['Disco cheio: vamos liberar espaço', 'Infraestrutura', 'Computador e Notebook', "Olá, {nome}!\n\nO disco do seu computador está quase cheio, por isso ele está lento. Vou acessar remotamente para limpar arquivos temporários. Posso entrar agora?\n\n{atendente} · T.I."],
    ];

    public static function url(int $id = 0): string
    {
        return Shell::url('/front/quickreplies.php' . ($id > 0 ? '?id=' . $id : ''));
    }

    /** So o T.I. usa e cadastra. */
    public static function canUse(): bool
    {
        return (bool) Session::haveRight('config', UPDATE) || Vault::isTI();
    }

    public static function ensure(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `title` VARCHAR(150) NOT NULL DEFAULT \'\',
                    `body` TEXT NULL,
                    `itilcategories_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `users_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `is_personal` TINYINT NOT NULL DEFAULT 0,
                    `uses` INT UNSIGNED NOT NULL DEFAULT 0,
                    `date_creation` TIMESTAMP NULL DEFAULT NULL,
                    `date_mod` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `itilcategories_id` (`itilcategories_id`),
                    KEY `users_id` (`users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }
            $cfg = \Config::getConfigurationValues('plugin:ativacentral', ['quickreplies_seed_v1']);
            if (empty($cfg['quickreplies_seed_v1'])) {
                $now = date('Y-m-d H:i:s');
                foreach (self::SEED as [$title, $cat, $sub, $body]) {
                    $DB->insert(self::TABLE, ['title' => $title, 'body' => $body,
                        'itilcategories_id' => $cat !== '' ? TicketCategories::idOf($cat, $sub) : 0,
                        'date_creation' => $now, 'date_mod' => $now]);
                }
                \Config::setConfigurationValues('plugin:ativacentral', ['quickreplies_seed_v1' => 1]);
            }
            $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Respostas prontas (tabela): ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }

    /** Respostas que a pessoa ve: as da equipe e as dela. @return list<array<string, mixed>> */
    public static function all(int $uid): array
    {
        global $DB;
        if (!self::ensure()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['OR' => ['is_personal' => 0, 'users_id' => $uid]], 'ORDER' => ['uses DESC', 'title']]) as $r) {
            $cat = (int) $r['itilcategories_id'];
            [$c, $s] = $cat > 0 ? TicketCategories::split($cat) : ['', ''];
            $out[] = [
                'id'       => (int) $r['id'],
                'title'    => (string) $r['title'],
                'body'     => (string) $r['body'],
                'cat'      => $cat,
                'scope'    => $cat > 0 ? trim($c . ($c !== '' && $s !== '' ? ' › ' : '') . $s) : 'Todos os chamados',
                'personal' => (int) $r['is_personal'] === 1,
                'owner'    => (int) $r['users_id'],
                'uses'     => (int) $r['uses'],
                'can_edit' => self::canEdit($r, $uid),
            ];
        }
        return $out;
    }

    /** Pessoal: so o dono; da equipe: qualquer um do T.I. */
    private static function canEdit(array $row, int $uid): bool
    {
        return (int) $row['is_personal'] === 1 ? (int) $row['users_id'] === $uid : self::canUse();
    }

    /** Lista e variaveis para a tela do chamado (null para quem nao e do T.I.). */
    public static function forTicket(Ticket $ticket, int $uid): ?array
    {
        if (!self::canUse()) {
            return null;
        }
        $cat = (int) $ticket->fields['itilcategories_id'];
        $items = [];
        $general = [];
        foreach (self::all($uid) as $r) {
            if ($r['cat'] === 0) {
                $general[] = $r;
            } elseif ($r['cat'] === $cat) {
                $items[] = $r;
            }
        }
        [, $sub] = TicketCategories::split($cat);
        return [
            'groups' => array_values(array_filter([
                $items !== [] ? ['title' => 'Para ' . ($sub !== '' ? $sub : 'esta categoria'), 'items' => $items] : null,
                $general !== [] ? ['title' => 'Gerais', 'items' => $general] : null,
            ])),
            'vars'   => self::vars($ticket, $uid),
            'manage' => self::url(),
        ];
    }

    /** Troca as variaveis conhecidas e preenchidas; as vazias ficam como {x} para o atendente ver. */
    public static function fill(string $body, array $vars): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/i', static function ($m) use ($vars) {
            $k = strtolower($m[1]);
            return isset($vars[$k]) && trim((string) $vars[$k]) !== '' ? (string) $vars[$k] : $m[0];
        }, $body);
    }

    /** Lista simples, com o texto ja preenchido, para o Ativa Atendimento. */
    public static function forDesk(?array $quick): ?array
    {
        if ($quick === null) {
            return null;
        }
        $out = [];
        foreach ($quick['groups'] as $g) {
            foreach ($g['items'] as $r) {
                $out[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'group' => (string) $g['title'],
                    'personal' => (bool) $r['personal'], 'uses' => (int) $r['uses'],
                    'text' => self::fill((string) $r['body'], $quick['vars'])];
            }
        }
        return $out;
    }

    /** Valores das variaveis para o chamado. @return array<string, string> */
    public static function vars(Ticket $ticket, int $uid): array
    {
        global $DB, $CFG_GLPI;
        $id = (int) $ticket->getID();
        $req = (int) ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_tickets_users',
            'WHERE' => ['tickets_id' => $id, 'type' => \CommonITILActor::REQUESTER], 'LIMIT' => 1])->current()['users_id'] ?? 0);
        $full = $req > 0 ? UserNames::clean((string) getUserName($req)) : '';
        $me = $uid > 0 ? UserNames::clean((string) getUserName($uid)) : '';
        $first = static fn (string $n): string => $n !== '' ? (string) preg_split('/\s+/', trim($n))[0] : '';

        $due = (string) ($ticket->fields['time_to_resolve'] ?? '');
        $prazo = '';
        if ($due !== '' && ($t = strtotime($due)) !== false) {
            $prazo = date('Y-m-d', $t) === date('Y-m-d') ? 'hoje, ' . date('H:i', $t)
                : (date('Y-m-d', $t) === date('Y-m-d', strtotime('+1 day')) ? 'amanhã, ' . date('H:i', $t) : date('d/m/Y H:i', $t));
        }
        [, $sub] = TicketCategories::split((int) $ticket->fields['itilcategories_id']);

        // Computador: o ligado ao chamado, senao o do cadastro de quem pediu
        $pc = $DB->request(['SELECT' => ['c.name'], 'FROM' => 'glpi_items_tickets AS it',
            'INNER JOIN' => ['glpi_computers AS c' => ['ON' => ['it' => 'items_id', 'c' => 'id']]],
            'WHERE' => ['it.tickets_id' => $id, 'it.itemtype' => 'Computer'], 'LIMIT' => 1])->current();
        $computer = (string) ($pc['name'] ?? '');
        if ($computer === '' && $req > 0) {
            $computer = (string) ($DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_computers',
                'WHERE' => ['users_id' => $req, 'is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'date_mod DESC', 'LIMIT' => 1])->current()['name'] ?? '');
        }
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $phone = (string) (\Config::getConfigurationValues('plugin:ativacentral', ['ti_phone'])['ti_phone'] ?? '');

        return [
            'nome'        => $first($full),
            'solicitante' => $full,
            'numero'      => '#' . TicketNumbers::of($id),
            'assunto'     => (string) $ticket->fields['name'],
            'atendente'   => $first($me),
            'prazo'       => $prazo,
            'categoria'   => $sub,
            'computador'  => $computer,
            'ramal'       => trim($phone),
            'link'        => $base !== '' ? $base . '/index.php?redirect=' . rawurlencode('/plugins/painel/front/ticket.php?id=' . $id) : '',
        ];
    }

    /** Conta o uso das respostas enviadas ("12,15" vindo do formulario). */
    public static function countUses(string $ids): void
    {
        global $DB;
        $list = array_values(array_unique(array_filter(array_map('intval', explode(',', $ids)), static fn ($i) => $i > 0)));
        if ($list === [] || !self::ensure()) {
            return;
        }
        try {
            $DB->update(self::TABLE, ['uses' => new \Glpi\DBAL\QueryExpression($DB->quoteName('uses') . ' + 1')], ['id' => array_slice($list, 0, 10)]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Respostas prontas (uso): ' . $e->getMessage() . "\n");
        }
    }

    /** Salva (cria ou edita). @return int id */
    public static function save(array $post, int $uid): int
    {
        global $DB;
        if (!self::canUse() || !self::ensure()) {
            throw new \InvalidArgumentException('Sem permissão.');
        }
        $title = mb_substr(trim(strip_tags((string) ($post['title'] ?? ''))), 0, 150);
        $body = trim(str_replace("\r\n", "\n", (string) ($post['body'] ?? '')));
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('Preencha o título e o texto.');
        }
        $data = [
            'title'             => $title,
            'body'              => mb_substr($body, 0, 8000),
            'itilcategories_id' => max(0, (int) ($post['itilcategories_id'] ?? 0)),
            'is_personal'       => !empty($post['is_personal']) ? 1 : 0,
            'date_mod'          => date('Y-m-d H:i:s'),
        ];
        $id = (int) ($post['id'] ?? 0);
        if ($id > 0) {
            $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
            if (!is_array($row) || !self::canEdit($row, $uid)) {
                throw new \InvalidArgumentException('Você não pode editar esta resposta.');
            }
            // Pessoal so muda de dono para a equipe pelo proprio dono
            if ($data['is_personal'] === 1 && (int) $row['is_personal'] === 0) {
                $data['users_id'] = $uid;
            }
            $DB->update(self::TABLE, $data, ['id' => $id]);
            return $id;
        }
        $DB->insert(self::TABLE, $data + ['users_id' => $uid, 'date_creation' => $data['date_mod']]);
        return (int) $DB->insertId();
    }

    public static function delete(int $id, int $uid): void
    {
        global $DB;
        if (!self::ensure()) {
            return;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!is_array($row) || !self::canEdit($row, $uid)) {
            throw new \InvalidArgumentException('Você não pode excluir esta resposta.');
        }
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /** Categorias para o combo "Vale para": [id => "Categoria › Subcategoria"]. */
    public static function scopes(): array
    {
        $out = [0 => 'Todos os chamados'];
        foreach (TicketCategories::tree() as $cat => $items) {
            foreach ($items as $it) {
                $out[(int) $it['id']] = $cat . ' › ' . $it['name'];
            }
        }
        return $out;
    }

    /** Texto -> HTML simples (paragrafos e quebras), para o editor e o Ativa Atendimento. */
    public static function toHtml(string $text): string
    {
        $parts = preg_split('/\n{2,}/', trim($text)) ?: [];
        return implode('', array_map(static fn ($p) => '<p>' . nl2br(htmlspecialchars($p, ENT_NOQUOTES, 'UTF-8'), false) . '</p>', $parts));
    }
}
