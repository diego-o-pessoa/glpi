<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;

/**
 * Central de Atendimento (programa Ativa Atendimento): lista no estilo de um
 * programa, com os filtros na lateral (Chamados e Meus chamados). Os dados
 * vem de TicketsList; o chamado abre a tela ticket.view.php dentro da janela.
 */
final class Desk
{
    public static function url(): string
    {
        return Shell::url('/front/desk.php');
    }

    /** Central e programa sao so do T.I.; quem administra o GLPI tambem entra. */
    public static function allowed(): bool
    {
        return Vault::isTI() || (bool) Session::haveRight('config', UPDATE);
    }

    /** @return array<string, string> */
    public static function deniedData(): array
    {
        return [
            'name'    => trim((string) preg_replace('/\s+-\s+Ativa\s+Loca\S*o$/iu', '', (string) getUserName((int) Session::getLoginUserID()))),
            'logo'    => Shell::url('/img/ativa-wordmark.png'),
            'logout'  => Shell::glpiUrl('/front/logout.php?noAUTO=1'),
            'css_url' => Shell::assetUrl('css/desk.css'),
        ];
    }

    /** Linhas da lista (tambem usadas na atualizacao automatica). */
    public static function rows(): array
    {
        $data = TicketsList::data();
        $rows = [];
        foreach ($data['tickets'] as $t) {
            $rows[] = [
                'id'        => $t['id'],
                'name'      => $t['name'],
                'category'  => $t['category'],
                'cat'       => $t['cat_root'],
                'module'    => $t['module'],
                'prio'      => min(5, max(2, (int) $t['priority'])),
                'prio_label' => TicketForm::PRIORITIES[min(5, max(2, (int) $t['priority']))] ?? $t['priority_label'],
                'requester' => $t['requester'],
                'techs'     => $t['techs'],
                'mine'      => $t['mine'],
                'watching'  => $t['watching'],
                'open'      => $t['open'],
                'sit'       => $t['situation'],
                'sit_label' => $t['sit_label'],
                'sit_tone'  => $t['sit_tone'],
                'st'        => $t['st'],
                'st_label'  => $t['st_label'],
                'st_tone'   => $t['st_tone'],
                'sla'       => $t['sla'] === null ? null : ['label' => $t['sla']['label'], 'tone' => $t['sla']['tone']],
                'sla_key'   => $t['sla_key'],
                'date'      => $t['date'],
                'ts'        => $t['ts'],
                'age'       => $t['age'],
            ];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        $me = (int) Session::getLoginUserID();
        $name = trim((string) preg_replace('/\s+-\s+Ativa\s+Loca\S*o$/iu', '', (string) getUserName($me)));
        $parts = preg_split('/\s+/u', $name) ?: ['?'];
        $initials = mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));

        $categories = [];
        foreach (TicketCategories::CATEGORIES as $cname => [, $icon]) {
            $categories[] = ['key' => $cname, 'icon' => $icon];
        }
        $priorities = [];
        foreach ([5, 4, 3, 2] as $p) {
            $priorities[] = ['key' => $p, 'label' => TicketForm::PRIORITIES[$p]];
        }
        $statuses = [];
        foreach (Statuses::STATUS as $key => [$label, $tone]) {
            $statuses[] = ['key' => $key, 'label' => $label, 'tone' => $tone];
        }

        return [
            'rows'        => self::rows(),
            'me_name'     => $name,
            'me_initials' => $initials,
            'categories'  => $categories,
            'priorities'  => $priorities,
            'statuses'    => $statuses,
            'can_improve' => Session::haveRight('ticket', Ticket::READALL),
            'urls'        => [
                'json'     => self::url() . '?json=1',
                'ticket'   => Shell::url('/front/ticket.view.php?id='),
                'new'      => Session::haveRight('ticket', CREATE) ? TicketForm::newUrl() : '',
                'improve'  => Improvements::url(),
                'notif'    => NotificationsMenu::url(),
                'logo'     => Shell::url('/img/ativa-wordmark.png'),
                'symbol'   => Shell::url('/img/ativa-symbol.png'),
                'home'     => Shell::glpiUrl('/front/central.php'),
            ],
            'css_url'     => Shell::assetUrl('css/desk.css'),
            'js_url'      => Shell::assetUrl('js/desk.js'),
        ];
    }
}
