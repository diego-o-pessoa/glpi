<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\ComputersList;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Ativos > Computadores no estilo do Ativa Central (usuario pela VPN).
Session::checkCentralAccess();
if (!ComputersList::canView()) {
    throw new AccessDeniedHttpException();
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'computers';
Html::header('Computadores', '', 'assets', 'computer');
try {
    TemplateRenderer::getInstance()->display('@ativacentral/computers.html.twig', ComputersList::data());
} catch (Throwable $e) {
    // Mostra o motivo (so T.I. ve esta tela) e guarda no log, em vez do erro generico
    Toolbox::logInFile('ativacentral', 'Computadores: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
    echo "<div class='alert alert-danger m-3'>Não foi possível montar a lista de computadores: " . htmlescape($e->getMessage())
        . " <a href='" . htmlescape(ComputersList::classicUrl()) . "'>Abrir a lista do GLPI</a></div>";
}
Html::footer();
