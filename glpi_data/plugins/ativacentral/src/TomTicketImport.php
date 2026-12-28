<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Glpi\RichText\RichText;
use Session;
use Throwable;
use Ticket;
use Toolbox;

/**
 * Importacao dos chamados em aberto do T.I. no TomTicket.
 * list() monta a conferencia (nada gravado): acha solicitante, responsavel,
 * categoria, prioridade, tipo e status do GLPI para cada chamado. import() traz
 * um chamado de cada vez: numero na sequencia do GLPI, data de abertura e
 * conversa com as datas e os autores originais, anexos, e nenhum e-mail ou
 * aviso. Cada chamado do TomTicket entra uma vez so (tt_id unico na tabela).
 */
final class TomTicketImport
{
    /** Status que da para escolher (so em aberto). */
    public const STATUSES = ['backlog', 'running', 'waiting_user', 'waiting_third', 'waiting_approval'];

    /** Prioridade do TomTicket => do GLPI. */
    private const PRIORITY = [1 => 2, 2 => 3, 3 => 4, 4 => 5];

    /** Nome do status no TomTicket (sem acento) contem => status do GLPI. */
    private const STATUS_WORDS = [
        'terceiro' => 'waiting_third', 'fornecedor' => 'waiting_third', 'totvs' => 'waiting_third', 'externo' => 'waiting_third',
        'aprova' => 'waiting_approval', 'autoriza' => 'waiting_approval',
        'aguardando usuario' => 'waiting_user', 'aguardando cliente' => 'waiting_user', 'aguardando solicitante' => 'waiting_user',
        'aguardando retorno' => 'waiting_user', 'aguardando resposta' => 'waiting_user', 'validacao' => 'waiting_user', 'homologa' => 'waiting_user',
        'execu' => 'running', 'andamento' => 'running', 'atendimento' => 'running', 'desenvolvimento' => 'running', 'analise' => 'running',
        'backlog' => 'backlog', 'fila' => 'backlog', 'nao iniciad' => 'backlog', 'aberto' => 'backlog', 'novo' => 'backlog',
    ];

    /** Palavras que indicam a categoria e a subcategoria. */
    private const ROOT_WORDS = [
        'Protheus' => ['protheus', 'totvs', 'erp'], 'Infraestrutura' => ['infraestrutura', 'infra', 'hardware', 'equipamento'],
        'Dados / BI' => ['bi', 'dados', 'dashboard', 'painel'], 'Software Diversos' => ['software', 'softwares', 'programa', 'aplicativo'],
        'Administrativo' => ['administrativo'],
    ];
    private const SUB_WORDS = [
        'Protheus' => [
            'Acessos e Senhas' => ['acesso', 'acessos', 'senha', 'senhas', 'liberacao', 'liberar', 'permissao'], 'Dúvidas' => ['duvida', 'duvidas'],
            'Erro Operacional' => ['operacional'], 'Erro Sistema' => ['erro', 'erros', 'bug', 'falha', 'travou', 'travando'],
            'Melhorias' => ['melhoria', 'melhorias', 'customizacao', 'desenvolvimento'],
        ],
        'Infraestrutura' => [
            'Computador e Notebook' => ['computador', 'computadores', 'notebook', 'notebooks', 'desktop', 'maquina', 'formatacao'],
            'Impressoras' => ['impressora', 'impressoras', 'impressao', 'toner', 'scanner'], 'Internet e Wifi' => ['internet', 'wifi', 'wi', 'rede', 'conexao'],
            'Periféricos' => ['periferico', 'perifericos', 'mouse', 'teclado', 'monitor', 'headset', 'fone', 'webcam'],
            'Telefonia' => ['telefonia', 'telefone', 'ramal', 'ramais', 'celular', 'chip'],
        ],
        'Dados / BI' => ['Acessos e Senhas' => ['acesso', 'acessos', 'senha'], 'Melhorias' => ['melhoria', 'melhorias', 'ajuste', 'correcao'], 'Novo' => ['novo', 'nova', 'criacao']],
        'Software Diversos' => [
            'E-mail' => ['email', 'mail', 'outlook'], 'Microsoft 365' => ['365', 'office', 'teams', 'onedrive', 'sharepoint', 'excel', 'word'],
            'VPN' => ['vpn'], 'Outros' => ['instalacao', 'instalar', 'outros'],
        ],
        'Administrativo' => [
            'Onboarding de Colaborador' => ['onboarding', 'admissao', 'colaborador'], 'Solicitar certificado' => ['certificado', 'certificados'],
            'Compras' => ['compra', 'compras', 'aquisicao'], 'Assinatura de e-mail' => ['assinatura', 'assinaturas'],
        ],
    ];

    /** @var array<int, string>|null */
    private static ?array $people = null;
    /** @var array<string, int>|null */
    private static ?array $mails = null;
    /** @var array<string, int>|null escolhas de solicitante ja feitas */
    private static ?array $chosen = null;
    /** @var array{by_name: array<string, list<int>>, names: array<int, string>}|null */
    private static ?array $index = null;
    /** @var array<int, string>|null usuarios desativados ou na lixeira */
    private static ?array $inactive = null;

    // ------------------------------------------------------------------
    // Conferencia
    // ------------------------------------------------------------------

