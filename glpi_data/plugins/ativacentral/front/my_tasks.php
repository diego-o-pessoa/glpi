<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\MyTasks;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// "Minhas tarefas" dos projetos no estilo novo (substitui a busca nativa do GLPI).
Session::checkCentralAccess();
if (!ProjectTask::canView()) {
    throw new AccessDeniedHttpException();
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'projects';
Html::header('Minhas tarefas', '', 'ac_project');
TemplateRenderer::getInstance()->display('@ativacentral/my_tasks.html.twig', MyTasks::data());
Html::footer();
