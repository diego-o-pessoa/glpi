<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\UsersList;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Usuarios e equipes > lista de usuarios no estilo do Ativa Central.
Session::checkCentralAccess();
if (!UsersList::canView()) {
    throw new AccessDeniedHttpException();
}

$GLOBALS['ATIVACENTRAL_SECTION'] = 'admin';
Html::header('Usuários', '', 'admin', 'user');
try {
    TemplateRenderer::getInstance()->display('@ativacentral/users.html.twig', UsersList::data());
} catch (Throwable $e) {
    // Mostra o motivo e guarda no log, em vez do erro generico
    Toolbox::logInFile('ativacentral', 'Usuarios: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
    echo "<div class='alert alert-danger m-3'>Não foi possível montar a lista de usuários: " . htmlescape($e->getMessage()) . '</div>';
}
Html::footer();
