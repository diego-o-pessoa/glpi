<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Janet IA dentro do programa Ativa Atendimento (etapa 4): a mesma Janet do
 * navegador (plugin janetia), com as mesmas conversas, ferramentas, memoria e
 * acoes com confirmacao. O programa manda a pergunta, consulta o andamento e
 * confirma/cancela as acoes propostas; com um chamado aberto a pergunta leva
 * o chamado como contexto (resumir, sugerir resposta...).
 */
final class DeskJanet
{
    /** Chat da Janet no programa: plugin ativo e configurado, chat ligado e a pessoa pode usar. */
    public static function ready(): bool
    {
        return class_exists(\GlpiPlugin\Janetia\Chat::class)
            && (new \Plugin())->isActivated('janetia')
            && \GlpiPlugin\Janetia\JanetConfig::chat()
            && \GlpiPlugin\Janetia\JanetConfig::canUse()
            && \GlpiPlugin\Janetia\JanetConfig::ready();
    }

    /** Cartao "Quem costuma resolver isso" do chamado sem responsavel (null = nao mostrar). */
    public static function triage(Ticket $ticket): ?array
    {
        try {
            return self::hasTriage() ? \GlpiPlugin\Janetia\Triage::card($ticket) : null;
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Triagem (chamado ' . $ticket->getID() . '): ' . $e->getMessage() . "\n");
            return null;
        }
    }

    /** Sugestao de responsavel na lista. @param list<int> $ids @return array<int, string> */
    public static function triageNames(array $ids): array
    {
        try {
            return self::hasTriage() ? \GlpiPlugin\Janetia\Triage::names($ids) : [];
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Triagem (lista): ' . $e->getMessage() . "\n");
            return [];
        }
    }

    public static function triageStamp(): string
    {
        return self::hasTriage() ? \GlpiPlugin\Janetia\Triage::stamp() : '';
    }

    private static function hasTriage(): bool
    {
        return (new \Plugin())->isActivated('janetia') && class_exists(\GlpiPlugin\Janetia\Triage::class)
            && \GlpiPlugin\Janetia\JanetConfig::triage();
    }

    /** @return array<string, mixed> */
    public static function ask(array $post, array $files = []): array
    {
        self::check();
        $me = (int) Session::getLoginUserID();
        $text = trim((string) ($post['text'] ?? ''));
        $mode = (string) ($post['mode'] ?? '');
        $ticketId = (int) ($post['ticket'] ?? 0);
        $projectId = (int) ($post['project'] ?? 0);
        $hasFiles = array_filter((array) ($files['error'] ?? []), static fn ($e) => (int) $e !== UPLOAD_ERR_NO_FILE) !== [];
        if ($ticketId > 0 && ($text !== '' || $mode !== '' || !$hasFiles)) {
            $text = self::withTicket($ticketId, $mode, $text);
        } elseif ($projectId > 0 && ($text !== '' || $mode !== '' || !$hasFiles)) {
            $text = self::withProject($projectId, $mode, $text);
        } elseif ($text === '' && !$hasFiles) {
            throw new \InvalidArgumentException('Escreva a pergunta.');
        }
        $r = \GlpiPlugin\Janetia\Chat::ask($me, (int) ($post['conversation'] ?? 0), $text, $files);
        return ['conv' => $r['conversation'], 'job' => $r['job'], 'title' => $r['title']];
    }

    /** @return array<string, mixed> */
    public static function poll(int $job): array
    {
        self::check();
        return \GlpiPlugin\Janetia\Chat::poll((int) Session::getLoginUserID(), $job);
    }

    /** @return array<string, mixed>|null */
    public static function load(int $conversation): ?array
    {
        self::check();
        return \GlpiPlugin\Janetia\Chat::conversation((int) Session::getLoginUserID(), $conversation);
    }

    /** @return list<array<string, mixed>> */
    public static function conversations(): array
    {
        self::check();
        return array_slice(\GlpiPlugin\Janetia\Chat::conversations((int) Session::getLoginUserID()), 0, 40);
    }

    /** Carimbo da lista e da conversa aberta (sincronia com o navegador). @return array<string, mixed> */
    public static function stamp(int $conv): array
    {
        self::check();
        return \GlpiPlugin\Janetia\Chat::stamp((int) Session::getLoginUserID(), $conv);
    }

