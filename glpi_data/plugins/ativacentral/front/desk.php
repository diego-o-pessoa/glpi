<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Desk;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Central de Atendimento (Ativa Atendimento): tela propria, sem a moldura do
// GLPI, usada pelo programa do Windows e tambem pelo navegador.
Session::checkCentralAccess();
if (!Session::haveRightsOr('ticket', [Ticket::READALL, Ticket::READMY, Ticket::READGROUP, Ticket::READASSIGN])) {
    throw new AccessDeniedHttpException();
}

// So para o pessoal do T.I. (equipe e gestor do setor das melhorias, em Gestores).
if (!Desk::allowed()) {
    if (isset($_GET['json'])) {
        http_response_code(403);
        return;
    }
    Html::popHeader('Ativa Atendimento');
    TemplateRenderer::getInstance()->display('@ativacentral/desk_denied.html.twig', Desk::deniedData());
    Html::popFooter();
    return;
}

if (isset($_GET['json'])) {
    // Atualizacao da lista sem recarregar a pagina.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(Desk::rows(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}

Html::popHeader('Ativa Atendimento');
TemplateRenderer::getInstance()->display('@ativacentral/desk.html.twig', Desk::data());
Html::popFooter();
