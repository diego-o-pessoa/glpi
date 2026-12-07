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
TemplateRenderer::getInstance()->display('@ativacentral/computers.html.twig', ComputersList::data());
Html::footer();
