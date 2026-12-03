<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\Shell;

include '../../../inc/includes.php';

// Botao "Trocar para Self-Service" do menu do usuario: muda para o perfil
// Self-Service e abre a Visao Geral do portal.
Session::checkLoginUser();

$id = Shell::selfServiceProfileId();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $id <= 0) {
    Html::redirect(Shell::glpiUrl('/front/central.php'));
}

Session::changeProfile($id);
Html::redirect(Shell::glpiUrl('/plugins/painel/front/overview.php'));
