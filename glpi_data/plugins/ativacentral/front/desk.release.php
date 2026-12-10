<?php

declare(strict_types=1);

include '../../../inc/includes.php';

// A publicacao do Ativa Atendimento mudou para a aba Ativa Atendimento do Ativa Updater.
global $CFG_GLPI;
Html::redirect($CFG_GLPI['root_doc'] . '/plugins/ativaupdater/front/desk.php');
