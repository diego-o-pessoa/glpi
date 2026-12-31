<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * API JSON do programa Ativa Atendimento (Windows, nativo). Usa a sessao do
 * GLPI (login com a conta Microsoft pelo SAML, feito na janela de login do
 * programa) e reaproveita as regras da tela do chamado (TicketView::handle).
 * Toda resposta leva um token CSRF novo para a proxima acao.
 */
final class DeskApi
{
    /** @return array<string, mixed> */
    public static function me(): array
    {
        $me = (int) Session::getLoginUserID();
        $name = self::clean((string) getUserName($me));
        $statuses = [];
        foreach (['backlog', 'running', 'waiting_user', 'waiting_third', 'waiting_approval'] as $k) {
            $statuses[] = ['key' => $k, 'label' => Statuses::STATUS[$k][0]];
        }
        $techs = [];
        foreach (TicketView::technicians() as $id => $n) {
            $techs[] = ['id' => $id, 'name' => $n];
        }
        $kinds = [];
        foreach (TicketCategories::kindOptions() as $k => $label) {
            $kinds[] = ['key' => (string) $k, 'label' => (string) $label];
        }
        $prios = [];
        foreach (TicketForm::PRIORITIES as $k => $label) {
            $prios[] = ['key' => (string) $k, 'label' => $label];
        }
        $cats = [];
        foreach (TicketCategories::CATEGORIES as $c => $_) {
            $cats[] = (string) $c;
        }
        return [
            'id'         => $me,
            'name'       => $name,
            'allowed'    => Desk::allowed(),
            'statuses'   => $statuses,
            'all_statuses' => array_map(static fn ($k, $v) => ['key' => $k, 'label' => $v[0]], array_keys(Statuses::STATUS), Statuses::STATUS),
            'priorities' => $prios,
            'kinds'      => $kinds,
            'techs'      => $techs,
            'categories' => $cats,
            'can_create' => (bool) Session::haveRight('ticket', CREATE),
            'can_delete' => (bool) Session::haveRight('ticket', PURGE),
            'new_url'    => TicketForm::newUrl(),
            // Janet IA no programa (plugin janetia ativo e configurado)
            'janet'      => DeskJanet::ready(),
        ];
    }

