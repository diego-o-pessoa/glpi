<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Atualizacoes do chamado (status, aprovacao, atendente, tipo) mostradas como
 * linha do tempo compacta entre as mensagens. Usado na tela do atendente
 * (TicketView) e no Self-Service (painel/front/ticket.php).
 *
 * Cada atualizacao: ['kind' => status|ok|no|ask|tech|type|info, 'icon' => ti-*,
 * 'html' => texto pronto (escapado), 'date_raw' => Y-m-d H:i:s].
 */
class TimelineUpdates
{
    /** Quantas ficam visiveis quando o bloco passa de MAX_OPEN. */
    public const KEEP = 2;
    public const MAX_OPEN = 4;

    private const ICONS = [
        'status' => 'ti-flag',
        'ok'     => 'ti-check',
        'no'     => 'ti-x',
        'ask'    => 'ti-user-question',
        'tech'   => 'ti-user',
        'type'   => 'ti-transfer',
        'info'   => 'ti-info-small',
    ];

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function first(string $name): string
    {
        $name = trim($name);
        return $name === '' ? '' : explode(' ', $name)[0];
    }

    /** Pilula colorida de uma situacao pelo nome ("Em execucao" -> tom cyan). */
    public static function pill(string $label): string
    {
        $tone = 'gray';
        foreach (array_merge(array_values(Statuses::SITUATIONS), array_values(Statuses::STATUS)) as $s) {
            if (mb_strtolower($s[0]) === mb_strtolower($label)) {
                $tone = $s[1];
                break;
            }
        }
        return '<span class="ac-tl-pill is-' . $tone . '">' . self::e($label) . '</span>';
    }

    private static function make(string $kind, string $html, string $date, array $extra = []): array
    {
        return ['kind' => $kind, 'icon' => self::ICONS[$kind], 'html' => $html, 'date_raw' => $date] + $extra;
    }

    /**
     * Converte um texto de evento (glpi_plugin_ativacentral_ticketevents) em
     * atualizacoes. $forUser = visao do Self-Service (frases para o usuario,
     * sem detalhes internos). Lista vazia = nao mostrar.
     *
     * @return list<array<string, mixed>>
     */
    public static function fromEvent(string $text, string $author, string $date, bool $forUser = false): array
    {
        $text = trim($text);
        $by = $author !== '' ? ' <span class="ac-tl-by">por ' . self::e(self::first($author)) . '</span>' : '';
        if (preg_match('/^Status definido como "(.+)"$/u', $text, $m)) {
            return [self::make('status', '<span class="ac-tl-what">' . ($forUser ? 'Situação' : 'Status') . '</span> ' . self::pill($m[1]) . ($forUser ? '' : $by), $date, ['status' => $m[1]])];
        }
        if (str_starts_with($text, 'Status removido')) {
            return [];
        }
        if (preg_match('/^Melhoria aprovada por (.+?); respons[aá]vel: (.+)$/u', $text, $m)) {
            if ($forUser) {
                return [
                    self::make('ok', '<span class="ac-tl-what">Sua melhoria foi</span> ' . '<span class="ac-tl-pill is-green">Aprovada</span>', $date),
                    self::make('tech', '<b>' . self::e($m[2]) . '</b> <span class="ac-tl-what">vai cuidar do seu pedido</span>', $date),
                ];
            }
            // A aprovacao ja aparece pela validacao; aqui fica o responsavel.
            return [self::make('tech', '<span class="ac-tl-what">Responsável:</span> <b>' . self::e($m[2]) . '</b>', $date)];
        }
        if (preg_match('/^Melhoria aprovada por (.+)$/u', $text)) {
            // Sem responsavel: para o atendente a aprovacao ja aparece pela validacao
            return $forUser ? [self::make('ok', '<span class="ac-tl-what">Sua melhoria foi</span> <span class="ac-tl-pill is-green">Aprovada</span>', $date)] : [];
        }
        if (preg_match('/^Melhoria rejeitada por (.+)$/u', $text, $m)) {
            return $forUser ? [self::make('no', '<span class="ac-tl-what">Sua melhoria</span> <span class="ac-tl-pill is-red">não foi aprovada</span>', $date)] : [];
        }
        if (preg_match('/^(.+) (?:está atendendo o chamado|é o responsável pelo chamado)$/u', $text, $m)) {
            return [self::make('tech', '<b>' . self::e($m[1]) . '</b> <span class="ac-tl-what">' . ($forUser ? 'está cuidando do seu pedido' : 'assumiu o atendimento') . '</span>', $date)];
        }
        if (str_starts_with($text, 'Tipo alterado')) {
            return $forUser ? [] : [self::make('type', '<span class="ac-tl-what">' . self::e($text) . '</span>', $date)];
        }
        return [self::make('info', '<span class="ac-tl-what">' . self::e($text) . '</span>', $date)];
    }