    /** @return array<string, mixed> chamados do TomTicket prontos para conferir */
    public static function list(): array
    {
        TomTicket::ensureTable();
        $done = self::done();
        $open = self::openHere();
        $rows = [];
        $ids = [];
        foreach (TomTicket::openTickets() as $t) {
            $row = self::row($t, $open);
            $ids[$row['id']] = true;
            $row['done'] = $done[$row['id']] ?? null;
            $rows[] = $row;
        }
        // Importacao interrompida, ou feita antes de os numeros seguirem a data de abertura
        $wait = countElementsInTable(TomTicket::TABLE, ['tickets_id' => ['>', 0], 'numbered' => ['<>', 1]]) > 0
            && array_filter(TicketNumbers::plan(), static fn (array $r): bool => $r['old'] !== $r['new']) !== [];
        return ['tickets' => $rows, 'done_total' => count($done), 'numbers_wait' => $wait];
    }

    /**
     * Antes de importar: quem muda de numero e o numero que cada um recebe (nada gravado).
     *
     * @param array<string, mixed> $coming id do TomTicket => data de abertura (so os que entram como chamado)
     * @return array{numbers: list<array<string, mixed>>}
     */
    public static function numbers(array $coming): array
    {
        $dates = [];
        foreach ($coming as $id => $date) {
            $dates[(string) $id] = self::sql($date) ?: date('Y-m-d H:i:s');
        }
        $out = [];
        foreach (TicketNumbers::plan($dates) as $r) {
            if ($r['id'] === 0 || $r['old'] !== $r['new']) {
                $out[] = ['key' => $r['key'], 'name' => $r['name'], 'date' => self::when($r['date']), 'old' => $r['id'] > 0 ? $r['old'] : 0, 'new' => $r['new']];
            }
        }
        return ['numbers' => $out];
    }