    /** Confirmar ou cancelar uma acao proposta pela Janet. @return array<string, mixed> */
    public static function action(int $id, string $do): array
    {
        self::check();
        $me = (int) Session::getLoginUserID();
        return $do === 'confirm' ? \GlpiPlugin\Janetia\Actions::confirm($me, $id) : \GlpiPlugin\Janetia\Actions::cancel($me, $id);
    }

    public static function cancel(int $job): void
    {
        self::check();
        \GlpiPlugin\Janetia\Chat::cancel((int) Session::getLoginUserID(), $job);
    }

    private static function check(): void
    {
        if (!self::ready()) {
            throw new \InvalidArgumentException('A Janet IA não está disponível (plugin desligado ou sem configurar).');
        }
    }

    /** Pergunta com o chamado aberto no programa como contexto. */
    /** Projeto como contexto da pergunta. */
    private static function withProject(int $id, string $mode, string $text): string
    {
        $p = new \Project();
        if (!$p->getFromDB($id) || !$p->canViewItem() || !empty($p->fields['is_deleted'])) {
            throw new \InvalidArgumentException('Projeto não encontrado.');
        }
        $label = 'o projeto #' . Desk::projectNumber($id) . ' "' . $p->fields['name'] . '" (id interno ' . $id . ')';
        return match ($mode) {
            'summary' => 'Resuma ' . $label . ': objetivo, andamento, fases, o que está atrasado e o próximo passo. Curto, em tópicos.',
            'next'    => 'Olhando ' . $label . ', o que falta para concluir? Liste as tarefas em aberto e atrasadas, quem está com elas e o que destravar primeiro.',
            default   => '(Contexto: estou falando d' . $label . '.)' . "\n" . ($text !== '' ? $text : 'O que você me diz sobre este projeto?'),
        };
    }

