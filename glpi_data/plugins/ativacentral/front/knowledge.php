<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\KnowledgeBase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Base de conhecimento: lista de artigos no estilo novo.
Session::checkCentralAccess();
if (!KnowbaseItem::canView()) {
    throw new AccessDeniedHttpException();
}

Html::header('Base de conhecimento', '', 'ac_kb');
TemplateRenderer::getInstance()->display('@ativacentral/knowledge.html.twig', KnowledgeBase::listData());
Html::footer();