    /** @return array<string, mixed> */
    public static function ticket(Ticket $ticket): array
    {
        $v = TicketView::viewData($ticket, 'chat');
        $id = (int) $ticket->getID();
        $msgs = [];
        foreach ($v['timeline'] ?? [] as $it) {
            if (($it['type'] ?? '') === 'Updates') {
                foreach ($it['updates'] as $u) {
                    $msgs[] = ['kind' => 'event', 'text' => self::text((string) $u['html']), 'date' => (string) ($u['date'] ?? '')];
                }
                continue;
            }
            $type = (string) $it['type'];
            // Abertura por formulario: pergunta normal, resposta em negrito (1.11.19)
            $marked = self::marked((string) ($it['html'] ?? ''), $type === 'Ticket');
            $msgs[] = [
                'kind'    => 'msg',
                'type'    => $type,
                'label'   => match ($type) {
                    'Ticket'       => 'Abertura',
                    'TicketTask'   => 'Tarefa',
                    'ITILSolution' => 'Solução',
                    default        => !empty($it['private']) ? 'Nota privada' : '',
                },
                'author'  => (string) $it['author'],
                'initials' => (string) $it['initials'],
                'side'    => (string) $it['side'],
                'private' => !empty($it['private']),
                'date'    => (string) $it['date'],
                'text'    => self::unmark($marked),
                'runs'    => self::runs($marked),
                'docs'    => array_map(static fn ($d) => ['name' => $d['name'], 'url' => $d['url']], $it['docs'] ?? []),
            ];
        }
        $sla = $v['sla'];
        $part = static fn (?array $p): ?array => $p === null ? null : ['label' => (string) $p['label'], 'tone' => (string) $p['tone'], // barra do programa = tempo de SLA que ja passou: enche da esquerda para a direita ate o prazo
            'pct' => (int) ($p['pct'] ?? 0),
            'used' => !empty($p['total']) ? 'SLA de ' . $p['total'] : '', 'due' => !empty($p['due']) ? date('d/m H:i', strtotime((string) $p['due'])) : ''];
        $phases = [];
        foreach (TicketPhases::build($id) ?? [] as $p) {
            $phases[] = ['label' => (string) $p['label'], 'state' => (string) $p['state'], 'sub' => (string) ($p['sub'] ?? '')];
        }
        $req = $v['requester'];
        return [
            'id'          => $id,
            'title'       => (string) $v['title'],
            'improvement' => $v['improvement'] !== null,
            // Numero proprio (#1, #2...): o da melhoria ou o do chamado
            'number'      => TicketNumbers::of($id),
            'situation'   => (string) $v['sit_label'],
            'status_key'  => (string) $v['status_key'],
            'status'      => (string) $v['status_label'],
            'is_open'     => (bool) $v['is_open'],
            'is_solved'   => (bool) $v['is_solved'],
            'can_update'  => (bool) $v['can_update'],
            // Com outro responsavel so ele ou o gestor do T.I. responde/assume
            'can_reply'   => (bool) $v['can_reply'] && empty($v['reply_locked']),
            'locked_by'   => (string) ($v['locked_by'] ?? ''),
            'category'    => (string) $v['category'],
            'module'      => (string) $v['module'],
            'priority'    => (int) $v['priority'],
            'kind'        => (string) $v['kind'],
            'date'        => (string) $v['date'],
            'responsible' => $v['responsible'] ? ['id' => (int) $v['responsible']['id'], 'name' => (string) $v['responsible']['name']] : null,
            'i_am_assigned' => (bool) $v['i_am_assigned'],
            'observers'   => array_map(static fn ($o) => (string) $o['name'], $v['observers']),
            'requester'   => $req === null ? null : [
                'name' => (string) $req['name'], 'initials' => (string) $req['initials'], 'email' => (string) $req['email'],
                'phone' => (string) $req['phone'], 'dept' => (string) $req['dept'], 'location' => (string) $req['location'],
            ],
            'sla'         => $sla === null ? null : ['tto' => $part($sla['tto']), 'ttr' => $part($sla['ttr']), 'exec_wait' => (bool) $sla['exec_wait']],
            'phases'      => $phases,
            'rating'      => $v['rating'] === null ? null : ['value' => (int) $v['rating']['rating'], 'label' => (string) $v['rating']['label'], 'color' => (string) $v['rating']['color'], 'bg' => (string) $v['rating']['bg'],
                'comment' => (string) $v['rating']['comment'], 'date' => $v['rating']['date'] !== '' ? date('d/m/Y H:i', strtotime($v['rating']['date'])) : ''],
            'validations' => array_map(static fn ($x) => ['who' => $x['who'], 'label' => $x['label'], 'date' => $x['date'], 'comment' => $x['comment']], $v['validations']),
            // Onboarding: botao que abre a janela do acesso Microsoft (1.11.20)
            // Pedir acesso remoto ao computador de quem abriu (1.11.24)
            'remote'      => (bool) $v['is_open'] && RemoteAccess::available(),
            'account'     => empty($v['account']) ? null : ['label' => $v['account']['label'], 'status' => $v['account']['status']],
            'triage'      => $v['triage'] ?? null,
            // 1a resposta: aviso na caixa ('ai' = conferir antes de enviar) e a avaliacao, para o gestor e o tecnico
            'first_reply' => (string) ($v['first_reply'] ?? ''),
            'first_reply_card' => empty($v['first_reply_card']) ? null : ['state' => $v['first_reply_card']['state'], 'label' => $v['first_reply_card']['label'],
                'note' => trim(($v['first_reply_card']['verdict'] !== '' ? 'IA: ' . mb_strtolower($v['first_reply_card']['verdict']) . '. ' : '') . $v['first_reply_card']['reason'])],
            'messages'    => $msgs,
            // Respostas prontas (texto ja preenchido com os dados do chamado)
            'quick'       => QuickReplies::forDesk($v['quick'] ?? null),
            'web_url'     => TicketView::url($id),
        ];
    }

