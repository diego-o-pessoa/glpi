<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonITILActor;
use Ticket_User;
use Toolbox;

/**
 * Pedido de compra: nunca vai direto para Compras. O chamado fica com o
 * gestor do T.I. (setor das melhorias em Gestores), que decide e encaminha;
 * os outros gestores do T.I. acompanham e todos recebem aviso no sino
 * (e no Windows, pelo Guardian).
 */
final class PurchaseRequest
{
    /** Frase do topo do chamado: "X está solicitando Y para Z, pois W." */
    public static function summary(int $uid, string $what, string $forWhom, string $why): string
    {
        $who = TaskApproval::userName($uid) ?: 'Usuário #' . $uid;
        $text = $who . ' está solicitando ' . $what . ($forWhom !== '' ? ' para ' . $forWhom : '') . ($why !== '' ? ', pois ' . $why : '') . '.';
        return '<p style="padding:10px 12px;border-left:4px solid #0b457e;background:#eaf1f9"><b>Pedido de compra:</b> '
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '<br>Fica com o gestor do T.I. para aprovar e encaminhar a Compras.</p>';
    }

    /** Coloca o chamado com o gestor do T.I. e avisa. */
    public static function toManager(int $ticketId, string $title): void
    {
        if ($ticketId <= 0) {
            return;
        }
        $managers = Managers::improvementApprovers();
        if ($managers === []) {
            Toolbox::logInFile('ativacentral', "Pedido de compra #$ticketId sem gestor do T.I. em Gestores\n");
            return;
        }
        try {
            (new Ticket_User())->add(['tickets_id' => $ticketId, 'users_id' => $managers[0], 'type' => CommonITILActor::ASSIGN]);
            foreach (array_slice($managers, 1) as $uid) {
                People::addTicketViewer($ticketId, $uid);
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Pedido de compra #' . $ticketId . ': ' . $e->getMessage() . "\n");
        }
        foreach ($managers as $uid) {
            NotificationsMenu::pushFeed($uid, 'approval', 'Pedido de compra #' . $ticketId, mb_substr($title, 0, 200), People::ticketUrl($ticketId));
        }
    }
}
