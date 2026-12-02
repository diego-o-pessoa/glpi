<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\StatesPage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Cadastros > Status de itens (lista com filtro por tipo de item).
Session::checkCentralAccess();
if (!State::canView()) {
    throw new AccessDeniedHttpException();
}
Html::header('Status de itens', '', 'ac_registers');
TemplateRenderer::getInstance()->display('@ativacentral/states.html.twig', StatesPage::listData((string) ($_GET['type'] ?? '')));
Html::footer();
