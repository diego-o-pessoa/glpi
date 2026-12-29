<?php

namespace GlpiPlugin\Ativacentral;

use Dropdown;
use Ticket;
use Toolbox;
use UserEmail;

/**
 * E-mail para o T.I. inteiro quando chega chamado novo na fila.
 * O tipo (melhoria) e a aprovacao antes do atendimento sao gravados depois do
 * item_add, por isso o envio fica para o fim da requisicao.
 */
class NewTicketMail
{
    /** @var list<int> */
    private static array $pending = [];

    /** Gancho item_add de Ticket. */
    public static function onTicketAdd(Ticket $ticket): void
    {
        $id = (int) $ticket->getID();
        // Importacao (sem e-mail) e chamado automatico do robo Jarbas ficam de fora
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        if ($id <= 0 || !empty($ticket->input['_disablenotif'])
            || ($jarbas > 0 && (int) ($ticket->fields['users_id_recipient'] ?? 0) === $jarbas)) {
            return;
        }
        if (self::$pending === []) {
            register_shutdown_function([self::class, 'flush']);
        }
        self::$pending[] = $id;
    }

    public static function flush(): void
    {
        foreach (array_unique(self::$pending) as $id) {
            try {
                // Melhoria tem aviso proprio; com aprovacao antes, vai quando for liberado
                if (Improvements::isImprovement($id) || OpenApproval::has($id)) {
                    continue;
                }
                self::send($id, false);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', "E-mail de chamado novo #$id: " . $e->getMessage() . "\n");
            }
        }
        self::$pending = [];
    }

    /** @return list<int> membros do T.I. e gestores do T.I. */
    private static function team(): array
    {
        return array_values(array_unique(array_merge(Managers::improvementTeam(), Managers::improvementApprovers())));
    }

    /** Envia o aviso; $released = chamado liberado depois da aprovacao do gestor. */
    public static function send(int $id, bool $released): void
    {
        global $DB, $CFG_GLPI;
        $ticket = new Ticket();
        if (!$ticket->getFromDB($id) || in_array((int) $ticket->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true)) {
            return;
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $requesters = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id, 'type' => \CommonITILActor::REQUESTER]]) as $r) {
            $requesters[(int) $r['users_id']] = UserNames::clean((string) getUserName((int) $r['users_id']));
        }
        $to = array_diff(self::team(), array_keys($requesters));
        if ($to === []) {
            return;
        }
        $label = TicketNumbers::label($id);
        $name = (string) $ticket->fields['name'];
        $cat = (int) $ticket->fields['itilcategories_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_itilcategories', (int) $ticket->fields['itilcategories_id']) : '';
        $rows = [
            'Solicitante' => $e($requesters !== [] ? implode(', ', array_filter($requesters)) : '—'),
            'Categoria'   => $e($cat !== '' ? str_replace(' > ', ' › ', $cat) : '—'),
            'Prioridade'  => $e((string) Ticket::getPriorityName((int) $ticket->fields['priority'])),
            'Aberto em'   => $e(date('d/m/Y H:i', strtotime((string) $ticket->fields['date']) ?: time())),
        ];
        $desc = self::descText((string) $ticket->fields['content']);
        $table = '<table style="border-collapse:collapse;width:100%;font-size:14px">';
        foreach ($rows as $k => $v) {
            $table .= '<tr><td style="color:#6b7280;width:120px;padding:3px 0">' . $k . '</td><td style="padding:3px 0">' . $v . '</td></tr>';
        }
        $table .= '</table>';
        if ($desc !== '') {
            $table .= self::descBox($desc);
        }
        $subject = ($released ? 'Chamado liberado para o T.I.: ' : 'Novo chamado ') . $label . ' ' . $name;
        $intro = $released ? 'O gestor aprovou e o chamado entrou na fila do T.I.' : 'Chegou um chamado novo na fila do T.I.';
        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        $html = Mail::layoutPublic($label . ' ' . $e($name), $intro, $table, 'Abrir o chamado', $e($base . TicketView::url($id)), 'Aviso automático da Central Ativa T.I para a equipe de T.I.');
        $text = $intro . "\n\n" . $label . ' ' . $name . "\n" . implode("\n", array_map(static fn ($k, $v) => $k . ': ' . html_entity_decode($v), array_keys($rows), $rows))
            . ($desc !== '' ? "\n\n" . $desc : '') . "\n\n" . $base . TicketView::url($id);
        foreach ($to as $uid) {
            $email = (string) UserEmail::getDefaultForUser((int) $uid);
            if ($email !== '') {
                // Os prints/arquivos do chamado vao anexados ao e-mail
                Mail::queueSystemMail($email, $subject, $html, $text, 'ativa_ticket_new_ti', 'Ticket', $id, true);
            }
        }
    }

    /**
     * Descricao do chamado em texto, uma pergunta por linha (as quebras do
     * HTML viram linhas), sem a linha de anexos e cortada em $max letras.
     */
    public static function descText(string $content, int $max = 1500): string
    {
        $raw = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw = DeskApi::cells($raw);
        $raw = (string) preg_replace('~<\s*(br|/p|/div|/li|/tr|/h\d)\b[^>]*>~i', "\n", $raw);
        $lines = [];
        foreach (preg_split('/\R/u', html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $line) {
            $line = trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $line));
            if ($line !== '' && !preg_match('/^Anexos?\s*:/iu', $line)) {
                $lines[] = $line;
            }
        }
        $desc = implode("\n", $lines);
        return mb_strlen($desc) > $max ? mb_substr($desc, 0, $max) . '…' : $desc;
    }

    /** Caixa cinza com a descricao, linha a linha (vazio = nada). */
    public static function descBox(string $desc): string
    {
        if ($desc === '') {
            return '';
        }
        return '<div style="background:#f3f4f6;border-left:3px solid #0b5cad;padding:10px 12px;margin:12px 0;border-radius:4px;line-height:1.6;font-size:14px">'
            . nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8')) . '</div>';
    }
}
