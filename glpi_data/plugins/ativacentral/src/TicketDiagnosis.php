<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Session;
use Ticket;
use Toolbox;

/**
 * Diagnostico automatico no chamado: ao abrir um chamado de computador, rede
 * ou software, o robo Jarbas deixa uma nota privada (so o T.I. ve) com o
 * retrato da maquina pelo Workspace/Guardian: pontos de atencao, uso de
 * CPU/memoria/disco, ligado ha, rede, antivirus e os programas que mais pesam.
 */
class TicketDiagnosis
{
    /** Categoria => subcategorias que recebem o diagnostico ([] = todas). */
    public const SUBS = [
        'Infraestrutura'    => ['Computador e Notebook', 'Internet e Wifi', 'Periféricos'],
        'Software Diversos' => [],
        'Protheus'          => ['Erro Sistema'],
    ];

    /** @var array<int, int> chamado => computador achado pelo IP de quem abriu */
    private static array $pending = [];

    /** Gancho item_add de Ticket (pela abertura do Sla). */
    public static function onTicketAdd(Ticket $ticket): void
    {
        $id = (int) $ticket->getID();
        if ($id <= 0 || !empty($ticket->input['_disablenotif'])) {
            return;
        }
        $jarbas = (int) (\Config::getConfigurationValues('plugin:ativacentral', ['jarbas_user'])['jarbas_user'] ?? 0);
        if ($jarbas > 0 && (int) ($ticket->fields['users_id_recipient'] ?? 0) === $jarbas) {
            return;
        }
        if (self::$pending === []) {
            // No fim da requisicao: o computador escolhido na abertura guiada ja foi ligado
            register_shutdown_function([self::class, 'flush']);
        }
        self::$pending[$id] = 0;
    }

    public static function flush(): void
    {
        foreach (array_keys(self::$pending) as $id) {
            try {
                self::run((int) $id);
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', "Diagnostico do chamado #$id: " . $e->getMessage() . "\n");
            }
        }
        self::$pending = [];
    }

    public static function run(int $id): void
    {
        global $DB;
        $ticket = new Ticket();
        if (!$ticket->getFromDB($id) || Improvements::isImprovement($id)) {
            return;
        }
        $linked = self::linkedComputer($id);
        if ($linked === 0 && !self::wanted((int) $ticket->fields['itilcategories_id'])) {
            return;
        }
        $requester = (int) ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_tickets_users',
            'WHERE' => ['tickets_id' => $id, 'type' => \CommonITILActor::REQUESTER], 'LIMIT' => 1])->current()['users_id'] ?? 0);
        [$pcId, $how] = self::computerFor($linked, $requester);
        if ($pcId <= 0) {
            return;
        }
        $d = ComputerPage::diagnosis($pcId, $id);
        if ($d === null) {
            return;
        }
        $jarbas = CertRequests::jarbasId();
        if ($jarbas <= 0) {
            return;
        }
        (new \ITILFollowup())->add([
            'itemtype'       => Ticket::class,
            'items_id'       => $id,
            'users_id'       => $jarbas,
            'content'        => self::html($d, $how) . "\n<!-- ATENDENTE_REPLY -->",
            'is_private'     => 1,
            '_disablenotif'  => true,
            // A nota do robo nao conta como "atendimento iniciado" no chamado
            '_do_not_compute_takeintoaccount' => true,
        ]);
    }

    /** Subcategoria do chamado esta na lista? */
    private static function wanted(int $categoryId): bool
    {
        [$cat, $sub] = TicketCategories::split($categoryId);
        if (!isset(self::SUBS[$cat])) {
            return false;
        }
        return self::SUBS[$cat] === [] || in_array($sub, self::SUBS[$cat], true);
    }

    private static function linkedComputer(int $id): int
    {
        global $DB;
        $row = $DB->request(['SELECT' => ['items_id'], 'FROM' => 'glpi_items_tickets',
            'WHERE' => ['tickets_id' => $id, 'itemtype' => 'Computer'], 'ORDER' => 'id', 'LIMIT' => 1])->current();
        return (int) ($row['items_id'] ?? 0);
    }

    /**
     * Computador do chamado: o ligado ao chamado; senao o que a pessoa usa agora
     * (IP do navegador = IP do agente e VPN dela, quando ela mesma abriu); senao
     * o do cadastro dela.
     *
     * @return array{0: int, 1: string}
     */
    private static function computerFor(int $linked, int $requester): array
    {
        global $DB;
        if ($linked > 0) {
            return [$linked, 'ligado ao chamado'];
        }
        if ($requester <= 0) {
            return [0, ''];
        }
        if ((int) Session::getLoginUserID() === $requester) {
            $v = CertRequests::verifyRequest($requester);
            if ((int) $v['computers_id'] > 0 && CertRequests::checksOk($v['checks'])) {
                return [(int) $v['computers_id'], 'em uso por quem abriu o chamado'];
            }
        }
        $row = $DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_computers',
            'WHERE' => ['users_id' => $requester, 'is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'date_mod DESC', 'LIMIT' => 1])->current();
        return [(int) ($row['id'] ?? 0), 'do cadastro de quem abriu o chamado'];
    }

    private static function html(array $d, string $how): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8');
        $out = '<p><b>Diagnóstico automático do computador</b> <a href="' . htmlspecialchars($d['url'], ENT_QUOTES, 'UTF-8') . '">' . $e($d['name']) . '</a>'
            . ' · ' . $e($how) . '<br>Retrato do momento da abertura (' . $e($d['source']) . '). Nota privada: só o T.I. vê.</p>';
        if ($d['alerts'] !== []) {
            $out .= '<p><b>Pontos de atenção</b></p><ul>';
            foreach ($d['alerts'] as $a) {
                $out .= '<li>' . $e($a) . '</li>';
            }
            $out .= '</ul>';
        } else {
            $out .= '<p><b>Pontos de atenção:</b> nada fora do normal.</p>';
        }
        $out .= '<ul>';
        foreach ($d['rows'] as $k => $v) {
            $out .= '<li><b>' . $e((string) $k) . ':</b> ' . $e($v) . '</li>';
        }
        if ($d['top'] !== []) {
            $out .= '<li><b>Programas que mais usam memória:</b> ' . $e(implode(', ', $d['top'])) . '</li>';
        }
        return $out . '</ul>';
    }
}