    /** Fim da importacao: numeros na ordem da abertura, uma vez so. @return array{changed: int, done: array<string, array>} */
    public static function renumber(): array
    {
        global $DB;
        TomTicket::ensureTable();
        $fresh = [];
        foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => TomTicket::TABLE, 'WHERE' => [
            'tickets_id' => ['>', 0], 'numbered' => 0, 'date' => ['>', date('Y-m-d H:i:s', time() - 6 * HOUR_TIMESTAMP)],
        ]]) as $r) {
            $fresh[] = (int) $r['tickets_id'];
        }
        $changed = TicketNumbers::reorder($fresh);
        $DB->update(TomTicket::TABLE, ['numbered' => 1], ['tickets_id' => ['>', 0]]);
        return ['changed' => $changed, 'done' => self::done()];
    }

    /** Conversa e anexos de um chamado, para o painel de detalhes. @return array<string, mixed> */
    public static function detail(string $ttId): array
    {
        $t = TomTicket::ticket($ttId);
        $files = static function ($list): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $a) {
                if (!empty($a['url'])) {
                    $url = (string) $a['url'];
                    $out[] = ['name' => (string) ($a['name'] ?? '') ?: 'arquivo', 'url' => preg_match('~^https?://~i', $url) === 1 ? $url : '', 'size' => (int) ($a['size'] ?? 0)];
                }
            }
            return $out;
        };
        $talk = [[
            'side' => 'user', 'who' => (string) ($t['customer']['name'] ?? 'Cliente'), 'date' => self::when($t['creation_date'] ?? ''),
            'html' => self::html((string) ($t['message'] ?? ''), (string) ($t['mimetype'] ?? '')), 'files' => $files($t['attachments'] ?? []),
        ]];
        foreach (self::replies($t) as $r) {
            $talk[] = [
                'side' => $r['client'] ? 'user' : 'staff', 'who' => $r['who'], 'date' => self::when($r['date']),
                'html' => $r['html'], 'files' => $files($r['files']),
            ];
        }
        $fields = [];
        foreach ((array) ($t['custom_fields'] ?? []) as $group) {
            foreach (is_array($group) ? $group : [] as $f) {
                $v = self::fieldValue($f);
                if ($v !== '') {
                    $fields[] = [(string) ($f['label'] ?? 'Campo'), $v];
                }
            }
        }
        return ['talk' => $talk, 'fields' => $fields, 'module' => self::moduleField($t)];
    }

    /**
     * @param array<string, mixed> $t chamado do TomTicket
     * @param array<int, list<array{id:int,name:string}>> $open chamados em aberto do GLPI por solicitante
     * @return array<string, mixed>
     */
    private static function row(array $t, array $open): array
    {
        $warn = [];
        $subject = self::subject($t);
        $customer = trim((string) ($t['customer']['name'] ?? ''));
        $mail = mb_strtolower(trim((string) ($t['customer']['email'] ?? '')));
        $many = [];
        $sure = true;
        $requester = self::person($customer, $mail, $many, $sure);
        if ($requester === 0) {
            $warn[] = self::whyNobody($customer, $mail, $many);
        } elseif (!$sure) {
            $warn[] = 'Confira o solicitante (no TomTicket: ' . $customer . ')';
        }
        $operator = trim((string) ($t['operator']['name'] ?? ''));
        $tech = $operator !== '' ? self::tech($operator) : 0;
        if ($operator !== '' && $tech === 0) {
            $warn[] = 'Atendente ' . $operator . ' não encontrado no GLPI';
        }
        $ttCat = trim((string) ($t['category']['name'] ?? ''));
        [$category, $sure] = self::category((string) ($t['category']['id'] ?? ''), $ttCat, $subject);
        if ($category === 0) {
            $warn[] = 'Escolha a categoria' . ($ttCat !== '' ? ' (no TomTicket: ' . $ttCat . ')' : '');
        } elseif (!$sure) {
            $warn[] = 'Confira a categoria' . ($ttCat !== '' ? ' (no TomTicket: ' . $ttCat . ')' : '');
        }
        $same = 0;
        foreach ($open[$requester] ?? [] as $o) {
            similar_text(ImprovementImport::norm($o['name']), ImprovementImport::norm($subject), $pct);
            if ($pct >= 72) {
                $same = $o['id'];
                $warn[] = 'Parecido com ' . (Improvements::isImprovement($o['id']) ? 'a melhoria ' : 'o chamado ') . TicketNumbers::label($o['id']) . ' que já está aberto no GLPI';
                break;
            }
        }
        $sit = (int) ($t['situation']['id'] ?? 0);
        $ttStatus = self::ttStatus($t);
        return [
            'id'        => (string) $t['id'],
            'protocol'  => (int) ($t['protocol'] ?? 0),
            'subject'   => $subject,
            'customer'  => $customer,
            'mail'      => $mail,
            'who'       => self::personKey($customer, $mail),
            'operator'  => $operator,
            'department' => (string) ($t['department']['name'] ?? ''),
            'tt_cat_id' => (string) ($t['category']['id'] ?? ''),
            'tt_cat'    => $ttCat,
            'tt_sit'    => trim((string) ($t['situation']['description'] ?? '')) ?: (TomTicket::SITUATIONS[$sit] ?? ''),
            'tt_status' => $ttStatus,
            'date'      => self::when($t['creation_date'] ?? ''),
            'opened'    => self::sql($t['creation_date'] ?? ''),
            'requester' => $requester,
            'tech'      => $tech,
            'category'  => $category,
            'module'    => self::module($category, $ttCat . ' ' . $subject),
            'priority'  => self::PRIORITY[(int) ($t['priority'] ?? 2)] ?? 3,
            'status'    => self::status($sit, $ttStatus),
            'kind'      => self::kind($category, (string) ($t['ticket_type'] ?? ''), $ttCat),
            'same'      => $same > 0,
            'warn'      => $warn,
        ];
    }

    /** Nome do status atual: o detalhe manda current_status; a lista, status. @param array<string, mixed> $t */
    private static function ttStatus(array $t): string
    {
        $s = $t['current_status'] ?? $t['status'] ?? null;
        if (is_array($s) && isset($s[0])) {
            $s = end($s);
        }
        return is_array($s) ? trim((string) ($s['description'] ?? '')) : '';
    }

    /** Status do GLPI: pelo nome do status do TomTicket; sem ele, pela situacao. */
    private static function status(int $situation, string $ttStatus): string
    {
        $name = ImprovementImport::norm($ttStatus);
        foreach ($name !== '' ? self::STATUS_WORDS : [] as $word => $key) {
            if (str_contains($name, $word)) {
                return $key;
            }
        }
        return match ($situation) {
            2, 10    => 'waiting_user',
            8, 9, 11 => 'waiting_approval',
            7        => 'running',
            default  => 'backlog',
        };
    }

    private static function kind(int $category, string $type, string $ttCat): string
    {
        $fixed = $category > 0 ? TicketCategories::kindFor($category) : '';
        if ($fixed !== '') {
            return $fixed;
        }
        $text = ImprovementImport::norm($type . ' ' . $ttCat);
        return match (true) {
            str_contains($text, 'melhoria') => 'improvement',
            preg_match('/servic|requis|solicita|duvida|acesso/', $text) === 1 => 'service',
            default => 'incident',
        };
    }

    /** @return array{0:int, 1:bool} subcategoria do GLPI (0 = nao achou) e se e certa */
    private static function category(string $ttId, string $ttCat, string $subject): array
    {
        $saved = TomTicket::categoryMap()[$ttId] ?? 0;
        $saved = $saved > 0 && TicketCategories::split($saved)[1] !== '' ? $saved : 0;
        // Sem plural, para "Equipamentos" e "equipamento" darem no mesmo
        $stem = static fn (array $list): array => array_map(static fn (string $w): string => rtrim($w, 's'), $list);
        $words = static fn (string $t): array => $stem(preg_split('/[^a-z0-9]+/', str_replace(['e-mail', 'wi-fi'], ['email', 'wifi'], ImprovementImport::norm($t)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $cat = $words($ttCat);
        $sub = $words($subject);
        $score = $bySubject = [];
        foreach (self::SUB_WORDS as $root => $subs) {
            $roots = $stem(self::ROOT_WORDS[$root]);
            $base = array_intersect($roots, $cat) !== [] ? 10 : (array_intersect($roots, $sub) !== [] ? 4 : 0);
            foreach ($subs as $name => $keys) {
                $id = TicketCategories::idOf($root, $name);
                $keys = $stem($keys);
                if ($id > 0) {
                    $own = array_diff($words($name), ['e', 'de']);
                    $inCat = $own !== [] && array_diff($own, $cat) === [] ? 11 : (array_intersect($keys, $cat) !== [] ? 8 : 0);
                    $inSub = array_intersect($keys, $sub) !== [] ? 3 : 0;
                    $score[$id] = $base + $inCat + $inSub;
                    $bySubject[$id] = $inCat === 0 && $inSub > 0;
                }
            }
        }
        arsort($score);
        $ids = array_keys($score);
        $best = $score[$ids[0] ?? 0] ?? 0;
        $found = $best >= 7 && $best > ($score[$ids[1] ?? 0] ?? 0);
        // Vale a escolha feita antes para esta categoria do TomTicket, menos quando a
        // categoria e generica ("Equipamentos") e o assunto aponta outra ("Notebook lento")
        if ($saved > 0) {
            return $found && $bySubject[$ids[0]] && (int) $ids[0] !== $saved ? [(int) $ids[0], false] : [$saved, true];
        }
        if (!$found) {
            return [0, false];
        }
        return [(int) $ids[0], $best >= 18];
    }

    private static function module(int $category, string $text): string
    {
        if ($category <= 0 || !TicketCategories::isProtheus($category)) {
            return '';
        }
        $text = ImprovementImport::norm($text);
        foreach (TicketCategories::MODULES as $m) {
            $name = ImprovementImport::norm((string) preg_replace('/^\d+\s*-\s*/', '', $m));
            if ($name !== 'outros' && preg_match('/\b' . preg_quote($name, '/') . '\b/', $text) === 1) {
                return $m;
            }
        }
        return '';
    }

    /** Modulo do Protheus escrito num campo do formulario do TomTicket. @param array<string, mixed> $t */
    private static function moduleField(array $t): string
    {
        foreach ((array) ($t['custom_fields']['open'] ?? []) as $f) {
            $value = self::fieldValue($f);
            if ($value !== '' && str_contains(ImprovementImport::norm((string) ($f['label'] ?? '')), 'modulo')) {
                $name = TicketCategories::moduleName($value);
                return in_array($name, TicketCategories::MODULES, true) ? $name : '';
            }
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Pessoas
    // ------------------------------------------------------------------

    /** @return array<int, string> usuarios ativos: id => nome */
    private static function allPeople(): array
    {
        global $DB;
        if (self::$people === null) {
            self::$people = [];
            self::$mails = [];
            foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0, 'is_active' => 1]]) as $u) {
                $id = (int) $u['id'];
                self::$people[$id] = trim((string) $u['firstname'] . ' ' . (string) $u['realname']) ?: (string) $u['name'];
                if (str_contains((string) $u['name'], '@')) {
                    self::$mails[mb_strtolower(trim((string) $u['name']))] = $id;
                }
            }
            foreach ($DB->request(['SELECT' => ['users_id', 'email'], 'FROM' => 'glpi_useremails']) as $m) {
                if (isset(self::$people[(int) $m['users_id']])) {
                    self::$mails[mb_strtolower(trim((string) $m['email']))] = (int) $m['users_id'];
                }
            }
        }
        return self::$people;
    }

    /** Quem e o solicitante para o TomTicket: o e-mail; sem ele, o nome. */
    private static function personKey(string $name, string $mail): string
    {
        return $mail !== '' ? $mail : ImprovementImport::norm($name);
    }

    /**
     * Do mais certo para o menos: escolha ja feita, e-mail, comeco do e-mail,
     * nome, nome completo x nome curto e grafia parecida ($sure = false).
     * Mais de uma pessoa no mesmo passo = nao escolhe (nomes em $many).
     *
     * @param list<string> $many
     */
    private static function person(string $name, string $mail, array &$many = [], bool &$sure = true): int
    {
        $people = self::allPeople();
        $many = [];
        $sure = true;
        self::$chosen ??= TomTicket::peopleMap();
        $id = self::$chosen[self::personKey($name, $mail)] ?? 0;
        if (isset($people[$id])) {
            return $id;
        }
        if ($mail !== '' && isset(self::$mails[$mail])) {
            return self::$mails[$mail];
        }
        $words = self::words($name);
        // Mesmo comeco do e-mail em outro dominio, se o primeiro nome tambem bater
        $local = explode('@', $mail)[0];
        if (str_contains($local, '.')) {
            $hits = array_filter(self::byLocal($local), static fn (int $u): bool => $words === [] || (self::words($people[$u])[0] ?? '') === $words[0]);
            if (count($hits) === 1) {
                return (int) reset($hits);
            }
        }
        $id = UserNames::find($name, $people, $many);
        // A busca tira as ultimas palavras: "Carla Souza Lima" pode cair em "Carla Souza Mendes"
        $cut = $id > 0 && array_diff($words, self::words($people[$id])) !== [];
        if ($id > 0 && !$cut) {
            return $id;
        }
        if ($many !== []) {
            // Cadastro repetido: vale o da empresa ("- Ativa Locacao")
            $id = UserNames::find($name, array_filter($people, [UserNames::class, 'isCompany']));
            if ($id > 0) {
                $many = [];
            }
            return $id;
        }
        if (count($words) < 2) {
            $sure = $id === 0;
            return $id;
        }
        // "Carla Souza Lima" no TomTicket = "Carla Lima" no GLPI
        $hits = [];
        foreach ($people as $u => $full) {
            $have = self::words($full);
            if (count($have) >= 2 && $have[0] === $words[0] && array_values(array_intersect($words, $have)) === $have) {
                $hits[] = $u;
            }
        }
        $hits = $hits ?: self::byLocal($words[0] . '.' . end($words));
        if (count($hits) > 1) {
            $company = array_values(array_filter($hits, static fn (int $u): bool => UserNames::isCompany($people[$u])));
            $hits = count($company) === 1 ? $company : $hits;
        }
        if (count($hits) === 1) {
            return (int) reset($hits);
        }
        if ($cut) {
            $sure = false;
            return $id;
        }
        if ($hits !== []) {
            $many = array_values(array_map(static fn (int $u): string => UserNames::clean($people[$u]), $hits));
            return 0;
        }
        // Grafia parecida (Souza x Sousa): a tela pede para conferir
        self::$index ??= ComputersList::userIndex();
        $id = ComputersList::matchUser(self::$index, $words[0] . end($words));
        $sure = $id === 0;
        return isset($people[$id]) ? $id : 0;
    }

    /** @return list<string> palavras do nome, sem acento, sem "- Ativa Locacao" nem "de/da/dos" */
    private static function words(string $name): array
    {
        $words = preg_split('/[^a-z0-9]+/', ImprovementImport::norm(UserNames::clean($name))) ?: [];
        return array_values(array_unique(array_diff($words, ['', 'de', 'da', 'do', 'das', 'dos', 'e'])));
    }

    /** @return list<int> usuarios com esse comeco de e-mail ou de login */
    private static function byLocal(string $local): array
    {
        $out = [];
        foreach (self::$mails ?? [] as $m => $u) {
            if (explode('@', (string) $m)[0] === $local) {
                $out[$u] = $u;
            }
        }
        return array_values($out);
    }

    /** Por que ninguem foi achado, para o aviso da tela. @param list<string> $many */
    private static function whyNobody(string $name, string $mail, array $many): string
    {
        if ($name === '' && $mail === '') {
            return 'O TomTicket não informou o solicitante: escolha quem é';
        }
        if ($many !== []) {
            return 'Solicitante ' . $name . ': mais de uma pessoa (' . implode(', ', array_slice($many, 0, 4)) . '), escolha quem é';
        }
        if (self::$inactive === null) {
            global $DB;
            self::$inactive = [];
            foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['OR' => ['is_deleted' => 1, 'is_active' => 0]]]) as $u) {
                self::$inactive[(int) $u['id']] = trim((string) $u['firstname'] . ' ' . (string) $u['realname']) ?: (string) $u['name'];
            }
        }
        return $name !== '' && UserNames::find($name, self::$inactive) > 0
            ? 'Solicitante ' . $name . ' está com o cadastro desativado no GLPI: ative ou escolha outra pessoa'
            : 'Solicitante ' . ($name ?: $mail) . ' não tem cadastro no GLPI: escolha quem é';
    }

    /** Atendente: primeiro no T.I., depois em todos. */
    private static function tech(string $name): int
    {
        $people = self::allPeople();
        $team = array_intersect_key($people, array_flip(array_merge(Managers::improvementTeam(), Managers::improvementApprovers())));
        return UserNames::find($name, $team) ?: UserNames::find($name, $people);
    }

    /** @return array{people: list<array{0:int,1:string}>, team: list<int>} para os combos da tela */
    public static function peopleLists(): array
    {
        $out = [];
        foreach (self::allPeople() as $id => $name) {
            $out[] = [$id, UserNames::clean($name)];
        }
        usort($out, static fn (array $a, array $b): int => strcmp(ImprovementImport::norm($a[1]), ImprovementImport::norm($b[1])));
        return ['people' => $out, 'team' => array_values(array_unique(array_merge(Managers::improvementTeam(), Managers::improvementApprovers())))];
    }

    // ------------------------------------------------------------------
    // Importar
    // ------------------------------------------------------------------

    /**
     * Traz um chamado. Os dados vem de novo do TomTicket; da tela so as escolhas.
     *
     * @param array<string, mixed> $in requester, tech, category, module, priority, status, kind
     * @return array{id:int, title:string, url:string, notes:list<string>}
     */
    public static function import(string $ttId, array $in): array
    {
        global $CFG_GLPI, $DB;
        $people = self::allPeople();
        $requester = (int) ($in['requester'] ?? 0);
        $tech = (int) ($in['tech'] ?? 0);
        $category = (int) ($in['category'] ?? 0);
        $status = (string) ($in['status'] ?? 'backlog');
        $kind = (string) ($in['kind'] ?? 'incident');
        if (!isset($people[$requester])) {
            throw new \InvalidArgumentException('Escolha o solicitante.');
        }
        if ($tech > 0 && !isset($people[$tech])) {
            throw new \InvalidArgumentException('Responsável inválido.');
        }
        TicketCategories::check($category, '');
        if (!in_array($status, self::STATUSES, true) || !isset(Statuses::KINDS[$kind])) {
            throw new \InvalidArgumentException('Status ou tipo inválido.');
        }
        $kind = TicketCategories::kindFor($category) ?: $kind;
        $priority = max(2, min(5, (int) ($in['priority'] ?? 3)));
        $module = TicketCategories::isProtheus($category) ? mb_substr((string) ($in['module'] ?? ''), 0, 100) : '';

        $t = TomTicket::ticket($ttId);
        if ($module === '' && TicketCategories::isProtheus($category)) {
            $module = self::moduleField($t);
        }
        self::claim($t);

        // Nenhum e-mail nem aviso: as pessoas ja receberam tudo pelo TomTicket
        $notif = $CFG_GLPI['use_notifications'] ?? 0;
        $CFG_GLPI['use_notifications'] = 0;
        ImprovementImport::$running = true;
        $id = 0;
        try {
            $id = self::create($t, $requester, $category, $priority, $kind, $module, $tech);
            $notes = self::fill($id, $t, $requester, $tech, $status, $kind);
            $DB->update(TomTicket::TABLE, ['tickets_id' => $id], ['tt_id' => $ttId]);
        } catch (Throwable $e) {
            // Nada pela metade: tira o chamado criado agora e libera para tentar de novo
            if ($id > 0) {
                (new Ticket())->delete(['id' => $id], true);
                Desk::forget($id);
            }
            $DB->delete(TomTicket::TABLE, ['tt_id' => $ttId, 'tickets_id' => 0]);
            Toolbox::logInFile('ativacentral', 'Importar TomTicket ' . $ttId . ': ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
            throw $e instanceof \InvalidArgumentException ? $e : new \RuntimeException('Não foi possível importar: ' . $e->getMessage());
        } finally {
            $CFG_GLPI['use_notifications'] = $notif;
            ImprovementImport::$running = false;
        }
        TomTicket::learnPerson(self::personKey(trim((string) ($t['customer']['name'] ?? '')), mb_strtolower(trim((string) ($t['customer']['email'] ?? '')))), $requester);
        TomTicket::learnCategory((string) ($t['category']['id'] ?? ''), $category);
        return ['id' => $id, 'title' => TicketNumbers::title($id), 'url' => TicketView::url($id), 'notes' => $notes];
    }

    /** Reserva o chamado do TomTicket: a chave unica impede importar duas vezes. @param array<string, mixed> $t */
    private static function claim(array $t): void
    {
        global $DB;
        TomTicket::ensureTable();
        $ttId = (string) $t['id'];
        // Reserva que ficou de uma importacao interrompida
        $DB->delete(TomTicket::TABLE, ['tt_id' => $ttId, 'tickets_id' => 0, 'date' => ['<', date('Y-m-d H:i:s', time() - 600)]]);
        $row = $DB->request(['FROM' => TomTicket::TABLE, 'WHERE' => ['tt_id' => $ttId]])->current();
        if (!$row) {
            $sit = (int) ($t['situation']['id'] ?? 0);
            $DB->doQuery(sprintf(
                'INSERT IGNORE INTO `%s` (`tt_id`, `protocol`, `situation`, `status`, `users_id`, `date`) VALUES (%s, %d, %s, %s, %d, %s)',
                TomTicket::TABLE,
                $DB->quote($ttId),
                (int) ($t['protocol'] ?? 0),
                $DB->quote(mb_substr(trim((string) ($t['situation']['description'] ?? '')) ?: (TomTicket::SITUATIONS[$sit] ?? ''), 0, 100)),
                $DB->quote(mb_substr(self::ttStatus($t), 0, 150)),
                (int) Session::getLoginUserID(),
                $DB->quote(date('Y-m-d H:i:s'))
            ));
            if ($DB->affectedRows() === 1) {
                return;
            }
            $row = $DB->request(['FROM' => TomTicket::TABLE, 'WHERE' => ['tt_id' => $ttId]])->current();
        }
        $done = (int) ($row['tickets_id'] ?? 0);
        throw new \InvalidArgumentException($done > 0 ? 'Já foi importado: ' . TicketNumbers::title($done) . '.' : 'Este chamado está sendo importado agora em outra tela.');
    }

    /** @param array<string, mixed> $t */
    private static function create(array $t, int $requester, int $category, int $priority, string $kind, string $module, int $tech): int
    {
        global $DB;
        $opened = self::sql($t['creation_date'] ?? '') ?: date('Y-m-d H:i:s');
        $content = self::html((string) ($t['message'] ?? ''), (string) ($t['mimetype'] ?? ''));
        $extra = [];
        foreach ((array) ($t['custom_fields']['open'] ?? []) as $f) {
            $v = self::fieldValue($f);
            if ($v !== '') {
                $extra[] = '<b>' . self::e((string) ($f['label'] ?? 'Campo')) . ':</b> ' . nl2br(self::e($v));
            }
        }
        $customer = trim((string) ($t['customer']['name'] ?? ''));
        if ($customer !== '' && self::person($customer, mb_strtolower(trim((string) ($t['customer']['email'] ?? '')))) !== $requester) {
            $extra[] = '<b>Solicitante no TomTicket:</b> ' . self::e($customer);
        }
        $id = (int) (new Ticket())->add([
            'name'                => mb_substr(self::subject($t), 0, 250),
            'content'             => ($content !== '' ? $content : '<p>' . self::e(self::subject($t)) . '</p>') . ($extra !== [] ? '<p>' . implode('<br>', $extra) . '</p>' : ''),
            'itilcategories_id'   => $category,
            'priority'            => $priority,
            'type'                => Statuses::KINDS[$kind][1],
            'entities_id'         => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'requesttypes_id'     => 1,
            'date'                => $opened,
            '_users_id_requester' => $requester,
            '_disablenotif'       => true,
            '_no_message'         => true,
        ]);
        if ($id <= 0) {
            throw new \RuntimeException('o GLPI não criou o chamado');
        }
        // Numero sempre o proximo da sequencia (o id podia ter o numero de um chamado excluido)
        TicketNumbers::forget($id);
        // Quem abriu foi o solicitante, nao quem importou
        $DB->update('glpi_tickets', ['users_id_recipient' => $requester, 'priority' => $priority, 'status' => $tech > 0 ? Ticket::ASSIGNED : Ticket::INCOMING], ['id' => $id]);
        $DB->delete('glpi_tickets_users', ['tickets_id' => $id, 'type' => CommonITILActor::ASSIGN]);
        if ($tech > 0) {
            $DB->insert('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $tech, 'type' => CommonITILActor::ASSIGN]);
        }
        if ($kind === 'improvement') {
            // Ja aprovada por quem importou, como na importacao por planilha
            Improvements::importRow($id, [
                'number' => 0, 'status' => 'approved', 'approver_id' => (int) Session::getLoginUserID(), 'priority' => $priority,
                'tool' => TicketCategories::split($category)[0], 'module' => $module, 'comment' => 'Importada do TomTicket.',
                'requested_at' => $opened, 'decided_at' => date('Y-m-d H:i:s'),
            ]);
        }
        Statuses::saveKind($id, $kind);
        if ($module !== '') {
            TicketCategories::saveModule($id, $category, $module, false);
        }
        return $id;
    }

    /** Conversa, anexos, status e SLA. @param array<string, mixed> $t @return list<string> o que nao deu para trazer */
    private static function fill(int $id, array $t, int $requester, int $tech, string $status, string $kind): array
    {
        global $DB;
        $lost = [];
        $content = (string) $DB->request(['SELECT' => 'content', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $id]])->current()['content'];
        $fixed = self::attach($id, 'Ticket', $id, $requester, $t['attachments'] ?? [], $content, $lost);
        if ($fixed !== $content) {
            $DB->update('glpi_tickets', ['content' => $fixed], ['id' => $id]);
        }

        $firstReply = '';
        foreach (self::replies($t) as $r) {
            $date = self::sql($r['date']) ?: date('Y-m-d H:i:s');
            $author = $r['client'] ? $requester : self::tech($r['who']);
            $html = $r['html'];
            // Quem escreveu nao e o solicitante nem tem cadastro: o nome vai junto do texto
            $sameClient = ImprovementImport::norm($r['who']) === ImprovementImport::norm((string) ($t['customer']['name'] ?? ''));
            if ($author === 0 || ($r['client'] && $r['who'] !== '' && !$sameClient)) {
                $html = '<p><b>' . self::e($r['who'] ?: 'Atendente') . ':</b></p>' . $html;
            }
            $html .= $r['client'] ? "\n<!-- USER_REPLY -->" : "\n<!-- ATENDENTE_REPLY -->";
            // Direto no banco: sem gatilhos de status, aviso ou data de agora
            $DB->insert('glpi_itilfollowups', [
                'itemtype' => 'Ticket', 'items_id' => $id, 'date' => $date, 'users_id' => $author, 'content' => $html, 'is_private' => 0,
                'requesttypes_id' => 1, 'date_mod' => $date, 'date_creation' => $date, 'timeline_position' => $r['client'] ? 1 : 4,
            ]);
            $fid = (int) $DB->insertId();
            $new = self::attach($id, 'ITILFollowup', $fid, $author, $r['files'], $html, $lost);
            if ($new !== $html) {
                $DB->update('glpi_itilfollowups', ['content' => $new], ['id' => $fid]);
            }
            if (!$r['client'] && $firstReply === '') {
                $firstReply = $date;
            }
        }

        $ticket = new Ticket();
        $ticket->getFromDB($id);
        if ($status !== 'backlog') {
            TicketView::setStatus($ticket, $status);
        }
        if ($tech > 0) {
            $DB->update('glpi_plugin_ativacentral_ticketevents', ['users_id' => $tech], ['tickets_id' => $id]);
        }
        // O GLPI marca inicio do atendimento na hora da importacao; vale a primeira resposta do TomTicket
        $DB->update('glpi_tickets', ['takeintoaccountdate' => $firstReply !== '' ? $firstReply : null], ['id' => $id]);
        if ($kind !== 'improvement') {
            // SLA conta a partir de agora (senao tudo ja entraria estourado); 1a resposta e a do TomTicket
            Sla::sync($id, true);
            if ($firstReply !== '' && $DB->tableExists('glpi_plugin_ativacentral_slastate')) {
                $DB->update('glpi_plugin_ativacentral_slastate', ['first_reply_at' => $firstReply], ['tickets_id' => $id]);
            }
        }
        Statuses::logEvent($id, 'Importado do TomTicket (protocolo ' . (int) ($t['protocol'] ?? 0) . ') por ' . TaskApproval::userName((int) Session::getLoginUserID()));
        if ($lost !== []) {
            $DB->insert('glpi_itilfollowups', [
                'itemtype' => 'Ticket', 'items_id' => $id, 'date' => date('Y-m-d H:i:s'), 'users_id' => (int) Session::getLoginUserID(), 'is_private' => 1,
                'content' => '<p>Anexos que não vieram do TomTicket (protocolo ' . (int) ($t['protocol'] ?? 0) . '):</p><ul><li>' . implode('</li><li>', array_map([self::class, 'e'], $lost)) . '</li></ul>' . "\n<!-- ATENDENTE_REPLY -->",
                'requesttypes_id' => 1, 'date_mod' => date('Y-m-d H:i:s'), 'date_creation' => date('Y-m-d H:i:s'), 'timeline_position' => 4,
            ]);
        }
        return $lost;
    }

    /**
     * Baixa os anexos e as imagens coladas no texto e liga ao chamado ou a
     * resposta. Devolve o texto com as imagens apontando para o GLPI.
     *
     * @param mixed $files
     * @param list<string> $lost
     */
    private static function attach(int $ticketId, string $type, int $itemId, int $userId, $files, string $html, array &$lost): string
    {
        $save = static function (string $url, string $name) use ($ticketId, $type, $itemId, $userId, &$lost): int {
            $name = trim((string) preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', $name)) ?: 'arquivo';
            $name = mb_strlen($name) > 120 ? mb_substr($name, -120) : $name;
            $prefix = uniqid('tt', true) . '_';
            $path = GLPI_TMP_DIR . '/' . $prefix . $name;
            try {
                TomTicket::download($url, $path);
                $entity = (int) ($_SESSION['glpiactive_entity'] ?? 0);
                $doc = (int) (new \Document())->add([
                    'name' => mb_substr($name, 0, 250), 'entities_id' => $entity, 'users_id' => $userId,
                    '_filename' => [$prefix . $name], '_prefix_filename' => [$prefix], '_no_message' => true,
                ]);
                if ($doc <= 0) {
                    throw new \RuntimeException('tipo de arquivo não aceito');
                }
                (new \Document_Item())->add(['documents_id' => $doc, 'itemtype' => $type, 'items_id' => $itemId, 'users_id' => $userId, 'entities_id' => $entity, '_do_notif' => false]);
                return $doc;
            } catch (Throwable $e) {
                $lost[] = $name . ' (' . mb_substr($e->getMessage(), 0, 120) . ')';
                return 0;
            } finally {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        };
        $byUrl = [];
        foreach (is_array($files) ? $files : [] as $a) {
            $url = (string) ($a['url'] ?? '');
            if ($url !== '' && !isset($byUrl[$url])) {
                $byUrl[$url] = $save($url, (string) ($a['name'] ?? '') ?: basename((string) parse_url($url, PHP_URL_PATH)));
            }
        }
        return (string) preg_replace_callback('~(<img\b[^>]*?\ssrc=")(https?://[^"]+)(")~i', static function (array $m) use (&$byUrl, $save, $ticketId): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $name = basename((string) parse_url($url, PHP_URL_PATH));
            $byUrl[$url] ??= $save($url, preg_match('/\.(png|jpe?g|gif|webp|bmp)$/i', $name) === 1 ? $name : 'imagem.png');
            return $byUrl[$url] > 0
                ? $m[1] . htmlspecialchars(Shell::glpiUrl('/front/document.send.php?docid=' . $byUrl[$url] . '&itemtype=Ticket&items_id=' . $ticketId), ENT_QUOTES, 'UTF-8') . $m[3]
                : $m[0];
        }, $html);
    }

    // ------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------

    /** @return array<string, array{title:string, url:string}> ja importados: id do TomTicket => chamado do GLPI */
    private static function done(): array
    {
        global $DB;
        $rows = iterator_to_array($DB->request(['SELECT' => ['tt_id', 'tickets_id'], 'FROM' => TomTicket::TABLE, 'WHERE' => ['tickets_id' => ['>', 0]]]), false);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['tickets_id'];
            $out[(string) $r['tt_id']] = ['title' => TicketNumbers::title($id), 'url' => TicketView::url($id)];
        }
        return $out;
    }

    /** @return array<int, list<array{id:int, name:string}>> chamados e melhorias em aberto no GLPI, por solicitante */
    private static function openHere(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['t.id', 't.name', 'tu.users_id'],
            'FROM'       => 'glpi_tickets AS t',
            'INNER JOIN' => ['glpi_tickets_users AS tu' => ['ON' => ['tu' => 'tickets_id', 't' => 'id', ['AND' => ['tu.type' => CommonITILActor::REQUESTER]]]]],
            'LEFT JOIN'  => [TomTicket::TABLE . ' AS x' => ['ON' => ['x' => 'tickets_id', 't' => 'id']]],
            'WHERE'      => ['t.is_deleted' => 0, 't.status' => ['<', Ticket::SOLVED], 'x.id' => null, 'tu.users_id' => ['>', 0]],
        ]) as $r) {
            $out[(int) $r['users_id']][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }
        return $out;
    }

    /** @param array<string, mixed> $t @return list<array{client:bool, who:string, date:string, html:string, files:array}> em ordem de data */
    private static function replies(array $t): array
    {
        $out = [];
        foreach (is_array($t['replies'] ?? null) ? $t['replies'] : [] as $r) {
            $html = self::html((string) ($r['message'] ?? ''), (string) ($r['mimetype'] ?? ''));
            $files = is_array($r['attachments'] ?? null) ? $r['attachments'] : [];
            if ($html === '' && $files === []) {
                continue;
            }
            $who = $r['sender'] ?? '';
            $out[] = [
                'client' => strtoupper((string) ($r['sender_type'] ?? '')) === 'C',
                'who'    => trim((string) (is_array($who) ? ($who['name'] ?? '') : $who)),
                'date'   => (string) ($r['date'] ?? ''),
                'html'   => $html !== '' ? $html : '<p>Arquivo enviado</p>',
                'files'  => $files,
            ];
        }
        usort($out, static fn (array $a, array $b): int => (int) strtotime($a['date']) <=> (int) strtotime($b['date']));
        return $out;
    }

    /** Texto do TomTicket em HTML seguro (sem script nem comentario). */
    private static function html(string $text, string $mime): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $isHtml = $mime !== '' ? str_contains(strtolower($mime), 'html') : preg_match('/<(p|br|div|span|b|strong|img|table|ul|a)\b/i', $text) === 1;
        if (!$isHtml) {
            return '<p>' . nl2br(self::e($text)) . '</p>';
        }
        return trim(RichText::getSafeHtml((string) preg_replace('/<!--.*?-->/s', '', $text)));
    }

    private static function fieldValue($f): string
    {
        $v = is_array($f) ? ($f['value'] ?? '') : '';
        if (is_array($v)) {
            $v = implode(', ', array_filter(array_map(static fn ($x): string => is_scalar($x) ? (string) $x : '', $v)));
        }
        return trim(strip_tags(is_scalar($v) ? (string) $v : ''));
    }

    /** @param array<string, mixed> $t */
    private static function subject(array $t): string
    {
        return trim(html_entity_decode(strip_tags((string) ($t['subject'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: 'Chamado ' . (int) ($t['protocol'] ?? 0) . ' do TomTicket';
    }

    private static function sql($date): string
    {
        $ts = is_string($date) && $date !== '' ? strtotime($date) : false;
        return $ts ? date('Y-m-d H:i:s', $ts) : '';
    }

    private static function when($date): string
    {
        $sql = self::sql($date);
        return $sql !== '' ? date('d/m/Y H:i', (int) strtotime($sql)) : '';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