    /** Pedido de aprovacao (TicketValidation) na visao do atendente. */
    public static function fromAsk(string $author, string $who, string $date, string $comment = ''): array
    {
        $html = '<b>' . self::e(self::first($author)) . '</b> <span class="ac-tl-what">pediu aprovação a</span> <b>' . self::e($who) . '</b>';
        return self::make('ask', $html, $date, ['title' => $comment]);
    }

    /** Resposta da aprovacao na visao do atendente. */
    public static function fromAnswer(string $author, bool $approved, string $date, string $comment = '', bool $improvement = false): array
    {
        $html = '<b>' . self::e(self::first($author)) . '</b> <span class="ac-tl-what">' . ($approved ? 'aprovou' : 'recusou') . ($improvement ? ' a melhoria' : '') . '</span> '
            . '<span class="ac-tl-pill is-' . ($approved ? 'green' : 'red') . '">' . ($approved ? 'Aprovada' : 'Recusada') . '</span>';
        if ($comment !== '' && !$approved) {
            $html .= ' <span class="ac-tl-by">· ' . self::e(mb_strimwidth($comment, 0, 120, '…')) . '</span>';
        }
        return self::make($approved ? 'ok' : 'no', $html, $date, ['title' => $comment]);
    }

    /**
     * Junta atualizacoes seguidas num bloco. $items: itens da conversa; os que
     * tem 'update' viram parte de um bloco ['type' => 'Updates', 'updates' => [...],
     * 'hidden' => n]. Status seguidos viram "de -> para".
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function group(array $items): array
    {
        $out = [];
        $block = null;
        $flush = static function () use (&$out, &$block): void {
            if ($block !== null && $block['updates'] !== []) {
                $n = count($block['updates']);
                $block['hidden'] = $n > self::MAX_OPEN ? $n - self::KEEP : 0;
                $out[] = $block;
            }
            $block = null;
        };
        foreach ($items as $it) {
            if (!isset($it['update'])) {
                $flush();
                $out[] = $it;
                continue;
            }
            $block ??= ['type' => 'Updates', 'updates' => []];
            foreach ($it['update'] as $u) {
                $u['date'] = $it['date'] ?? $u['date_raw'];
                $last = end($block['updates']);
                if ($u['kind'] === 'status' && $last !== false && $last['kind'] === 'status' && isset($last['status'], $u['status'])) {
                    // Status seguidos: "Em execucao -> Aguardando terceiro"
                    array_pop($block['updates']);
                    $u['from'] = (string) ($last['from'] ?? $last['status']);
                    if ($u['from'] !== $u['status']) {
                        $u['html'] = preg_replace('/(<span class="ac-tl-pill[^"]*">)/u', self::pill($u['from']) . ' <span class="ac-tl-arrow">→</span> $1', $u['html'], 1);
                    }
                }
                $block['updates'][] = $u;
            }
        }
        $flush();
        return $out;
    }
}