    /**
     * Chamados, melhorias e projetos para anexar a conversa: pelo numero (#N) ou
     * pelo nome; sem busca, os mais recentes. So o que a pessoa pode ver.
     *
     * @return list<array{kind:string,id:int,number:int,title:string,status:string}>
     */
    public static function refs(string $q, string $kind): array
    {
        global $DB;
        self::check();
        $q = trim(ltrim(trim($q), '#'));
        $num = ctype_digit($q) ? (int) $q : 0;
        $out = [];
        $kinds = in_array($kind, ['ticket', 'improvement', 'project'], true) ? [$kind] : ['ticket', 'improvement', 'project'];
        $per = count($kinds) === 1 ? 25 : 10;

        if (array_intersect($kinds, ['ticket', 'improvement'])) {
            $ids = [];
            if ($num > 0) {
                if (in_array('ticket', $kinds, true) && ($id = TicketNumbers::idOf($num)) > 0) {
                    $ids[] = $id;
                }
                if (in_array('improvement', $kinds, true)) {
                    foreach ($DB->request(['SELECT' => 'tickets_id', 'FROM' => Improvements::TABLE, 'WHERE' => ['number' => $num]]) as $r) {
                        $ids[] = (int) $r['tickets_id'];
                    }
                }
            }
            $where = ['is_deleted' => 0];
            if ($q !== '' && $num === 0) {
                $where['name'] = ['LIKE', '%' . $q . '%'];
            }
            if ($q === '' || $num === 0) {
                foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => $where, 'ORDER' => 'date_mod DESC', 'LIMIT' => 150]) as $r) {
                    $ids[] = (int) $r['id'];
                }
            }
            $count = ['ticket' => 0, 'improvement' => 0];
            foreach (array_unique($ids) as $id) {
                $t = new Ticket();
                if (!$t->getFromDB($id) || !$t->canViewItem() || !empty($t->fields['is_deleted'])) {
                    continue;
                }
                $k = Improvements::isImprovement($id) ? 'improvement' : 'ticket';
                if (!in_array($k, $kinds, true) || $count[$k] >= $per) {
                    continue;
                }
                $count[$k]++;
                $out[] = ['kind' => $k, 'id' => $id, 'number' => TicketNumbers::of($id), 'title' => (string) $t->fields['name'],
                    'status' => (string) Ticket::getStatus((int) $t->fields['status'])];
            }
        }

        if (in_array('project', $kinds, true)) {
            $nums = Desk::projectNumbers();
            $ids = [];
            if ($num > 0) {
                $flip = array_flip($nums);
                if (isset($flip[$num])) {
                    $ids[] = (int) $flip[$num];
                }
            } else {
                $where = ['is_deleted' => 0, 'is_template' => 0];
                if ($q !== '') {
                    $where['name'] = ['LIKE', '%' . $q . '%'];
                }
                foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_projects', 'WHERE' => $where, 'ORDER' => 'date_mod DESC', 'LIMIT' => 100]) as $r) {
                    $ids[] = (int) $r['id'];
                }
            }
            $n = 0;
            foreach ($ids as $id) {
                $p = new \Project();
                if ($n >= $per || !$p->getFromDB($id) || !$p->canViewItem()) {
                    continue;
                }
                $n++;
                $out[] = ['kind' => 'project', 'id' => $id, 'number' => $nums[$id] ?? $id, 'title' => (string) $p->fields['name'],
                    'status' => (int) $p->fields['projectstates_id'] > 0 ? (string) \Dropdown::getDropdownName('glpi_projectstates', (int) $p->fields['projectstates_id']) : ''];
            }
        }
        return $out;
    }

    /**
     * Chamados, melhorias e projetos escolhidos no "+" do chat do navegador vao
     * na frente da pergunta. A tela le esta linha para mostrar as etiquetas.
     *
     * @param list<string> $refs "ticket:ID", "improvement:ID" ou "project:ID"
     */
    public static function withRefs(array $refs, string $text): string
    {
        self::check();
        $labels = [];
        foreach (array_slice(array_unique($refs), 0, 5) as $ref) {
            [$kind, $id] = array_pad(explode(':', (string) $ref, 2), 2, '');
            $id = (int) $id;
            $item = $kind === 'project' ? new \Project() : new Ticket();
            if ($id <= 0 || !$item->getFromDB($id) || !$item->canViewItem() || !empty($item->fields['is_deleted'])) {
                throw new \InvalidArgumentException($kind === 'project' ? 'Projeto não encontrado.' : 'Chamado não encontrado.');
            }
            $what = $kind === 'project' ? 'projeto #' . Desk::projectNumber($id)
                : (Improvements::isImprovement($id) ? 'melhoria' : 'chamado') . ' #' . TicketNumbers::of($id);
            // O nome fica entre aspas numa linha so
            $name = trim((string) preg_replace('/\s+/u', ' ', str_replace('"', "'", (string) $item->fields['name'])));
            $labels[] = $what . ' "' . $name . '" (id interno ' . $id . ')';
        }
        if ($labels === []) {
            return $text;
        }
        $default = count($labels) > 1 ? 'O que você me diz sobre estes itens?' : 'O que você me diz sobre este item?';
        return '(Contexto: estou falando de ' . implode('; ', $labels) . '.)' . "\n" . ($text !== '' ? $text : $default);
    }

    private static function withTicket(int $id, string $mode, string $text): string
    {
        $t = new Ticket();
        if (!$t->getFromDB($id) || !$t->canViewItem()) {
            throw new \InvalidArgumentException('Chamado não encontrado.');
        }
        $imp = Improvements::isImprovement($id);
        $ref = ($imp ? 'melhoria' : 'chamado') . ' #' . TicketNumbers::of($id) . ' (id interno ' . $id . ')';
        $label = ($imp ? 'a ' : 'o ') . $ref;
        return match ($mode) {
            'summary' => 'Resuma ' . $label . ' que estou atendendo no Ativa Atendimento: o que foi pedido, o que já foi feito, '
                . 'a situação agora (status, SLA) e o próximo passo que você sugere. Curto, em tópicos.',
            'draft'   => 'Escreva um rascunho da próxima resposta ao solicitante ' . ($imp ? 'da ' : 'do ') . $ref . ', que estou atendendo no Ativa Atendimento. '
                . 'Leia a conversa inteira antes. Tom cordial e direto, em português, sem prometer prazo que não esteja no chamado. '
                . ($text !== '' ? 'O que eu quero dizer: ' . $text . '. ' : '')
                . 'Responda SOMENTE com o texto da resposta, pronto para eu revisar e enviar: sem título, sem comentários antes ou depois e sem Markdown.',
            'next'    => 'Olhando ' . $label . ', o que falta para resolver? Liste os próximos passos práticos, em ordem, e o que preciso perguntar ao solicitante, se faltar informação.',
            default   => '(Contexto: estou atendendo ' . $label . ' no Ativa Atendimento.)' . "\n" . ($text !== '' ? $text : 'O que você me diz sobre este chamado?'),
        };
    }
}
