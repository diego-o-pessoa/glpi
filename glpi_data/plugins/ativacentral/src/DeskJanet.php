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
    /** Plugin da Janet ativo, configurado e a pessoa pode usar. */
    public static function ready(): bool
    {
        return class_exists(\GlpiPlugin\Janetia\Chat::class)
            && (new \Plugin())->isActivated('janetia')
            && \GlpiPlugin\Janetia\JanetConfig::canUse()
            && \GlpiPlugin\Janetia\JanetConfig::ready();
    }

    /** @return array<string, mixed> */
    public static function ask(array $post): array
    {
        self::check();
        $me = (int) Session::getLoginUserID();
        $text = trim((string) ($post['text'] ?? ''));
        $mode = (string) ($post['mode'] ?? '');
        $ticketId = (int) ($post['ticket'] ?? 0);
        if ($ticketId > 0) {
            $text = self::withTicket($ticketId, $mode, $text);
        } elseif ($text === '') {
            throw new \InvalidArgumentException('Escreva a pergunta.');
        }
        $r = \GlpiPlugin\Janetia\Chat::ask($me, (int) ($post['conversation'] ?? 0), $text);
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