    /**
     * Linha em branco digitada no programa: ele manda um paragrafo para cada
     * bloco, e sem espaco entre paragrafos ela sumia na conversa e no e-mail.
     * Vira quebra explicita, que aparece igual em todo lugar.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function keepBlankLines(array $post): array
    {
        foreach (['content', 'solution'] as $k) {
            if (isset($post[$k]) && is_string($post[$k])) {
                $post[$k] = str_replace('</p><p>', '<br><br>', $post[$k]);
            }
        }
        return $post;
    }

    /**
     * Janela "Criar acesso Microsoft" do chamado de onboarding: dados do pedido e
     * acoes save|create|refuse, com as regras do Ativa Usuarios.
     *
     * @param array<string, mixed>|null $post null = so ler
     * @return array<string, mixed>
     */
    public static function account(Ticket $ticket, ?array $post): array
    {
        $req = \GlpiPlugin\Ativausuarios\Requests::class;
        if (!\Plugin::isPluginActive('ativausuarios') || !class_exists($req) || $req::ticketButton($ticket) === null) {
            return ['ok' => false, 'error' => 'Este chamado não tem acesso Microsoft para criar.'];
        }
        $error = '';
        $msg = '';
        $id = 0;
        try {
            $id = $req::openForTicket($ticket);
            switch ((string) ($post['do'] ?? '')) {
                case 'save':
                    $req::update($id, $post);
                    $msg = 'Dados salvos.';
                    break;
                case 'create':
                    // Fechar a janela no meio nao interrompe a criacao
                    ignore_user_abort(true);
                    set_time_limit(180);
                    $req::update($id, $post);
                    $r = $req::approveAndCreate($id);
                    $msg = 'Conta ' . $r['upn'] . ' criada.' . ($r['warnings'] !== [] ? ' Com avisos: ' . implode(' | ', $r['warnings']) : '');
                    break;
                case 'refuse':
                    $req::refuse($id, (string) ($post['reason'] ?? ''));
                    $msg = 'Pedido recusado.';
                    break;
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        return ['ok' => $error === '', 'error' => $error, 'message' => $msg, 'account' => $id > 0 ? $req::deskData($id) : null];
    }

    /** HTML da conversa em texto simples (o programa mostra texto). */
    public static function text(string $html): string
    {
        return self::unmark(self::marked($html, false));
    }

    /** Linha de tabela (pergunta | resposta) vira "Pergunta: resposta"; $open/$close em volta da resposta. */
    public static function cells(string $html, string $open = '', string $close = ''): string
    {
        $s = preg_replace_callback(
            '~<tr\b[^>]*>\s*<t[dh]\b[^>]*>((?:(?!</?t[dhr]\b).)*)</t[dh]>\s*<t[dh]\b[^>]*>((?:(?!</?t[dhr]\b).)*)</t[dh]>\s*</tr>~is',
            static function (array $m) use ($open, $close): string {
                $k = trim(strip_tags($m[1]));
                return $k . ($k === '' || preg_match('/[:?]$/u', $k) === 1 ? ' ' : ': ') . $open . trim($m[2]) . $close . '</tr>';
            },
            $html
        ) ?? $html;
        // Tabela com mais colunas: separa os valores
        return preg_replace('~</t[dh]>\s*(?=<t[dh]\b)~i', ' | ', $s) ?? $s;
    }

    private const MARKS = ["\x02", "\x03", "\x04", "\x05"];

    private static function unmark(string $s): string
    {
        return str_replace(self::MARKS, '', $s);
    }

    /** @return list<array{t: string, k: string}> trechos do texto: '' normal, 'b' resposta, 'h' titulo (vazio = sem destaque) */
    private static function runs(string $marked): array
    {
        $out = [];
        $k = '';
        foreach (preg_split('/([\x02-\x05])/', $marked, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $p) {
            if (in_array($p, self::MARKS, true)) {
                $k = ["\x02" => 'b', "\x04" => 'h'][$p] ?? '';
            } else {
                $out[] = ['t' => $p, 'k' => $k];
            }
        }
        return count($out) > 1 ? $out : [];
    }

    /** Texto com marcas em volta das respostas (\x02 \x03) e dos titulos (\x04 \x05). */
    private static function marked(string $html, bool $form): string
    {
        $html = self::cells(str_replace(self::MARKS, '', $html), "\x02", "\x03");
        $html = preg_replace('~<h[1-6]\b[^>]*>(.*?)</h[1-6]>~is', "\n\n\x04$1\x05\n", $html) ?? $html;
        if ($form && str_contains($html, 'Aberto pela abertura guiada')) {
            // <b>Pergunta:</b> resposta (pode ter mais de uma linha)
            $html = preg_replace('~<(b|strong)>([^<]+:)</\1>\s*(.*?)(?=(?:<br\s*/?>\s*)*(?:<(?:b|strong)>|</p>|$))~is', "$2 \x02$3\x03", $html) ?? $html;
        }
        // Paragrafos colados (</p><p>) sao a linha em branco digitada no programa
        $s = preg_replace('~</p><p\b[^>]*>~i', "\n\n", $html) ?? $html;
        // <br /> seguido de quebra no codigo (nl2br) e uma linha so
        $s = preg_replace('~<\s*br\s*/?>\r?\n?~i', "\n", $s) ?? $s;
        $s = preg_replace('~</\s*(p|div|li|tr|h[1-6])\s*>~i', "\n", $s) ?? $s;
        $s = preg_replace('~<\s*li[^>]*>~i', '• ', $s) ?? $s;
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace("/[ \t\x{00A0}]+/u", ' ', $s) ?? $s;
        $s = preg_replace("/ *\n */", "\n", $s) ?? $s;
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $s));
    }

    private static function clean(string $name): string
    {
        return trim((string) preg_replace('/\s*[-\x{2013}\x{2014}]\s*Ativa\s+Loca\S*\s*$/iu', '', $name));
    }
}
